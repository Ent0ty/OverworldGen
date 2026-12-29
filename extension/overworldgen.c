#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "php_ini.h"
#include "zend_exceptions.h"
#include "zend_smart_str.h"
#include "ext/standard/info.h"
#include "ext/json/php_json.h"
#include "ext/spl/spl_exceptions.h"

#include <inttypes.h>
#include <pthread.h>
#include <stdint.h>
#include <stdio.h>
#include <string.h>
#include <sys/types.h>
#include <unistd.h>

#include "overworldgen.h"
#include "php_overworldgen.h"

#if PHP_VERSION_ID < 80400
# error "overworldgen requires PHP 8.4"
#endif

#define OG_ERR_NOMEM        100          /* extension malloc failed */
#define OG_MAX_BATCH        ((size_t)1 << 20)
#define OG_BLOB_HEADER_LEN  32
#define OG_HASH_HEX_LEN     17
#define OG_ERROR_BUFFER_LEN 512
#define OG_BLOB_FLAG_WATER  1
#define OG_BLOB_FLAG_BIOMES_EXPANDED 2
#define OG_BLOCKS_PER_SECTION 4096
#define OG_BIOMES_PER_SECTION 64

static zend_class_entry *og_ce_context;
static zend_class_entry *og_ce_exception;
static zend_object_handlers og_ctx_handlers;

/* PHP_INI_SYSTEM: does not change after startup -> no locking needed. */
static volatile int og_persistent_engines = 1;

#define og_throw(code, ...) zend_throw_exception_ex(og_ce_exception, (zend_long)(code), __VA_ARGS__)

static ZEND_COLD void og_throw_status(int status, const char *what)
{
    const char *msg = ogen_last_error();
    zend_throw_exception_ex(og_ce_exception, (zend_long)status, "%s: %s", what,
                            (msg && *msg) ? msg : "unknown error");
}

typedef struct og_engine_entry {
    char                   *key;
    size_t                  key_len;
    ogen_engine            *engine;
    unsigned                refcount;
    pid_t                   pid;       /* fork protection: other PIDs are never touched */
    struct og_engine_entry *next;
} og_engine_entry;

static og_engine_entry *og_engines = NULL;
static pthread_mutex_t   og_engines_lock = PTHREAD_MUTEX_INITIALIZER;

/* Process-wide, ref-counted: creation rebuilds registries, too costly per request. */
static og_engine_entry *og_engine_acquire(const char *json, size_t len, int *status,
                                          char *errbuf, size_t errlen)
{
    pid_t pid = getpid();
    og_engine_entry *e;

    pthread_mutex_lock(&og_engines_lock);
    for (e = og_engines; e; e = e->next) {
        if (e->pid == pid && e->key_len == len && memcmp(e->key, json, len) == 0) {
            e->refcount++;
            pthread_mutex_unlock(&og_engines_lock);
            return e;
        }
    }

    ogen_engine *engine = NULL;
    int rc = ogen_engine_create(json, &engine);
    if (rc != OGEN_OK || !engine) {
        const char *msg = ogen_last_error();
        snprintf(errbuf, errlen, "%s", (msg && *msg) ? msg : "unknown error");
        *status = rc != OGEN_OK ? rc : OGEN_ERR_WORLDGEN;
        pthread_mutex_unlock(&og_engines_lock);
        return NULL;
    }

    e = malloc(sizeof(*e));
    char *key = malloc(len + 1);
    if (!e || !key) {
        free(e);
        free(key);
        ogen_engine_destroy(engine);
        snprintf(errbuf, errlen, "out of memory");
        *status = OG_ERR_NOMEM;
        pthread_mutex_unlock(&og_engines_lock);
        return NULL;
    }
    memcpy(key, json, len);
    key[len] = '\0';
    e->key = key;
    e->key_len = len;
    e->engine = engine;
    e->refcount = 1;
    e->pid = pid;
    e->next = og_engines;
    og_engines = e;
    pthread_mutex_unlock(&og_engines_lock);
    return e;
}

static void og_engine_release(og_engine_entry *entry)
{
    pthread_mutex_lock(&og_engines_lock);
    if (entry->refcount > 0) {
        entry->refcount--;
    }
    /* Foreign PID (after fork): never touch, only decrement the count. */
    if (entry->refcount == 0 && !og_persistent_engines && entry->pid == getpid()) {
        og_engine_entry **pp = &og_engines;
        while (*pp && *pp != entry) {
            pp = &(*pp)->next;
        }
        if (*pp) {
            *pp = entry->next;
        }
        ogen_engine_destroy(entry->engine);
        free(entry->key);
        free(entry);
    }
    pthread_mutex_unlock(&og_engines_lock);
}

static void og_engines_shutdown(void)
{
    pid_t pid = getpid();
    pthread_mutex_lock(&og_engines_lock);
    og_engine_entry *e = og_engines;
    while (e) {
        og_engine_entry *next = e->next;
        if (e->pid == pid) {
            ogen_engine_destroy(e->engine);
        }
        free(e->key);
        free(e);
        e = next;
    }
    og_engines = NULL;
    pthread_mutex_unlock(&og_engines_lock);
}

/* Generator handles belong to their Context; never shared. */
typedef struct {
    zend_long       id;
    ogen_generator *handle;
    zend_string    *spec;      /* normalized spec JSON (dedupe key) */
} og_slot;

