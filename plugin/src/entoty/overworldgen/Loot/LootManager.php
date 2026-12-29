<?php

declare(strict_types=1);

namespace entoty\overworldgen\Loot;

use OverworldGen\Context;
use entoty\overworldgen\Config\EngineConfig;
use entoty\overworldgen\Config\GeneratorOptions;
use entoty\overworldgen\Main;
use entoty\overworldgen\Native\EngineLocator;
use entoty\overworldgen\Native\NativeRuntime;
use pocketmine\block\tile\Container;
use pocketmine\event\Listener;
use pocketmine\event\world\ChunkLoadEvent;
use pocketmine\inventory\Inventory;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function count;
use function crc32;
use function is_a;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function min;
use function range;
use function spl_object_id;
use function str_ends_with;
use function strtolower;

/** Populates generated chest/barrel tiles with loot rolled from the datapack tables. */
final class LootManager implements Listener{

	private const MAX_EVALUATION_WARNINGS = 20;

	/** @var array<string, array{context: Context, handle: int, options: GeneratorOptions, repository: LootTableRepository, evaluator: LootTableEvaluator, biomeMap: array<int, list<string>>}> */
	private array $states = [];
	/** @var array<string, true> */
	private array $skipped = [];
	/** @var array<string, true> */
	private array $warned = [];
	private int $warningCount = 0;

	public function __construct(
		private readonly ?string $vanillaDatapackDir,
		private readonly \Logger $logger,
	){}

	public function onChunkLoad(ChunkLoadEvent $event) : void{
		if(!$event->isNewChunk()){
			return;
		}
		$world = $event->getWorld();
		try{
			$worldData = $world->getProvider()->getWorldData();
			if($worldData->getGenerator() !== Main::GENERATOR_NAME){
				return;
			}
			$rawOptions = $worldData->getGeneratorOptions();
			$key = $world->getFolderName() . "|" . $world->getSeed() . "|" . $rawOptions;
			$state = $this->states[$key] ?? null;
			if($state === null){
				if(isset($this->skipped[$key])){
					return;
				}
				$options = GeneratorOptions::parse($rawOptions);
				if($options->stage < 3){
					//Containers require the features stage.
					$this->skipped[$key] = true;
					return;
				}
				$state = $this->stateFor($world, $key, $options);
				if($state === null){
					$this->skipped[$key] = true;
					return;
				}
			}
			$chunkX = $event->getChunkX();
			$chunkZ = $event->getChunkZ();
			$entries = $state["context"]->lootTables($state["handle"], $chunkX, $chunkZ);
			if(count($entries) === 0){
				return;
			}
			foreach($entries as $entry){
				if(!is_array($entry)){
					continue;
				}
				$x = (int) ($entry["x"] ?? 0);
				$y = (int) ($entry["y"] ?? 0);
				$z = (int) ($entry["z"] ?? 0);
				$table = (string) ($entry["table"] ?? "");
				if($table === ""){
					continue;
				}
				$this->populateContainer($world, $state, $x, $y, $z, $table, is_int($entry["seed"] ?? null) ? $entry["seed"] : null);
			}
		}catch(\Throwable $e){
			$this->warn("chunk:" . spl_object_id($world), "Chunk loot population failed: " . $e->getMessage());
		}
	}

	/** @param array{context: Context, handle: int, options: GeneratorOptions, repository: LootTableRepository, evaluator: LootTableEvaluator, biomeMap: array<int, list<string>>} $state */
	private function populateContainer(World $world, array $state, int $x, int $y, int $z, string $table, ?int $seed) : void{
		$block = $world->getBlockAt($x, $y, $z);
		$tileClass = $block->getIdInfo()->getTileClass();
		if($tileClass === null || !is_a($tileClass, Container::class, true)){
			//Dispensers/droppers have no tile in PocketMine.
			return;
		}
		$tile = $world->getTileAt($x, $y, $z);
		if($tile === null){
			try{
				$tile = new $tileClass($world, new Vector3($x, $y, $z));
				$world->addTile($tile);
			}catch(\Throwable $e){
				$this->warn("tile:" . $tileClass, "Cannot create container tile $tileClass at $x,$y,$z: " . $e->getMessage());
				return;
			}
		}
		if(!$tile instanceof Container){
			return;
		}
		$inventory = $tile->getRealInventory();
		if(!self::inventoryIsEmpty($inventory)){
			//Already populated.
			return;
		}
		if($seed === null){
			$seed = crc32($world->getSeed() . ":" . $x . ":" . $y . ":" . $z . ":" . $table);
		}
		$biomeId = $world->getBiomeId($x, $y, $z);
		$context = new LootContext(
			new DeterministicRandom($seed),
			$state["biomeMap"][$biomeId] ?? [],
			$x, $y, $z
		);
		$items = $state["evaluator"]->evaluate($table, $context);
		$this->fillInventory($inventory, $items, $context);
	}

