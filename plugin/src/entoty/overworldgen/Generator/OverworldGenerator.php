<?php

declare(strict_types=1);

namespace entoty\overworldgen\Generator;

use OverworldGen\Context;
use entoty\overworldgen\Chunk\ChunkConverter;
use entoty\overworldgen\Chunk\FallbackTerrain;
use entoty\overworldgen\Config\GeneratorOptions;
use entoty\overworldgen\Exception\ChunkConversionException;
use entoty\overworldgen\Exception\NativeUnavailableException;
use entoty\overworldgen\Exception\OverworldGenException;
use entoty\overworldgen\Mapping\BiomeMapper;
use entoty\overworldgen\Mapping\BlockStateMapper;
use entoty\overworldgen\Metrics\GenerationStats;
use entoty\overworldgen\Native\NativeRuntime;
use pocketmine\world\ChunkManager;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\SubChunk;
use pocketmine\world\generator\Generator;
use pocketmine\world\generator\InvalidGeneratorOptionsException;
use function hrtime;
use function intdiv;
use function sprintf;

/** Initialized lazily in worker threads. */
final class OverworldGenerator extends Generator{

	private const MAX_LOGGED_FALLBACK_CHUNKS = 5;

	private readonly GeneratorOptions $options;

	private ?string $initError = null;
	private ?Context $context = null;
	private int $handle = 0;
	private ?ChunkConverter $converter = null;
	private int $fallbackCount = 0;
	private int $lastEngineUs = 0;
	private int $lastConvertUs = 0;

	public function __construct(int $seed, string $preset){
		parent::__construct($seed, $preset);
		try{
			$this->options = GeneratorOptions::parse($preset);
		}catch(InvalidGeneratorOptionsException $e){
			\GlobalLogger::get()->error("OverworldGen: invalid generator options (" . $e->getMessage() . "), using defaults");
			$this->options = GeneratorOptions::defaults();
		}
	}

	public function generateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
		$minY = $world->getMinY();
		$maxY = $world->getMaxY();
		$chunk = $world->getChunk($chunkX, $chunkZ);
		if($chunk === null){
			$chunk = new Chunk([], false);
			$world->setChunk($chunkX, $chunkZ, $chunk);
		}

		$last = null;
		$attempts = $this->options->retries + 1;
		$chunkStart = hrtime(true);
		for($attempt = 1; $attempt <= $attempts; $attempt++){
			try{
				$this->ensureInitialized();
				foreach($this->generateSubChunks($chunkX, $chunkZ, $minY, $maxY) as $index => $subChunk){
					$chunk->setSubChunk($index, $subChunk);
				}
				GenerationStats::instance()?->recordChunk(intdiv(hrtime(true) - $chunkStart, 1000), $this->lastEngineUs, $this->lastConvertUs, $attempt, false);
				return;
			}catch(\Throwable $e){
				GenerationStats::instance()?->recordFailedAttempt();
				$last = $e;
				//Retrying cannot help if the engine is unavailable
				if($e instanceof NativeUnavailableException){
					break;
				}
				\GlobalLogger::get()->warning(sprintf(
					"OverworldGen: chunk %d,%d failed (attempt %d/%d): %s",
					$chunkX, $chunkZ, $attempt, $attempts, $e->getMessage()
				));
				//Conversion errors are deterministic; regenerating would only discard the engine's chunk store
				if($e instanceof ChunkConversionException){
					break;
				}
				$this->resetStoreQuietly();
			}
		}

		if($this->options->onError === GeneratorOptions::ON_ERROR_THROW){
			throw new OverworldGenException("Chunk $chunkX,$chunkZ could not be generated: " . ($last?->getMessage() ?? "unknown error"), 0, $last);
		}

		GenerationStats::instance()?->recordChunk(0, 0, 0, $attempts, true);
		$this->fallbackCount++;
		if($this->fallbackCount <= self::MAX_LOGGED_FALLBACK_CHUNKS){
			\GlobalLogger::get()->error("OverworldGen: using {$this->options->fallbackTerrain} fallback terrain for chunk $chunkX,$chunkZ");
		}elseif($this->fallbackCount === self::MAX_LOGGED_FALLBACK_CHUNKS + 1){
			\GlobalLogger::get()->error("OverworldGen: further fallback chunks will not be logged individually");
		}
		FallbackTerrain::apply($chunk, $this->options->fallbackTerrain, $this->options->fallbackBiome, $minY, $maxY);
	}

	public function populateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
	}

	/** @return array<int, SubChunk> */
	private function generateSubChunks(int $chunkX, int $chunkZ, int $minY, int $maxY) : array{
		$context = $this->context ?? throw new NativeUnavailableException("Engine is not initialized");
		$converter = $this->converter ?? throw new NativeUnavailableException("Chunk converter is not initialized");

		$engineStart = hrtime(true);
		$blob = $context->generate($this->handle, $chunkX, $chunkZ, $this->options->stage);
		$engineEnd = hrtime(true);
		$decoded = Context::decodeChunk($blob);
		$result = $converter->convert($decoded, $chunkX, $chunkZ, $minY, $maxY);
		$this->lastEngineUs = intdiv($engineEnd - $engineStart, 1000);
		$this->lastConvertUs = intdiv(hrtime(true) - $engineEnd, 1000);
		return $result;
	}

	/** @throws NativeUnavailableException */
	private function ensureInitialized() : void{
		if($this->converter !== null){
			return;
		}
		if($this->initError !== null){
			throw new NativeUnavailableException($this->initError);
		}
		$initStart = hrtime(true);
		try{
			$context = NativeRuntime::context($this->options->engine);
			$handle = $context->openGenerator($this->seed, $this->options->dimension, $this->options->preset);

			$logger = $this->options->logUnmapped ? \GlobalLogger::get() : null;
			$blocks = new BlockStateMapper($context->palette(), $this->options->blockReplacements, $this->options->fallbackBlock, $logger);
			$biomes = new BiomeMapper($this->options->biomeOverrides, $this->options->fallbackBiome, $logger);
			$hash = $this->options->verifyPaletteHash ? $context->paletteHash() : null;

			$this->context = $context;
			$this->handle = $handle;
			$this->converter = new ChunkConverter($blocks, $biomes, $hash);
			GenerationStats::instance()?->recordInit(intdiv(hrtime(true) - $initStart, 1000));
		}catch(\Throwable $e){
			$this->initError = "OverworldGen engine could not be initialized: " . $e->getMessage();
			\GlobalLogger::get()->error($this->initError);
			throw new NativeUnavailableException($this->initError, 0, $e);
		}
	}

	private function resetStoreQuietly() : void{
		try{
			$this->context?->resetStore($this->handle);
		}catch(\Throwable){ //best effort: store may already be gone
		}
	}
}