typedef struct {
    og_engine_entry *engine;
    og_slot         *slots;
    uint32_t         nslots;
    uint32_t         cap;
    zend_long        next_id;
    zend_string     *last_error;     /* first error message of the last batch */
    zval             palette_cache;  /* decoded palette (immutable per engine) */
    zval             biomes_cache;
    zend_object      std;
} og_context;

static inline og_context *og_from_obj(zend_object *obj)
{
    return (og_context *)((char *)obj - XtOffsetOf(og_context, std));
}
#define Z_OGCTX_P(zv) og_from_obj(Z_OBJ_P(zv))

static zend_object *og_ctx_create(zend_class_entry *ce)
{
    og_context *c = zend_object_alloc(sizeof(og_context), ce);
    zend_object_std_init(&c->std, ce);
    object_properties_init(&c->std, ce);
    c->std.handlers = &og_ctx_handlers;
    c->next_id = 1;
    ZVAL_UNDEF(&c->palette_cache);
    ZVAL_UNDEF(&c->biomes_cache);
    return &c->std;
}

static void og_ctx_free(zend_object *obj)
{
    og_context *c = og_from_obj(obj);

    for (uint32_t i = 0; i < c->nslots; i++) {
        ogen_generator_destroy(c->slots[i].handle);
        zend_string_release(c->slots[i].spec);
    }
    if (c->slots) {
        efree(c->slots);
        c->slots = NULL;
    }
    c->nslots = c->cap = 0;

    if (c->engine) {
        og_engine_release(c->engine);
        c->engine = NULL;
    }
    if (c->last_error) {
        zend_string_release(c->last_error);
        c->last_error = NULL;
    }
    zval_ptr_dtor(&c->palette_cache);
    zval_ptr_dtor(&c->biomes_cache);
    ZVAL_UNDEF(&c->palette_cache);
    ZVAL_UNDEF(&c->biomes_cache);

    zend_object_std_dtor(&c->std);
}

#define OG_CTX()                                                              \
    og_context *c = Z_OGCTX_P(ZEND_THIS);                                     \
    if (UNEXPECTED(!c->engine)) {                                             \
        zend_throw_error(NULL, "OverworldGen\\Context is not initialized");   \
        RETURN_THROWS();                                                      \
    }

static og_slot *og_slot_find(og_context *c, zend_long id)
{
    for (uint32_t i = 0; i < c->nslots; i++) {
        if (c->slots[i].id == id) {
            return &c->slots[i];
        }
    }
    return NULL;
}

static og_slot *og_slot_get(og_context *c, zend_long id)
{
    og_slot *s = og_slot_find(c, id);
    if (!s) {
        zend_argument_value_error(1, "is not an open generator handle (%" ZEND_LONG_FMT ")", id);
    }
    return s;
}

static zend_string *og_json_encode(zval *value)
{
    smart_str buf = {0};
    if (php_json_encode(&buf, value, PHP_JSON_UNESCAPED_SLASHES | PHP_JSON_UNESCAPED_UNICODE) == FAILURE
        || !buf.s) {
        smart_str_free(&buf);
        return NULL;
    }
    smart_str_0(&buf);
    return buf.s;
}

static bool og_json_decode(const char *s, size_t len, zval *out)
{
    ZVAL_NULL(out);
    return php_json_decode_ex(out, s, len, PHP_JSON_OBJECT_AS_ARRAY, PHP_JSON_PARSER_DEFAULT_DEPTH) == SUCCESS;
}

/* Copies a Rust buffer into a zend_string and frees it. */
static zend_string *og_buffer_take_string(ogen_buffer *b)
{
    zend_string *volatile s = NULL;
    if (b->data == NULL || b->len == 0) {
        ogen_buffer_free(b);
        return ZSTR_EMPTY_ALLOC();
    }
    zend_try {
        s = zend_string_init((const char *)b->data, b->len, 0);
    } zend_catch {
        ogen_buffer_free(b);   /* memory_limit etc.: do not leak the Rust buffer */
        zend_bailout();
    } zend_end_try();
    ogen_buffer_free(b);
    return s;
}

/* Copy to a zend_string (NUL-terminated) for the JSON parser; always frees the buffer. */
static bool og_buffer_decode_json(ogen_buffer *b, zval *out)
{
    ZVAL_NULL(out);
    zend_string *s = og_buffer_take_string(b);
    bool ok = og_json_decode(ZSTR_VAL(s), ZSTR_LEN(s), out);
    zend_string_release(s);
    if (!ok) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
        og_throw(OGEN_ERR_BLOB, "native library returned invalid JSON");
    }
    return ok;
}

static bool og_check_i32(zend_long v, uint32_t argnum)
{
    if (v < INT32_MIN || v > INT32_MAX) {
        zend_argument_value_error(argnum, "must be within the signed 32-bit integer range");
        return false;
    }
    return true;
}

static bool og_check_stage(zend_long stage, uint32_t argnum)
{
    if (stage < OGEN_STAGE_BIOMES || stage > OGEN_STAGE_FEATURES) {
        zend_argument_value_error(argnum, "must be one of Context::STAGE_BIOMES, STAGE_TERRAIN, STAGE_FEATURES");
        return false;
    }
    return true;
}

static bool og_check_flags(zend_long flags, uint32_t argnum)
{
    if (flags < 0 || (flags & ~(zend_long)OGEN_FLAG_NATIVE_BIOMES) != 0) {
        zend_argument_value_error(argnum, "contains unknown flags");
        return false;
    }
    return true;
}

