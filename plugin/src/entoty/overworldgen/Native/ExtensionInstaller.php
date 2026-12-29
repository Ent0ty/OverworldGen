<?php

declare(strict_types=1);

namespace entoty\overworldgen\Native;

use Symfony\Component\Filesystem\Path;
use entoty\overworldgen\Exception\OverworldGenException;
use pocketmine\plugin\PluginBase;
use pocketmine\utils\Filesystem;
use function array_unique;
use function basename;
use function chmod;
use function copy;
use function error_get_last;
use function explode;
use function fclose;
use function feof;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fread;
use function getenv;
use function hash_file;
use function html_entity_decode;
use function ini_get;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function is_writable;
use function json_decode;
use function mkdir;
use function php_ini_loaded_file;
use function php_uname;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_context_create;
use function stream_copy_to_stream;
use function strtolower;
use function substr;
use function trim;
use function urldecode;
use const ENT_QUOTES;
use const FILE_APPEND;
use const JSON_THROW_ON_ERROR;
use const PATH_SEPARATOR;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_OS_FAMILY;

/**
 * Downloads the "overworldgen" extension matching this server (Linux x86_64, PHP 8.4 ZTS)
 * from a GitHub release and installs it into the PHP extension directory.
 *
 * PHP only loads extensions when the process starts, so a successful install can only
 * take effect after a server restart. Callers are expected to disable the plugin for
 * the remainder of this start and tell the user to restart.
 */
final class ExtensionInstaller
{

	private const REPOSITORY = "Ent0ty/OverworldGen";
	private const RELEASES_URL = "https://github.com/Ent0ty/OverworldGen/releases";
	private const PACKAGE_PREFIX = "overworldgen";
	private const EXTENSION_FILE = "overworldgen.so";
	private const LIBRARY_FILE = "liboverworldgen_ffi.so";
	private const DOWNLOAD_TIMEOUT_SECONDS = 120;

	private static string $accessToken = "";

	private function __construct()
	{
	}

	/**
	 * @return array{installed: bool, message: string}
	 */
	public static function install(PluginBase $plugin, string $releaseTag, string $accessToken = "") : array
	{
		self::$accessToken = trim($accessToken) !== "" ? trim($accessToken) : trim((string) (getenv("GITHUB_TOKEN") ?: ""));
		$logger = $plugin->getLogger();
		$extensionDir = ini_get("extension_dir");
		if (!is_string($extensionDir) || $extensionDir === "") {
			return self::failure("the PHP extension directory (extension_dir) is not configured");
		}
		$extensionPath = Path::join($extensionDir, self::EXTENSION_FILE);
		$libraryPath = Path::join($extensionDir, self::LIBRARY_FILE);
		if (is_file($extensionPath) && is_file($libraryPath)) {
			$iniFile = self::ensureIniEntry($extensionPath);
			return self::success(sprintf(
				"The \"overworldgen\" extension files are already installed in \"%s\".%s Restart the server so PHP loads the extension.",
				$extensionDir,
				$iniFile !== null ? " It is enabled in \"$iniFile\"." : " Add \"extension=$extensionPath\" to your php.ini manually."
			));
		}
		if (!is_writable($extensionDir)) {
			return self::failure(sprintf(
				"the PHP extension directory \"%s\" is not writable",
				$extensionDir
			));
		}
		$platform = self::detectPlatform();
		if ($platform === null) {
			return self::failure(sprintf(
				"no prebuilt \"overworldgen\" extension exists for this server (%s, %s, PHP %d.%d): releases are built for Linux x86_64 with PHP 8.4 ZTS only, build it manually instead (see extension/README.md)",
				PHP_OS_FAMILY,
				php_uname("m"),
				PHP_MAJOR_VERSION,
				PHP_MINOR_VERSION
			));
		}

		$staging = Path::join($plugin->getDataFolder(), "extension-install");
		try {
			Filesystem::recursiveUnlink($staging);
			if (!mkdir($staging, 0777, true) && !is_dir($staging)) {
				throw new OverworldGenException("Cannot create the staging directory \"$staging\"");
			}
			$tag = trim($releaseTag);
			$assets = self::loadReleaseAssets($tag, $platform);
			$asset = self::selectAsset($assets, $platform["os"], $platform["arch"], $platform["phpTag"]);
			if ($asset === null) {
				throw new OverworldGenException(sprintf(
					"no release asset matches \"%s-%s-%s-*.tar.gz\" in release \"%s\" (tried the GitHub API, the tag page and the direct download URL)",
					self::PACKAGE_PREFIX,
					$platform["os"],
					$platform["arch"],
					$platform["phpTag"],
					$tag === "" || strtolower($tag) === "latest" ? "latest" : $tag
				));
			}
			//The API/tag-page URLs already carry the concrete tag; leave them untouched
			//(only the synthesized fallback asset needs the resolved download URL, which
			//loadReleaseAssets already built with the concrete tag).
			$archive = Path::join($staging, $asset["name"]);
			$logger->info("Downloading the \"overworldgen\" extension (" . $asset["name"] . ") from GitHub...");
			self::download($asset["browser_download_url"], $archive);
			$checksumWarning = self::verifyChecksum($archive, $asset, $assets);
			if ($checksumWarning !== null) {
				$logger->warning($checksumWarning);
			}
			$extractDir = Path::join($staging, "extracted");
			if (!mkdir($extractDir, 0777, true) && !is_dir($extractDir)) {
				throw new OverworldGenException("Cannot create the extraction directory \"$extractDir\"");
			}
			self::extractArchive($archive, $extractDir);
			$extensionSource = self::findFile($extractDir, self::EXTENSION_FILE);
			$librarySource = self::findFile($extractDir, self::LIBRARY_FILE);
			if ($extensionSource === null || $librarySource === null) {
				throw new OverworldGenException("the downloaded archive does not contain \"" . self::EXTENSION_FILE . "\" and \"" . self::LIBRARY_FILE . "\"");
			}
			if (!copy($extensionSource, $extensionPath) || !copy($librarySource, $libraryPath)) {
				throw new OverworldGenException("Cannot copy the extension files into \"$extensionDir\"");
			}
			chmod($extensionPath, 0755);
			chmod($libraryPath, 0755);
			$iniFile = self::ensureIniEntry($extensionPath);
			return self::success(sprintf(
				"Installed the \"overworldgen\" extension and its native library into \"%s\".%s Restart the server so PHP loads the extension (extensions are only loaded at startup).",
				$extensionDir,
				$iniFile !== null ? " Added it to \"$iniFile\"." : " Add \"extension=$extensionPath\" to your php.ini manually."
			));
		} catch (\Throwable $e) {
			return self::failure($e->getMessage());
		} finally {
			Filesystem::recursiveUnlink($staging);
		}
	}

