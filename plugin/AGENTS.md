# PHP rules (`plugin/`)

The Coding Guidelines in [../AGENTS.md](../AGENTS.md) apply in full. This file adds syntax and
project conventions.

## PHP version: 8.4 only
- Target PocketMine-MP 5 (API 5.0.0) running on PHP 8.4. No other PHP version is supported.
- Do not write compatibility code for other versions (`PHP_VERSION_ID` checks, polyfills, fallbacks).
- PHP 8.4 features may be used where they make code simpler: property hooks, asymmetric
  visibility (`private(set)`), `new Foo()->bar()`, `array_find()`, `array_any()`, `array_all()`,
  `#[\Deprecated]`.
- Do not use anything deprecated in 8.4, e.g. implicitly nullable parameters (write `?int $x = null`).
- Do not rewrite existing code only to use newer features.
- The version is enforced in `plugin.yml` (`extensions.Core`) and in `extension/overworldgen.c`.
  Change both together.

## File structure
- `<?php`, blank line, `declare(strict_types=1);`, blank line, `namespace`.
- One class per file, the path matches the namespace below `src/entoty/overworldgen/`.
- No closing `?>`.
- Import functions and constants individually (`use function count;`, `use const JSON_THROW_ON_ERROR;`).
- Global classes with a leading backslash (`\RuntimeException`, `\GlobalLogger`).

## Formatting (PocketMine style)
- Indent with tabs (exception: `build.php` uses spaces and stays that way).
- Opening brace on the same line, without a space before it.
- No space between `if`, `for`, `foreach`, `while`, `switch`, `catch` and `(`.
- Space before and after the colon of a return type.
- `}else{`, `}elseif(...){` and `}catch(...){` stay on one line.

```php
final class BiomeCache{

	/** @var array<int, int> */
	private array $biomes = [];

	public function findBiome(int $biomeId) : ?int{
		if($biomeId < 0){
			return null;
		}
		return $this->biomes[$biomeId] ?? null;
	}
}
```

## Naming
- Classes `PascalCase`, methods and variables `camelCase`, constants `UPPER_SNAKE_CASE`.

## Types
- Always type parameters, properties and return values. Type class constants in new code.
- Classes are `final` by default, immutable properties `readonly`.
- Describe array shapes in PHPDoc (`array<string, int>`, `list<int>`) where the type cannot.
- Strict comparisons (`===`, `!==`).

## Comments
- English only, following section 8 of the guidelines. Line comments without a space: `//Reason`.
- PHPDoc only if it says more than the signature.

## Error handling
- Own runtime failures extend `OverworldGenException`.
- Invalid generator options throw `InvalidGeneratorOptionsException`.
- Log through the plugin logger, in generator workers through `\GlobalLogger::get()`.
- `catch(\Throwable)` only at boundaries (worker, self-test, justified best effort).

## Runtime
- The generator runs in worker threads: no access to the plugin, server or `config.yml`.
  Everything needed comes from the generator options or process-wide state.
- `EngineConfig::toJson()` must stay canonical because the text identifies the engine.

## Checks
From the project root, with the official Axolotl-PM PHP binaries (`axolotl-pm/PHP-Binaries`, PHP 8.4) — never a distro/system PHP:

```sh
find plugin/src plugin/stubs plugin/tests -name '*.php' -print0 | xargs -0 -n1 php -l
php -d phar.readonly=0 plugin/build.php
```

Style and static analysis run through Composer from `plugin/` (`composer install` first;
PocketMine-MP 5.x is a require-dev dependency only so PHPStan can resolve `pocketmine\\` classes —
the phar still ships only `src/` + `resources/` via `build.php`):

```sh
composer --working-dir=plugin cs        #PHP-CS-Fixer dry-run (PocketMine style, see .php-cs-fixer.dist.php)
composer --working-dir=plugin cs-fix    #apply formatting fixes
composer --working-dir=plugin phpstan   #PHPStan level 5 + strict rules (phpstan.neon, baseline: phpstan-baseline.neon)
```

`build.php` is excluded from PHP-CS-Fixer on purpose (spaces by rule). Existing PHPStan findings
are frozen in `phpstan-baseline.neon`; regenerate with `vendor/bin/phpstan analyse --generate-baseline`
only when fixing the underlying error. Do not add new baseline entries for new errors — fix them.

`build.php` writes `OverworldGen.phar` (ignored by Git). There are no plugin tests yet.
Introduce a test framework only after consultation.