/* [[x, z], ...] -> int32[2*n]. Throws on error; *out is NULL then. */
static bool og_parse_coords(HashTable *ht, uint32_t argnum, int32_t **out, size_t *out_count)
{
    size_t count = zend_hash_num_elements(ht);
    *out = NULL;
    *out_count = count;
    if (count == 0) {
        return true;
    }
    if (count > OG_MAX_BATCH) {
        zend_argument_value_error(argnum, "must not contain more than %d chunks", (int)OG_MAX_BATCH);
        return false;
    }

    int32_t *buf = safe_emalloc(count, 2 * sizeof(int32_t), 0);
    size_t i = 0;
    zval *entry;

    ZEND_HASH_FOREACH_VAL(ht, entry) {
        zval *zx = NULL, *zz = NULL;
        ZVAL_DEREF(entry);
        if (Z_TYPE_P(entry) == IS_ARRAY) {
            zx = zend_hash_index_find(Z_ARRVAL_P(entry), 0);
            zz = zend_hash_index_find(Z_ARRVAL_P(entry), 1);
        }
        if (zx) ZVAL_DEREF(zx);
        if (zz) ZVAL_DEREF(zz);
        if (!zx || !zz || Z_TYPE_P(zx) != IS_LONG || Z_TYPE_P(zz) != IS_LONG
            || zend_hash_num_elements(Z_ARRVAL_P(entry)) != 2) {
            efree(buf);
            zend_argument_type_error(argnum, "must be a list of [x, z] integer pairs");
            return false;
        }
        if (!og_check_i32(Z_LVAL_P(zx), argnum) || !og_check_i32(Z_LVAL_P(zz), argnum)) {
            efree(buf);
            return false;
        }
        buf[2 * i]     = (int32_t)Z_LVAL_P(zx);
        buf[2 * i + 1] = (int32_t)Z_LVAL_P(zz);
        i++;
    } ZEND_HASH_FOREACH_END();

    *out = buf;
    return true;
}

typedef struct {
    const unsigned char *p;
    size_t n;
    size_t pos;
} og_rd;

static const unsigned char *og_take(og_rd *r, size_t k)
{
    if (k > r->n - r->pos) {
        return NULL;
    }
    const unsigned char *q = r->p + r->pos;
    r->pos += k;
    return q;
}

static inline uint16_t og_u16(const unsigned char *q)
{
    return (uint16_t)(q[0] | (q[1] << 8));
}
static inline uint32_t og_u32(const unsigned char *q)
{
    return (uint32_t)q[0] | ((uint32_t)q[1] << 8) | ((uint32_t)q[2] << 16) | ((uint32_t)q[3] << 24);
}
static inline uint64_t og_u64(const unsigned char *q)
{
    return (uint64_t)og_u32(q) | ((uint64_t)og_u32(q + 4) << 32);
}

static unsigned og_bits_for_palette(size_t n)
{
    if (n <= 1) return 0;
    if (n == 2) return 1;
    if (n <= 4) return 2;
    if (n <= 8) return 3;
    if (n <= 16) return 4;
    if (n <= 32) return 5;
    if (n <= 64) return 6;
    if (n <= 256) return 8;
    return 16;
}

/* Storage -> ['bits'=>int,'palette'=>int[],'words'=>string(LE u32 words)[,'values'=>int[]]] */
static const char *og_parse_storage(og_rd *r, size_t len, bool expand, zval *out)
{
    const unsigned char *h = og_take(r, 4);
    if (!h) return "unexpected end of data";

    unsigned bits = h[0];
    size_t plen = og_u16(h + 2);
    if (plen == 0) return "empty palette";
    if (!(bits == 0 || bits == 1 || bits == 2 || bits == 3 || bits == 4 || bits == 5 || bits == 6
          || bits == 8 || bits == 16)) {
        return "invalid bit width";
    }
    if (bits != og_bits_for_palette(plen)) return "bit width does not match palette size";

    const unsigned char *pal = og_take(r, plen * 4);
    if (!pal) return "unexpected end of data";

    size_t per = bits ? 32 / bits : 0;
    size_t words = bits ? (len + per - 1) / per : 0;
    const unsigned char *w = og_take(r, words * 4);
    if (!w) return "unexpected end of data";

    uint32_t mask = bits >= 16 ? 0xFFFFu : (bits ? ((1u << bits) - 1u) : 0);
    if (bits) {
        for (size_t i = 0; i < len; i++) {
            uint32_t idx = (og_u32(w + 4 * (i / per)) >> ((i % per) * bits)) & mask;
            if (idx >= plen) return "palette index out of range";
        }
    }

    array_init(out);
    add_assoc_long(out, "bits", (zend_long)bits);

    zval zp;
    array_init_size(&zp, (uint32_t)plen);
    for (size_t i = 0; i < plen; i++) {
        add_next_index_long(&zp, (zend_long)og_u32(pal + 4 * i));
    }
    add_assoc_zval(out, "palette", &zp);
    add_assoc_stringl(out, "words", (const char *)w, words * 4);

    if (expand) {
        zval zv;
        array_init_size(&zv, (uint32_t)len);
        for (size_t i = 0; i < len; i++) {
            uint32_t idx = bits ? ((og_u32(w + 4 * (i / per)) >> ((i % per) * bits)) & mask) : 0;
            add_next_index_long(&zv, (zend_long)og_u32(pal + 4 * (size_t)idx));
        }
        add_assoc_zval(out, "values", &zv);
    }
    return NULL;
}

