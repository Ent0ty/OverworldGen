# Contributing to OverworldGen

Thanks for your interest! This document summarizes the project conventions.
The detailed coding guidelines live in [AGENTS.md](AGENTS.md) and in the
per-folder `AGENTS.md` files — please read the one for the area you touch
before changing code.

## Requirements

- Rust toolchain pinned in `native/rust-toolchain.toml` (nightly).
- PHP 8.4 (ZTS) with development headers (`phpize`, `php-config`) for the
  extension. PHP 8.4 is the only supported version.
- Compile the extension with **standard PHP 8.4 ZTS binaries** (with `phpize`/headers, PHP API 20240924) — never a distro/system PHP. Run smoke tests and build the phar with the **official Axolotl-PM PHP binaries** ([axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries), PHP 8.4 ZTS for PM5). CI compiles via `shivammathur/setup-php` (`phpts: zts`) and uses `axolotl-pm/setup-php-action` for the runtime/phar jobs.
- PocketMine-MP 5 (API 5.0.0) to run the plugin.

Validated releases are built for Linux x86_64.

## Building and testing

```bash
cd native
cargo test --locked --workspace

cd ../plugin
php -dphar.readonly=0 build.php
php tests/loot_tables_test.php
```

Extension tests use the C-ABI mock (see `extension/README.md`):
`extension/tests/mock/build.sh`, then usual `phpize && ./configure && make test`.

## Guidelines (summary)

- English comments only; comments explain *why*, and only when necessary.
- Keep functions short and focused; no magic numbers or strings.
- No `unwrap()`/`expect()` in Rust library code; SAFETY comments on
  unsafe blocks; never panic across the C ABI.
- Deterministic output matters: the block palette order changes its hash —
  change it only deliberately.
- LF line endings, UTF-8 (no BOM); indentation follows `.editorconfig`.
- Do not hand-edit `native/vendor/`, `native/target/` or
  `native/resources/`.
- Interfaces that exist in several places must be changed on all sides
  together (see the table in `AGENTS.md`).

## AI-assisted contributions

AI tools may be used, but the rules in [AI-GUIDELINES.md](AI-GUIDELINES.md)
apply: disclosure is mandatory, you own every line you submit, and
untested or unexplained AI output will be closed without review.

## Pull requests

- Keep changes focused; do not reformat unrelated code.
- Note notable changes in `changelogs/unreleased.md` (see `changelogs/README.md`); on release it becomes `changelogs/<version>.md` and is published as the GitHub release notes.
- Tests must pass locally (Rust, extension mock tests, loot-table test).
- Describe what changed and why, and call out assumptions or trade-offs.
