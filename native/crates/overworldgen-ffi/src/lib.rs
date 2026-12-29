//! Stable C ABI for `overworldgen`; must match `include/overworldgen.h` (panics are caught).

#![allow(non_camel_case_types, clippy::missing_safety_doc)]

use std::cell::RefCell;
use std::ffi::{CStr, CString, c_char, c_int};
use std::mem::ManuallyDrop;
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::OnceLock;

use overworldgen::blob::{self, BlobOptions};
use overworldgen::{ChunkCoord, Engine, EngineConfig, Error, Generator, GeneratorSpec, Stage};

/// ABI version. Incremented on every incompatible change.
pub const OGEN_ABI_VERSION: u32 = 1;

pub const OGEN_OK: c_int = 0;
pub const OGEN_ERR_INVALID_ARGUMENT: c_int = 1;
pub const OGEN_ERR_CONFIG: c_int = 2;
pub const OGEN_ERR_MAPPING: c_int = 3;
pub const OGEN_ERR_WORLDGEN: c_int = 4;
pub const OGEN_ERR_PANIC: c_int = 5;
pub const OGEN_ERR_IO: c_int = 6;
pub const OGEN_ERR_BLOB: c_int = 7;

/// Blob flag: biomes at native 4×4×4 resolution instead of expanded to 16³.
pub const OGEN_FLAG_NATIVE_BIOMES: u32 = 1;

/// Opaque engine handle.
pub struct ogen_engine(Engine);
/// Opaque generator handle.
pub struct ogen_generator(Generator);

/// Byte buffer allocated by Rust.
#[repr(C)]
pub struct ogen_buffer {
    pub data: *mut u8,
    pub len: usize,
    pub cap: usize,
}

impl ogen_buffer {
    const EMPTY: ogen_buffer = ogen_buffer { data: std::ptr::null_mut(), len: 0, cap: 0 };

    fn from_vec(value: Vec<u8>) -> Self {
        let mut value = ManuallyDrop::new(value);
        Self { data: value.as_mut_ptr(), len: value.len(), cap: value.capacity() }
    }
}

struct Failure {
    code: c_int,
    message: String,
}

impl Failure {
    fn invalid(message: impl Into<String>) -> Self {
        Self { code: OGEN_ERR_INVALID_ARGUMENT, message: message.into() }
    }
}

impl From<Error> for Failure {
    fn from(e: Error) -> Self {
        let code = match &e {
            Error::Config(_) => OGEN_ERR_CONFIG,
            Error::Mapping(_) => OGEN_ERR_MAPPING,
            Error::Worldgen(_) => OGEN_ERR_WORLDGEN,
            Error::Panic(_) => OGEN_ERR_PANIC,
            Error::Blob(_) => OGEN_ERR_BLOB,
            Error::Io(_) => OGEN_ERR_IO,
        };
        Self { code, message: e.to_string() }
    }
}

thread_local! {
    static LAST_ERROR: RefCell<CString> = RefCell::new(CString::default());
}

fn set_last_error(message: &str) {
    let sanitized = message.replace('\0', " ");
    LAST_ERROR.with(|slot| *slot.borrow_mut() = CString::new(sanitized).unwrap_or_default());
}

fn panic_text(payload: &(dyn std::any::Any + Send)) -> String {
    if let Some(s) = payload.downcast_ref::<&str>() {
        (*s).to_owned()
    } else if let Some(s) = payload.downcast_ref::<String>() {
        s.clone()
    } else {
        "unknown panic".to_owned()
    }
}

/// Runs `f`, translating errors/panics into status codes; `Ok(Some(note))` sets the last-error note.
fn guard_note(f: impl FnOnce() -> Result<Option<String>, Failure>) -> c_int {
    match catch_unwind(AssertUnwindSafe(f)) {
        Ok(Ok(note)) => {
            set_last_error(note.as_deref().unwrap_or(""));
            OGEN_OK
        }
        Ok(Err(failure)) => {
            set_last_error(&failure.message);
            failure.code
        }
        Err(payload) => {
            set_last_error(&format!("panic: {}", panic_text(payload.as_ref())));
            OGEN_ERR_PANIC
        }
    }
}

fn guard(f: impl FnOnce() -> Result<(), Failure>) -> c_int {
    guard_note(|| f().map(|()| None))
}