/* Returns NULL on success (out filled), otherwise an error message (out unchanged). */
static const char *og_decode_blob(const unsigned char *data, size_t n, bool expand, zval *out)
{
    og_rd r = {data, n, 0};
    const unsigned char *h = og_take(&r, OG_BLOB_HEADER_LEN);
    if (!h) return "unexpected end of data";
    if (memcmp(h, "OGB1", 4) != 0) return "bad magic";
    if (og_u16(h + 4) != 1) return "unsupported version";

    unsigned flags = og_u16(h + 6);
    int32_t cx = (int32_t)og_u32(h + 8);
    int32_t cz = (int32_t)og_u32(h + 12);
    int32_t min_y = (int32_t)og_u32(h + 16);
    unsigned count = og_u16(h + 20);
    unsigned stage = h[22];
    uint64_t hash = og_u64(h + 24);
    if (stage < 1 || stage > 3) return "bad stage";

    size_t biome_len = (flags & OG_BLOB_FLAG_BIOMES_EXPANDED) ? OG_BLOCKS_PER_SECTION : OG_BIOMES_PER_SECTION;
    const char *err = NULL;
    zval sections;
    array_init(&sections);

    for (unsigned i = 0; i < count && !err; i++) {
        const unsigned char *sh = og_take(&r, 4);
        if (!sh) { err = "unexpected end of data"; break; }
        unsigned layers = sh[2];
        if (layers < 1 || layers > 2) { err = "bad layer count"; break; }

        zval sec, st;
        array_init(&sec);
        add_assoc_long(&sec, "y", (zend_long)(int16_t)og_u16(sh));

        if ((err = og_parse_storage(&r, OG_BLOCKS_PER_SECTION, expand, &st))) { zval_ptr_dtor(&sec); break; }
        add_assoc_zval(&sec, "blocks", &st);

        if (layers == 2) {
            if ((err = og_parse_storage(&r, OG_BLOCKS_PER_SECTION, expand, &st))) { zval_ptr_dtor(&sec); break; }
            add_assoc_zval(&sec, "water", &st);
        } else {
            add_assoc_null(&sec, "water");
        }

        if ((err = og_parse_storage(&r, biome_len, expand, &st))) { zval_ptr_dtor(&sec); break; }
        add_assoc_zval(&sec, "biomes", &st);

        add_next_index_zval(&sections, &sec);
    }
    if (!err && r.pos != n) err = "trailing bytes";
    if (err) {
        zval_ptr_dtor(&sections);
        return err;
    }

    char hex[OG_HASH_HEX_LEN];
    snprintf(hex, sizeof hex, "%016" PRIx64, hash);

    array_init(out);
    add_assoc_long(out, "chunkX", cx);
    add_assoc_long(out, "chunkZ", cz);
    add_assoc_long(out, "minY", min_y);
    add_assoc_long(out, "stage", stage);
    add_assoc_long(out, "flags", flags);
    add_assoc_bool(out, "hasWaterLayer", (flags & OG_BLOB_FLAG_WATER) != 0);
    add_assoc_bool(out, "biomesExpanded", (flags & OG_BLOB_FLAG_BIOMES_EXPANDED) != 0);
    add_assoc_string(out, "paletteHash", hex);
    add_assoc_zval(out, "sections", &sections);
    return NULL;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_og_construct, 0, 0, 0)
    ZEND_ARG_TYPE_MASK(0, config, MAY_BE_ARRAY|MAY_BE_STRING|MAY_BE_NULL, "null")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_openGenerator, 0, 1, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, seed, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, dimension, IS_STRING, 0, "\"overworld\"")
    ZEND_ARG_TYPE_MASK(0, preset, MAY_BE_ARRAY|MAY_BE_STRING|MAY_BE_NULL, "null")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_closeGenerator, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_none_array, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_none_string, 0, 0, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_none_int, 0, 0, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_lastError, 0, 0, IS_STRING, 1)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_generate, 0, 3, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, chunkX, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, chunkZ, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, stage, IS_LONG, 0, "self::STAGE_FEATURES")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, flags, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_generateBatch, 0, 2, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, coords, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, stage, IS_LONG, 0, "self::STAGE_FEATURES")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, flags, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_prefetch, 0, 2, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, coords, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, stage, IS_LONG, 0, "self::STAGE_FEATURES")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_biomeAt, 0, 4, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, x, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, y, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, z, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_resetStore, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_stats, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_lootTables, 0, 3, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, generator, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, chunkX, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, chunkZ, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_og_decodeChunk, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, blob, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, expand, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_METHOD(OverworldGen_Context, __construct)
{
    zval *cfg = NULL;

    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_ZVAL(cfg)
    ZEND_PARSE_PARAMETERS_END();

    og_context *c = Z_OGCTX_P(ZEND_THIS);
    if (c->engine) {
        zend_throw_error(NULL, "OverworldGen\\Context is already constructed");
        RETURN_THROWS();
    }

    zend_string *json;
    if (!cfg || Z_TYPE_P(cfg) == IS_NULL) {
        json = zend_string_init("{}", 2, 0);
    } else if (Z_TYPE_P(cfg) == IS_ARRAY) {
        if (zend_hash_num_elements(Z_ARRVAL_P(cfg)) == 0) {
            json = zend_string_init("{}", 2, 0);
        } else {
            json = og_json_encode(cfg);
            if (!json) {
                og_throw(OGEN_ERR_CONFIG, "config cannot be encoded as JSON");
                RETURN_THROWS();
            }
        }
    } else if (Z_TYPE_P(cfg) == IS_STRING) {
        json = Z_STRLEN_P(cfg) ? zend_string_copy(Z_STR_P(cfg)) : zend_string_init("{}", 2, 0);
    } else {
        zend_argument_type_error(1, "must be of type array|string|null, %s given", zend_zval_type_name(cfg));
        RETURN_THROWS();
    }

    if (memchr(ZSTR_VAL(json), '\0', ZSTR_LEN(json)) != NULL) {
        zend_string_release(json);
        zend_argument_value_error(1, "must not contain null bytes");
        RETURN_THROWS();
    }

    int status = OGEN_OK;
    char err[OG_ERROR_BUFFER_LEN] = "";
    og_engine_entry *e = og_engine_acquire(ZSTR_VAL(json), ZSTR_LEN(json), &status, err, sizeof err);
    zend_string_release(json);
    if (!e) {
        og_throw(status, "cannot create engine: %s", err);
        RETURN_THROWS();
    }
    c->engine = e;
}

