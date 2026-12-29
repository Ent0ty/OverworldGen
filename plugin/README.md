# OverworldGen plugin (PocketMine-MP, API 5)

This is the PocketMine side of OverworldGen. It asks the native Rust engine
for chunks and converts them into PocketMine chunks.

## What you need

- Newest Axolotl-PM Version on PHP 8.4, built with the **official Axolotl-PM PHP binaries** ([axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries)) 
- The `overworldgen` PHP extension. If it is missing, the plugin downloads the matching build (Linux x86_64, PHP 8.4 ZTS) from the GitHub releases of Ent0ty/OverworldGen, verifies its SHA-256 checksum when the release ships one, installs `overworldgen.so` and `liboverworldgen_ffi.so` into the PHP extension directory and enables it in `php.ini`. Set `auto-install-extension: false` in `config.yml` to turn this off, or `extension-release` to pin a specific release tag instead of `latest`. You can also install it manually (see [`../extension/README.md`](../extension/README.md))

If a required extension is missing, the server prints an error naming it
when the plugin loads and OverworldGen stays disabled. This is enforced
twice: by `ExtensionChecker` in `Main::onLoad()` and by native runtime checks.

**Restart required after auto-install:** PHP loads extensions only when the
process starts, so a freshly downloaded extension cannot be activated in the
running server. After a successful download the plugin disables itself for
this start and logs that you must restart the server once; from the next
start on, the extension is loaded normally. If the download fails (no
matching release asset for your platform, no network, missing write
permissions), the log contains manual installation instructions instead.

## Installation

1. Build the phar with the official Axolotl-PM PHP binaries (see above): `php -dphar.readonly=0 build.php`
2. Copy `OverworldGen.phar` into your `plugins/` folder and start the server.
3. Optionally adjust `plugin_data/OverworldGen/config.yml`.

You can also load the source folder directly with the DevTools plugin if
you prefer not to build a phar.

## Things worth knowing

- **Features happen in `generateChunk`.** Stage 3 already places trees,
  ores and so on. `populateChunk` is empty on purpose.
- **When generation fails.** A chunk gets `retries` extra attempts. After
  that, `on_error` decides between emergency terrain (`flat`/`void`) and
  throwing an exception.
- **Two separate mappings.** The engine maps Java to Bedrock block states,
  the plugin maps Bedrock to PocketMine. Blocks that cannot be mapped are
  replaced with `fallback_block` and logged once. `block_replacements`
  lets you redirect individual blocks.
- **Restart after swapping the Rust library.** The palette hash is checked
  for every chunk, so a mismatched library will not silently produce
  garbage.

## Layout

```
plugin.yml
resources/config.yml
src/entoty/overworldgen/
  Main.php                      registration and self-test
  ExtensionChecker.php          required-extension check at startup
  Config/                       EngineConfig, GeneratorOptions
  Generator/OverworldGenerator.php
  Chunk/                        ChunkConverter, FallbackTerrain
  Mapping/                      BlockStateMapper, BiomeMapper, MappingInspection
  Native/                       EngineLocator, NativeRuntime, VanillaDatapack, ExtensionInstaller
  Loot/                         LootManager, LootTableRepository, LootTableEvaluator, ItemResolver, LootContext, LootItem, DeterministicRandom
  Metrics/                      BStatsMetrics, GenerationStats, ThreadSafeStats
  Exception/                    OverworldGenException, ChunkConversionException, NativeUnavailableException
stubs/overworldgen.php          IDE stub, not loaded at runtime
stubs/ThreadSafe.stub.php     PHPStan stub for pmmp\\thread\\ThreadSafe
build.php                       builds the phar
```
