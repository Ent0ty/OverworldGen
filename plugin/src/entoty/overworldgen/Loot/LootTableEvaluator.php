<?php

declare(strict_types=1);

namespace entoty\overworldgen\Loot;

use function array_is_list;
use function array_values;
use function ceil;
use function class_exists;
use function count;
use function floor;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function method_exists;
use function min;
use function round;
use function str_contains;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/** Evaluates vanilla (flattened) loot table JSON into concrete item stacks. */
final class LootTableEvaluator{

	private const MAX_DEPTH = 8;
	private const MAX_ROLLS = 256;
	private const MAX_BINOMIAL_TRIALS = 1024;
	private const DEFAULT_ENCHANTMENT_OPTIONS = "#minecraft:on_random_loot";
	private const ENCHANTMENT_PARSER_CLASS = "pocketmine\\item\\enchantment\\StringToEnchantmentParser";
	private const ENCHANTMENT_INSTANCE_CLASS = "pocketmine\\item\\enchantment\\EnchantmentInstance";

	/** @var array<string, true> */
	private array $warned = [];
	/** @var list<string>|null */
	private ?array $enchantmentNames = null;

	public function __construct(
		private readonly LootTableRepository $repository,
		private readonly ItemResolver $resolver,
	){}

	/** @return list<LootItem> */
	public function evaluate(string $tableId, LootContext $context) : array{
		$stacks = $this->evaluateTable($tableId, $context, 0);
		$result = [];
		foreach($stacks as $stack){
			if(!$stack->discard && $stack->item !== null && $stack->count > 0){
				$result[] = $stack;
			}
		}
		return $result;
	}

	/** @return list<LootItem> */
	private function evaluateTable(string $tableId, LootContext $context, int $depth) : array{
		if($depth > self::MAX_DEPTH){
			return [];
		}
		$data = $this->repository->table($tableId);
		if($data === null){
			return [];
		}
		$output = [];
		$pools = $data["pools"] ?? [];
		if(!is_array($pools)){
			return [];
		}
		foreach($pools as $pool){
			if(!is_array($pool) || !$this->conditionsPass($pool["condition"] ?? null, $context)){
				continue;
			}
			$rolls = (int) floor($this->number($pool["rolls"] ?? 1, $context));
			$rolls = max(0, min(self::MAX_ROLLS, $rolls));
			$entries = $pool["entries"] ?? [];
			if(!is_array($entries)){
				continue;
			}
			for($roll = 0; $roll < $rolls; $roll++){
				$entry = $this->pickEntry($entries, $context);
				if($entry === null){
					continue;
				}
				foreach($this->produceEntry($entry, $context, $depth) as $item){
					$keep = $this->applyModifiers($pool["modifier"] ?? null, $item, $context);
					if($keep && !$item->discard && $item->count > 0){
						$output[] = $item;
					}
				}
			}
		}
		if(isset($data["modifier"])){
			$filtered = [];
			foreach($output as $item){
				if($this->applyModifiers($data["modifier"], $item, $context) && !$item->discard && $item->count > 0){
					$filtered[] = $item;
				}
			}
			$output = $filtered;
		}
		return $output;
	}