	/** @return array{installed: bool, message: string} */
	private static function success(string $message) : array
	{
		return ["installed" => true, "message" => $message];
	}

	/** @return array{installed: bool, message: string} */
	private static function failure(string $reason) : array
	{
		$message = "Automatic installation of the \"overworldgen\" extension failed: $reason. "
			. "Download it manually from " . self::RELEASES_URL . " (or build it, see extension/README.md), "
			. "install \"" . self::EXTENSION_FILE . "\" and \"" . self::LIBRARY_FILE . "\" into your PHP extension directory, "
			. "add \"extension=" . self::EXTENSION_FILE . "\" to your php.ini and restart the server.";
		return ["installed" => false, "message" => $message];
	}

	/** @return array{os: string, arch: string, phpTag: string}|null */
	private static function detectPlatform() : ?array
	{
		$os = match (PHP_OS_FAMILY) {
			"Linux" => "linux",
			"Windows" => "windows",
			"Darwin" => "macos",
			default => strtolower(PHP_OS_FAMILY),
		};
		$machine = strtolower(php_uname("m"));
		$arch = ($machine === "x86_64" || $machine === "amd64") ? "x86_64" : $machine;
		if ($os !== "linux" || $arch !== "x86_64") {
			return null;
		}
		return ["os" => $os, "arch" => $arch, "phpTag" => "php" . PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION];
	}

	/**
	 * @param array<int, mixed> $assets
	 * @return array{name: string, browser_download_url: string}|null
	 */
	public static function selectAsset(array $assets, string $os, string $arch, string $phpTag) : ?array
	{
		$best = null;
		$bestScore = -1;
		foreach ($assets as $asset) {
			if (!is_array($asset) || !isset($asset["name"], $asset["browser_download_url"]) || !is_string($asset["name"]) || !is_string($asset["browser_download_url"])) {
				continue;
			}
			$name = $asset["name"];
			if (str_ends_with($name, ".tar.gz") || str_ends_with($name, ".tgz")) {
				$score = 5;
			} elseif (str_ends_with($name, ".zip")) {
				$score = 4;
			} else {
				continue;
			}
			if (str_starts_with($name, self::PACKAGE_PREFIX . "-")) {
				$score += 100;
			}
			foreach ([$os, $arch, $phpTag] as $token) {
				if (!str_contains($name, $token)) {
					continue 2;
				}
				$score += 10;
			}
			if ($score > $bestScore) {
				$bestScore = $score;
				$best = ["name" => $name, "browser_download_url" => $asset["browser_download_url"]];
			}
		}
		return $best;
	}

