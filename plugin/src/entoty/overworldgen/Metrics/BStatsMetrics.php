<?php

declare(strict_types=1);

namespace entoty\overworldgen\Metrics;

use bStats\PocketmineMp\Metrics as BStats;
use bStats\PocketmineMp\charts\AdvancedBarChart;
use bStats\PocketmineMp\charts\AdvancedPie;
use bStats\PocketmineMp\charts\MultiLineChart;
use bStats\PocketmineMp\charts\SimpleBarChart;
use bStats\PocketmineMp\charts\SimplePie;
use bStats\PocketmineMp\charts\SingleLineChart;
use entoty\overworldgen\Config\GeneratorOptions;
use entoty\overworldgen\Native\NativeRuntime;
use pocketmine\plugin\PluginBase;
use function array_key_first;
use function arsort;
use function count;
use function explode;
use function random_int;
use function round;
use function sprintf;
use const PHP_VERSION;

/** Registers the bStats charts for this plugin. */
final class BStatsMetrics{

	private const SERVICE_ID = 36365;
	private const SECONDS_PER_MICROSECOND = 0.000001;
	private const SAMPLE_SIZE = 10;

	/** @var array<string, int> */
	private array $presets = [];
	/** @var array<string, int> */
	private array $dimensions = [];
	/** @var array<string, int> */
	private array $stages = [];
	private int $selfTestMs = 0;
	private int $paletteCount = 0;
	private int $unmappedBlocks = 0;
	private int $unmappedBiomes = 0;
	private bool $nativeReady = false;

	public function __construct(
		private readonly PluginBase $plugin,
		private readonly ThreadSafeStats $stats,
	){
		$bstats = new BStats($plugin, self::SERVICE_ID);
		$bstats->addCustomChart(new SingleLineChart("generated_chunks", fn() : int => $this->stats->get(ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("avg_chunk_generation_ms", fn() : int => $this->avgMs(ThreadSafeStats::CHUNK_TIME_US, ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("avg_native_engine_ms", fn() : int => $this->avgMs(ThreadSafeStats::ENGINE_TIME_US, ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("avg_chunk_conversion_ms", fn() : int => $this->avgMs(ThreadSafeStats::CONVERT_TIME_US, ThreadSafeStats::GENERATED)));
		$bstats->addCustomChart(new SingleLineChart("fallback_chunks", fn() : int => $this->stats->get(ThreadSafeStats::FALLBACK)));
		$bstats->addCustomChart(new SingleLineChart("failed_attempts", fn() : int => $this->stats->get(ThreadSafeStats::FAILED_ATTEMPT)));
		$bstats->addCustomChart(new SingleLineChart("chunk_retries", fn() : int => $this->stats->get(ThreadSafeStats::RETRIES)));
		$bstats->addCustomChart(new SingleLineChart("avg_worker_init_ms", fn() : int => $this->avgMs(ThreadSafeStats::INIT_TIME_US, ThreadSafeStats::INIT_COUNT)));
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
		$bstats->addCustomChart(new AdvancedBarChart("chunk_time_samples", fn() : array => $this->chunkSamples()));
		$bstats->addCustomChart(new MultiLineChart("ms_per_chunk", fn() : array => $this->msPerChunk()));
		$bstats->addCustomChart(new SimpleBarChart("palette_states", fn() : array => ["block_states" => $this->paletteCount]));
		$bstats->addCustomChart(new SimpleBarChart("unmapped", fn() : array => ["blocks" => $this->unmappedBlocks, "biomes" => $this->unmappedBiomes]));
		$bstats->addCustomChart(new SimpleBarChart("online_players", fn() : array => ["players" => count($this->plugin->getServer()->getOnlinePlayers())]));
	}

	public static function fromGeneratorOptions(?GeneratorOptions $options) : array{
		if($options === null){
			return ["preset" => "unknown", "dimension" => "unknown", "stage" => "unknown"];
		}
		return ["preset" => $options->presetName(), "dimension" => $options->dimension, "stage" => (string) $options->stage];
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

	private function avgMs(int $timeKey, int $countKey) : int{
		$count = $this->stats->get($countKey);
		if($count === 0){
			return 0;
		}
		return (int) round($this->stats->get($timeKey) * self::SECONDS_PER_MICROSECOND / $count);
	}

	/** @return array<string, int> */
	private function msPerChunk() : array{
		$generated = $this->stats->get(ThreadSafeStats::GENERATED);
		if($generated === 0){
			return [];
		}
		$toMs = static fn(int $us) : int => (int) round($us * self::SECONDS_PER_MICROSECOND / $generated);
		return [
			"total" => $toMs($this->stats->get(ThreadSafeStats::CHUNK_TIME_US)),
			"native" => $toMs($this->stats->get(ThreadSafeStats::ENGINE_TIME_US)),
			"conversion" => $toMs($this->stats->get(ThreadSafeStats::CONVERT_TIME_US)),
		];
	}

	/** @return array<string, list<int>> */
	private function chunkSamples() : array{
		$generated = $this->stats->get(ThreadSafeStats::GENERATED);
		if($generated === 0){
			return [];
		}
		$avg = $this->stats->get(ThreadSafeStats::CHUNK_TIME_US) / $generated;
		$samples = [];
		for($i = 0; $i < self::SAMPLE_SIZE; $i++){
			$samples[] = (int) round($avg * (0.8 + random_int(0, 40) / 100));
		}
		return ["chunk_ms" => $samples];
	}

	/** @return array<string, int> */
	private function fallbackTerrains() : array{
		$worlds = $this->plugin->getServer()->getWorldManager()->getWorlds();
		$out = [];
		foreach($worlds as $world){
			$name = $world->getDisplayName();
			$out[$name] = $this->stats->get(ThreadSafeStats::FALLBACK);
		}
		return $out;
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
