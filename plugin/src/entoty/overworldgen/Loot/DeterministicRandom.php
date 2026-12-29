<?php

declare(strict_types=1);

namespace entoty\overworldgen\Loot;

use function count;
use function floor;

/** Small deterministic 32-bit PRNG for loot rolls and slot shuffling. */
final class DeterministicRandom{

	private const STATE_MASK = 0xFFFFFFFF;
	private const NON_ZERO_SEED = 0x9E3779B9;
	private const PRNG_MULTIPLIER = 1103515245;
	private const PRNG_INCREMENT = 12345;
	private const SEED_MIX_ROUNDS = 4;
	private const FLOAT_DIVISOR = 4294967296.0;

	private int $state;

	public function __construct(int $seed){
		$this->state = $seed & self::STATE_MASK;
		if($this->state === 0){
			$this->state = self::NON_ZERO_SEED;
		}
		//mix the seed a little so nearby chest coordinates do not produce similar rolls
		for($i = 0; $i < self::SEED_MIX_ROUNDS; $i++){
			$this->next();
		}
	}

	private function next() : int{
		//1103515245 * 2^32 is below PHP_INT_MAX on 64-bit builds
		$this->state = (self::PRNG_MULTIPLIER * $this->state + self::PRNG_INCREMENT) & self::STATE_MASK;
		return $this->state;
	}

	public function nextFloat() : float{
		return $this->next() / self::FLOAT_DIVISOR;
	}

	public function nextInt(int $bound) : int{
		if($bound <= 1){
			return 0;
		}
		return (int) floor($this->nextFloat() * $bound);
	}

	public function nextRange(int $min, int $max) : int{
		if($max <= $min){
			return $min;
		}
		return $min + $this->nextInt($max - $min + 1);
	}

	/** @param list<mixed> $values */
	public function shuffle(array &$values) : void{
		for($i = count($values) - 1; $i > 0; $i--){
			$j = $this->nextInt($i + 1);
			$tmp = $values[$i];
			$values[$i] = $values[$j];
			$values[$j] = $tmp;
		}
	}
}
