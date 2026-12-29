#!/bin/sh
# Builds the mock library into tests/mock/lib/ (for CI without a Rust toolchain).
set -e
cd "$(dirname "$0")"
mkdir -p lib
${CC:-cc} -shared -fPIC -Wall -I../../include -o lib/liboverworldgen_ffi.so ogen_mock.c
echo "mock library: $(pwd)/lib"