	/**
	 * @param array<mixed> $entries
	 * @return array<string, mixed>|null
	 */
	private function pickEntry(array $entries, LootContext $context) : ?array{
		$candidates = [];
		$totalWeight = 0;
		foreach($entries as $entry){
			if(!is_array($entry) || !$this->conditionsPass($entry["condition"] ?? null, $context)){
				continue;
			}
			$weight = $entry["weight"] ?? 1;
			$weight = is_int($weight) ? max(0, $weight) : max(0, (int) $weight);
			if($weight <= 0){
				continue;
			}
			$candidates[] = [$entry, $weight];
			$totalWeight += $weight;
		}
		if($totalWeight <= 0){
			return null;
		}
		$roll = $context->random->nextInt($totalWeight);
		foreach($candidates as [$entry, $weight]){
			$roll -= $weight;
			if($roll < 0){
				return $entry;
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $entry
	 * @return list<LootItem>
	 */
	private function produceEntry(array $entry, LootContext $context, int $depth) : array{
		$type = (string) ($entry["type"] ?? "minecraft:item");
		switch($type){
			case "minecraft:item":
				$name = $entry["name"] ?? null;
				if(!is_string($name) || $name === ""){
					return [];
				}
				$loot = new LootItem($this->resolver->resolve($name), $name);
				if(!$this->applyModifiers($entry["modifier"] ?? null, $loot, $context) || $loot->discard || $loot->count <= 0){
					return [];
				}
				return [$loot];
			case "minecraft:alternatives":
				foreach(($entry["children"] ?? []) as $child){
					if(is_array($child) && $this->conditionsPass($child["condition"] ?? null, $context)){
						return $this->produceEntry($child, $context, $depth + 1);
					}
				}
				return [];
			case "minecraft:loot_table":
				$value = $entry["value"] ?? null;
				if(!is_string($value) || $value === ""){
					return [];
				}
				$produced = $this->evaluateTable($value, $context, $depth + 1);
				$result = [];
				foreach($produced as $item){
					if($this->applyModifiers($entry["modifier"] ?? null, $item, $context) && !$item->discard && $item->count > 0){
						$result[] = $item;
					}
				}
				return $result;
			case "minecraft:tag":
				$names = $entry["items"] ?? null;
				if(!is_array($names) || count($names) === 0){
					return [];
				}
				$names = array_values($names);
				$expand = (bool) ($entry["expand"] ?? false);
				$selected = [];
				if($expand){
					$selected = $names;
				}else{
					$selected = [$names[$context->random->nextInt(count($names))]];
				}
				$result = [];
				foreach($selected as $name){
					if(!is_string($name) || $name === ""){
						continue;
					}
					$loot = new LootItem($this->resolver->resolve($name), $name);
					if($this->applyModifiers($entry["modifier"] ?? null, $loot, $context) && !$loot->discard && $loot->count > 0){
						$result[] = $loot;
					}
				}
				return $result;
			case "minecraft:empty":
			case "minecraft:dynamic":
				return [];
			default:
				//Fall back to an item entry for datapacks that omit the explicit item type.
				if(isset($entry["name"]) && is_string($entry["name"])){
					return $this->produceEntry(["type" => "minecraft:item"] + $entry, $context, $depth + 1);
				}
				return [];
		}
	}

	private function applyModifiers(mixed $modifiers, LootItem $item, LootContext $context) : bool{
		if($modifiers === null || $modifiers === []){
			return true;
		}
		if(is_array($modifiers) && array_is_list($modifiers)){
			foreach($modifiers as $modifier){
				if(!$this->applyModifiers($modifier, $item, $context)){
					return false;
				}
			}
			return true;
		}
		if(!is_array($modifiers)){
			return true;
		}
		$type = $modifiers["type"] ?? null;
		if(!is_string($type)){
			return true;
		}
		if(isset($modifiers["condition"]) && !$this->conditionsPass($modifiers["condition"], $context)){
			return true;
		}
		switch($type){
			case "minecraft:set_count":
				$count = (int) round($this->number($modifiers["count"] ?? 1, $context));
				if(($modifiers["add"] ?? false) === true){
					$item->count += $count;
				}else{
					$item->count = $count;
				}
				return $item->count > 0;
			case "minecraft:exploration_map":
				$item->mapId = (string) ($modifiers["decoration"] ?? $modifiers["destination"] ?? "map");
				//PocketMine's item set has no filled-map item in the supported version, so only the filter state is tracked.
				return true;
			case "minecraft:filtered":
				$predicates = $modifiers["item_filter"]["predicates"] ?? [];
				$passes = true;
				if(is_array($predicates) && isset($predicates["minecraft:map_id"])){
					$passes = $item->mapId !== null;
				}
				if($passes){
					return true;
				}
				$onFail = $modifiers["on_fail"] ?? null;
				if($onFail === null){
					$item->discard = true;
					return false;
				}
				return $this->applyModifiers($onFail, $item, $context);
			case "minecraft:discard":
				$item->discard = true;
				return false;
			case "minecraft:set_damage":
				if($item->item !== null && method_exists($item->item, "getMaxDurability") && method_exists($item->item, "setDamage")){
					$maxDurability = (int) $item->item->getMaxDurability();
					if($maxDurability > 0){
						$fraction = (float) $this->number($modifiers["damage"] ?? 1, $context);
						$fraction = max(0.0, min(1.0, $fraction));
						$item->item->setDamage((int) floor((1.0 - $fraction) * $maxDurability));
					}
				}
				return true;
			case "minecraft:enchant_randomly":
				$name = $this->pickEnchantment($modifiers["options"] ?? self::DEFAULT_ENCHANTMENT_OPTIONS, $context);
				if($name !== null){
					$this->applyEnchantment($item, $name, $context->random->nextRange(1, 3));
				}
				return true;
			case "minecraft:enchant_with_levels":
				$levels = (int) $this->number($modifiers["levels"] ?? 1, $context);
				$name = $this->pickEnchantment($modifiers["options"] ?? self::DEFAULT_ENCHANTMENT_OPTIONS, $context);
				if($name !== null){
					$this->applyEnchantment($item, $name, max(1, min(5, (int) ceil(max(1, $levels) / 10))));
				}
				return true;
			case "minecraft:set_enchantments":
				$enchantments = $modifiers["enchantments"] ?? [];
				if(is_array($enchantments)){
					foreach($enchantments as $name => $level){
						if(is_string($name)){
							$this->applyEnchantment($item, $name, max(1, (int) round($this->number($level, $context))));
						}
					}
				}
				return true;
			case "minecraft:set_name":
				$name = $modifiers["name"] ?? null;
				if(is_array($name)){
					$name = $name["text"] ?? null;
				}
				if(is_string($name) && $name !== "" && $item->item !== null && method_exists($item->item, "setCustomName")){
					$item->item->setCustomName($name);
				}
				return true;
			case "minecraft:set_potion":
			case "minecraft:set_stew_effect":
			case "minecraft:set_instrument":
			case "minecraft:set_ominous_bottle_amplifier":
				//Best effort: the base item stays intact if this PocketMine version has no setter for the component.
				return true;
			default:
				$this->warn("modifier:" . $type, "Unsupported loot modifier \"$type\" ignored");
				return true;
		}
	}

	private function number(mixed $provider, LootContext $context) : float{
		if(is_int($provider) || is_numeric($provider)){
			return (float) $provider;
		}
		if(!is_array($provider)){
			return 0.0;
		}
		$type = $provider["type"] ?? "minecraft:constant";
		switch($type){
			case "minecraft:uniform":
				$min = $provider["min"] ?? 0;
				$max = $provider["max"] ?? $min;
				$isInt = is_int($min) && is_int($max);
				$minF = (float) $this->number($min, $context);
				$maxF = (float) $this->number($max, $context);
				if($maxF < $minF){
					[$minF, $maxF] = [$maxF, $minF];
					$isInt = false;
				}
				if($isInt){
					return (float) $context->random->nextRange((int) $minF, (int) $maxF);
				}
				return $minF + $context->random->nextFloat() * ($maxF - $minF);
			case "minecraft:binomial":
				$n = max(0, (int) $this->number($provider["n"] ?? 0, $context));
				$p = max(0.0, min(1.0, (float) $this->number($provider["p"] ?? 0, $context)));
				$successes = 0;
				for($i = 0; $i < min($n, self::MAX_BINOMIAL_TRIALS); $i++){
					if($context->random->nextFloat() < $p){
						$successes++;
					}
				}
				return (float) $successes;
			case "minecraft:constant":
				return (float) $this->number($provider["value"] ?? 0, $context);
			case "minecraft:linear":
				return (float) $this->number($provider["base"] ?? 0, $context);
			default:
				$this->warn("number:" . $type, "Unsupported loot number provider \"$type\" treated as 0");
				return 0.0;
		}
	}

	private function conditionsPass(mixed $condition, LootContext $context) : bool{
		if($condition === null || $condition === []){
			return true;
		}
		if(is_string($condition)){
			return $this->conditionIdPasses($condition);
		}
		if(!is_array($condition)){
			return true;
		}
		if(array_is_list($condition)){
			foreach($condition as $term){
				if(!$this->conditionsPass($term, $context)){
					return false;
				}
			}
			return true;
		}
		$type = $condition["type"] ?? null;
		if(!is_string($type)){
			return true;
		}
		$type = self::stripNamespace($type);
		switch($type){
			case "inverted":
				return !$this->conditionsPass($condition["term"] ?? null, $context);
			case "all_of":
				foreach(($condition["terms"] ?? []) as $term){
					if(!$this->conditionsPass($term, $context)){
						return false;
					}
				}
				return true;
			case "any_of":
				foreach(($condition["terms"] ?? []) as $term){
					if($this->conditionsPass($term, $context)){
						return true;
					}
				}
				return false;
			case "random_chance":
				$chance = (float) ($condition["chance"] ?? 0.0);
				if($chance <= 0.0){
					return false;
				}
				if($chance >= 1.0){
					return true;
				}
				return $context->random->nextFloat() < $chance;
			case "location_check":
				return $this->locationCheck($condition["predicate"] ?? [], $context);
			case "table_bonus":
				$chances = $condition["chances"] ?? [];
				if(!is_array($chances) || count($chances) === 0){
					return false;
				}
				return $context->random->nextFloat() < (float) $chances[0];
			case "survives_explosion":
			case "match_block":
				return true;
			case "entity_properties":
			case "killed_by_player":
			case "damage_source_properties":
			case "match_tool":
			case "value_check":
			case "time_check":
			case "weather_check":
				return false;
			default:
				$this->warn("condition:" . $type, "Unsupported loot condition \"$type\" evaluated as false");
				return false;
		}
	}

	private function conditionIdPasses(string $id) : bool{
		$id = self::stripNamespace($id);
		switch($id){
			case "survives_explosion":
			case "match_block":
				return true;
			case "tool/can_silk_touch":
			case "tool/can_shear":
			case "shears":
			case "silk_touch":
				return false;
			default:
				$this->warn("condition-id:" . $id, "Unsupported loot condition \"$id\" evaluated as false");
				return false;
		}
	}

	private function locationCheck(mixed $predicate, LootContext $context) : bool{
		if(!is_array($predicate) || !isset($predicate["biomes"])){
			return true;
		}
		$biomes = $predicate["biomes"];
		$list = is_array($biomes) ? $biomes : [$biomes];
		foreach($list as $biome){
			if(!is_string($biome)){
				continue;
			}
			if(str_starts_with($biome, "#")){
				//Biome tags are not needed by the bundled vanilla chest tables; unknown tags do not match.
				continue;
			}
			if($context->hasBiome($biome)){
				return true;
			}
		}
		return false;
	}

	private static function stripNamespace(string $value) : string{
		$value = strtolower(trim($value));
		if(str_starts_with($value, "#")){
			$value = substr($value, 1);
		}
		if(str_contains($value, ":")){
			$value = substr($value, strpos($value, ":") + 1);
		}
		return $value;
	}

	/** @return list<string> */
	private function enchantmentNames() : array{
		if($this->enchantmentNames !== null){
			return $this->enchantmentNames;
		}
		$this->enchantmentNames = [];
		$parserClass = self::ENCHANTMENT_PARSER_CLASS;
		if(class_exists($parserClass)){
			try{
				$parser = $parserClass::getInstance();
				if(method_exists($parser, "getKnownAliases")){
					$this->enchantmentNames = array_values($parser->getKnownAliases());
				}
			}catch(\Throwable){
				//Enchantments are optional; keep evaluating the base item if the parser fails.
			}
		}
		return $this->enchantmentNames;
	}

	private function pickEnchantment(mixed $options, LootContext $context) : ?string{
		if(is_array($options) && count($options) > 0){
			$options = array_values($options);
			$choice = $options[$context->random->nextInt(count($options))];
			return is_string($choice) ? $choice : null;
		}
		$names = $this->enchantmentNames();
		if(count($names) === 0){
			return null;
		}
		return $names[$context->random->nextInt(count($names))];
	}

	private function applyEnchantment(LootItem $loot, string $name, int $level) : void{
		$item = $loot->item;
		if($item === null || !method_exists($item, "addEnchantment")){
			return;
		}
		$name = self::stripNamespace($name);
		$parserClass = self::ENCHANTMENT_PARSER_CLASS;
		$instanceClass = self::ENCHANTMENT_INSTANCE_CLASS;
		if(!class_exists($parserClass) || !class_exists($instanceClass)){
			return;
		}
		try{
			$enchantment = $parserClass::getInstance()->parse($name);
			if($enchantment === null){
				return;
			}
			if(method_exists($enchantment, "getMaxLevel")){
				$level = max(1, min($level, max(1, (int) $enchantment->getMaxLevel())));
			}
			$item->addEnchantment(new $instanceClass($enchantment, max(1, $level)));
		}catch(\Throwable){
			//Enchantments are optional; keep the base item.
		}
	}

	private function warn(string $key, string $message) : void{
		if(isset($this->warned[$key])){
			return;
		}
		$this->warned[$key] = true;
		$this->repository->warn($key, $message);
	}
}
