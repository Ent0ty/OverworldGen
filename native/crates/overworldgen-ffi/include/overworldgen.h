/* C ABI of the overworldgen engine; must match crates/overworldgen-ffi/src/lib.rs.
 * 0 = OK, else OGEN_ERR_*; free buffers with ogen_buffer_free(). */
#ifndef OVERWORLDGEN_H
#define OVERWORLDGEN_H

#include <stddef.h>
#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

/* Keep in sync with overworldgen-ffi/src/lib.rs; bump on incompatible changes. */
#define OGEN_ABI_VERSION 1u

/* Status codes (return values, not to be confused with blob error codes). */
enum {
    OGEN_OK                   = 0,
    OGEN_ERR_INVALID_ARGUMENT = 1,
    OGEN_ERR_CONFIG           = 2,
    OGEN_ERR_MAPPING          = 3,
    OGEN_ERR_WORLDGEN         = 4,
    OGEN_ERR_PANIC            = 5,
    OGEN_ERR_IO               = 6,
    OGEN_ERR_BLOB             = 7
};

/* Flags for ogen_generate / ogen_generate_batch. */
enum {
    /* Biomes in native 4x4x4 resolution instead of expanded to 16^3. */
    OGEN_FLAG_NATIVE_BIOMES = 1u << 0
};

/* Generation stages (argument `stage`). */
enum {
    OGEN_STAGE_BIOMES   = 1,
    OGEN_STAGE_TERRAIN  = 2,
    OGEN_STAGE_FEATURES = 3
};

typedef struct ogen_engine    ogen_engine;    /* opaque */
typedef struct ogen_generator ogen_generator; /* opaque */

/* Byte buffer allocated by Rust. Free with ogen_buffer_free() after use. */
typedef struct ogen_buffer {
    uint8_t *data;
    size_t   len;
    size_t   cap;
} ogen_buffer;

/* ABI version of the loaded library. Compare with OGEN_ABI_VERSION. */
uint32_t     ogen_abi_version(void);

/* Crate version as a NUL-terminated string. */
const char  *ogen_version(void);

/* Last error of this thread (empty if none); valid until the next ogen_* call. */
const char  *ogen_last_error(void);

/* Path of the embedded vanilla data (compile-time path of the build machine). */
const char  *ogen_builtin_datapack_dir(void);

/* Frees a buffer supplied by the library. NULL/empty allowed. */
void         ogen_buffer_free(ogen_buffer *buffer);

/* NULL/"" = defaults; expensive, once per process; *out stays NULL on failure. */
int32_t ogen_engine_create(const char *config_json, ogen_engine **out);

/* Destroys the engine. Generators created earlier stay valid. */
void    ogen_engine_destroy(ogen_engine *engine);

/* All Bedrock block states as a JSON array; index = block state ID in blobs. */
int32_t ogen_engine_palette_json(const ogen_engine *engine, ogen_buffer *out);

/* 64-bit fingerprint of the palette (also stored in the blob header). */
int32_t ogen_engine_palette_hash(const ogen_engine *engine, uint64_t *out);

/* Biomes as a JSON array [{java, bedrock}, ...]. */
int32_t ogen_engine_biomes_json(const ogen_engine *engine, ogen_buffer *out);

/* Coverage report of the mapping table as JSON. */
int32_t ogen_engine_mapping_report_json(const ogen_engine *engine, ogen_buffer *out);

/* Shares generator for spec_json ({"seed":42,...}); *out stays NULL on failure. */
int32_t ogen_generator_create(const ogen_engine *engine, const char *spec_json, ogen_generator **out);

/* Destroys the handle; the shared store survives while other handles exist. */
void    ogen_generator_destroy(ogen_generator *generator);

/* Discards the generator's internal chunk store. */
int32_t ogen_generator_reset(const ogen_generator *generator);

/* Returns a ChunkBlob v1; flags: OGEN_FLAG_*; *out empty (NULL/0) on failure. */
int32_t ogen_generate(const ogen_generator *generator,
                      int32_t chunk_x, int32_t chunk_z,
                      int32_t stage, uint32_t flags,
                      ogen_buffer *out);

/* coords has 2*count values (x, z, ...); per-chunk errors are in out_status. */
int32_t ogen_generate_batch(const ogen_generator *generator,
                            const int32_t *coords, size_t count,
                            int32_t stage, uint32_t flags,
                            ogen_buffer *out_buffers, int32_t *out_status);

/* Warms the chunk store in parallel. Returns the first error encountered. */
int32_t ogen_prefetch(const ogen_generator *generator,
                      const int32_t *coords, size_t count,
                      int32_t stage);

/* *out_present = 0 if y is outside the world bounds (then *out_biome = 0). */
int32_t ogen_biome_at(const ogen_generator *generator,
                      int32_t x, int32_t y, int32_t z,
                      uint32_t *out_biome, int32_t *out_present);

/* Generator statistics as JSON. */
int32_t ogen_stats_json(const ogen_generator *generator, ogen_buffer *out);

/* Loot containers of the chunk (x,y,z,table,seed) as a JSON array. */
int32_t ogen_chunk_loot_json(const ogen_generator *generator, int32_t chunk_x, int32_t chunk_z, ogen_buffer *out);

#ifdef __cplusplus
} /* extern "C" */
#endif

#endif /* OVERWORLDGEN_H */
