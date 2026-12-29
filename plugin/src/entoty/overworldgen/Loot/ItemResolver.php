<?php

declare(strict_types=1);

namespace entoty\overworldgen\Loot;

use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use function class_exists;
use function method_exists;
use function strtolower;
use function trim;

/** Resolves Java item IDs to PocketMine items, skipping IDs unknown to this server version. */
final class ItemResolver{

	public function __construct(private readonly ?LootTableRepository $repository = null){}

	public function resolve(string $id) : ?Item{
		$key = strtolower(trim($id));
		if($key === "" || $key === "minecraft:air" || $key === "air"){
			return null;
		}
		if(!class_exists(StringToItemParser::class)){
			return null;
		}
		try{
			$item = StringToItemParser::getInstance()->parse($key);
		}catch(\Throwable){
			//Unknown or unsupported IDs must not abort the whole loot table.
			$item = null;
		}
		if($item === null){
			$this->repository?->warn("item:" . $key, "Item \"$id\" is not available in this PocketMine version; skipping it");
			return null;
		}
		if(method_exists($item, "isNull") && $item->isNull()){
			return null;
		}
		return $item;
	}
}
