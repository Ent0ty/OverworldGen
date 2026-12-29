# Python rules (`tools/`)

The Coding Guidelines in [../AGENTS.md](../AGENTS.md) apply here too.

## Syntax
- Python 3, PEP 8, 4 spaces, `snake_case`, constants `UPPER_SNAKE_CASE`.
- Standard library only.
- Paths with `pathlib`.

## Reproducibility
- Pin external sources to a version or commit and verify checksums where possible.
- Produce deterministic output (sorted keys, `gzip` with `mtime=0`).
- Block state canonicalization must match `java_key` in
  `native/crates/overworldgen/src/mapping.rs`.
