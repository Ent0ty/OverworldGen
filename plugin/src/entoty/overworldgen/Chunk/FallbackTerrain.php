<?php

declare(strict_types=1);

namespace entoty\overworldgen\Chunk;

use entoty\overworldgen\Config\GeneratorOptions;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function max;
use function min;

/** Emergency terrain for `on_error: fallback`, so the server stays playable if the engine fails for a chunk. */
final class FallbackTerrain{

	private const SURFACE_Y = 62;
	private const DIRT_DEPTH = 3;

	private function __construct(){}

	/** @param string $mode GeneratorOptions::FALLBACK_FLAT or FALLBACK_VOID */
	public static function apply(Chunk $chunk, string $mode, int $biomeId, int $minY, int $maxY) : void{
		$first = max(Chunk::MIN_SUBCHUNK_INDEX, $minY >> SubChunk::COORD_BIT_SIZE);
		$last = min(Chunk::MAX_SUBCHUNK_INDEX, ($maxY - 1) >> SubChunk::COORD_BIT_SIZE);

		$air = Block::EMPTY_STATE_ID;
		$flat = $mode === GeneratorOptions::FALLBACK_FLAT;
		if($flat){
			$bedrock = VanillaBlocks::BEDROCK()->getStateId();
			$stone = VanillaBlocks::STONE()->getStateId();
			$dirt = VanillaBlocks::DIRT()->getStateId();
			$grass = VanillaBlocks::GRASS()->getStateId();
		}

		for($index = $first; $index <= $last; $index++){
			$layers = [];
			if($flat){
				$blocks = new PalettedBlockArray($air);
				$baseY = $index << SubChunk::COORD_BIT_SIZE;
				$any = false;
				for($y = 0; $y < 16; $y++){
					$worldY = $baseY + $y;
					if($worldY < $minY || $worldY > self::SURFACE_Y){
						continue;
					}
					$state = match(true){
						$worldY === $minY => $bedrock,
						$worldY === self::SURFACE_Y => $grass,
						$worldY >= self::SURFACE_Y - self::DIRT_DEPTH => $dirt,
						default => $stone,
					};
					for($x = 0; $x < 16; $x++){
						for($z = 0; $z < 16; $z++){
							$blocks->set($x, $y, $z, $state);
						}
					}
					$any = true;
				}
				if($any){
					$layers[] = $blocks;
				}
			}
			$chunk->setSubChunk($index, new SubChunk($air, $layers, new PalettedBlockArray($biomeId)));
		}
	}
}
