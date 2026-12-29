<?php

declare(strict_types=1);

namespace entoty\overworldgen\Loot;

use function array_key_exists;
use function class_exists;
use function explode;
use function file_get_contents;
use function is_array;
use function is_file;
use function json_decode;
use function ltrim;
use function rtrim;
use function str_contains;
use function str_replace;
use function strtolower;
use function trim;
use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/** Loads loot table JSON from installed datapack directories or zips with override order. */
final class LootTableRepository{

	private const JSON_DEPTH = 512;

	/** @var array<string, array<string, mixed>|null> */
	private array $cache = [];
	/** @var array<string, \ZipArchive|false> */
	private array $zips = [];
	/** @var array<string, true> */
	private array $warned = [];

	/**
	 * @param list<array{type: string, path: string}> $roots highest priority first
	 */
	public function __construct(
		private readonly array $roots,
		private readonly \Logger $logger,
	){}

	/** @return array<string, mixed>|null */
	public function table(string $id) : ?array{
		$key = self::normalizeId($id);
		if(array_key_exists($key, $this->cache)){
			return $this->cache[$key];
		}
		$data = $this->load($key);
		if($data === null){
			$this->warn("table:" . $key, "Loot table \"$id\" was not found in the configured datapack(s); container stays empty");
		}
		return $this->cache[$key] = $data;
	}

	public static function normalizeId(string $id) : string{
		$id = strtolower(trim($id));
		if(!str_contains($id, ":")){
			$id = "minecraft:" . $id;
		}
		return $id;
	}

	/** @return array<string, mixed>|null */
	private function load(string $id) : ?array{
		[$namespace, $path] = explode(":", $id, 2);
		$path = ltrim($path, "/");
		$namespaced = ["datapack/$namespace/loot_table/$path.json", "data/$namespace/loot_table/$path.json", "$namespace/loot_table/$path.json"];
		$relativeCandidates = ["loot_table/$path.json"];
		foreach($namespaced as $candidate){
			$relativeCandidates[] = $candidate;
		}

		foreach($this->roots as $root){
			$type = $root["type"] ?? "directory";
			$base = rtrim($root["path"], "/\\");
			if($type === "directory"){
				foreach($relativeCandidates as $relative){
					$file = $base . DIRECTORY_SEPARATOR . str_replace("/", DIRECTORY_SEPARATOR, $relative);
					if(is_file($file)){
						$raw = file_get_contents($file);
						if($raw === false){
							continue;
						}
						return $this->decode($raw, $file);
					}
				}
			}elseif($type === "zip"){
				$zip = $this->zip($base);
				if($zip === null){
					continue;
				}
				foreach($relativeCandidates as $relative){
					$raw = $zip->getFromName($relative);
					if($raw !== false){
						return $this->decode($raw, $base . "!" . $relative);
					}
				}
			}
		}
		return null;
	}

	/** @return array<string, mixed>|null */
	private function decode(string $raw, string $source) : ?array{
		try{
			$data = json_decode($raw, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
		}catch(\JsonException $e){
			$this->warn("json:" . $source, "Invalid loot table JSON in \"$source\": " . $e->getMessage());
			return null;
		}
		if(!is_array($data)){
			return null;
		}
		return $data;
	}

	private function zip(string $path) : ?\ZipArchive{
		if(array_key_exists($path, $this->zips)){
			$zip = $this->zips[$path];
			return $zip === false ? null : $zip;
		}
		if(!class_exists(\ZipArchive::class)){
			$this->zips[$path] = false;
			return null;
		}
		$zip = new \ZipArchive();
		if($zip->open($path) !== true){
			$this->warn("zip:" . $path, "Cannot open datapack archive \"$path\" for loot tables");
			$this->zips[$path] = false;
			return null;
		}
		return $this->zips[$path] = $zip;
	}

	public function warn(string $key, string $message) : void{
		if(isset($this->warned[$key])){
			return;
		}
		$this->warned[$key] = true;
		$this->logger->warning("OverworldGen loot: " . $message);
	}
}