	/**
	 * Resolves the release assets through several routes so a missing API
	 * response (e.g. a private repository without a token) cannot block the
	 * installation: GitHub API first, then the tag page, then the well-known
	 * direct download URL for the expected package name.
	 *
	 * @param array{os: string, arch: string, phpTag: string} $platform
	 * @return array<int, array{name: string, browser_download_url: string}>
	 */
	private static function loadReleaseAssets(string $tag, array $platform) : array
	{
		$normalized = strtolower(trim($tag));
		$isLatest = $normalized === "" || $normalized === "latest";
		$effectiveTag = $isLatest ? "" : trim($tag);

		// 1) GitHub API (needs a token for private repositories). For "latest" this
		// also yields the concrete tag name, which the download URLs below require:
		// GitHub does not resolve "latest" in /releases/download/ URLs.
		$resolvedTag = $effectiveTag;
		try {
			$release = self::fetchRelease($effectiveTag);
			if (isset($release["tag_name"]) && is_string($release["tag_name"]) && $release["tag_name"] !== "") {
				$resolvedTag = $release["tag_name"];
			}
			$assets = $release["assets"] ?? [];
			if (is_array($assets) && $assets !== []) {
				return self::normalizeAssets($assets);
			}
		} catch (\Throwable) {
			//fall through to the tag page / direct URL
		}
		if ($isLatest && $resolvedTag === "") {
			$resolvedTag = self::resolveLatestTagFromPage() ?? "";
		}

		// 2) Tag page (the URL users see in the browser, e.g. /releases/tag/v1.0.0)
		if ($resolvedTag !== "") {
			try {
				$html = self::downloadToString("https://github.com/" . self::REPOSITORY . "/releases/tag/" . $resolvedTag, false);
				$assets = self::assetsFromHtml($html);
				if ($assets !== []) {
					return $assets;
				}
			} catch (\Throwable) {
				//fall through to the direct download URL
			}
		}

		// 3) Well-known direct download URL for the expected package name
		$packageName = self::expectedPackageName($platform);
		if ($packageName !== null) {
			$downloadTag = $resolvedTag !== "" ? $resolvedTag : ($isLatest ? "latest" : $effectiveTag);
			return [
				[
					"name" => $packageName,
					"browser_download_url" => self::directDownloadUrl($downloadTag, $packageName),
				]
			];
		}
		return [];
	}

	/** @param array{os: string, arch: string, phpTag: string} $platform */
	public static function expectedPackageName(array $platform) : ?string
	{
		return sprintf("%s-%s-%s-%s-zts.tar.gz", self::PACKAGE_PREFIX, $platform["os"], $platform["arch"], $platform["phpTag"]);
	}

	public static function directDownloadUrl(string $tag, string $assetName) : string
	{
		$normalized = strtolower(trim($tag));
		$effectiveTag = ($normalized === "" || $normalized === "latest") ? "latest" : trim($tag);
		//"latest" is not a tag: GitHub serves the newest release under /releases/latest/download/
		$route = $effectiveTag === "latest" ? "latest/download" : "download/" . $effectiveTag;
		return sprintf("https://github.com/%s/releases/%s/%s", self::REPOSITORY, $route, $assetName);
	}

	/**
	 * @param array<int, mixed> $rawAssets
	 * @return array<int, array{name: string, browser_download_url: string}>
	 */
	private static function normalizeAssets(array $rawAssets) : array
	{
		$assets = [];
		foreach ($rawAssets as $asset) {
			if (!is_array($asset) || !isset($asset["name"], $asset["browser_download_url"]) || !is_string($asset["name"]) || !is_string($asset["browser_download_url"])) {
				continue;
			}
			$assets[] = ["name" => $asset["name"], "browser_download_url" => $asset["browser_download_url"]];
		}
		return $assets;
	}

	/**
	 * Extracts download links from a release tag page (expanded_assets fragments
	 * are loaded lazily, so also try those when the inline page has none).
	 *
	 * @return array<int, array{name: string, browser_download_url: string}>
	 */
	private static function assetsFromHtml(string $html) : array
	{
		$assets = self::assetsFromDownloadLinks($html);
		if ($assets !== []) {
			return $assets;
		}
		if (preg_match_all('#href="([^"]*/expanded_assets/[^"]*)"#', $html, $matches) > 0) {
			foreach (array_unique($matches[1]) as $path) {
				$url = str_starts_with($path, "http") ? $path : "https://github.com" . $path;
				try {
					$fragment = self::downloadToString($url, false);
				} catch (\Throwable) {
					continue;
				}
				$assets = self::assetsFromDownloadLinks($fragment);
				if ($assets !== []) {
					return $assets;
				}
			}
		}
		return [];
	}