ZEND_METHOD(OverworldGen_Context, openGenerator)
{
    zend_long seed;
    zend_string *dim = NULL;
    zval *preset = NULL;

    ZEND_PARSE_PARAMETERS_START(1, 3)
        Z_PARAM_LONG(seed)
        Z_PARAM_OPTIONAL
        Z_PARAM_STR(dim)
        Z_PARAM_ZVAL(preset)
    ZEND_PARSE_PARAMETERS_END();

    OG_CTX();

    zval spec, p;
    ZVAL_UNDEF(&p);
    array_init(&spec);
    add_assoc_long(&spec, "seed", seed);
    add_assoc_str(&spec, "dimension", dim ? zend_string_copy(dim) : zend_string_init("overworld", 9, 0));

    if (preset && Z_TYPE_P(preset) != IS_NULL) {
        if (Z_TYPE_P(preset) == IS_ARRAY) {
            ZVAL_COPY(&p, preset);
        } else if (Z_TYPE_P(preset) == IS_STRING) {
            zend_string *ps = Z_STR_P(preset);
            if (ZSTR_LEN(ps) > 0 && ZSTR_VAL(ps)[0] == '{') {
                if (!og_json_decode(ZSTR_VAL(ps), ZSTR_LEN(ps), &p) || Z_TYPE(p) != IS_ARRAY) {
                    zval_ptr_dtor(&p);
                    zval_ptr_dtor(&spec);
                    zend_argument_value_error(3, "is not a valid JSON object");
                    RETURN_THROWS();
                }
            } else {
                // Short form: preset name, e.g. "amplified" -> {"type":"amplified"}
                array_init(&p);
                add_assoc_str(&p, "type", zend_string_copy(ps));
            }
        } else {
            zval_ptr_dtor(&spec);
            zend_argument_type_error(3, "must be of type array|string|null, %s given", zend_zval_type_name(preset));
            RETURN_THROWS();
        }
        add_assoc_zval(&spec, "preset", &p);
    }

    zend_string *json = og_json_encode(&spec);
    zval_ptr_dtor(&spec);
    if (!json) {
        og_throw(OGEN_ERR_CONFIG, "generator spec cannot be encoded as JSON");
        RETURN_THROWS();
    }

    /* Same spec -> same handle ID. */
    for (uint32_t i = 0; i < c->nslots; i++) {
        if (zend_string_equals(c->slots[i].spec, json)) {
            zend_long id = c->slots[i].id;
            zend_string_release(json);
            RETURN_LONG(id);
        }
    }

    ogen_generator *g = NULL;
    int rc = ogen_generator_create(c->engine->engine, ZSTR_VAL(json), &g);
    if (rc != OGEN_OK || !g) {
        zend_string_release(json);
        og_throw_status(rc != OGEN_OK ? rc : OGEN_ERR_WORLDGEN, "cannot create generator");
        RETURN_THROWS();
    }

    if (c->nslots == c->cap) {
        c->cap = c->cap ? c->cap * 2 : 4;
        c->slots = safe_erealloc(c->slots, c->cap, sizeof(og_slot), 0);
    }
    og_slot *slot = &c->slots[c->nslots++];
    slot->id = c->next_id++;
    slot->handle = g;
    slot->spec = json;
    RETURN_LONG(slot->id);
}

ZEND_METHOD(OverworldGen_Context, closeGenerator)
{
    zend_long gid;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(gid)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();

    uint32_t idx = (uint32_t)(s - c->slots);
    ogen_generator_destroy(s->handle);
    zend_string_release(s->spec);
    memmove(&c->slots[idx], &c->slots[idx + 1], (c->nslots - idx - 1) * sizeof(og_slot));
    c->nslots--;
}

ZEND_METHOD(OverworldGen_Context, generators)
{
    ZEND_PARSE_PARAMETERS_NONE();
    OG_CTX();

    array_init_size(return_value, c->nslots);
    for (uint32_t i = 0; i < c->nslots; i++) {
        zval spec;
        if (!og_json_decode(ZSTR_VAL(c->slots[i].spec), ZSTR_LEN(c->slots[i].spec), &spec)) {
            zval_ptr_dtor(&spec);
            zval_ptr_dtor(return_value);
            og_throw(OGEN_ERR_CONFIG, "internal: cannot decode stored generator spec");
            RETURN_THROWS();
        }
        add_index_zval(return_value, c->slots[i].id, &spec);
    }
}

