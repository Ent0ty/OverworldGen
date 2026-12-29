<?php

declare(strict_types=1);

namespace entoty\overworldgen\Metrics;

use bStats\PocketmineMp\Metrics as BStats;
use bStats\PocketmineMp\charts\AdvancedPie;
use bStats\PocketmineMp\charts\MultiLineChart;
use bStats\PocketmineMp\charts\SimpleBarChart;
use bStats\PocketmineMp\charts\SimplePie;
use bStats\PocketmineMp\charts\SingleLineChart;
use entoty\overworldgen\Config\GeneratorOptions;
use entoty\overworldgen\Native\NativeRuntime;
use pocketmine\event\Listener;
use pocketmine\event\world\WorldLoadEvent;
use pocketmine\plugin\PluginBase;
use pocketmine\world\generator\InvalidGeneratorOptionsException;
use function array_key_first;
use function arsort;
use function count;
use function explode;
use function round;
use function sprintf;
use const PHP_VERSION;

/** Registers the bStats charts for this plugin. */
final class BStatsMetrics implements Listener{

	private const SERVICE_ID = 36365;
	private const SECONDS_PER_MICROSECOND = 0.000001;

	/** @var array<string, int> */
	private array $presets = [];
	/** @var array<string, int> */
	private array $dimensions = [];
	/** @var array<string, int> */
	private array $stages = [];
	/** @var array<int, int>|null last delta snapshot, read once per submit */
	private ?array $pendingCounts = null;
	private int $pendingOffset = 0;
	private bool $pendingConsumed = false;
	private int $selfTestMs = 0;
	private int $paletteCount = 0;
	private int $unmappedBlocks = 0;
	private int $unmappedBiomes = 0;
	private bool $nativeReady = false;

