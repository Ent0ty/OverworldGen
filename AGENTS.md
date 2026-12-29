# AGENTS.md

OverworldGen generates vanilla-like overworld chunks for PocketMine-MP (API 5) with a native
Rust engine.

## Layout

| Path | Content | Additional rules |
|---|---|---|
| `plugin/` | PocketMine plugin (PHP 8.4) | [plugin/AGENTS.md](plugin/AGENTS.md) |
| `extension/` | PHP 8.4 extension (C) | [extension/AGENTS.md](extension/AGENTS.md) |
| `native/` | Engine and C ABI (Rust) | [native/AGENTS.md](native/AGENTS.md) |
| `tools/` | Resource generators (Python) | [tools/AGENTS.md](tools/AGENTS.md) |

Data flow: `plugin` → `extension` → `native/crates/overworldgen-ffi` → `native/crates/overworldgen`.

**Read the AGENTS.md of the affected folder before making any change.**

## Project-wide rules

- **PHP 8.4 is the only supported PHP version**, for the plugin, the extension, the scripts and CI.
- **Compile the extension with standard PHP 8.4 ZTS binaries** (with headers, PHP API 20240924) — never a distro/system PHP; **run tests and build the phar with the official Axolotl-PM PHP binaries** (`axolotl-pm/PHP-Binaries`, PHP 8.4 ZTS for PM5). CI uses `shivammathur/setup-php` (`phpts: zts`) for compiles and `axolotl-pm/setup-php-action` for runtime/phar.
- Do not edit `native/vendor/`, `native/target/` or `native/resources/` by hand.
- `plugin/OverworldGen.phar` is a build artifact from `plugin/build.php` and ignored by Git; do not edit it.
- Line endings are LF, indentation is defined in `.editorconfig`.
- Some interfaces exist in several places. Always change all sides together:

| Interface | Places |
|---|---|
| C ABI | `native/crates/overworldgen-ffi/src/lib.rs`, both `overworldgen.h`, `extension/overworldgen.c`, `extension/tests/mock/ogen_mock.c` |
| ChunkBlob format | `native/crates/overworldgen/src/blob.rs`, decoder in `extension/overworldgen.c`, mock, `plugin/src/entoty/overworldgen/Chunk/ChunkConverter.php` |
| Engine configuration | `native/crates/overworldgen/src/config.rs`, `plugin/src/entoty/overworldgen/Config/EngineConfig.php` |
| PHP API | `extension/overworldgen.c`, `plugin/stubs/overworldgen.php`, `extension/README.md` |

---

# Coding Guidelines (all languages)

These rules apply to all code you write or change. Where they conflict with existing project
conventions, the project conventions take precedence (exception: comment language, see section 8).

## 1. Way of working
- Read the surrounding code first and follow existing patterns, naming and structure.
- Change only what the task requires. No unrequested refactoring, no unnecessary reformatting.
- If something is unclear or there are several reasonable solutions, ask briefly instead of guessing.
- Deliver the simplest solution that meets the requirement. No speculative extensibility (YAGNI).
- Do not invent APIs, libraries or functions. Check that they exist.

## 2. Code quality
- Functions have one clear task and stay short.
- Avoid deep nesting. Use early returns and guard clauses.
- No magic numbers or magic strings. Use named constants.
- No duplication: extract reusable logic, but only on real repetition (not preemptively).
- No dead code, no commented-out code blocks, no unused imports or variables.

## 3. Naming
- Names describe purpose, not implementation (`userCount`, not `n` or `data2`).
- Boolean names read as a statement (`isActive`, `hasPermission`).
- Function names start with a verb (`fetchUser`, `calculateTotal`).
- No abbreviations unless established in the project.
- Follow the naming conventions of the language (e.g. camelCase, snake_case, PascalCase).

## 4. Error handling
- Handle errors explicitly. Never swallow exceptions (no empty `catch`).
- Only catch errors you can handle meaningfully.
- Error messages are informative and include relevant context.
- Validate input at system boundaries (user input, APIs, files).

## 5. Tests
- Cover new logic and bug fixes with tests, if the project uses tests.
- Tests check behavior, not implementation details.
- A test checks one thing and has a descriptive name.
- Do not weaken or delete existing tests to make them pass.

## 6. Dependencies
- Do not add new dependencies without consultation.
- Use existing project dependencies before introducing something new.

## 7. Security
- No secrets, tokens or passwords in code or logs.
- Use parameterized queries, never string concatenation for SQL.
- Do not trust external input. Validate and escape it.
- Do not log sensitive data.

## 8. Code comments
- Write comments in English only, in every language of this project. When you change code next to
  a comment in a other language, translate that comment. Do not translate untouched files unprompted.
- Keep comments short, precise and factual.
- Comment only when really necessary (complex logic, unusual decisions, important technical background).
- Explain the *why*, not the *what*.
- Never comment obvious or self-explanatory code.
- No multi-line explanations, no repetitive comments.
- No comments above every method, class or variable without real value.
- Prefer self-explanatory code over comments.
- Remove superfluous, outdated or redundant comments when you change that spot anyway.

## 9. Finishing a task
- Briefly summarize what you changed and why.
- Point out assumptions, open issues and deliberate trade-offs.

**Principle:** Less is more. Code should be understandable through structure and readability.
Every line, comment and abstraction must provide real value.