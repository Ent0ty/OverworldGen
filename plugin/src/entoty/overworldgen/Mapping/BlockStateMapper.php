<?php

declare(strict_types=1);

namespace entoty\overworldgen\Mapping;

use entoty\overworldgen\Exception\ChunkConversionException;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\block\BlockStateSerializeException;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\Tag;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function array_diff;
use function array_keys;
use function arsort;
use function count;
use function explode;
use function implode;
use function is_bool;
use function json_encode;
use function ksort;
use function strlen;
use function substr;

/** Textual index tolerates property drift between versions. */
final class BlockStateMapper{

	private const MAX_ERROR_MESSAGE_LENGTH = 160;
	private const TRUNCATED_MESSAGE_LENGTH = 157;
	private const ELLIPSIS = "...";

	/** @var array<string, array<string, int>>|null name => (sorted "key=value,..." => state ID) */
	private static ?array $index = null;

	/** @var array<int, int> engine state ID => PocketMine state ID */
	private array $cache = [];

	/** @var array<string, true> */
	private array $loggedFailures = [];

	private readonly int $fallbackStateId;

	/**
	 * @param list<array{name: string, states?: array<string, bool|int|string>}> $palette
	 * @param array<string, string> $replacements Bedrock block name => Bedrock block name
	 */
	public function __construct(
		private readonly array $palette,
		private readonly array $replacements,
		string $fallbackBlock,
		private readonly ?\Logger $logger = null,
		private readonly int $maxLoggedFailures = 25,
	){
		try{
			$this->fallbackStateId = $this->lookup($fallbackBlock, []);
		}catch(\Throwable $e){
			$logger?->warning("Fallback block \"$fallbackBlock\" cannot be resolved (" . $e->getMessage() . "), using minecraft:stone");
			$this->fallbackStateId = VanillaBlocks::STONE()->getStateId();
		}
	}

	/** Frees the shared index, e.g. after a one-off check on the main thread. */
	public static function releaseIndex() : void{
		self::$index = null;
	}

	/** @throws ChunkConversionException if the ID is not part of the palette */
	public function map(int $engineStateId) : int{
		return $this->cache[$engineStateId] ??= $this->resolveEntry($engineStateId);
	}

	/** Checks the whole palette without logging. */
	public function inspectAll() : MappingInspection{
		$failures = [];
		$mapped = 0;
		$replaced = 0;
		foreach($this->palette as $entry){
			$name = $entry["name"];
			try{
				$this->translate($name, $entry["states"] ?? []);
				$mapped++;
				if(isset($this->replacements[$name])){
					$replaced++;
				}
			}catch(\Throwable $e){
				$key = $name . ": " . $this->shortMessage($e);
				$failures[$key] = ($failures[$key] ?? 0) + 1;
			}
		}
		arsort($failures);
		return new MappingInspection(count($this->palette), $mapped, $replaced, $failures);
	}

	private function resolveEntry(int $engineStateId) : int{
		$entry = $this->palette[$engineStateId]
			?? throw new ChunkConversionException("Block state ID $engineStateId is outside the engine palette (size " . count($this->palette) . ")");
		return $this->resolve($entry["name"], $entry["states"] ?? []);
	}

	/** @param array<string, mixed> $states */
	private function resolve(string $name, array $states) : int{
		try{
			return $this->translate($name, $states);
		}catch(\Throwable $e){
			if($this->logger !== null && count($this->loggedFailures) < $this->maxLoggedFailures){
				$message = $this->shortMessage($e);
				$key = "$name: $message";
				if(!isset($this->loggedFailures[$key])){
					$this->loggedFailures[$key] = true;
					$this->logger->warning("Cannot map Bedrock block $name " . json_encode($states) . " to PocketMine ($message), using fallback block");
				}
			}
			return $this->fallbackStateId;
		}
	}

	/**
	 * @param array<string, mixed> $states
	 * @throws ChunkConversionException
	 */
	private function translate(string $name, array $states) : int{
		if(isset($this->replacements[$name])){
			return $this->lookup($this->replacements[$name], []);
		}
		return $this->lookup($name, $states);
	}

