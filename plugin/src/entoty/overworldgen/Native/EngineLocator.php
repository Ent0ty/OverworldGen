<?php

declare(strict_types=1);

namespace entoty\overworldgen\Native;

use Symfony\Component\Filesystem\Path;
use entoty\overworldgen\Config\EngineConfig;
use entoty\overworldgen\Exception\OverworldGenException;
use function file_exists;
use function getcwd;
use function getenv;
use function is_array;
use function json_decode;
use function json_encode;
use function putenv;
use function str_ends_with;
use function strtolower;
use const JSON_THROW_ON_ERROR;

/** Resolves the datapack in any thread from process-wide state. */
final class EngineLocator{

	private const ENV_DATAPACK = "OVERWORLDGEN_DATAPACK";
	private const JSON_DEPTH = 4;

	private function __construct(){}

	/** Makes a datapack visible to generator workers; call on the main thread before worlds load. */
	public static function publishDatapack(string $path, bool $layeredOverVanilla, ?string $base = null) : void{
		$source = [
			"type" => str_ends_with(strtolower($path), ".zip") ? "zip" : "directory",
			"path" => $path,
			"layered_over_builtin" => $layeredOverVanilla,
		];
		if($base !== null){
			$source["base"] = $base;
		}
		if(!putenv(self::ENV_DATAPACK . "=" . json_encode($source, JSON_THROW_ON_ERROR))){
			throw new OverworldGenException("Cannot publish the datapack setting to generator workers");
		}
	}

	public static function resolve(EngineConfig $engine, \Logger $logger) : EngineConfig{
		$values = $engine->toArray();
		$datapack = self::resolveDatapack($values["datapack"] ?? null, $logger);
		if($datapack === null){
			unset($values["datapack"]);
		}else{
			$values["datapack"] = $datapack;
		}
		return EngineConfig::fromArray($values);
	}

	/**
	 * @param array<string, mixed>|null $configured
	 * @return array<string, mixed>|null null selects the engine's built-in datapack
	 */
	private static function resolveDatapack(?array $configured, \Logger $logger) : ?array{
		if($configured === null){
			return self::publishedDatapack();
		}
		if(!isset($configured["path"])){
			return $configured;
		}

		//Relative paths resolve against the server's working directory
		$cwd = getcwd();
		$path = $cwd === false ? $configured["path"] : Path::makeAbsolute($configured["path"], $cwd);
		if(!file_exists($path)){
			$logger->warning("OverworldGen: datapack \"$path\" does not exist, using the datapack provided by the plugin instead");
			return self::publishedDatapack();
		}
		$configured["path"] = $path;
		return $configured;
	}

	/** @return array<string, mixed>|null */
	private static function publishedDatapack() : ?array{
		$json = getenv(self::ENV_DATAPACK);
		if($json === false){
			return null;
		}
		$source = json_decode($json, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
		return is_array($source) ? $source : null;
	}
}
