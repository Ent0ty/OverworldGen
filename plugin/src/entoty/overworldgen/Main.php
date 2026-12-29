<?php

declare(strict_types=1);

namespace entoty\overworldgen;

use Symfony\Component\Filesystem\Path;
use entoty\overworldgen\Config\GeneratorOptions;
use entoty\overworldgen\Exception\OverworldGenException;
use entoty\overworldgen\Generator\OverworldGenerator;
use entoty\overworldgen\Loot\LootManager;
use entoty\overworldgen\Mapping\BlockStateMapper;
use entoty\overworldgen\Metrics\BStatsMetrics;
use entoty\overworldgen\Metrics\GenerationStats;
use entoty\overworldgen\Metrics\ThreadSafeStats;
use entoty\overworldgen\Native\EngineLocator;
use entoty\overworldgen\Native\ExtensionInstaller;
use entoty\overworldgen\Native\NativeRuntime;
use entoty\overworldgen\Native\VanillaDatapack;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\generator\GeneratorManager;
use pocketmine\world\generator\InvalidGeneratorOptionsException;
use function array_slice;
use function count;
use function file_exists;
use function hrtime;
use function intdiv;
use function is_string;
use function putenv;
use function trim;

final class Main extends PluginBase
{

	public const GENERATOR_NAME = "overworldgen";

	private const MAX_LOGGED_FAILURES = 10;

	private ?string $vanillaDatapackDir = null;
	private ?LootManager $lootManager = null;
	private ?BStatsMetrics $metrics = null;
	private ?ThreadSafeStats $stats = null;
	private bool $extensionsMissing = false;
	/** Install result that still has to be shown once the server has started */
	private ?string $pendingRestartMessage = null;

	protected function onLoad() : void
	{
		$this->assertRequiredExtensions();
		if ($this->extensionsMissing) {
			return;
		}
		$this->saveDefaultConfig();
		$vanilla = $this->installVanillaDatapack();
		$this->vanillaDatapackDir = $vanilla;
		if (!$this->publishCustomDatapack($vanilla) && $vanilla !== null) {
			EngineLocator::publishDatapack($vanilla, false);
		}

		GeneratorManager::getInstance()->addGenerator(
			OverworldGenerator::class,
			self::GENERATOR_NAME,
			static function (string $options) : ?InvalidGeneratorOptionsException {
				try {
					GeneratorOptions::parse($options);
				} catch (InvalidGeneratorOptionsException $e) {
					return $e;
				}
				return null;
			}
		);
	}

	protected function onEnable() : void
	{
		if ($this->extensionsMissing) {
			if ($this->pendingRestartMessage !== null) {
				$this->getScheduler()->scheduleDelayedTask(new ClosureTask(function () : void {
					$this->logRestartNotice();
				}), 1);
			}
			return;
		}
		$statsPath = $this->getDataFolder() . "bstats-stats.txt";
		$this->stats = new ThreadSafeStats($statsPath);
		putenv("OVERWORLDGEN_STATS=" . $statsPath);
		GenerationStats::attach($this->stats);
		$this->metrics = new BStatsMetrics($this, $this->stats);
		$this->selfTest();
		$this->lootManager = new LootManager($this->vanillaDatapackDir, $this->getLogger());
		$this->getServer()->getPluginManager()->registerEvents($this->lootManager, $this);
	}

	private function assertRequiredExtensions() : void
	{
		$checker = new ExtensionChecker();
		if (!$checker->hasMissingExtensions()) {
			return;
		}
		$this->extensionsMissing = true;
		$missing = $checker->missingExtensions();
		$onlyNativeMissing = $missing === ["overworldgen"];
		if ($onlyNativeMissing && (bool) $this->getConfig()->get("auto-install-extension", true)) {
			$releaseTag = $this->getConfig()->get("extension-release", "latest");
			$githubToken = $this->getConfig()->get("github-token", "");
			$result = ExtensionInstaller::install($this, is_string($releaseTag) ? $releaseTag : "latest", is_string($githubToken) ? $githubToken : "");
			if ($result["installed"]) {
				$this->pendingRestartMessage = $result["message"];
			} else {
				$this->getLogger()->error($result["message"]);
			}
			return;
		}
		$this->getLogger()->error($checker->errorMessage());
	}

	private function logRestartNotice() : void
	{
		if ($this->pendingRestartMessage === null) {
			return;
		}
		$log = $this->getLogger();
		$log->warning($this->pendingRestartMessage);
		$log->warning("==================================================");
		$log->warning(" SERVER RESTART REQUIRED!");
		$log->warning(" Please restart the server once more.");
		$log->warning(" OverworldGen will not work until you do.");
		$log->warning("==================================================");
		$this->pendingRestartMessage = null;
	}

	protected function onDisable() : void
	{
		$this->logRestartNotice();
		$this->lootManager?->close();
		$this->lootManager = null;
	}

	private function installVanillaDatapack() : ?string
	{
		try {
			return VanillaDatapack::install($this);
		} catch (OverworldGenException $e) {
			$this->getLogger()->error("Vanilla datapack could not be installed: " . $e->getMessage());
			return null;
		}
	}

	/** @return bool whether a custom datapack from config.yml is in use */
	private function publishCustomDatapack(?string $vanilla) : bool
	{
		$configured = $this->getConfig()->get("datapack", "");
		if (!is_string($configured) || trim($configured) === "") {
			return false;
		}
		$path = Path::makeAbsolute(trim($configured), $this->getDataFolder());
		if (!file_exists($path)) {
			$this->getLogger()->error("Datapack \"$path\" from config.yml does not exist, using the vanilla datapack");
			return false;
		}
		$layered = (bool) $this->getConfig()->get("layered-over-vanilla", true);
		if ($layered && $vanilla !== null) {
			EngineLocator::publishDatapack($path, false, $vanilla);
		} else {
			EngineLocator::publishDatapack($path, $layered);
		}
		$this->getLogger()->info("Using custom datapack: $path");
		return true;
	}

	/** Builds the shared engine on the main thread and logs startup problems. */
	private function selfTest() : void
	{
		$log = $this->getLogger();
		$startNs = hrtime(true);
		$paletteCount = 0;
		$ready = false;
		try {
			NativeRuntime::assertAvailable();
			$options = GeneratorOptions::defaults();
			$context = NativeRuntime::context($options->engine);
			$paletteCount = count($context->palette());
			$this->metrics?->noteGenerator($options);
			$log->info("Native engine ready (" . NativeRuntime::describe() . ", " . $paletteCount . " block states)");

			try {
				$mapper = new BlockStateMapper($context->palette(), $options->blockReplacements, $options->fallbackBlock);
				$result = $mapper->inspectAll();
			} finally {
				//Release the large index used only for this check
				BlockStateMapper::releaseIndex();
			}
			$log->info("Block mapping: " . $result->summary());
			$ready = true;
			foreach (array_slice($result->failures, 0, self::MAX_LOGGED_FAILURES, true) as $description => $count) {
				$log->warning("  $description ($count states)");
			}
		} catch (\Throwable $e) {
			$log->error("Self-test failed: " . $e->getMessage());
			$log->error("Worlds using the \"" . self::GENERATOR_NAME . "\" generator will fall back to emergency terrain until this is fixed.");
		}
		$this->metrics?->noteSelfTest(intdiv(hrtime(true) - $startNs, 1000000), $paletteCount, $ready ? count($result->failures ?? []) : 0, 0, $ready);
	}
}
