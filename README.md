# OverworldGen

[![Build](https://github.com/Ent0ty/OverworldGen/actions/workflows/build.yml/badge.svg)](https://github.com/Ent0ty/OverworldGen/actions/workflows/build.yml)

Vanilla generation for Axolotl-PM (PocketMine-MP) — powered by a native Rust engine, featuring vanilla structures, terrain, loot and more.

> [!WARNING]
> **OverworldGen is under active development and is not suitable for production servers.** Bugs, like incomplete or incorrectly generated chunks, and compatibility issues may occur. Use at your own risk.

## What is OverworldGen?

Axolotl-PM (PocketMine-MP) does not provide vanilla world generation out of the box. OverworldGen bridges this gap by bringing Vanilla Generation to Axolotl-PM (PocketMine-MP).

The actual generation does not run in PHP, but in a high-performance native Rust-based engine. A small PHP extension connects the engine to the plugin, which then converts the generated data into actual PocketMine chunks.

## Features

- **Vanilla Overworld generation:** Same Terrain, Same Seeds like Vanilla Minecraft Java
- **Structures from the vanilla datapack** are generated as well.
- **Authentic vanilla loot:** Chests and other containers are populated with items from the original vanilla loot tables.
- **Multiple world presets:** `default`, `amplified`, `large_biomes`, `single_biome`, `superflat`, and `debug` — as well as custom presets from datapacks.
- **Custom datapack support:** Additional datapacks (e.g. Terralith) can be provided as directories or ZIP files and optionally layered on top of the vanilla data.
- **High performance through a native engine:** World generation runs in Rust instead of PHP, resulting in significantly better performance.
- **Customizable:** Individual blocks and biomes can be selectively replaced or overridden if certain elements cannot be mapped correctly.

## Requirements

- Newest Axolotl-PM Version with PHP 8.4, based on the official Axolotl-PM binaries.
- The `overworldgen` PHP extension (Linux x86_64, PHP 8.4 ZTS). If the extension is missing, the plugin automatically downloads it from the GitHub Releases (including checksum verification). A server restart is required afterward because PHP extensions can only be loaded at startup. Automatic installation can be disabled in `config.yml`.
- Currently, **only Linux x86_64** is built and tested as a release platform.

## Getting Started

1. Build the plugin PHAR or download a release and place it in the `plugins/` directory.
2. Start the server. If the extension is missing, it will be installed automatically — restart the server once afterward.
3. Optionally configure the `config.yml` to specify a custom datapack, enable or disable automatic extension installation, or pin a specific release version.

For detailed instructions on installation, configuration, and available options, see the [plugin documentation](plugin/README.md).

## Project Structure

| Path | Description |
|---|---|
| `native/` | Rust engine, C interface (FFI), and vendored world generation library |
| `extension/` | PHP extension (C) that exposes the engine to PHP |
| `plugin/` | PocketMine plugin, including the bundled vanilla datapack |
| `tools/` | Scripts used to generate block and mapping data for the engine |

## For Developers

If you want to build everything yourself, detailed instructions for building the Rust library, PHP extension, and plugin PHAR can be found in the READMEs of the respective subdirectories — [`extension/README.md`](extension/README.md) and [`plugin/README.md`](plugin/README.md) — as well as in the CI configuration at [`.github/workflows/build.yml`](.github/workflows/build.yml).

**Important when building:** The extension is compiled using standard PHP 8.4 ZTS binaries, while tests and the PHAR build use the official Axolotl-PM binaries — never a system PHP installation. See the linked documentation for details.

## Contributing

Contributions are welcome! See [CONTRIBUTING.md](CONTRIBUTING.md) for details. If you use AI tools to make changes, please read [AI-GUIDELINES.md](AI-GUIDELINES.md) beforehand.

## License

Apache-2.0. See [LICENSE](LICENSE). Third-party components and the bundled vanilla data are listed in [NOTICE](NOTICE).