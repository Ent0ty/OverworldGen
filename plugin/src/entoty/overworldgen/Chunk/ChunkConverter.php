<?php

declare(strict_types=1);

namespace entoty\overworldgen\Chunk;

use entoty\overworldgen\Exception\ChunkConversionException;
use entoty\overworldgen\Mapping\BiomeMapper;
use entoty\overworldgen\Mapping\BlockStateMapper;
use pocketmine\block\Block;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function abs;
use function array_flip;
use function array_map;
use function count;
use function intdiv;
use function is_array;
use function is_int;
use function ksort;
use function max;
use function min;
use function sprintf;
use function unpack;

/** Storage words are copied unchanged, only palette IDs are mapped. */
final class ChunkConverter{

	private const CELLS = 4096;

	/** @var \Closure(int) : int */
	private readonly \Closure $mapBlock;
	/** @var \Closure(int) : int */
	private readonly \Closure $mapBiome;

	public function __construct(
		BlockStateMapper $blocks,
		BiomeMapper $biomes,
		private readonly ?string $expectedPaletteHash,
	){
		$this->mapBlock = $blocks->map(...);
		$this->mapBiome = $biomes->map(...);
	}

	/**
	 * @param array<string, mixed> $decoded
	 * @param int $maxY exclusive upper bound of the target world
	 *
	 * @return array<int, SubChunk> sub-chunk index (Y >> 4) => sub-chunk, gap-free over the world's height
	 * @throws ChunkConversionException
	 */
	public function convert(array $decoded, int $chunkX, int $chunkZ, int $minY, int $maxY) : array{
		$this->validateHeader($decoded, $chunkX, $chunkZ);

		$first = max(Chunk::MIN_SUBCHUNK_INDEX, $minY >> SubChunk::COORD_BIT_SIZE);
		$last = min(Chunk::MAX_SUBCHUNK_INDEX, ($maxY - 1) >> SubChunk::COORD_BIT_SIZE);

		/** @var array<int, SubChunk> $result */
		$result = [];
		/** @var array<int, int> $biomeOf sub-chunk index => representative biome, used to fill gaps */
		$biomeOf = [];

		foreach($decoded["sections"] as $section){
			$y = $section["y"] ?? null;
			if(!is_int($y)){
				throw new ChunkConversionException("Section without Y index");
			}
			if($y < $first || $y > $last){
				continue;
			}
			if(isset($result[$y])){
				throw new ChunkConversionException("Duplicate section $y in chunk $chunkX,$chunkZ");
			}

			try{
				$layers = [$this->buildArray($section["blocks"], $this->mapBlock)];
				if(is_array($section["water"] ?? null)){
					$layers[] = $this->buildArray($section["water"], $this->mapBlock);
				}
				$biomes = $this->buildArray($section["biomes"], $this->mapBiome);
			}catch(\Throwable $e){
				if($e instanceof ChunkConversionException){
					throw $e;
				}
				throw new ChunkConversionException("Cannot convert section $y of chunk $chunkX,$chunkZ: " . $e->getMessage(), 0, $e);
			}

			$result[$y] = new SubChunk(Block::EMPTY_STATE_ID, $layers, $biomes);
			$biomeOf[$y] = $biomes->getPalette()[0];
		}

		if(count($result) === 0){
			throw new ChunkConversionException("Chunk $chunkX,$chunkZ contains no section inside the world height range $minY..$maxY");
		}

		//Gaps (e.g. nether in a taller world): use the nearest biome to avoid ocean
		for($y = $first; $y <= $last; $y++){
			if(!isset($result[$y])){
				$result[$y] = new SubChunk(Block::EMPTY_STATE_ID, [], new PalettedBlockArray($biomeOf[$this->nearest($y, $biomeOf)]));
			}
		}
		ksort($result);
		return $result;
	}

	/**
	 * @param array<string, mixed> $decoded
	 * @throws ChunkConversionException
	 */
	private function validateHeader(array $decoded, int $chunkX, int $chunkZ) : void{
		if(($decoded["chunkX"] ?? null) !== $chunkX || ($decoded["chunkZ"] ?? null) !== $chunkZ){
			throw new ChunkConversionException(sprintf(
				"Engine returned chunk %s,%s but %d,%d was requested",
				(string) ($decoded["chunkX"] ?? "?"), (string) ($decoded["chunkZ"] ?? "?"), $chunkX, $chunkZ
			));
		}
		if(($decoded["biomesExpanded"] ?? false) !== true){
			throw new ChunkConversionException("Engine returned native 4x4x4 biomes; PocketMine needs expanded biomes (do not pass FLAG_NATIVE_BIOMES)");
		}
		if($this->expectedPaletteHash !== null && ($decoded["paletteHash"] ?? null) !== $this->expectedPaletteHash){
			throw new ChunkConversionException(sprintf(
				"Palette hash mismatch (blob %s, engine %s): the block palette changed between generation and conversion. Restart the server after replacing liboverworldgen.",
				(string) ($decoded["paletteHash"] ?? "?"), $this->expectedPaletteHash
			));
		}
		if(!is_array($decoded["sections"] ?? null)){
			throw new ChunkConversionException("Decoded chunk has no sections");
		}
	}

	/**
	 * @param array{bits: int, palette: list<int>, words: string} $storage
	 * @param \Closure(int) : int $map engine ID => target ID
	 */
	private function buildArray(array $storage, \Closure $map) : PalettedBlockArray{
		$bits = $storage["bits"];
		/** @var list<int> $palette */
		$palette = array_map($map, $storage["palette"]);

		if($bits === 0){
			return new PalettedBlockArray($palette[0]);
		}
		if(count(array_flip($palette)) === count($palette)){
			return PalettedBlockArray::fromData($bits, $storage["words"], $palette);
		}
		//Duplicate palette entries are invalid after mapping
		return $this->rebuild($bits, $storage["words"], $palette);
	}

	/** @param list<int> $palette */
	private function rebuild(int $bits, string $words, array $palette) : PalettedBlockArray{
		$perWord = intdiv(32, $bits);
		$mask = $bits >= 16 ? 0xFFFF : (1 << $bits) - 1;
		$w = unpack("V*", $words);
		if($w === false || count($w) !== intdiv(self::CELLS + $perWord - 1, $perWord)){
			throw new ChunkConversionException("Word array has an unexpected size for $bits bits per block");
		}
		$out = new PalettedBlockArray($palette[0]);
		for($i = 0; $i < self::CELLS; $i++){
			$index = ($w[intdiv($i, $perWord) + 1] >> (($i % $perWord) * $bits)) & $mask;
			if(!isset($palette[$index])){
				throw new ChunkConversionException("Palette index $index out of range");
			}
			//engine cell order: (x << 8) | (z << 4) | y
			$out->set($i >> 8, $i & 15, ($i >> 4) & 15, $palette[$index]);
		}
		return $out;
	}

	/** @param array<int, int> $biomeOf */
	private function nearest(int $y, array $biomeOf) : int{
		$best = null;
		foreach($biomeOf as $candidate => $_){
			if($best === null || abs($candidate - $y) < abs($best - $y)){
				$best = $candidate;
			}
		}
		return $best ?? throw new ChunkConversionException("No section to take a biome from");
	}
}
