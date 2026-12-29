# php-overworldgen

The PHP extension (C, PHP 8.4 ZTS, Linux x86_64) that connects PHP to the
Rust `overworldgen` engine through the stable C ABI in
`include/overworldgen.h`.

The extension does not ship a datapack. If you use it on its own you need
to point the engine config (`datapack`) at a vanilla datapack. The
PocketMine plugin in `../plugin/` already bundles one.

## Building

Compile the extension with **standard PHP 8.4 ZTS binaries** (with `phpize`/headers, PHP API 20240924) — never a distro/system PHP. Run smoke tests and build the phar with the **official Axolotl-PM PHP binaries** ([axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries), PHP 8.4 ZTS for PM5). CI compiles via `shivammathur/setup-php` (`phpts: zts`) and uses `axolotl-pm/setup-php-action` for the runtime/phar jobs.

```sh
# 1. Build the Rust library
cargo build --release -p overworldgen-ffi        # -> target/release/liboverworldgen_ffi.so

# 2. Build the extension (the configure path points at a folder containing
#    target/release/ or a lib/ install of the Rust library)
phpize
./configure --with-overworldgen=/path/to/workspace
make -j"$(nproc)"
sudo make install                                 # then add extension=overworldgen to php.ini

# Tests without a Rust build, against the C ABI mock:
tests/mock/build.sh
./configure --with-overworldgen=$PWD/tests/mock && make && make test
```

The rpath of the Rust library is baked in. If your library has a different
name, adjust `overworldgen_ffi` in `config.m4`.

## API

```php
namespace OverworldGen;

final class Context {
    const STAGE_BIOMES = 1, STAGE_TERRAIN = 2, STAGE_FEATURES = 3;
    const FLAG_NATIVE_BIOMES = 1;                 // biomes as 4x4x4 blocks instead of expanded to 16x16x16
    const BLOB_FLAG_WATER_LAYER = 1, BLOB_FLAG_BIOMES_EXPANDED = 2, ABI_VERSION = 1;

    public function __construct(array|string|null $config = null);   // EngineConfig (JSON or array)

    // Generators and seeds. Handles are ints and only valid inside this Context.
    public function openGenerator(int $seed, string $dimension = "overworld",
                                  array|string|null $preset = null): int;  // same spec => same handle
    public function closeGenerator(int $generator): void;
    public function generators(): array;                                   // handle => spec

    // Generation
    public function generate(int $generator, int $chunkX, int $chunkZ,
                             int $stage = self::STAGE_FEATURES, int $flags = 0): string;   // ChunkBlob v1
    public function generateBatch(int $generator, array $coords, int $stage = 3, int $flags = 0): array;
        // coords = [[x,z],...]; per index: string (blob) or int (OGEN_ERR_* code)
    public function prefetch(int $generator, array $coords, int $stage = 3): void;
    public function biomeAt(int $generator, int $x, int $y, int $z): ?int;
    public function resetStore(int $generator): void;
    public function stats(int $generator): array;
    public function lastError(): ?string;         // first error message of the last generateBatch()

    // Engine data. Palette index = BlockStateId in the blobs.
    public function palette(): array;             // [{name, states}, ...] (cached)
    public function paletteJson(): string;
    public function paletteHash(): string;        // 16 hex digits == blob header
    public function biomes(): array;              // [{java, bedrock}, ...] index = Java biome id
    public function mappingReport(): array;

    public static function decodeChunk(string $blob, bool $expand = false): array;
    public static function version(): string;
    public static function abiVersion(): int;
}
class Exception extends \RuntimeException {}      // getCode() = Exception::ERR_*
```

```php
$ctx = new OverworldGen\Context(['worker_threads' => 4]);
$g   = $ctx->openGenerator(12345);
$blob = $ctx->generate($g, 0, 0);                       // compact binary string
$chunk = OverworldGen\Context::decodeChunk($blob, true);
foreach ($chunk['sections'] as $s) {
    $id = $s['blocks']['values'][($x << 8) | ($z << 4) | $y];   // BlockStateId
    echo $ctx->palette()[$id]['name'];
}
```

## The blob format

`generate*()` returns the ChunkBlob v1 as a raw PHP string, no JSON
involved. The Rust side already does the Bedrock palette packing and bit
packing. `decodeChunk()` validates strictly, just like `blob.rs`, and
returns per storage: `bits`, `palette` (int array), `words` (raw
little-endian u32 words you can copy straight into Bedrock sub-chunk
structures) and, with `$expand = true`, additionally `values` (resolved
ids in cell order `(x<<8)|(z<<4)|y`, native biomes `(x<<4)|(z<<2)|y`).

## Memory, errors, threads

- **Memory:** Rust buffers are copied into `zend_string`s right away and
  released with `ogen_buffer_free`, also on `memory_limit` fatals
  (`zend_try`/`zend_catch`). Handles belong to the Context and are
  destroyed in its destructor.
- **Errors:** a status code plus `ogen_last_error()` (copied immediately,
  thread-local) becomes an `OverworldGen\Exception` with the
  `OGEN_ERR_*` code. Wrong arguments raise `TypeError`/`ValueError`.
  Rust panics come back as `ERR_PANIC` and leave the process alive.
- **Threads (ZTS):** Rust handles are thread-safe. The extension itself
  only shares the mutex-guarded, refcounted engine table (keyed by the
  config JSON). Context objects and generator handles stay private to
  their PHP thread/request.
- **Engine lifetime:** Creating an engine takes a few hundred milliseconds,
  so it outlives single requests (`overworldgen.persistent_engines=1`,
  `PHP_INI_SYSTEM`) and is destroyed at MSHUTDOWN. Rust allows exactly one
  datapack config per process, so do not mix different `datapack` settings
  in the same process.
- **fork():** Engines remember the PID that created them. After a `fork()`
  (pcntl, FPM workers) a foreign engine is never reused or destroyed, a new
  one is created lazily instead. So don't create a `Context` in the FPM
  master process or during preload.
