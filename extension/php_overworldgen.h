#ifndef PHP_OVERWORLDGEN_H
#define PHP_OVERWORLDGEN_H

extern zend_module_entry overworldgen_module_entry;
#define phpext_overworldgen_ptr &overworldgen_module_entry

#define PHP_OVERWORLDGEN_VERSION "0.1.0"

#if defined(ZTS) && defined(COMPILE_DL_OVERWORLDGEN)
ZEND_TSRMLS_CACHE_EXTERN()
#endif

#endif /* PHP_OVERWORLDGEN_H */
