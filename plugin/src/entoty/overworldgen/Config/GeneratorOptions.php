<?php

declare(strict_types=1);

namespace entoty\overworldgen\Config;

use pocketmine\world\generator\InvalidGeneratorOptionsException;
use function array_diff;
use function array_keys;
use function count;
use function filter_var;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function str_starts_with;
use function trim;
use const FILTER_VALIDATE_INT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/** Workers only receive seed and preset string, not the persisted JSON. */
final class GeneratorOptions{

	public const FORMAT_VERSION = 1;

	public const ON_ERROR_FALLBACK = "fallback";
	public const ON_ERROR_THROW = "throw";

	public const FALLBACK_FLAT = "flat";
	public const FALLBACK_VOID = "void";

	/** Short names the extension understands without extra fields. */
	public const SIMPLE_PRESETS = ["default", "amplified", "large_biomes", "debug"];
	/** All `type` values of the Rust `Preset` enum. */
	public const PRESET_TYPES = ["default", "amplified", "large_biomes", "single_biome", "superflat", "debug", "datapack"];

	public const NAMESPACED_KEY = '/^[a-z0-9_.\-]+:[a-z0-9_.\-\/]+$/';
	private const DIMENSION_PATTERN = '/^[a-z0-9_.\-]+(:[a-z0-9_.\-\/]+)?$/';

	private const KEYS = [
		"v", "dimension", "preset", "engine", "stage", "on_error", "fallback_terrain", "retries",
		"fallback_block", "fallback_biome", "block_state_version", "block_replacements",
		"biome_overrides", "verify_palette_hash", "log_unmapped",
	];

	/**
	 * @param array<string, mixed>|string|null $preset passed as-is to Context::openGenerator()
	 * @param array<string, string> $blockReplacements Bedrock block name => Bedrock block name
	 * @param array<int, int> $biomeOverrides Bedrock biome ID => Bedrock biome ID
	 */
	public function __construct(
		public readonly string $dimension,
		public readonly array|string|null $preset,
		public readonly EngineConfig $engine,
		public readonly int $stage,
		public readonly string $onError,
		public readonly string $fallbackTerrain,
		public readonly int $retries,
		public readonly string $fallbackBlock,
		public readonly int $fallbackBiome,
		public readonly ?int $blockStateVersion,
		public readonly array $blockReplacements,
		public readonly array $biomeOverrides,
		public readonly bool $verifyPaletteHash,
		public readonly bool $logUnmapped,
	){}

	public static function defaults() : self{
		return self::fromArray([]);
	}

	/** @throws InvalidGeneratorOptionsException */
	public static function parse(string $raw) : self{
		$raw = trim($raw);
		if($raw === ""){
			return self::defaults();
		}
		if(str_starts_with($raw, "{")){
			try{
				$data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
			}catch(\JsonException $e){
				throw new InvalidGeneratorOptionsException("Generator options are not valid JSON: " . $e->getMessage(), 0, $e);
			}
			if(!is_array($data)){
				throw new InvalidGeneratorOptionsException("Generator options must be a JSON object");
			}
			return self::fromArray($data);
		}
		return self::fromArray(["preset" => $raw]);
	}

