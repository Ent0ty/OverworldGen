# C rules (`extension/`)

The Coding Guidelines in [../AGENTS.md](../AGENTS.md) apply here too.

## PHP version
- The extension builds against PHP 8.4 only (ZTS), using the official
  standard PHP 8.4 ZTS binaries (with headers, PHP API 20240924) — never a distro/system PHP. The Axolotl-PM tarball (same API version) is the runtime target. No `PHP_VERSION_ID` branches for other versions.

## Syntax
- 4 spaces. Opening brace of a function on its own line, otherwise on the same line.
- Space after `if`, `for`, `while`, `switch`.
- `snake_case`; internal symbols prefixed `og_` / `OG_`, C ABI `ogen_` / `OGEN_`.
- Internal functions are `static`.

## Zend and memory
- Request memory with `emalloc`/`efree`, process-wide memory with `malloc`/`free`.
- Release every `ogen_buffer` with `ogen_buffer_free` on all paths, including bailout.
- Copy or use `ogen_last_error()` immediately.
- Check all PHP input (type, range, null bytes).
- Mind ZTS: change global state only under a mutex.

## Checks
Tests against the mock, without Rust (in a copy, because the build creates files):

```sh
cp -r extension /tmp/ext-mock && cd /tmp/ext-mock
sh tests/mock/build.sh
phpize
./configure --with-overworldgen="$PWD/tests/mock" CPPFLAGS="-I$PWD/include"
make && NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test
```

New behavior gets a `.phpt` test in `tests/`.
