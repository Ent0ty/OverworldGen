# Rust rules (`native/`)

The Coding Guidelines in [../AGENTS.md](../AGENTS.md) apply here too.

## Syntax
- Edition 2024, toolchain from `rust-toolchain.toml` (pinned nightly).
- 4 spaces, standard Rust naming conventions.
- The existing code is not fully `rustfmt` clean: do not reformat whole files.

## Errors and safety
- Return errors as `Result` with `crate::error::Error`.
- No `unwrap()`/`expect()` in library code, except for provably impossible errors. Tests may use them.
- No panic across the C ABI: exported functions that return a status use `guard`/`guard_note`.
- Do not change `panic = "unwind"` in the release profile.
- Every `unsafe` block needs a short `SAFETY` reason.
- Incompatible ABI changes increase `OGEN_ABI_VERSION`.

## Determinism
- The order of the block palette changes the palette hash. Change it only deliberately.
- Do not adjust golden files just to make tests pass.

## Checks

```sh
cd native
cargo test --locked --workspace
cargo build --release --locked -p overworldgen-ffi
```

`--workspace` is required: `-p overworldgen-ffi` alone does not run the engine tests.
