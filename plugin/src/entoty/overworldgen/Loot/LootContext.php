<?php

declare(strict_types=1);

namespace entoty\overworldgen\Loot;

use function str_contains;
use function strtolower;

/** Per-container evaluation context (RNG, biome and block position). */
final class LootContext{

	/** @param list<string> $biomes Java biome IDs such as "minecraft:bamboo_jungle" */
	public function __construct(
		public readonly DeterministicRandom $random,
		public readonly array $biomes = [],
		public readonly int $x = 0,
		public readonly int $y = 0,
		public readonly int $z = 0,
	){}

	public function hasBiome(string $biome) : bool{
		$biome = strtolower($biome);
		$biome = str_contains($biome, ":") ? $biome : "minecraft:" . $biome;
		foreach($this->biomes as $candidate){
			$candidate = strtolower($candidate);
			if(!str_contains($candidate, ":")){
				$candidate = "minecraft:" . $candidate;
			}
			if($candidate === $biome){
				return true;
			}
		}
		return false;
	}
}