unsafe fn str_arg<'a>(ptr: *const c_char, name: &str) -> Result<&'a str, Failure> {
    if ptr.is_null() {
        return Err(Failure::invalid(format!("{name} is null")));
    }
    // SAFETY: caller guarantees a valid NUL-terminated string.
    unsafe { CStr::from_ptr(ptr) }
        .to_str()
        .map_err(|_| Failure::invalid(format!("{name} is not valid UTF-8")))
}

unsafe fn handle<'a, T>(ptr: *const T, name: &str) -> Result<&'a T, Failure> {
    // SAFETY: caller guarantees a live handle returned by `ogen_*_create`.
    unsafe { ptr.as_ref() }.ok_or_else(|| Failure::invalid(format!("{name} is null")))
}

unsafe fn out_ref<'a, T>(ptr: *mut T, name: &str) -> Result<&'a mut T, Failure> {
    // SAFETY: caller guarantees a writable pointer.
    unsafe { ptr.as_mut() }.ok_or_else(|| Failure::invalid(format!("{name} is null")))
}

fn stage_arg(stage: i32) -> Result<Stage, Failure> {
    u8::try_from(stage)
        .ok()
        .and_then(Stage::from_u8)
        .ok_or_else(|| Failure::invalid(format!("invalid stage {stage} (1=biomes, 2=terrain, 3=features)")))
}

fn blob_options(flags: u32) -> BlobOptions {
    BlobOptions { expand_biomes: flags & OGEN_FLAG_NATIVE_BIOMES == 0 }
}

/// ABI version of the loaded library (compare with `OGEN_ABI_VERSION` in the header!).
#[unsafe(no_mangle)]
pub extern "C" fn ogen_abi_version() -> u32 {
    OGEN_ABI_VERSION
}

/// Crate version as a static string.
#[unsafe(no_mangle)]
pub extern "C" fn ogen_version() -> *const c_char {
    concat!(env!("CARGO_PKG_VERSION"), "\0").as_ptr().cast()
}

/// Last error of this thread; valid until the next `ogen_*` call on the same thread.
#[unsafe(no_mangle)]
pub extern "C" fn ogen_last_error() -> *const c_char {
    LAST_ERROR.with(|slot| slot.borrow().as_ptr())
}

/// Path of the embedded vanilla data (compile-time path of the build machine).
#[unsafe(no_mangle)]
pub extern "C" fn ogen_builtin_datapack_dir() -> *const c_char {
    static PATH: OnceLock<CString> = OnceLock::new();
    PATH.get_or_init(|| CString::new(Engine::builtin_datapack_dir()).unwrap_or_default()).as_ptr()
}

/// Frees a buffer returned by Rust and resets it to empty. `NULL` and empty buffers are allowed.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_buffer_free(buffer: *mut ogen_buffer) {
    // SAFETY: pointer is null or points to a buffer filled by this library.
    let Some(buffer) = (unsafe { buffer.as_mut() }) else { return };
    if !buffer.data.is_null() {
        // SAFETY: data/len/cap come from `ogen_buffer::from_vec`.
        drop(unsafe { Vec::from_raw_parts(buffer.data, buffer.len, buffer.cap) });
    }
    *buffer = ogen_buffer::EMPTY;
}

/// Creates the engine from JSON config (`NULL`/empty = defaults); call once per process.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_engine_create(config_json: *const c_char, out: *mut *mut ogen_engine) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `out` is writable and non-null.
        let out = unsafe { out_ref(out, "out") }?;
        *out = std::ptr::null_mut();
        // SAFETY: non-null `config_json` is a valid NUL-terminated string.
        let json = if config_json.is_null() { "" } else { unsafe { str_arg(config_json, "config_json") }? };
        let engine = Engine::new(EngineConfig::from_json(json)?)?;
        *out = Box::into_raw(Box::new(ogen_engine(engine)));
        Ok(())
    })
}

/// Destroys the engine. Generators created earlier remain valid.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_engine_destroy(engine: *mut ogen_engine) {
    if !engine.is_null() {
        // SAFETY: handle was returned by `ogen_engine_create`.
        if let Err(payload) = catch_unwind(AssertUnwindSafe(|| drop(unsafe { Box::from_raw(engine) }))) {
            set_last_error(&format!("panic: {}", panic_text(payload.as_ref())));
        }
    }
}

fn json_out(out: *mut ogen_buffer, json: String) -> Result<(), Failure> {
    // SAFETY: caller guarantees `out` is writable and non-null.
    let out = unsafe { out_ref(out, "out") }?;
    *out = ogen_buffer::from_vec(json.into_bytes());
    Ok(())
}

