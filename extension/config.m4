PHP_ARG_WITH([overworldgen],
  [for OverworldGen support],
  [AS_HELP_STRING([--with-overworldgen[=DIR]],
    [Enable OverworldGen support. DIR contains lib/liboverworldgen_ffi.{so,dylib}
     (optional include/overworldgen.h; otherwise the bundled include/ is used)])],
  [no])

if test "$PHP_OVERWORLDGEN" != "no"; then
  OGEN_LIBDIR=""
  for base in "$PHP_OVERWORLDGEN" /usr/local /usr; do
    for sub in lib lib64 target/release . ; do
      for ext in so dylib; do
        if test -r "$base/$sub/liboverworldgen_ffi.$ext"; then
          OGEN_LIBDIR="$base/$sub"
          OGEN_BASE="$base"
          break 3
        fi
      done
    done
  done
  AC_MSG_CHECKING([for liboverworldgen_ffi])
  if test -z "$OGEN_LIBDIR"; then
    AC_MSG_RESULT([not found])
    AC_MSG_ERROR([liboverworldgen_ffi.{so,dylib} not found. Run 'cargo build --release -p overworldgen-ffi' first and pass --with-overworldgen=DIR.])
  fi
  AC_MSG_RESULT([$OGEN_LIBDIR])

  if test -r "$OGEN_BASE/include/overworldgen.h"; then
    PHP_ADD_INCLUDE([$OGEN_BASE/include])
  else
    PHP_ADD_INCLUDE([$srcdir/include])
  fi

  PHP_ADD_LIBRARY_WITH_PATH([overworldgen_ffi], [$OGEN_LIBDIR], [OVERWORLDGEN_SHARED_LIBADD])
  PHP_ADD_LIBRARY([pthread], 1, [OVERWORLDGEN_SHARED_LIBADD])
  dnl rpath so the Rust library is found at runtime without LD_LIBRARY_PATH
  OVERWORLDGEN_SHARED_LIBADD="$OVERWORLDGEN_SHARED_LIBADD -Wl,-rpath,$OGEN_LIBDIR"
  PHP_SUBST([OVERWORLDGEN_SHARED_LIBADD])

  AC_DEFINE([HAVE_OVERWORLDGEN], [1], [Whether OverworldGen is enabled])

  PHP_NEW_EXTENSION([overworldgen], [overworldgen.c], [$ext_shared],,
    [-DZEND_ENABLE_STATIC_TSRMLS_CACHE=1 -Wall -Wextra -Wno-unused-parameter -Wno-missing-field-initializers])
  PHP_ADD_EXTENSION_DEP([overworldgen], [json])
fi