ZEND_METHOD(OverworldGen_Context, generate)
{
    zend_long gid, x, z, stage = OGEN_STAGE_FEATURES, flags = 0;

    ZEND_PARSE_PARAMETERS_START(3, 5)
        Z_PARAM_LONG(gid)
        Z_PARAM_LONG(x)
        Z_PARAM_LONG(z)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(stage)
        Z_PARAM_LONG(flags)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();
    if (!og_check_i32(x, 2) || !og_check_i32(z, 3) || !og_check_stage(stage, 4) || !og_check_flags(flags, 5)) {
        RETURN_THROWS();
    }

    ogen_buffer buf = {0};
    int rc = ogen_generate(s->handle, (int32_t)x, (int32_t)z, (int32_t)stage, (uint32_t)flags, &buf);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "generate failed");
        ogen_buffer_free(&buf);
        RETURN_THROWS();
    }
    RETURN_STR(og_buffer_take_string(&buf));
}

ZEND_METHOD(OverworldGen_Context, generateBatch)
{
    zend_long gid, stage = OGEN_STAGE_FEATURES, flags = 0;
    HashTable *coords_ht;

    ZEND_PARSE_PARAMETERS_START(2, 4)
        Z_PARAM_LONG(gid)
        Z_PARAM_ARRAY_HT(coords_ht)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(stage)
        Z_PARAM_LONG(flags)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();
    if (!og_check_stage(stage, 3) || !og_check_flags(flags, 4)) RETURN_THROWS();

    int32_t *coords;
    size_t count;
    if (!og_parse_coords(coords_ht, 2, &coords, &count)) RETURN_THROWS();

    if (c->last_error) {
        zend_string_release(c->last_error);
        c->last_error = NULL;
    }
    if (count == 0) {
        RETURN_EMPTY_ARRAY();
    }

    ogen_buffer *bufs = ecalloc(count, sizeof(ogen_buffer));
    int32_t *status = ecalloc(count, sizeof(int32_t));

    int rc = ogen_generate_batch(s->handle, coords, count, (int32_t)stage, (uint32_t)flags, bufs, status);
    efree(coords);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "generateBatch failed");
        for (size_t i = 0; i < count; i++) ogen_buffer_free(&bufs[i]);
        efree(bufs);
        efree(status);
        RETURN_THROWS();
    }

    /* Save the first batch error message immediately (thread-local, short-lived). */
    const char *note = ogen_last_error();
    if (note && *note) {
        c->last_error = zend_string_init(note, strlen(note), 0);
    }

    array_init_size(return_value, (uint32_t)count);
    zend_try {
        for (size_t i = 0; i < count; i++) {
            if (status[i] == OGEN_OK) {
                ogen_buffer *b = &bufs[i];
                zend_string *str = (b->data && b->len) ? zend_string_init((const char *)b->data, b->len, 0)
                                                       : ZSTR_EMPTY_ALLOC();
                ogen_buffer_free(b);
                add_next_index_str(return_value, str);
            } else {
                ogen_buffer_free(&bufs[i]);
                add_next_index_long(return_value, status[i]);
            }
        }
    } zend_catch {
        for (size_t i = 0; i < count; i++) ogen_buffer_free(&bufs[i]);
        zend_bailout();
    } zend_end_try();

    efree(bufs);
    efree(status);
}

ZEND_METHOD(OverworldGen_Context, prefetch)
{
    zend_long gid, stage = OGEN_STAGE_FEATURES;
    HashTable *coords_ht;

    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_LONG(gid)
        Z_PARAM_ARRAY_HT(coords_ht)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(stage)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();
    if (!og_check_stage(stage, 3)) RETURN_THROWS();

    int32_t *coords;
    size_t count;
    if (!og_parse_coords(coords_ht, 2, &coords, &count)) RETURN_THROWS();
    if (count == 0) return;

    int rc = ogen_prefetch(s->handle, coords, count, (int32_t)stage);
    efree(coords);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "prefetch failed");
        RETURN_THROWS();
    }
}

ZEND_METHOD(OverworldGen_Context, biomeAt)
{
    zend_long gid, x, y, z;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_LONG(gid)
        Z_PARAM_LONG(x)
        Z_PARAM_LONG(y)
        Z_PARAM_LONG(z)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();
    if (!og_check_i32(x, 2) || !og_check_i32(y, 3) || !og_check_i32(z, 4)) RETURN_THROWS();

    uint32_t biome = 0;
    int32_t present = 0;
    int rc = ogen_biome_at(s->handle, (int32_t)x, (int32_t)y, (int32_t)z, &biome, &present);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "biomeAt failed");
        RETURN_THROWS();
    }
    if (!present) RETURN_NULL();
    RETURN_LONG((zend_long)biome);
}

ZEND_METHOD(OverworldGen_Context, resetStore)
{
    zend_long gid;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(gid)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();
    int rc = ogen_generator_reset(s->handle);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "resetStore failed");
        RETURN_THROWS();
    }
}

ZEND_METHOD(OverworldGen_Context, stats)
{
    zend_long gid;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(gid)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();
    ogen_buffer b = {0};
    int rc = ogen_stats_json(s->handle, &b);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "stats failed");
        ogen_buffer_free(&b);
        RETURN_THROWS();
    }
    if (!og_buffer_decode_json(&b, return_value)) RETURN_THROWS();
}

ZEND_METHOD(OverworldGen_Context, lootTables)
{
    zend_long gid, chunk_x, chunk_z;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(gid)
        Z_PARAM_LONG(chunk_x)
        Z_PARAM_LONG(chunk_z)
    ZEND_PARSE_PARAMETERS_END();
    OG_CTX();

    og_slot *s = og_slot_get(c, gid);
    if (!s) RETURN_THROWS();
    if (!og_check_i32(chunk_x, 2) || !og_check_i32(chunk_z, 3)) RETURN_THROWS();
    ogen_buffer b = {0};
    int rc = ogen_chunk_loot_json(s->handle, (int32_t)chunk_x, (int32_t)chunk_z, &b);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "lootTables failed");
        ogen_buffer_free(&b);
        RETURN_THROWS();
    }
    if (!og_buffer_decode_json(&b, return_value)) RETURN_THROWS();
}