/// All Bedrock block states as JSON array `[{"name":…,"states":{…}}, …]`; the index is the ID in the blobs.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_engine_palette_json(engine: *const ogen_engine, out: *mut ogen_buffer) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `engine` is a live engine handle.
        let engine = unsafe { handle(engine, "engine") }?;
        let json = engine.0.palette().to_json()?;
        json_out(out, json)
    })
}

/// 64-bit fingerprint of the palette (also stored in the blob header).
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_engine_palette_hash(engine: *const ogen_engine, out: *mut u64) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `engine` is a live engine handle.
        let engine = unsafe { handle(engine, "engine") }?;
        // SAFETY: caller guarantees `out` is writable and non-null.
        *unsafe { out_ref(out, "out") }? = engine.0.palette().hash();
        Ok(())
    })
}

/// Biomes as JSON `[{"java":"minecraft:plains","bedrock":1}, …]`.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_engine_biomes_json(engine: *const ogen_engine, out: *mut ogen_buffer) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `engine` is a live engine handle.
        let engine = unsafe { handle(engine, "engine") }?;
        let json = engine.0.mapper().biomes_json()?;
        json_out(out, json)
    })
}

/// Mapping table coverage report as JSON (including `missing_states`).
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_engine_mapping_report_json(engine: *const ogen_engine, out: *mut ogen_buffer) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `engine` is a live engine handle.
        let engine = unsafe { handle(engine, "engine") }?;
        let json = serde_json::to_string(engine.0.mapping_report())
            .map_err(|e| Failure { code: OGEN_ERR_MAPPING, message: e.to_string() })?;
        json_out(out, json)
    })
}

/// Creates or shares a generator for `spec_json`.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_generator_create(
    engine: *const ogen_engine,
    spec_json: *const c_char,
    out: *mut *mut ogen_generator,
) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `out` is writable and non-null.
        let out = unsafe { out_ref(out, "out") }?;
        *out = std::ptr::null_mut();
        // SAFETY: caller guarantees `engine` is a live engine handle.
        let engine = unsafe { handle(engine, "engine") }?;
        // SAFETY: caller guarantees `spec_json` is a valid NUL-terminated string.
        let spec = GeneratorSpec::from_json(unsafe { str_arg(spec_json, "spec_json") }?)?;
        *out = Box::into_raw(Box::new(ogen_generator(engine.0.generator(spec)?)));
        Ok(())
    })
}

#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_generator_destroy(generator: *mut ogen_generator) {
    if !generator.is_null() {
        // SAFETY: handle was returned by `ogen_generator_create`.
        if let Err(payload) = catch_unwind(AssertUnwindSafe(|| drop(unsafe { Box::from_raw(generator) }))) {
            set_last_error(&format!("panic: {}", panic_text(payload.as_ref())));
        }
    }
}

/// Discards the internal chunk store (frees memory).
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_generator_reset(generator: *const ogen_generator) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `generator` is a live generator handle.
        unsafe { handle(generator, "generator") }?.0.reset_store()?;
        Ok(())
    })
}

/// Generates a chunk (`stage`: 1 Biomes, 2 Terrain, 3 Features) and returns a `ChunkBlob v1`.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_generate(
    generator: *const ogen_generator,
    chunk_x: i32,
    chunk_z: i32,
    stage: i32,
    flags: u32,
    out: *mut ogen_buffer,
) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `out` is writable and non-null.
        let out = unsafe { out_ref(out, "out") }?;
        *out = ogen_buffer::EMPTY;
        // SAFETY: caller guarantees `generator` is a live generator handle.
        let generator = unsafe { handle(generator, "generator") }?;
        let chunk = generator.0.generate(ChunkCoord::new(chunk_x, chunk_z), stage_arg(stage)?)?;
        *out = ogen_buffer::from_vec(blob::encode(&chunk, blob_options(flags)));
        Ok(())
    })
}

unsafe fn coords_arg(coords: *const i32, count: usize) -> Result<Vec<ChunkCoord>, Failure> {
    if count == 0 {
        return Ok(Vec::new());
    }
    if coords.is_null() {
        return Err(Failure::invalid("coords is null"));
    }
    // SAFETY: caller guarantees 2*count valid i32 values (x, z, x, z, …).
    let raw = unsafe { std::slice::from_raw_parts(coords, count.checked_mul(2).ok_or_else(|| Failure::invalid("count overflow"))?) };
    Ok(raw.as_chunks::<2>().0.iter().map(|&[x, z]| ChunkCoord::new(x, z)).collect())
}

