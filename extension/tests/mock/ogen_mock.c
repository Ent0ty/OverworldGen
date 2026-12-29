/* Mock C ABI for the phpt tests (no Rust build); returns a minimal ChunkBlob v1. */
#include <stdlib.h>
#include <string.h>
#include <stdio.h>
#include "overworldgen.h"

static __thread char og_err[256];

static void og_set_error(const char *m)
{
    snprintf(og_err, sizeof og_err, "%s", m);
}

struct ogen_engine { int dummy; };
struct ogen_generator { int dummy; };

uint32_t ogen_abi_version(void)
{
    return OGEN_ABI_VERSION;
}

const char *ogen_version(void)
{
    return "0.0.0-mock";
}

const char *ogen_last_error(void)
{
    return og_err;
}

const char *ogen_builtin_datapack_dir(void)
{
    return "";
}

void ogen_buffer_free(ogen_buffer *b)
{
    if (!b) {
        return;
    }
    free(b->data);
    b->data = NULL;
    b->len = 0;
    b->cap = 0;
}

static void og_buffer_put(ogen_buffer *out, const char *s)
{
    out->len = strlen(s);
    out->cap = out->len;
    out->data = malloc(out->len ? out->len : 1);
    memcpy(out->data, s, out->len);
}

int32_t ogen_engine_create(const char *cfg, ogen_engine **out)
{
    og_err[0] = 0;
    *out = NULL;
    if (cfg && strstr(cfg, "\"worker_threads\":0")) {
        og_set_error("worker_threads must be at least 1");
        return OGEN_ERR_CONFIG;
    }
    *out = calloc(1, sizeof(ogen_engine));
    return OGEN_OK;
}

void ogen_engine_destroy(ogen_engine *e)
{
    free(e);
}

int32_t ogen_engine_palette_json(const ogen_engine *e, ogen_buffer *out)
{
    (void)e;
    og_buffer_put(out, "[{\"name\":\"minecraft:air\",\"states\":{}},{\"name\":\"minecraft:stone\",\"states\":{}}]");
    return 0;
}

int32_t ogen_engine_palette_hash(const ogen_engine *e, uint64_t *out)
{
    (void)e;
    *out = 0x1122334455667788ULL;
    return 0;
}

int32_t ogen_engine_biomes_json(const ogen_engine *e, ogen_buffer *out)
{
    (void)e;
    og_buffer_put(out, "[{\"java\":\"minecraft:plains\",\"bedrock\":1}]");
    return 0;
}

int32_t ogen_engine_mapping_report_json(const ogen_engine *e, ogen_buffer *out)
{
    (void)e;
    og_buffer_put(out, "{\"java_states\":2,\"mapped_states\":2,\"missing_states\":[]}");
    return 0;
}

int32_t ogen_generator_create(const ogen_engine *e, const char *spec, ogen_generator **out)
{
    (void)e;
    og_err[0] = 0;
    *out = NULL;
    if (!strstr(spec, "\"seed\"")) {
        og_set_error("seed missing");
        return OGEN_ERR_CONFIG;
    }
    if (strstr(spec, "\"nether\"") && strstr(spec, "\"preset\"")) {
        og_set_error("presets only apply to the overworld");
        return OGEN_ERR_CONFIG;
    }
    *out = calloc(1, sizeof(ogen_generator));
    return 0;
}

void ogen_generator_destroy(ogen_generator *g)
{
    free(g);
}

int32_t ogen_generator_reset(const ogen_generator *g)
{
    (void)g;
    return 0;
}

static void og_put_u16_le(unsigned char *p, unsigned v)
{
    p[0] = v;
    p[1] = v >> 8;
}

static void og_put_u32_le(unsigned char *p, uint32_t v)
{
    for (int i = 0; i < 4; i++) {
        p[i] = v >> (8 * i);
    }
}

int32_t ogen_generate(const ogen_generator *g, int32_t cx, int32_t cz, int32_t stage, uint32_t flags, ogen_buffer *out)
{
    (void)g;
    og_err[0] = 0;
    memset(out, 0, sizeof *out);
    if (cx == 1000) {
        og_set_error("mock: chunk 1000 fails");
        return OGEN_ERR_WORLDGEN;
    }
    int native = flags & OGEN_FLAG_NATIVE_BIOMES;
    size_t n = 32 + 4 + 8 + 8;
    unsigned char *b = calloc(1, n);
    memcpy(b, "OGB1", 4);
    og_put_u16_le(b + 4, 1);
    og_put_u16_le(b + 6, native ? 0 : 2);
    og_put_u32_le(b + 8, cx);
    og_put_u32_le(b + 12, cz);
    og_put_u32_le(b + 16, 0);
    og_put_u16_le(b + 20, 1);
    b[22] = (unsigned char)stage;
    og_put_u32_le(b + 24, 0x55667788);
    og_put_u32_le(b + 28, 0x11223344);
    unsigned char *s = b + 32;
    og_put_u16_le(s, 0);
    s[2] = 1;
    s += 4;
    s[0] = 0;
    og_put_u16_le(s + 2, 1);
    og_put_u32_le(s + 4, 1);
    s += 8;
    s[0] = 0;
    og_put_u16_le(s + 2, 1);
    og_put_u32_le(s + 4, 1);
    out->data = b;
    out->len = n;
    out->cap = n;
    return 0;
}

int32_t ogen_generate_batch(const ogen_generator *g, const int32_t *coords, size_t count, int32_t stage,
                            uint32_t flags, ogen_buffer *bufs, int32_t *status)
{
    og_err[0] = 0;
    char first[256] = "";
    for (size_t i = 0; i < count; i++) {
        status[i] = ogen_generate(g, coords[2 * i], coords[2 * i + 1], stage, flags, &bufs[i]);
        if (status[i] && !first[0]) {
            snprintf(first, sizeof first, "%s", og_err);
        }
    }
    og_set_error(first);
    return 0;
}

int32_t ogen_prefetch(const ogen_generator *g, const int32_t *c, size_t n, int32_t stage)
{
    (void)g;
    (void)c;
    (void)n;
    (void)stage;
    return 0;
}

int32_t ogen_biome_at(const ogen_generator *g, int32_t x, int32_t y, int32_t z, uint32_t *b, int32_t *p)
{
    (void)g;
    (void)x;
    (void)z;
    *b = y >= 0 && y < 16 ? 1 : 0;
    *p = y >= 0 && y < 16;
    return 0;
}

int32_t ogen_stats_json(const ogen_generator *g, ogen_buffer *out)
{
    (void)g;
    og_buffer_put(out, "{\"requests\":0,\"errors\":0,\"panics\":0}");
    return 0;
}

int32_t ogen_chunk_loot_json(const ogen_generator *g, int32_t cx, int32_t cz, ogen_buffer *out)
{
    (void)g;
    (void)cx;
    (void)cz;
    og_buffer_put(out, "[]");
    return 0;
}