/* Shared by palette() and biomes(): decode once, then copy the cached array. */
static void og_cached_json(og_context *c, zval *cache, zval *return_value,
                           int (*fn)(const ogen_engine *, ogen_buffer *), const char *what)
{
    if (Z_TYPE_P(cache) == IS_UNDEF) {
        ogen_buffer b = {0};
        int rc = fn(c->engine->engine, &b);
        if (rc != OGEN_OK) {
            og_throw_status(rc, what);
            ogen_buffer_free(&b);
            return;
        }
        zval tmp;
        if (!og_buffer_decode_json(&b, &tmp)) return;
        ZVAL_COPY_VALUE(cache, &tmp);
    }
    ZVAL_COPY(return_value, cache);
}

ZEND_METHOD(OverworldGen_Context, palette)
{
    ZEND_PARSE_PARAMETERS_NONE();
    OG_CTX();
    og_cached_json(c, &c->palette_cache, return_value, ogen_engine_palette_json, "palette failed");
}

ZEND_METHOD(OverworldGen_Context, paletteJson)
{
    ZEND_PARSE_PARAMETERS_NONE();
    OG_CTX();
    ogen_buffer b = {0};
    int rc = ogen_engine_palette_json(c->engine->engine, &b);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "paletteJson failed");
        ogen_buffer_free(&b);
        RETURN_THROWS();
    }
    RETURN_STR(og_buffer_take_string(&b));
}

ZEND_METHOD(OverworldGen_Context, paletteHash)
{
    ZEND_PARSE_PARAMETERS_NONE();
    OG_CTX();
    uint64_t h = 0;
    int rc = ogen_engine_palette_hash(c->engine->engine, &h);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "paletteHash failed");
        RETURN_THROWS();
    }
    char hex[OG_HASH_HEX_LEN];
    snprintf(hex, sizeof hex, "%016" PRIx64, h);
    RETURN_STRING(hex);
}

ZEND_METHOD(OverworldGen_Context, biomes)
{
    ZEND_PARSE_PARAMETERS_NONE();
    OG_CTX();
    og_cached_json(c, &c->biomes_cache, return_value, ogen_engine_biomes_json, "biomes failed");
}

ZEND_METHOD(OverworldGen_Context, mappingReport)
{
    ZEND_PARSE_PARAMETERS_NONE();
    OG_CTX();
    ogen_buffer b = {0};
    int rc = ogen_engine_mapping_report_json(c->engine->engine, &b);
    if (rc != OGEN_OK) {
        og_throw_status(rc, "mappingReport failed");
        ogen_buffer_free(&b);
        RETURN_THROWS();
    }
    if (!og_buffer_decode_json(&b, return_value)) RETURN_THROWS();
}

ZEND_METHOD(OverworldGen_Context, lastError)
{
    ZEND_PARSE_PARAMETERS_NONE();
    OG_CTX();
    if (c->last_error) {
        RETURN_STR_COPY(c->last_error);
    }
    RETURN_NULL();
}

ZEND_METHOD(OverworldGen_Context, decodeChunk)
{
    char *data;
    size_t len;
    bool expand = false;

    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_STRING(data, len)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(expand)
    ZEND_PARSE_PARAMETERS_END();

    const char *err = og_decode_blob((const unsigned char *)data, len, expand, return_value);
    if (err) {
        og_throw(OGEN_ERR_BLOB, "invalid chunk blob: %s", err);
        RETURN_THROWS();
    }
}

ZEND_METHOD(OverworldGen_Context, version)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_STRING(ogen_version());
}

ZEND_METHOD(OverworldGen_Context, abiVersion)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_LONG((zend_long)ogen_abi_version());
}