	/**
	 * @param array<mixed> $d
	 * @throws InvalidGeneratorOptionsException
	 */
	public static function fromArray(array $d) : self{
		$unknown = array_diff(array_keys($d), self::KEYS);
		if(count($unknown) > 0){
			throw new InvalidGeneratorOptionsException("Unknown generator option(s): " . implode(", ", $unknown));
		}
		$version = $d["v"] ?? self::FORMAT_VERSION;
		if($version !== self::FORMAT_VERSION){
			throw new InvalidGeneratorOptionsException("Unsupported generator options version " . json_encode($version) . " (expected " . self::FORMAT_VERSION . ")");
		}

		$dimension = $d["dimension"] ?? "overworld";
		if(!is_string($dimension) || preg_match(self::DIMENSION_PATTERN, $dimension) !== 1){
			throw new InvalidGeneratorOptionsException("dimension must be \"overworld\", \"nether\", \"end\" or a namespaced key");
		}

		$preset = self::validatePreset($d["preset"] ?? null);
		if(!in_array($dimension, ["overworld", "minecraft:overworld"], true) && !self::isDefaultPreset($preset)){
			throw new InvalidGeneratorOptionsException("Presets other than \"default\" only apply to the overworld");
		}

		$engineRaw = $d["engine"] ?? [];
		if(!is_array($engineRaw)){
			throw new InvalidGeneratorOptionsException("engine must be an object");
		}

		$fallbackBlock = $d["fallback_block"] ?? "minecraft:stone";
		if(!self::isNamespacedKey($fallbackBlock)){
			throw new InvalidGeneratorOptionsException("fallback_block must be a Bedrock block name like \"minecraft:stone\"");
		}

		$stateVersion = $d["block_state_version"] ?? null;
		if($stateVersion !== null && (!is_int($stateVersion) || $stateVersion < 1)){
			throw new InvalidGeneratorOptionsException("block_state_version must be null or a positive integer (Bedrock block state version)");
		}

		$verify = $d["verify_palette_hash"] ?? true;
		$log = $d["log_unmapped"] ?? true;
		if(!is_bool($verify) || !is_bool($log)){
			throw new InvalidGeneratorOptionsException("verify_palette_hash and log_unmapped must be true or false");
		}

		return new self(
			$dimension,
			$preset,
			EngineConfig::fromArray($engineRaw),
			self::boundedInt($d, "stage", 3, 2, 3, "stage must be 2 (terrain only) or 3 (terrain + features)"),
			self::oneOf($d, "on_error", self::ON_ERROR_FALLBACK, [self::ON_ERROR_FALLBACK, self::ON_ERROR_THROW], "on_error must be \"fallback\" or \"throw\""),
			self::oneOf($d, "fallback_terrain", self::FALLBACK_FLAT, [self::FALLBACK_FLAT, self::FALLBACK_VOID], "fallback_terrain must be \"flat\" or \"void\""),
			self::boundedInt($d, "retries", 1, 0, 5, "retries must be an integer between 0 and 5"),
			$fallbackBlock,
			self::boundedInt($d, "fallback_biome", 1, 0, 255, "fallback_biome must be a Bedrock biome ID between 0 and 255"),
			$stateVersion,
			self::validateReplacements($d["block_replacements"] ?? []),
			self::validateBiomeOverrides($d["biome_overrides"] ?? []),
			$verify,
			$log
		);
	}

	/**
	 * @return array<string, mixed>|string|null
	 * @throws InvalidGeneratorOptionsException
	 */
	private static function validatePreset(mixed $preset) : array|string|null{
		if($preset === null){
			return null;
		}
		if(is_string($preset)){
			if(!in_array($preset, self::SIMPLE_PRESETS, true)){
				throw new InvalidGeneratorOptionsException("Unknown preset \"$preset\". Short names: " . implode(", ", self::SIMPLE_PRESETS) . ". Use an object with \"type\" for single_biome, superflat or datapack presets.");
			}
			return $preset;
		}
		if(!is_array($preset) || !isset($preset["type"]) || !is_string($preset["type"]) || !in_array($preset["type"], self::PRESET_TYPES, true)){
			throw new InvalidGeneratorOptionsException("preset.type must be one of: " . implode(", ", self::PRESET_TYPES));
		}
		switch($preset["type"]){
			case "single_biome":
				if(!isset($preset["biome"]) || !is_string($preset["biome"])){
					throw new InvalidGeneratorOptionsException("preset single_biome needs a \"biome\" key like \"minecraft:plains\"");
				}
				break;
			case "datapack":
				if(!isset($preset["key"]) || !is_string($preset["key"])){
					throw new InvalidGeneratorOptionsException("preset datapack needs a \"key\" like \"namespace:name\"");
				}
				break;
			case "superflat":
				$hasPreset = isset($preset["preset"]) && is_string($preset["preset"]);
				$hasLayers = isset($preset["layers"]) && is_array($preset["layers"]) && count($preset["layers"]) > 0;
				if(!$hasPreset && !$hasLayers){
					throw new InvalidGeneratorOptionsException("preset superflat needs either \"preset\" (e.g. classic_flat) or at least one entry in \"layers\"");
				}
				break;
		}
		return $preset;
	}

	/** @param array<string, mixed>|string|null $preset */
	private static function isDefaultPreset(array|string|null $preset) : bool{
		return $preset === null || $preset === "default" || (is_array($preset) && ($preset["type"] ?? null) === "default");
	}

