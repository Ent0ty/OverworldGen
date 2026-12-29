<?php

declare(strict_types=1);

namespace entoty\overworldgen;

use function extension_loaded;
use function implode;
use function ltrim;
use function phpversion;
use function sprintf;
use function str_starts_with;
use function version_compare;

/** Checks on startup that every PHP extension required by this plugin is loaded. */
final class ExtensionChecker{

	private const REQUIRED_EXTENSIONS = [
		"Core" => ">=8.4",
		"overworldgen" => ">=0.1.0",
		"json" => "*",
		"zip" => "*",
	];

	/** @var list<string> */
	private array $missing = [];

	/**
	 * @param array<string, string> $requiredExtensions extension name => version constraint ("*" = any version)
	 */
	public function __construct(array $requiredExtensions = self::REQUIRED_EXTENSIONS){
		foreach($requiredExtensions as $name => $constraint){
			if(!extension_loaded($name)){
				$this->missing[] = $name;
				continue;
			}
			$requiredVersion = ltrim($constraint, ">=<");
			$loadedVersion = phpversion($name) ?: "";
			if($constraint !== "*" && !version_compare($loadedVersion, $requiredVersion, ">=")){
				$this->missing[] = sprintf("%s (need %s, got %s)", $name, $constraint, $loadedVersion !== "" ? $loadedVersion : "?");
			}
		}
	}

	public function hasMissingExtensions() : bool{
		return $this->missing !== [];
	}

	/** @return list<string> */
	public function missingExtensions() : array{
		return $this->missing;
	}

	public function errorMessage() : string{
		$names = implode(", ", $this->missing);
		$hint = "";
		foreach($this->missing as $missing){
			if(str_starts_with($missing, "overworldgen")){
				$hint = ' OverworldGen Extensions are missing. Please install.';
				break;
			}
		}
		return sprintf(
			"The following required PHP extension(s) are not loaded: %s. OverworldGen cannot start without them.%s",
			$names,
			$hint
		);
	}
}
