<?php

declare(strict_types=1);

/*Standalone test against bundled datapack zip; needs neither PocketMine nor extension. Run: php tests/loot_tables_test.php*/

namespace pocketmine\item {
	final class Item{
		public int $count = 1;

		public function __construct(public string $id){}

		public function getMaxStackSize() : int{ return 64; }
		public function setCount(int $count) : void{ $this->count = $count; }
		public function getMaxDurability() : int{ return 1561; }
		public function setDamage(int $damage) : void{}
		public function setCustomName(string $name) : void{}
		public function isNull() : bool{ return false; }
		public function addEnchantment(object $enchantment) : void{}
	}

	final class StringToItemParser{
		private static ?self $instance = null;

		public static function getInstance() : self{
			return self::$instance ??= new self();
		}

		public function parse(string $id) : ?Item{
			$id = \strtolower($id);
			if($id === "air" || $id === "minecraft:air"){
				return null;
			}
			return new Item($id);
		}
	}
}

namespace pocketmine\item\enchantment {
	final class Enchantment{
		public function getMaxLevel() : int{ return 5; }
	}

	final class EnchantmentInstance{
		public function __construct(
			public Enchantment $enchantment,
			public int $level = 1,
		){}
	}

	final class StringToEnchantmentParser{
		private static ?self $instance = null;

		public static function getInstance() : self{
			return self::$instance ??= new self();
		}

		/** @return list<string> */
		public function getKnownAliases() : array{
			return [
				"sharpness", "smite", "bane_of_arthropods", "unbreaking", "efficiency",
				"protection", "fire_protection", "feather_falling", "power", "punch",
				"fire_aspect", "looting", "mending", "fortune", "silk_touch",
			];
		}

		public function parse(string $name) : ?Enchantment{
			return new Enchantment();
		}
	}
}

namespace {
	interface Logger{
		public function warning(string $message) : void;
	}

	final class TestLogger implements Logger{
		/** @var list<string> */
		public array $warnings = [];

		public function warning(string $message) : void{
			$this->warnings[] = $message;
		}
	}

	$lootDir = dirname(__DIR__) . "/src/entoty/overworldgen/Loot/";
	foreach(["DeterministicRandom", "LootContext", "LootItem", "LootTableRepository", "ItemResolver", "LootTableEvaluator"] as $file){
		require $lootDir . $file . ".php";
	}

	use entoty\overworldgen\Loot\DeterministicRandom;
	use entoty\overworldgen\Loot\ItemResolver;
	use entoty\overworldgen\Loot\LootContext;
	use entoty\overworldgen\Loot\LootTableEvaluator;
	use entoty\overworldgen\Loot\LootTableRepository;

	$zipPath = dirname(__DIR__) . "/resources/vanilla-datapack.zip";
	if(!class_exists(ZipArchive::class)){
		fwrite(STDERR, "PHP zip extension is required\n");
		exit(1);
	}
	$zip = new ZipArchive();
	if($zip->open($zipPath) !== true){
		fwrite(STDERR, "Cannot open $zipPath\n");
		exit(1);
	}

	$tables = [];
	for($i = 0; $i < $zip->numFiles; $i++){
		$name = $zip->getNameIndex($i);
		if($name !== false && preg_match('#^datapack/minecraft/loot_table/((?:chests|barrels)/.+)\.json$#', $name, $m) === 1){
			$tables[] = "minecraft:" . $m[1];
		}
	}
	$zip->close();
	sort($tables);
	if(count($tables) === 0){
		fwrite(STDERR, "No chest/barrel loot tables found in $zipPath\n");
		exit(1);
	}

	$logger = new TestLogger();
	$repository = new LootTableRepository([["type" => "zip", "path" => $zipPath]], $logger);
	$evaluator = new LootTableEvaluator($repository, new ItemResolver($repository));

	$contexts = [
		["minecraft:plains"],
		["minecraft:plains", "minecraft:snowy_plains", "minecraft:desert"],
		["minecraft:ocean", "minecraft:beach", "minecraft:bamboo_jungle", "minecraft:swamp"],
	];

	$evaluations = 0;
	$emptyTables = [];
	$nondeterministic = [];

	foreach($tables as $table){
		$nonEmpty = false;
		foreach($contexts as $index => $biomes){
			$seed = crc32($table) + $index;
			$run = function() use ($evaluator, $table, $biomes, $seed) : array{
				$items = $evaluator->evaluate($table, new LootContext(new DeterministicRandom($seed), $biomes));
				return array_map(static fn($item) => $item->id . "x" . $item->count, $items);
			};
			$first = $run();
			$second = $run();
			$evaluations++;
			if(count($first) > 0){
				$nonEmpty = true;
			}
			if($first !== $second){
				$nondeterministic[] = $table . " (context $index)";
			}
		}
		if(!$nonEmpty){
			$emptyTables[] = $table;
		}
	}

	$ok = true;
	foreach(array_unique($logger->warnings) as $warning){
		fwrite(STDERR, "WARN: $warning\n");
		$ok = false;
	}
	foreach($emptyTables as $table){
		fwrite(STDERR, "EMPTY: $table\n");
		$ok = false;
	}
	foreach(array_unique($nondeterministic) as $table){
		fwrite(STDERR, "NONDETERMINISTIC: $table\n");
		$ok = false;
	}

	if(!$ok){
		exit(1);
	}
	echo "Loot tables OK: ", count($tables), " tables, ", $evaluations, " evaluations, 0 warnings\n";
}
