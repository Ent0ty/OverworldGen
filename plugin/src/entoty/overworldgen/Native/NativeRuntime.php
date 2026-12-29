<?php

declare(strict_types=1);

namespace entoty\overworldgen\Native;

use OverworldGen\Context;
use entoty\overworldgen\Config\EngineConfig;
use entoty\overworldgen\Exception\NativeUnavailableException;
use function class_exists;
use function phpversion;
use function sprintf;

/** Statics are thread-local; the extension shares the actual engine process-wide. */
final class NativeRuntime{

	/** @var array<string, Context> */
	private static array $contexts = [];
	private static bool $verified = false;

	private function __construct(){}

	public static function isLoaded() : bool{
		return class_exists(Context::class, false);
	}

	/** @throws NativeUnavailableException */
	public static function assertAvailable() : void{
		if(self::$verified){
			return;
		}
		if(!self::isLoaded()){
			throw new NativeUnavailableException(
				"The PHP extension \"overworldgen\" is not loaded. Build it (see README) and add \"extension=overworldgen\" to the php.ini used by PocketMine-MP."
			);
		}
		if(Context::abiVersion() !== Context::ABI_VERSION){
			throw new NativeUnavailableException(sprintf(
				"overworldgen ABI mismatch: extension was built for ABI %d but the native library reports %d. Rebuild both from the same source tree.",
				Context::ABI_VERSION,
				Context::abiVersion()
			));
		}
		self::$verified = true;
	}

	public static function describe() : string{
		if(!self::isLoaded()){
			return "not loaded";
		}
		return "extension " . (phpversion("overworldgen") ?: "?") . ", native library " . Context::version() . ", ABI " . Context::abiVersion();
	}

	/**
	 * @throws NativeUnavailableException
	 * @throws \OverworldGen\Exception if the engine cannot be built (e.g. invalid datapack)
	 */
	public static function context(EngineConfig $engine) : Context{
		self::assertAvailable();
		$resolved = EngineLocator::resolve($engine, \GlobalLogger::get());
		$key = $resolved->toJson();
		return self::$contexts[$key] ??= new Context($key);
	}
}