	/**
	 * @param array<string, mixed> $states
	 * @throws ChunkConversionException
	 */
	private function lookup(string $name, array $states) : int{
		$candidates = self::index()[$name]
			?? throw new ChunkConversionException("PocketMine has no block named \"$name\"");

		$wanted = [];
		foreach($states as $key => $value){
			$wanted[(string) $key] = self::stateToString($value);
		}
		ksort($wanted);

		$exact = $candidates[self::joinProperties($wanted)] ?? null;
		if($exact !== null){
			return $exact;
		}

		//PocketMine registers defaults first; the first superset match is the default choice
		$wantedPairs = [];
		foreach($wanted as $k => $v){
			$wantedPairs[] = "$k=$v";
		}
		$best = null;
		$bestScore = -1;
		foreach($candidates as $properties => $id){
			$havePairs = $properties === '' ? [] : explode(',', $properties);
			if(array_diff($wantedPairs, $havePairs) === []){
				return $id;
			}
			if(array_diff($havePairs, $wantedPairs) === [] && count($havePairs) > $bestScore){
				$best = $id;
				$bestScore = count($havePairs);
			}
		}
		if($best !== null){
			return $best;
		}

		//PocketMine exposes some Bedrock properties only with a fixed dummy value
		//(e.g. pumpkin's minecraft:cardinal_direction=south, which has no visible effect).
		//Any value of such a property may be dropped when the remaining properties match.
		foreach($candidates as $properties => $id){
			$havePairs = $properties === '' ? [] : explode(',', $properties);
			$have = [];
			foreach($havePairs as $pair){
				[$key, $value] = explode('=', $pair, 2);
				$have[$key] = $value;
			}
			$matches = true;
			foreach($wanted as $key => $value){
				if(isset($have[$key]) && $have[$key] !== $value){
					//Only acceptable if this is the block's sole property, i.e. a dummy with no effect
					if(count($have) !== 1){
						$matches = false;
						break;
					}
				}
			}
			if($matches && array_diff(array_keys($have), array_keys($wanted)) === []){
				return $id;
			}
		}
		throw new ChunkConversionException("no PocketMine state of \"$name\" matches " . json_encode($states));
	}

	/** @return array<string, array<string, int>> */
	private static function index() : array{
		return self::$index ??= self::buildIndex();
	}

	/** Lowest state ID wins for duplicate Bedrock states. @return array<string, array<string, int>> */
	private static function buildIndex() : array{
		$serializer = GlobalBlockStateHandlers::getSerializer();
		$index = [];
		foreach(RuntimeBlockStateRegistry::getInstance()->getAllKnownStates() as $block){
			try{
				//serializeBlock() is uncached; serialize() caches every state
				$data = $serializer->serializeBlock($block);
			}catch(BlockStateSerializeException){
				continue;
			}
			$properties = [];
			foreach($data->getStates() as $key => $tag){
				$properties[(string) $key] = self::tagValue($tag);
			}
			ksort($properties);
			$index[$data->getName()][self::joinProperties($properties)] ??= $block->getStateId();
		}
		return $index;
	}

	private static function tagValue(Tag $tag) : string{
		return $tag instanceof StringTag ? $tag->getValue() : (string) $tag->getValue();
	}

	/** Matches PocketMine tag formatting (bools become "1"/"0"). */
	private static function stateToString(mixed $value) : string{
		if(is_bool($value)){
			return $value ? "1" : "0";
		}
		return (string) $value;
	}

	/** @param array<string, string> $sorted */
	private static function joinProperties(array $sorted) : string{
		$parts = [];
		foreach($sorted as $k => $v){
			$parts[] = "$k=$v";
		}
		return implode(',', $parts);
	}

	private function shortMessage(\Throwable $e) : string{
		$m = $e->getMessage();
		return strlen($m) > self::MAX_ERROR_MESSAGE_LENGTH ? substr($m, 0, self::TRUNCATED_MESSAGE_LENGTH) . self::ELLIPSIS : $m;
	}
}
