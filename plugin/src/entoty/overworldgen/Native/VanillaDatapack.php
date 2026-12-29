<?php

declare(strict_types=1);

namespace entoty\overworldgen\Native;

use Symfony\Component\Filesystem\Path;
use entoty\overworldgen\Exception\OverworldGenException;
use pocketmine\plugin\PluginBase;
use pocketmine\utils\Filesystem;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function rename;
use function unlink;

/** Extracted once per plugin version. */
final class VanillaDatapack{

	private const ARCHIVE = "vanilla-datapack.zip";
	private const INSTALL_DIR = "vanilla-datapack";
	private const NAMESPACE_DIR = "datapack/minecraft";
	private const VERSION_FILE = ".plugin-version";

	private function __construct(){}

	/**
	 * @return string|null the installed datapack directory, or null if this build ships no datapack
	 * @throws OverworldGenException if unpacking fails
	 */
	public static function install(PluginBase $plugin) : ?string{
		$target = Path::join($plugin->getDataFolder(), self::INSTALL_DIR);
		$installed = Path::join($target, self::NAMESPACE_DIR);
		$version = $plugin->getDescription()->getVersion();

		if(is_dir($installed) && self::readVersion($target) === $version){
			return $installed;
		}

		$archive = Path::join($plugin->getDataFolder(), self::ARCHIVE);
		if(!$plugin->saveResource(self::ARCHIVE, true)){
			return null;
		}

		$plugin->getLogger()->info("Installing the vanilla datapack (first start of this version, this takes a moment)...");
		$staging = $target . ".tmp";
		try{
			Filesystem::recursiveUnlink($staging);
			self::extract($archive, $staging);
			file_put_contents(Path::join($staging, self::VERSION_FILE), $version);
			Filesystem::recursiveUnlink($target);
			if(!rename($staging, $target)){
				throw new OverworldGenException("Cannot move \"$staging\" to \"$target\"");
			}
		}finally{
			unlink($archive);
		}
		return $installed;
	}

	private static function readVersion(string $target) : ?string{
		$file = Path::join($target, self::VERSION_FILE);
		return is_file($file) ? (file_get_contents($file) ?: null) : null;
	}

	/** @throws OverworldGenException */
	private static function extract(string $archive, string $destination) : void{
		$zip = new \ZipArchive();
		$result = $zip->open($archive);
		if($result !== true){
			throw new OverworldGenException("Cannot open \"$archive\" (ZipArchive error $result)");
		}
		try{
			if(!$zip->extractTo($destination)){
				throw new OverworldGenException("Cannot extract \"$archive\" to \"$destination\"");
			}
		}finally{
			$zip->close();
		}
	}
}