/// Generates `count` chunks in parallel from `2*count` coordinates (x, z, …).
/// Per-chunk errors are in `out_status`; the return value validates arguments.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_generate_batch(
    generator: *const ogen_generator,
    coords: *const i32,
    count: usize,
    stage: i32,
    flags: u32,
    out_buffers: *mut ogen_buffer,
    out_status: *mut i32,
) -> c_int {
    guard_note(|| {
        // SAFETY: caller guarantees `generator` is a live generator handle.
        let generator = unsafe { handle(generator, "generator") }?;
        let stage = stage_arg(stage)?;
        // SAFETY: caller guarantees 2*count valid i32 values (x, z, x, z, …).
        let coords = unsafe { coords_arg(coords, count) }?;
        if count > 0 && (out_buffers.is_null() || out_status.is_null()) {
            return Err(Failure::invalid("out_buffers/out_status is null"));
        }
        let results = generator.0.generate_batch(&coords, stage);
        let options = blob_options(flags);
        let mut first_error: Option<String> = None;
        for (i, result) in results.into_iter().enumerate() {
            // SAFETY: i < count; caller guarantees capacity for `count` entries.
            let (buffer, status) = unsafe { (&mut *out_buffers.add(i), &mut *out_status.add(i)) };
            match result {
                Ok(chunk) => {
                    *buffer = ogen_buffer::from_vec(blob::encode(&chunk, options));
                    *status = OGEN_OK;
                }
                Err(e) => {
                    *buffer = ogen_buffer::EMPTY;
                    let failure = Failure::from(e);
                    *status = failure.code;
                    first_error.get_or_insert(failure.message);
                }
            }
        }
        Ok(first_error)
    })
}

/// Warms the chunk store in parallel; returns the first error code.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_prefetch(
    generator: *const ogen_generator,
    coords: *const i32,
    count: usize,
    stage: i32,
) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `generator` is a live generator handle.
        let generator = unsafe { handle(generator, "generator") }?;
        let stage = stage_arg(stage)?;
        // SAFETY: caller guarantees 2*count valid i32 values (x, z, x, z, …).
        let coords = unsafe { coords_arg(coords, count) }?;
        for result in generator.0.prefetch(&coords, stage) {
            result?;
        }
        Ok(())
    })
}

/// Bedrock biome ID at block `(x, y, z)`. `*out_present` is 0 when `y` is outside world bounds.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_biome_at(
    generator: *const ogen_generator,
    x: i32,
    y: i32,
    z: i32,
    out_biome: *mut u32,
    out_present: *mut i32,
) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `generator` is a live generator handle.
        let generator = unsafe { handle(generator, "generator") }?;
        // SAFETY: caller guarantees `out_biome` is writable and non-null.
        let out_biome = unsafe { out_ref(out_biome, "out_biome") }?;
        // SAFETY: caller guarantees `out_present` is writable and non-null.
        let out_present = unsafe { out_ref(out_present, "out_present") }?;
        match generator.0.biome_at(x, y, z)? {
            Some(id) => {
                *out_biome = id;
                *out_present = 1;
            }
            None => {
                *out_biome = 0;
                *out_present = 0;
            }
        }
        Ok(())
    })
}

/// Generator statistics as JSON.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_stats_json(generator: *const ogen_generator, out: *mut ogen_buffer) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `generator` is a live generator handle.
        let generator = unsafe { handle(generator, "generator") }?;
        let json = serde_json::to_string(&generator.0.stats())
            .map_err(|e| Failure { code: OGEN_ERR_PANIC, message: e.to_string() })?;
        json_out(out, json)
    })
}

/// Loot containers of a chunk as a JSON array.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn ogen_chunk_loot_json(
    generator: *const ogen_generator,
    chunk_x: i32,
    chunk_z: i32,
    out: *mut ogen_buffer,
) -> c_int {
    guard(|| {
        // SAFETY: caller guarantees `generator` is a live generator handle.
        let generator = unsafe { handle(generator, "generator") }?;
        let entries = generator
            .0
            .loot_tables(ChunkCoord { x: chunk_x, z: chunk_z })
            .map_err(Failure::from)?;
        let json = serde_json::to_string(&entries)
            .map_err(|e| Failure { code: OGEN_ERR_PANIC, message: e.to_string() })?;
        json_out(out, json)
    })
}