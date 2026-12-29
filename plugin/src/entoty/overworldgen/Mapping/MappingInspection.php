<?php

declare(strict_types=1);

namespace entoty\overworldgen\Mapping;

use function sprintf;

final class MappingInspection{

	/** @param array<string, int> $failures description => affected state count, most frequent first */
	public function __construct(
		public readonly int $total,
		public readonly int $mapped,
		public readonly int $replaced,
		public readonly array $failures,
	){}

	public function failed() : int{
		return $this->total - $this->mapped;
	}

	public function summary() : string{
		return sprintf("%d/%d block states mapped (%d replaced), %d failed", $this->mapped, $this->total, $this->replaced, $this->failed());
	}
}