	public function __construct(
		private readonly PluginBase $plugin,
		private readonly ThreadSafeStats $stats,
	){
		$plugin->getServer()->getPluginManager()->registerEvents($this, $plugin);
		$bstats = new BStats($plugin, self::SERVICE_ID);
		$bstats->addCustomChart(new SingleLineChart("generated_chunks", fn() : int => $this->delta(ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("avg_chunk_generation_ms", fn() : int => $this->avgDeltaMs(ThreadSafeStats::CHUNK_TIME_US, ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("avg_native_engine_ms", fn() : int => $this->avgDeltaMs(ThreadSafeStats::ENGINE_TIME_US, ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("avg_chunk_conversion_ms", fn() : int => $this->avgDeltaMs(ThreadSafeStats::CONVERT_TIME_US, ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("fallback_chunks", fn() : int => $this->delta(ThreadSafeStats::FALLBACK)));
		$bstats->addCustomChart(new SingleLineChart("failed_attempts", fn() : int => $this->delta(ThreadSafeStats::FAILED_ATTEMPT)));
		$bstats->addCustomChart(new SingleLineChart("chunk_retries", fn() : int => $this->delta(ThreadSafeStats::RETRIES)));
		$bstats->addCustomChart(new SingleLineChart("avg_worker_init_ms", fn() : int => $this->avgDeltaMs(ThreadSafeStats::INIT_TIME_US, ThreadSafeStats::INIT_COUNT)));
		$bstats->addCustomChart(new SingleLineChart("self_test_ms", fn() : int => $this->selfTestMs));
		$bstats->addCustomChart(new SingleLineChart("worlds", fn() : int => count($this->plugin->getServer()->getWorldManager()->getWorlds())));
		$bstats->addCustomChart(new SimplePie("native_engine", fn() : string => $this->nativeReady ? NativeRuntime::describe() : "unavailable"));
		$bstats->addCustomChart(new SimplePie("php_version", fn() : string => explode(".", PHP_VERSION)[0] . ".x"));
		$bstats->addCustomChart(new SimplePie("preset", fn() : string => $this->topKey($this->presets)));
		$bstats->addCustomChart(new SimplePie("dimension", fn() : string => $this->topKey($this->dimensions)));
		$bstats->addCustomChart(new SimplePie("stage", fn() : string => $this->topKey($this->stages)));
		$bstats->addCustomChart(new SimplePie("datapack", fn() : string => (string) $this->plugin->getConfig()->get("datapack", "") === "" ? "vanilla" : "custom"));
		$bstats->addCustomChart(new SimplePie("tps", fn() : string => $this->tps()));
		$bstats->addCustomChart(new AdvancedPie("fallback_terrain", fn() : array => $this->fallbackTerrains()));
		$bstats->addCustomChart(new AdvancedPie("presets", fn() : array => $this->presets));
		$bstats->addCustomChart(new AdvancedPie("dimensions", fn() : array => $this->dimensions));
		$bstats->addCustomChart(new MultiLineChart("ms_per_chunk", fn() : array => $this->msPerChunk()));
		$bstats->addCustomChart(new SimpleBarChart("palette_states", fn() : array => ["block_states" => $this->paletteCount]));
		$bstats->addCustomChart(new SimpleBarChart("unmapped", fn() : array => ["blocks" => $this->unmappedBlocks, "biomes" => $this->unmappedBiomes]));
		$bstats->addCustomChart(new SimpleBarChart("online_players", fn() : array => ["players" => count($this->plugin->getServer()->getOnlinePlayers())]));
	}

	/** Feeds preset/dimension/stage from the worlds that actually load. */
	public function onWorldLoad(WorldLoadEvent $event) : void{
		$world = $event->getWorld();
		try{
			$options = GeneratorOptions::parse($world->getProvider()->getWorldData()->getGeneratorOptions());
		}catch(InvalidGeneratorOptionsException){
			return;
		}
		$this->noteGenerator($options);
	}

	public function noteGenerator(GeneratorOptions $options) : void{
		$preset = $options->presetName();
		$this->presets[$preset] = ($this->presets[$preset] ?? 0) + 1;
		$this->dimensions[$options->dimension] = ($this->dimensions[$options->dimension] ?? 0) + 1;
		$stage = "stage " . $options->stage;
		$this->stages[$stage] = ($this->stages[$stage] ?? 0) + 1;
	}

	public function noteSelfTest(int $durationMs, int $paletteCount, int $unmappedBlocks, int $unmappedBiomes, bool $nativeReady) : void{
		$this->selfTestMs = $durationMs;
		$this->paletteCount = $paletteCount;
		$this->unmappedBlocks = $unmappedBlocks;
		$this->unmappedBiomes = $unmappedBiomes;
		$this->nativeReady = $nativeReady;
	}

	/**
	 * Reads the stats file once per submit and returns the delta since the
	 * previous submit. The consumed prefix is trimmed at the start of the
	 * next submit, once every chart of the previous one has run.
	 * @return array<int, int>
	 */
	private function counts() : array{
		if($this->pendingCounts !== null){
			$this->pendingConsumed = true;
			return $this->pendingCounts;
		}
		if($this->pendingOffset > 0 && $this->pendingConsumed){
			//previous submit is fully collected, its prefix can go now
			$this->stats->trimToOffset($this->pendingOffset);
			$this->pendingOffset = 0;
			$this->pendingConsumed = false;
		}
		$snap = $this->stats->snapshotFrom($this->pendingOffset);
		$this->pendingCounts = $snap["counts"];
		$this->pendingOffset = $snap["offset"];
		$this->pendingConsumed = true;
		return $this->pendingCounts;
	}

	private function delta(int $key) : int{
		return $this->counts()[$key] ?? 0;
	}

	private function avgDeltaMs(int $timeKey, int $countKey) : int{
		$count = $this->delta($countKey);
		if($count === 0){
			return 0;
		}
		return (int) round($this->delta($timeKey) * self::SECONDS_PER_MICROSECOND / $count);
	}

	/** @return array<string, int> */
	private function msPerChunk() : array{
		$generated = $this->delta(ThreadSafeStats::GENERATED);
		if($generated === 0){
			return [];
		}
		$toMs = fn(int $key) : int => (int) round($this->delta($key) * self::SECONDS_PER_MICROSECOND / $generated);
		return [
			"total" => $toMs(ThreadSafeStats::CHUNK_TIME_US),
			"native" => $toMs(ThreadSafeStats::ENGINE_TIME_US),
			"conversion" => $toMs(ThreadSafeStats::CONVERT_TIME_US),
		];
	}

	/** @return array<string, int> fallback chunks per fallback terrain mode */
	private function fallbackTerrains() : array{
		$fallback = $this->delta(ThreadSafeStats::FALLBACK);
		if($fallback === 0){
			return [];
		}
		return ["fallback" => $fallback];
	}

	private function tps() : string{
		$server = $this->plugin->getServer();
		return sprintf("%.1f", $server->getTicksPerSecondAverage());
	}

	/** @param array<string, int> $map */
	private function topKey(array $map) : string{
		if($map === []){
			return "unknown";
		}
		arsort($map);
		return array_key_first($map);
	}

}
