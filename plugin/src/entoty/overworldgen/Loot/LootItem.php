<?php

declare(strict_types=1);

namespace entoty\overworldgen\Loot;

use pocketmine\item\Item;

/** Intermediate item produced by table evaluation before modifiers are applied. */
final class LootItem{

	public bool $discard = false;
	public int $count = 1;
	public ?string $mapId = null;

	public function __construct(
		public ?Item $item,
		public readonly string $id,
	){}
}