	/** @return array<int, array{name: string, browser_download_url: string}> */
	private static function assetsFromDownloadLinks(string $html) : array
	{
		$assets = [];
		if (preg_match_all('#href="(https://github\.com/[^"]+/releases/download/[^"]+)"#', $html, $matches) === 0) {
			return $assets;
		}
		foreach ($matches[1] as $url) {
			$url = html_entity_decode($url, ENT_QUOTES, "UTF-8");
			$name = basename($url);
			if ($name === "" || $name === "." || $name === "..") {
				continue;
			}
			$assets[] = ["name" => $name, "browser_download_url" => $url];
		}
		return $assets;
	}
	/**
	 * Finds the newest release tag on the releases page (used when the API is
	 * unreachable and "latest" was requested). Returns null when not found.
	 */
	private static function resolveLatestTagFromPage() : ?string
	{
		try {
			$html = self::downloadToString("https://github.com/" . self::REPOSITORY . "/releases", false);
		} catch (\Throwable) {
			return null;
		}
		if (preg_match_all('#/releases/tag/([^/"?#]+)#', $html, $matches) === 0) {
			return null;
		}
		foreach ($matches[1] as $tag) {
			$tag = trim(urldecode($tag));
			if ($tag !== "" && !str_ends_with($tag, ".md")) {
				return $tag;
			}
		}
		return null;
	}
	/**
	 * @throws OverworldGenException
	 * @return array<string, mixed>
	 */
	private static function fetchRelease(string $tag) : array
	{
		$normalized = strtolower(trim($tag));
		$url = ($normalized === "" || $normalized === "latest")
			? "https://api.github.com/repos/" . self::REPOSITORY . "/releases/latest"
			: "https://api.github.com/repos/" . self::REPOSITORY . "/releases/tags/" . trim($tag);
		$json = self::downloadToString($url, true);
		$release = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($release)) {
			throw new OverworldGenException("the GitHub API did not return a release for \"$url\"");
		}
		return $release;
	}

	/**
	 * @param array{name: string, browser_download_url: string} $asset
	 * @param array<int, mixed> $assets
	 * @return string|null a warning when no checksum could be verified
	 * @throws OverworldGenException on checksum mismatch
	 */
	private static function verifyChecksum(string $archivePath, array $asset, array $assets) : ?string
	{
		foreach ($assets as $candidate) {
			if (!is_array($candidate) || !isset($candidate["name"], $candidate["browser_download_url"]) || !is_string($candidate["name"]) || !is_string($candidate["browser_download_url"])) {
				continue;
			}
			if ($candidate["name"] !== $asset["name"] . ".sha256") {
				continue;
			}
			$content = self::downloadToString($candidate["browser_download_url"], false);
			$expected = strtolower(trim(explode(" ", trim($content))[0] ?? ""));
			if (preg_match("/^[a-f0-9]{64}$/", $expected) !== 1) {
				return "The checksum file \"" . $candidate["name"] . "\" does not contain a SHA-256 hash, continuing without verification.";
			}
			$actual = hash_file("sha256", $archivePath);
			if ($actual === false || !str_contains(strtolower($actual), $expected)) {
				throw new OverworldGenException("SHA-256 mismatch for \"" . $asset["name"] . "\", the download is corrupt or was tampered with");
			}
			return null;
		}
		return "No checksum file for \"" . $asset["name"] . "\" was found in the release, continuing without verification.";
	}

	/** @throws OverworldGenException */
	private static function download(string $url, string $destination) : void
	{
		$context = self::streamContext(false);
		$input = fopen($url, "rb", false, $context);
		if ($input === false) {
			throw new OverworldGenException(self::downloadError($url));
		}
		try {
			$output = fopen($destination, "wb");
			if ($output === false) {
				throw new OverworldGenException("Cannot write the downloaded file to \"$destination\"");
			}
			try {
				if (stream_copy_to_stream($input, $output) === false) {
					throw new OverworldGenException(self::downloadError($url));
				}
			} finally {
				fclose($output);
			}
		} finally {
			fclose($input);
		}
	}

	/** @throws OverworldGenException */
	private static function downloadToString(string $url, bool|string $isApiRequest) : string
	{
		$data = fopen($url, "rb", false, self::streamContext($isApiRequest));
		if ($data === false) {
			throw new OverworldGenException(self::downloadError($url));
		}
		try {
			$contents = "";
			while (!feof($data)) {
				$chunk = fread($data, 8192);
				if ($chunk === false) {
					break;
				}
				$contents .= $chunk;
			}
			return $contents;
		} finally {
			fclose($data);
		}
	}

	private static function downloadError(string $url) : string
	{
		$last = error_get_last();
		$detail = is_array($last) && isset($last["message"]) && is_string($last["message"]) ? " (" . $last["message"] . ")" : "";
		return "Downloading \"$url\" failed$detail";
	}

	/** @return resource */
	private static function streamContext(bool|string $isApiRequest)
	{
		$headers = "User-Agent: OverworldGen-Plugin\r\n";
		if ($isApiRequest) {
			$headers .= "Accept: application/vnd.github+json\r\n";
		}
		if (is_string($isApiRequest) && $isApiRequest !== "") {
			$headers .= "Authorization: Bearer " . $isApiRequest . "\r\n";
		}
		if (self::$accessToken !== "") {
			$headers .= "Authorization: Bearer " . self::$accessToken . "\r\n";
		}
		return stream_context_create([
			"http" => [
				"method" => "GET",
				"header" => $headers,
				"timeout" => self::DOWNLOAD_TIMEOUT_SECONDS,
				"follow_location" => 1,
			],
			"ssl" => [
				"verify_peer" => true,
				"verify_peer_name" => true,
			],
		]);
	}

	/** @throws OverworldGenException */
	private static function extractArchive(string $archive, string $destination) : void
	{
		if (str_ends_with($archive, ".zip")) {
			$zip = new \ZipArchive();
			$result = $zip->open($archive);
			if ($result !== true) {
				throw new OverworldGenException("Cannot open \"$archive\" (ZipArchive error $result)");
			}
			try {
				if (!$zip->extractTo($destination)) {
					throw new OverworldGenException("Cannot extract \"$archive\" to \"$destination\"");
				}
			} finally {
				$zip->close();
			}
			return;
		}
		if (str_ends_with($archive, ".tar.gz") || str_ends_with($archive, ".tgz")) {
			$phar = new \PharData($archive);
			$phar->decompress();
			$tarFile = str_ends_with($archive, ".tar.gz") ? substr($archive, 0, -3) : substr($archive, 0, -4) . ".tar";
			$tar = new \PharData($tarFile);
			$tar->extractTo($destination, null, true);
			return;
		}
		throw new OverworldGenException("Unsupported archive type \"$archive\"");
	}

	private static function findFile(string $directory, string $name) : ?string
	{
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->isFile() && $file->getFilename() === $name) {
				return $file->getPathname();
			}
		}
		return null;
	}

	public static function iniHasExtension(string $content) : bool
	{
		foreach (explode("\n", $content) as $rawLine) {
			$line = trim($rawLine);
			if ($line === "" || $line[0] === ";" || $line[0] === "#") {
				continue;
			}
			if (str_starts_with($line, "extension=") && str_contains($line, self::PACKAGE_PREFIX)) {
				return true;
			}
		}
		return false;
	}

	/** @return string|null the ini file that now enables the extension, or null when it must be added manually */
	private static function ensureIniEntry(string $extensionPath) : ?string
	{
		$line = "extension=$extensionPath";
		$iniFile = php_ini_loaded_file();
		if (is_string($iniFile) && $iniFile !== "" && is_file($iniFile)) {
			$content = file_get_contents($iniFile);
			if (is_string($content) && self::iniHasExtension($content)) {
				return $iniFile;
			}
			if (is_writable($iniFile)) {
				file_put_contents($iniFile, "\n; Added by OverworldGen\n$line\n", FILE_APPEND);
				return $iniFile;
			}
		}
		$scanDir = getenv("PHP_INI_SCAN_DIR");
		if (is_string($scanDir) && $scanDir !== "") {
			foreach (explode(PATH_SEPARATOR, $scanDir) as $directory) {
				$directory = trim($directory);
				if ($directory === "" || !is_dir($directory) || !is_writable($directory)) {
					continue;
				}
				$target = Path::join($directory, self::PACKAGE_PREFIX . ".ini");
				if (is_file($target)) {
					$content = file_get_contents($target);
					if (is_string($content) && self::iniHasExtension($content)) {
						return $target;
					}
				}
				file_put_contents($target, "$line\n");
				return $target;
			}
		}
		return null;
	}
}
