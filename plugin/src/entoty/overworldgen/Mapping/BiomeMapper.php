<?php

declare(strict_types=1);

namespace entoty\overworldgen\Mapping;

use pocketmine\world\biome\Biome;

final class BiomeMapper{

	/** @var array<int, int> */
	private array $cache = [];

	/** @param array<int, int> $overrides Bedrock biome ID => Bedrock biome ID */
	public function __construct(
		private readonly array $overrides,
		private readonly int $fallback,
		private readonly ?\Logger $logger = null,
	){}

	public function map(int $bedrockBiomeId) : int{
		return $this->cache[$bedrockBiomeId] ??= $this->resolve($bedrockBiomeId);
	}

	private function resolve(int $bedrockBiomeId) : int{
		$id = $this->overrides[$bedrockBiomeId] ?? $bedrockBiomeId;
		//IDs unknown to PocketMine but inside the storable range are kept (BiomeRegistry creates an UnknownBiome)
		if($id >= 0 && $id < Biome::MAX_BIOMES){
			return $id;
		}
		$this->logger?->warning("Bedrock biome ID $id is outside 0..255, using fallback biome {$this->fallback}");
		return $this->fallback;
	}
}