static const zend_function_entry og_context_methods[] = {
    ZEND_ME(OverworldGen_Context, __construct,    arginfo_og_construct,       ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, openGenerator,  arginfo_og_openGenerator,   ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, closeGenerator, arginfo_og_closeGenerator,  ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, generators,     arginfo_og_none_array,      ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, generate,       arginfo_og_generate,        ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, generateBatch,  arginfo_og_generateBatch,   ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, prefetch,       arginfo_og_prefetch,        ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, biomeAt,        arginfo_og_biomeAt,         ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, resetStore,     arginfo_og_resetStore,      ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, stats,          arginfo_og_stats,           ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, lootTables,     arginfo_og_lootTables,      ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, palette,        arginfo_og_none_array,      ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, paletteJson,    arginfo_og_none_string,     ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, paletteHash,    arginfo_og_none_string,     ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, biomes,         arginfo_og_none_array,      ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, mappingReport,  arginfo_og_none_array,      ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, lastError,      arginfo_og_lastError,       ZEND_ACC_PUBLIC)
    ZEND_ME(OverworldGen_Context, decodeChunk,    arginfo_og_decodeChunk,     ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    ZEND_ME(OverworldGen_Context, version,        arginfo_og_none_string,     ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    ZEND_ME(OverworldGen_Context, abiVersion,     arginfo_og_none_int,        ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    ZEND_FE_END
};

static ZEND_INI_MH(og_on_persistent_engines)
{
    og_persistent_engines = zend_ini_parse_bool(new_value) ? 1 : 0;
    return SUCCESS;
}

PHP_INI_BEGIN()
    PHP_INI_ENTRY("overworldgen.persistent_engines", "1", PHP_INI_SYSTEM, og_on_persistent_engines)
PHP_INI_END()

#define OG_CONST(ce, name, value) \
    zend_declare_class_constant_long((ce), name, sizeof(name) - 1, (zend_long)(value))

PHP_MINIT_FUNCTION(overworldgen)
{
    if (ogen_abi_version() != OGEN_ABI_VERSION) {
        zend_error(E_WARNING, "overworldgen: ABI mismatch (header %u, library %u)",
                   (unsigned)OGEN_ABI_VERSION, (unsigned)ogen_abi_version());
        return FAILURE;
    }
    REGISTER_INI_ENTRIES();

    zend_class_entry ce;

    INIT_NS_CLASS_ENTRY(ce, "OverworldGen", "Exception", NULL);
    og_ce_exception = zend_register_internal_class_ex(&ce, spl_ce_RuntimeException);
    OG_CONST(og_ce_exception, "ERR_INVALID_ARGUMENT", OGEN_ERR_INVALID_ARGUMENT);
    OG_CONST(og_ce_exception, "ERR_CONFIG",   OGEN_ERR_CONFIG);
    OG_CONST(og_ce_exception, "ERR_MAPPING",  OGEN_ERR_MAPPING);
    OG_CONST(og_ce_exception, "ERR_WORLDGEN", OGEN_ERR_WORLDGEN);
    OG_CONST(og_ce_exception, "ERR_PANIC",    OGEN_ERR_PANIC);
    OG_CONST(og_ce_exception, "ERR_IO",       OGEN_ERR_IO);
    OG_CONST(og_ce_exception, "ERR_BLOB",     OGEN_ERR_BLOB);
    OG_CONST(og_ce_exception, "ERR_OUT_OF_MEMORY", OG_ERR_NOMEM);

    INIT_NS_CLASS_ENTRY(ce, "OverworldGen", "Context", og_context_methods);
    og_ce_context = zend_register_internal_class_ex(&ce, NULL);
    og_ce_context->create_object = og_ctx_create;
    og_ce_context->ce_flags |= ZEND_ACC_FINAL | ZEND_ACC_NO_DYNAMIC_PROPERTIES | ZEND_ACC_NOT_SERIALIZABLE;

    memcpy(&og_ctx_handlers, zend_get_std_object_handlers(), sizeof(zend_object_handlers));
    og_ctx_handlers.offset = XtOffsetOf(og_context, std);
    og_ctx_handlers.free_obj = og_ctx_free;
    og_ctx_handlers.clone_obj = NULL;

    OG_CONST(og_ce_context, "STAGE_BIOMES",   OGEN_STAGE_BIOMES);
    OG_CONST(og_ce_context, "STAGE_TERRAIN",  OGEN_STAGE_TERRAIN);
    OG_CONST(og_ce_context, "STAGE_FEATURES", OGEN_STAGE_FEATURES);
    OG_CONST(og_ce_context, "FLAG_NATIVE_BIOMES", OGEN_FLAG_NATIVE_BIOMES);
    OG_CONST(og_ce_context, "BLOB_FLAG_WATER_LAYER", OG_BLOB_FLAG_WATER);
    OG_CONST(og_ce_context, "BLOB_FLAG_BIOMES_EXPANDED", OG_BLOB_FLAG_BIOMES_EXPANDED);
    OG_CONST(og_ce_context, "ABI_VERSION", OGEN_ABI_VERSION);
    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(overworldgen)
{
    UNREGISTER_INI_ENTRIES();
    og_engines_shutdown();
    return SUCCESS;
}

PHP_RINIT_FUNCTION(overworldgen)
{
#if defined(ZTS) && defined(COMPILE_DL_OVERWORLDGEN)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    return SUCCESS;
}

PHP_MINFO_FUNCTION(overworldgen)
{
    unsigned engines = 0;
    pthread_mutex_lock(&og_engines_lock);
    for (og_engine_entry *e = og_engines; e; e = e->next) engines++;
    pthread_mutex_unlock(&og_engines_lock);

    char abi[32];
    snprintf(abi, sizeof abi, "%u", (unsigned)ogen_abi_version());

    php_info_print_table_start();
    php_info_print_table_row(2, "OverworldGen support", "enabled");
    php_info_print_table_row(2, "Extension version", PHP_OVERWORLDGEN_VERSION);
    php_info_print_table_row(2, "Native library version", ogen_version());
    php_info_print_table_row(2, "Native ABI version", abi);
#ifdef ZTS
    php_info_print_table_row(2, "Thread safety", "enabled (ZTS)");
#else
    php_info_print_table_row(2, "Thread safety", "disabled (NTS)");
#endif
    char n[16];
    snprintf(n, sizeof n, "%u", engines);
    php_info_print_table_row(2, "Cached engines (this process)", n);
    php_info_print_table_end();

    DISPLAY_INI_ENTRIES();
}

static const zend_module_dep og_deps[] = {
    ZEND_MOD_REQUIRED("json")
    ZEND_MOD_END
};

zend_module_entry overworldgen_module_entry = {
    STANDARD_MODULE_HEADER_EX, NULL, og_deps,
    "overworldgen",
    NULL,
    PHP_MINIT(overworldgen),
    PHP_MSHUTDOWN(overworldgen),
    PHP_RINIT(overworldgen),
    NULL,
    PHP_MINFO(overworldgen),
    PHP_OVERWORLDGEN_VERSION,
    STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_OVERWORLDGEN
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(overworldgen)
#endif