	/** @phpstan-assert-if-true string $value */
	private static function isNamespacedKey(mixed $value) : bool{
		return is_string($value) && preg_match(self::NAMESPACED_KEY, $value) === 1;
	}

	/**
	 * @param array<mixed> $d
	 * @throws InvalidGeneratorOptionsException
	 */
	private static function boundedInt(array $d, string $key, int $default, int $min, int $max, string $error) : int{
		$v = $d[$key] ?? $default;
		if(!is_int($v) || $v < $min || $v > $max){
			throw new InvalidGeneratorOptionsException($error);
		}
		return $v;
	}

	/**
	 * @param array<mixed> $d
	 * @param list<string> $allowed
	 * @throws InvalidGeneratorOptionsException
	 */
	private static function oneOf(array $d, string $key, string $default, array $allowed, string $error) : string{
		$v = $d[$key] ?? $default;
		if(!is_string($v) || !in_array($v, $allowed, true)){
			throw new InvalidGeneratorOptionsException($error);
		}
		return $v;
	}

	/**
	 * @return array<string, string>
	 * @throws InvalidGeneratorOptionsException
	 */
	private static function validateReplacements(mixed $replacements) : array{
		if(!is_array($replacements)){
			throw new InvalidGeneratorOptionsException("block_replacements must be an object of \"minecraft:from\": \"minecraft:to\"");
		}
		foreach($replacements as $from => $to){
			if(!self::isNamespacedKey($to) || !self::isNamespacedKey((string) $from)){
				throw new InvalidGeneratorOptionsException("block_replacements entries must map Bedrock block names to Bedrock block names (bad entry: " . json_encode($from) . ")");
			}
		}
		return $replacements;
	}

	/**
	 * @return array<int, int>
	 * @throws InvalidGeneratorOptionsException
	 */
	private static function validateBiomeOverrides(mixed $overrides) : array{
		if(!is_array($overrides)){
			throw new InvalidGeneratorOptionsException("biome_overrides must be an object of Bedrock biome ID → Bedrock biome ID");
		}
		$clean = [];
		foreach($overrides as $from => $to){
			if(!is_int($to) || $to < 0 || $to > 255 || filter_var($from, FILTER_VALIDATE_INT) === false || (int) $from < 0 || (int) $from > 0xFFFFFFFF){
				throw new InvalidGeneratorOptionsException("biome_overrides entries must map biome IDs to IDs in 0..255 (bad entry: " . json_encode($from) . ")");
			}
			$clean[(int) $from] = $to;
		}
		return $clean;
	}

	public function presetName() : string{
		if($this->preset === null){
			return "default";
		}
		return is_string($this->preset) ? $this->preset : (string) ($this->preset["type"] ?? "default");
	}

	/** @param array<string, mixed>|string|null $preset */
	public function withPreset(array|string|null $preset) : self{
		$d = $this->toArray();
		if($preset === null){
			unset($d["preset"]);
		}else{
			$d["preset"] = $preset;
		}
		return self::fromArray($d);
	}

	/** @return array<string, mixed> */
	public function toArray() : array{
		$d = [
			"v" => self::FORMAT_VERSION,
			"dimension" => $this->dimension,
		];
		if($this->preset !== null){
			$d["preset"] = $this->preset;
		}
		return $d + [
			"engine" => $this->engine->toArray(),
			"stage" => $this->stage,
			"on_error" => $this->onError,
			"fallback_terrain" => $this->fallbackTerrain,
			"retries" => $this->retries,
			"fallback_block" => $this->fallbackBlock,
			"fallback_biome" => $this->fallbackBiome,
			"block_state_version" => $this->blockStateVersion,
			"block_replacements" => $this->blockReplacements,
			"biome_overrides" => $this->biomeOverrides,
			"verify_palette_hash" => $this->verifyPaletteHash,
			"log_unmapped" => $this->logUnmapped,
		];
	}

	/** JSON for `WorldCreationOptions::setGeneratorOptions()`. */
	public function toJson() : string{
		$d = $this->toArray();
		//empty maps must serialize as {} instead of []
		foreach(["engine", "block_replacements", "biome_overrides"] as $k){
			if(count($d[$k]) === 0){
				$d[$k] = new \stdClass();
			}
		}
		return json_encode($d, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}
}
