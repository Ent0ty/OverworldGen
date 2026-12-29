<?php

declare(strict_types=1);

namespace entoty\overworldgen\Metrics;

use function getenv;

/**
 * Bridge for generator workers. The shared counters are published to the
 * workers through process-wide state (the stats file path), because static
 * properties are thread-local in PocketMine.
 */
final class GenerationStats{

	private static ?self $instance = null;
	private ?ThreadSafeStats $shared = null;

	public function __construct(?ThreadSafeStats $shared = null){
		$this->shared = $shared;
	}

	public static function attach(ThreadSafeStats $shared) : void{
		self::$instance = new self($shared);
	}

	public static function instance() : ?self{
		return self::$instance ?? self::fromEnvironment();
	}

	private static function fromEnvironment() : ?self{
		$path = getenv("OVERWORLDGEN_STATS");
		if($path === false || $path === ""){
			return null;
		}
		$stats = new ThreadSafeStats($path);
		self::$instance = new self($stats);
		return self::$instance;
	}

	public function recordChunk(int $totalUs, int $engineUs, int $convertUs, int $attempts, bool $fallback) : void{
		if($fallback){
			$this->add(ThreadSafeStats::FALLBACK);
			return;
		}
		$this->add(ThreadSafeStats::GENERATED);
		$this->add(ThreadSafeStats::CHUNK_TIME_US, $totalUs);
		$this->add(ThreadSafeStats::ENGINE_TIME_US, $engineUs);
		$this->add(ThreadSafeStats::CONVERT_TIME_US, $convertUs);
		if($attempts > 1){
			$this->add(ThreadSafeStats::RETRIES, $attempts - 1);
		}
	}

	public function recordFailedAttempt() : void{
		$this->add(ThreadSafeStats::FAILED_ATTEMPT);
	}

	public function recordInit(int $durationUs) : void{
		$this->add(ThreadSafeStats::INIT_TIME_US, $durationUs);
		$this->add(ThreadSafeStats::INIT_COUNT);
	}

	public function add(int $key, int $amount = 1) : void{
		$this->shared?->add($key, $amount);
	}

	public function shared() : ?ThreadSafeStats{
		return $this->shared;
	}
}
