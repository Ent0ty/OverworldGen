<?php

declare(strict_types=1);

//IDE stub for the PHP extension "overworldgen". Not loaded at runtime.

namespace OverworldGen;

final class Exception extends \RuntimeException{
	public const ERR_INVALID_ARGUMENT = 1, ERR_CONFIG = 2, ERR_MAPPING = 3, ERR_WORLDGEN = 4, ERR_PANIC = 5, ERR_IO = 6, ERR_BLOB = 7;
}

final class Context{
	public const STAGE_BIOMES = 1, STAGE_TERRAIN = 2, STAGE_FEATURES = 3;
	public const FLAG_NATIVE_BIOMES = 1;
	public const BLOB_FLAG_WATER_LAYER = 1, BLOB_FLAG_BIOMES_EXPANDED = 2, ABI_VERSION = 1;

	public function __construct(array|string|null $config = null){}
	public function openGenerator(int $seed, string $dimension = "overworld", array|string|null $preset = null) : int{}
	public function closeGenerator(int $generator) : void{}
	public function generators() : array{}
	public function generate(int $generator, int $chunkX, int $chunkZ, int $stage = self::STAGE_FEATURES, int $flags = 0) : string{}
	public function generateBatch(int $generator, array $coords, int $stage = 3, int $flags = 0) : array{}
	public function prefetch(int $generator, array $coords, int $stage = 3) : void{}
	public function biomeAt(int $generator, int $x, int $y, int $z) : ?int{}
	public function resetStore(int $generator) : void{}
	public function stats(int $generator) : array{}
	public function lootTables(int $generator, int $chunkX, int $chunkZ) : array{}
	public function lastError() : ?string{}
	public function palette() : array{}
	public function paletteJson() : string{}
	public function paletteHash() : string{}
	public function biomes() : array{}
	public function mappingReport() : array{}
	public static function decodeChunk(string $blob, bool $expand = false) : array{}
	public static function version() : string{}
	public static function abiVersion() : int{}
}
