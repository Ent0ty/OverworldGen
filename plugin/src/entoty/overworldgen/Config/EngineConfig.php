<?php

declare(strict_types=1);

namespace entoty\overworldgen\Config;

use pocketmine\world\generator\InvalidGeneratorOptionsException;
use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_encode;
use function ksort;
use function preg_match;
use function rtrim;
use function str_starts_with;
use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/** `toJson()` must stay canonical because the JSON identifies the shared engine. */
final class EngineConfig{

	private const KEYS = [
		"datapack", "mapping", "missing_block", "fallback_biome",
		"rayon_threads", "worker_threads", "crop_to_bedrock_height", "store_recycle_after",
	];

	private const MAX_THREADS = 1024;

	/** @param array<string, mixed> $values already validated */
	private function __construct(private array $values){}

	public static function empty() : self{
		return new self([]);
	}

	/**
	 * @param array<mixed> $raw
	 * @throws InvalidGeneratorOptionsException
	 */
	public static function fromArray(array $raw) : self{
		$unknown = array_diff(array_keys($raw), self::KEYS);
		if(count($unknown) > 0){
			throw new InvalidGeneratorOptionsException("Unknown engine option(s): " . implode(", ", $unknown) . " (allowed: " . implode(", ", self::KEYS) . ")");
		}

		$out = [];
		if(array_key_exists("datapack", $raw)){
			$out["datapack"] = self::validateSource($raw["datapack"], "datapack", ["builtin", "directory", "zip"]);
		}
		if(array_key_exists("mapping", $raw)){
			$out["mapping"] = self::validateSource($raw["mapping"], "mapping", ["embedded", "file"]);
		}
		if(array_key_exists("missing_block", $raw)){
			$v = $raw["missing_block"];
			if(!is_string($v) || !in_array($v, ["air", "stone", "error"], true)){
				throw new InvalidGeneratorOptionsException("engine.missing_block must be one of: air, stone, error");
			}
			$out["missing_block"] = $v;
		}
		if(array_key_exists("fallback_biome", $raw)){
			$v = $raw["fallback_biome"];
			if(!is_string($v) || preg_match(GeneratorOptions::NAMESPACED_KEY, $v) !== 1){
				throw new InvalidGeneratorOptionsException("engine.fallback_biome must be a namespaced key like \"minecraft:plains\"");
			}
			$out["fallback_biome"] = $v;
		}
		if(array_key_exists("rayon_threads", $raw)){
			$v = self::nullableMinInt($raw["rayon_threads"], 1, "engine.rayon_threads");
			if($v !== null && $v > self::MAX_THREADS){
				throw new InvalidGeneratorOptionsException("engine.rayon_threads must not exceed " . self::MAX_THREADS);
			}
			$out["rayon_threads"] = $v;
		}
		if(array_key_exists("worker_threads", $raw)){
			$v = $raw["worker_threads"];
			if(!is_int($v) || $v < 1 || $v > self::MAX_THREADS){
				throw new InvalidGeneratorOptionsException("engine.worker_threads must be an integer between 1 and " . self::MAX_THREADS);
			}
			$out["worker_threads"] = $v;
		}
		if(array_key_exists("crop_to_bedrock_height", $raw)){
			if(!is_bool($raw["crop_to_bedrock_height"])){
				throw new InvalidGeneratorOptionsException("engine.crop_to_bedrock_height must be true or false");
			}
			$out["crop_to_bedrock_height"] = $raw["crop_to_bedrock_height"];
		}
		if(array_key_exists("store_recycle_after", $raw)){
			//null means "never recycle" and must be preserved
			$out["store_recycle_after"] = self::nullableMinInt($raw["store_recycle_after"], 1, "engine.store_recycle_after");
		}
		return new self($out);
	}

	/**
	 * @param string[] $types
	 * @return array<string, mixed>
	 * @throws InvalidGeneratorOptionsException
	 */
	private static function validateSource(mixed $value, string $name, array $types) : array{
		if(!is_array($value) || !isset($value["type"]) || !is_string($value["type"]) || !in_array($value["type"], $types, true)){
			throw new InvalidGeneratorOptionsException("engine.$name.type must be one of: " . implode(", ", $types));
		}
		$type = $value["type"];
		$allowed = ["type"];
		$out = ["type" => $type];

		if($type === "directory" || $type === "zip" || $type === "file"){
			$allowed[] = "path";
			if(!isset($value["path"]) || !is_string($value["path"]) || $value["path"] === ""){
				throw new InvalidGeneratorOptionsException("engine.$name.path must be a non-empty string for type \"$type\"");
			}
			$out["path"] = $value["path"];
		}
		if($type === "directory" || $type === "zip"){
			$allowed[] = "layered_over_builtin";
			$allowed[] = "base";
			if(array_key_exists("layered_over_builtin", $value)){
				if(!is_bool($value["layered_over_builtin"])){
					throw new InvalidGeneratorOptionsException("engine.$name.layered_over_builtin must be true or false");
				}
				$out["layered_over_builtin"] = $value["layered_over_builtin"];
			}
			if(array_key_exists("base", $value)){
				if(!is_string($value["base"]) || $value["base"] === ""){
					throw new InvalidGeneratorOptionsException("engine.$name.base must be a non-empty string");
				}
				$out["base"] = $value["base"];
			}
		}
		$unknown = array_diff(array_keys($value), $allowed);
		if(count($unknown) > 0){
			throw new InvalidGeneratorOptionsException("Unknown option(s) in engine.$name: " . implode(", ", $unknown));
		}
		return $out;
	}

	/** @throws InvalidGeneratorOptionsException */
	private static function nullableMinInt(mixed $v, int $min, string $name) : ?int{
		if($v === null){
			return null;
		}
		if(!is_int($v) || $v < $min){
			throw new InvalidGeneratorOptionsException("$name must be null or an integer >= $min");
		}
		return $v;
	}

	/** Relative paths would depend on the working directory once stored in world options. */
	public function withResolvedPaths(string $baseDir) : self{
		$values = $this->values;
		foreach(["datapack", "mapping"] as $key){
			if(isset($values[$key]["path"]) && !self::isAbsolute($values[$key]["path"])){
				$values[$key]["path"] = rtrim($baseDir, "/\\") . DIRECTORY_SEPARATOR . $values[$key]["path"];
			}
		}
		return new self($values);
	}

	private static function isAbsolute(string $path) : bool{
		return str_starts_with($path, "/") || str_starts_with($path, "\\") || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
	}

	public function isEmpty() : bool{
		return count($this->values) === 0;
	}

	/** @return array<string, mixed> */
	public function toArray() : array{
		return $this->values;
	}

	public function toJson() : string{
		if(count($this->values) === 0){
			return "{}";
		}
		return json_encode(self::canonicalize($this->values), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	private static function canonicalize(mixed $v) : mixed{
		if(!is_array($v)){
			return $v;
		}
		foreach($v as $k => $item){
			$v[$k] = self::canonicalize($item);
		}
		if(!array_is_list($v)){
			ksort($v);
		}
		return $v;
	}
}