	/** @param list<LootItem> $lootItems */
	private function fillInventory(Inventory $inventory, array $lootItems, LootContext $context) : void{
		$stacks = [];
		foreach($lootItems as $loot){
			$item = $loot->item;
			if($item === null || $loot->discard || $loot->count <= 0){
				continue;
			}
			$maxStack = max(1, $item->getMaxStackSize());
			$remaining = $loot->count;
			while($remaining > 0){
				$stack = clone $item;
				$take = min($remaining, $maxStack);
				$stack->setCount($take);
				$stacks[] = $stack;
				$remaining -= $take;
			}
		}
		if(count($stacks) === 0){
			return;
		}
		$context->random->shuffle($stacks);
		$slots = range(0, $inventory->getSize() - 1);
		$context->random->shuffle($slots);
		$slotIndex = 0;
		foreach($stacks as $stack){
			while($slotIndex < count($slots)){
				$slot = $slots[$slotIndex++];
				if($inventory->getItem($slot)->isNull()){
					$inventory->setItem($slot, $stack);
					continue 2;
				}
			}
			break;
		}
	}

	private static function inventoryIsEmpty(Inventory $inventory) : bool{
		$size = $inventory->getSize();
		for($i = 0; $i < $size; ++$i){
			if(!$inventory->getItem($i)->isNull()){
				return false;
			}
		}
		return true;
	}

	/**
	 * @return array{context: Context, handle: int, options: GeneratorOptions, repository: LootTableRepository, evaluator: LootTableEvaluator, biomeMap: array<int, list<string>>}|null
	 */
	private function stateFor(World $world, string $key, GeneratorOptions $options) : ?array{
		try{
			$context = NativeRuntime::context($options->engine);
			$handle = $context->openGenerator($world->getSeed(), $options->dimension, $options->preset);
		}catch(\Throwable $e){
			$this->warn("context:" . $key, "Cannot initialize loot engine for world \"" . $world->getFolderName() . "\": " . $e->getMessage());
			return null;
		}
		try{
			$repository = new LootTableRepository($this->datapackRoots($options->engine), $this->logger);
			$evaluator = new LootTableEvaluator($repository, new ItemResolver($repository));
			$biomeMap = [];
			foreach($context->biomes() as $biome){
				if(is_array($biome) && isset($biome["java"], $biome["bedrock"]) && is_string($biome["java"])){
					$biomeMap[(int) $biome["bedrock"]][] = $biome["java"];
				}
			}
			return $this->states[$key] = [
				"context" => $context,
				"handle" => $handle,
				"options" => $options,
				"repository" => $repository,
				"evaluator" => $evaluator,
				"biomeMap" => $biomeMap,
			];
		}catch(\Throwable $e){
			//Handle is shared with OverworldGenerator; do not close it.
			$this->warn("state:" . $key, "Cannot prepare loot tables for world \"" . $world->getFolderName() . "\": " . $e->getMessage());
			return null;
		}
	}

	/** @return list<array{type: string, path: string}> */
	private function datapackRoots(EngineConfig $engine) : array{
		$resolved = EngineLocator::resolve($engine, $this->logger)->toArray();
		$roots = [];
		$datapack = $resolved["datapack"] ?? null;
		if(is_array($datapack) && isset($datapack["path"]) && is_string($datapack["path"])){
			$path = $datapack["path"];
			$roots[] = ["type" => ($datapack["type"] ?? "") === "zip" || str_ends_with(strtolower($path), ".zip") ? "zip" : "directory", "path" => $path];
			$base = $datapack["base"] ?? null;
			if(!is_string($base) || $base === ""){
				//Layered configs use the engine's vanilla data as base.
				$base = (bool) ($datapack["layered_over_builtin"] ?? false) ? $this->vanillaDatapackDir : null;
			}
			if(is_string($base) && $base !== ""){
				$roots[] = ["type" => str_ends_with(strtolower($base), ".zip") ? "zip" : "directory", "path" => $base];
			}
		}elseif($this->vanillaDatapackDir !== null){
			$roots[] = ["type" => "directory", "path" => $this->vanillaDatapackDir];
		}
		return $roots;
	}

	private function warn(string $key, string $message) : void{
		if(isset($this->warned[$key]) || $this->warningCount >= self::MAX_EVALUATION_WARNINGS){
			return;
		}
		$this->warned[$key] = true;
		$this->warningCount++;
		$this->logger->warning("OverworldGen loot: " . $message);
	}

	public function close() : void{
		//Handles are shared with OverworldGenerator; closing would break active generation.
		$this->states = [];
		$this->skipped = [];
	}
}
