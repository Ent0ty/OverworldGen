//! A generator = one chunk store for (seed, dimension, preset).

use std::collections::{HashMap, VecDeque};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::atomic::{AtomicBool, AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, PoisonError, RwLock};
use std::time::Instant;

use chunkgen::{ChunkPos, ChunkView, Worldgen, WorldgenBuilder, WorldPreset};
use serde::Serialize;
use shulkr::util::Key;

use crate::chunk::Chunk;
use crate::convert::{CropRange, build_chunk};
use crate::engine::{EngineShared, panic_message};
use crate::error::{Error, Result};
use crate::layout::SECTION_SIZE;
use crate::spec::GeneratorSpec;
use crate::types::{ChunkCoord, Stage};

/// Loot metadata of a generated container (e.g. chest or barrel).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ChunkLootTable {
    pub x: i32,
    pub y: i32,
    pub z: i32,
    pub table: String,
    pub seed: Option<i64>,
}

/// Snapshot of a generator's counters.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
pub struct GeneratorStats {
    /// Successful requests (all stages).
    pub requests: u64,
    pub biomes_requests: u64,
    pub terrain_requests: u64,
    pub features_requests: u64,
    pub errors: u64,
    pub panics: u64,
    /// How often the internal chunk store was discarded and rebuilt.
    pub store_recycles: u64,
    /// Sum of wall time of all successful requests (µs, across all threads).
    pub total_micros: u64,
}

const LOOT_CACHE_CAPACITY: usize = 4096;

/// Bounded loot metadata cache that survives store recycling.
#[derive(Default)]
struct LootCache {
    entries: HashMap<ChunkCoord, Vec<ChunkLootTable>>,
    order: VecDeque<ChunkCoord>,
}

#[derive(Default)]
struct Counters {
    requests: AtomicU64,
    biomes: AtomicU64,
    terrain: AtomicU64,
    features: AtomicU64,
    errors: AtomicU64,
    panics: AtomicU64,
    recycles: AtomicU64,
    micros: AtomicU64,
}

pub(crate) struct GeneratorInner {
    shared: Arc<EngineShared>,
    spec: GeneratorSpec,
    crop: CropRange,
    /// Current chunkgen store; replaced atomically on recycling.
    store: RwLock<Worldgen>,
    since_recycle: AtomicU64,
    recycling: AtomicBool,
    loot_cache: Mutex<LootCache>,
    counters: Counters,
}

impl GeneratorInner {
    pub(crate) fn new(shared: Arc<EngineShared>, spec: GeneratorSpec) -> Result<Arc<Self>> {
        let preset = spec.preset.to_world_preset()?;
        let dimension = spec.dimension.key()?;
        let crop = if shared.config.crop_to_bedrock_height { spec.dimension.bedrock_range() } else { None };
        let store = Self::build_store(&shared, spec.seed, &dimension, &preset)?;
        Ok(Arc::new(Self {
            shared,
            spec,
            crop,
            store: RwLock::new(store),
            since_recycle: AtomicU64::new(0),
            recycling: AtomicBool::new(false),
            loot_cache: Mutex::new(LootCache::default()),
            counters: Counters::default(),
        }))
    }

    fn build_store(shared: &EngineShared, seed: i64, dimension: &Key, preset: &WorldPreset) -> Result<Worldgen> {
        let built = catch_unwind(AssertUnwindSafe(|| {
            WorldgenBuilder::new()
                .with_seed(seed)
                .with_dimension(dimension.clone())
                .with_datapack(shared.datapack.clone())
                .with_preset(preset.clone())
                .build()
        }));
        match built {
            Ok(result) => Ok(result?),
            Err(payload) => Err(Error::Panic(panic_message(payload.as_ref()))),
        }
    }

    /// Replaces the store with an empty one, keeping the generator.
    fn recycle(&self) -> Result<()> {
        let fresh = self
            .store
            .read()
            .unwrap_or_else(PoisonError::into_inner)
            .with_fresh_store();
        *self.store.write().unwrap_or_else(PoisonError::into_inner) = fresh;
        self.since_recycle.store(0, Ordering::Relaxed);
        self.counters.recycles.fetch_add(1, Ordering::Relaxed);
        Ok(())
    }

    fn remember_loot(&self, coord: ChunkCoord, entries: Vec<ChunkLootTable>) {
        let mut cache = self.loot_cache.lock().unwrap_or_else(PoisonError::into_inner);
        if cache.entries.insert(coord, entries).is_none() {
            cache.order.push_back(coord);
            while cache.order.len() > LOOT_CACHE_CAPACITY {
                if let Some(oldest) = cache.order.pop_front() {
                    cache.entries.remove(&oldest);
                }
            }
        }
    }

    fn cached_loot(&self, coord: ChunkCoord) -> Option<Vec<ChunkLootTable>> {
        self.loot_cache
            .lock()
            .unwrap_or_else(PoisonError::into_inner)
            .entries
            .get(&coord)
            .cloned()
    }

    /// Reads a generated chunk without generating or recycling.
    fn read_existing_chunk<T>(
        &self,
        coord: ChunkCoord,
        stage: Stage,
        read: impl FnOnce(&ChunkView<'_>) -> T,
    ) -> Result<Option<T>> {
        let store = self.store.read().unwrap_or_else(PoisonError::into_inner).clone();
        let outcome = catch_unwind(AssertUnwindSafe(|| {
            store.read_existing(ChunkPos::new(coord.x, coord.z), stage.status(), read)
        }));
        match outcome {
            Ok(value) => Ok(value),
            Err(payload) => {
                self.counters.panics.fetch_add(1, Ordering::Relaxed);
                if let Err(e) = self.recycle() {
                    tracing::error!("cannot rebuild chunk store after panic: {e}");
                }
                Err(Error::Panic(panic_message(payload.as_ref())))
            }
        }
    }

    fn maybe_recycle(&self) {
        let Some(limit) = self.shared.config.store_recycle_after else { return };
        let n = self.since_recycle.fetch_add(1, Ordering::Relaxed) + 1;
        if n >= limit
            && self
                .recycling
                .compare_exchange(false, true, Ordering::AcqRel, Ordering::Acquire)
                .is_ok()
        {
            if let Err(e) = self.recycle() {
                tracing::warn!("chunk store recycling failed: {e}");
            }
            self.recycling.store(false, Ordering::Release);
        }
    }

    /// Runs `read` on the generated chunk; a chunkgen panic discards the store.
    fn with_chunk<T>(
        &self,
        coord: ChunkCoord,
        stage: Stage,
        read: impl FnOnce(&ChunkView<'_>) -> T,
    ) -> Result<T> {
        let start = Instant::now();
        let store = self.store.read().unwrap_or_else(PoisonError::into_inner).clone();
        let outcome = catch_unwind(AssertUnwindSafe(|| {
            store.generate(ChunkPos::new(coord.x, coord.z), stage.status(), read)
        }));
        match outcome {
            Ok(Ok(value)) => {
                let c = &self.counters;
                c.requests.fetch_add(1, Ordering::Relaxed);
                match stage {
                    Stage::Biomes => c.biomes.fetch_add(1, Ordering::Relaxed),
                    Stage::Terrain => c.terrain.fetch_add(1, Ordering::Relaxed),
                    Stage::Features => c.features.fetch_add(1, Ordering::Relaxed),
                };
                c.micros.fetch_add(
                    u64::try_from(start.elapsed().as_micros()).unwrap_or(u64::MAX),
                    Ordering::Relaxed,
                );
                self.maybe_recycle();
                Ok(value)
            }
            Ok(Err(e)) => {
                self.counters.errors.fetch_add(1, Ordering::Relaxed);
                Err(e.into())
            }
            Err(payload) => {
                self.counters.panics.fetch_add(1, Ordering::Relaxed);
                // After a panic, chunkgen locks/state may be inconsistent.
                if let Err(e) = self.recycle() {
                    tracing::error!("cannot rebuild chunk store after panic: {e}");
                }
                Err(Error::Panic(panic_message(payload.as_ref())))
            }
        }
    }
}

/// Generates chunks for a fixed (seed, dimension, preset); cloneable and thread-safe.
#[derive(Clone)]
pub struct Generator {
    inner: Arc<GeneratorInner>,
}

fn extract_loot_tables(view: &ChunkView<'_>) -> Vec<ChunkLootTable> {
    let Some(tables) = view.loot_tables_if_any() else {
        return Vec::new();
    };
    let mut entries: Vec<ChunkLootTable> = tables
        .iter()
        .map(|(pos, entry)| ChunkLootTable {
            x: pos.x(),
            y: pos.y(),
            z: pos.z(),
            table: entry.table.clone(),
            seed: entry.seed,
        })
        .collect();
    entries.sort_by_key(|e| (e.x, e.y, e.z));
    entries
}

impl Generator {
    pub(crate) fn from_inner(inner: Arc<GeneratorInner>) -> Self {
        Self { inner }
    }

    pub fn spec(&self) -> &GeneratorSpec {
        &self.inner.spec
    }

    /// Generates an independent copy up to `stage`; `Features` resolves neighbours
    /// and yields a final chunk.
    pub fn generate(&self, coord: ChunkCoord, stage: Stage) -> Result<Chunk> {
        let mapper = &self.inner.shared.mapper;
        let crop = self.inner.crop;
        let (chunk, loot) = self.inner.with_chunk(coord, stage, |view| {
            let chunk = build_chunk(view, mapper, stage, crop);
            let loot = if stage == Stage::Features {
                Some(extract_loot_tables(view))
            } else {
                None
            };
            (chunk, loot)
        })?;
        if let Some(entries) = loot {
            self.inner.remember_loot(coord, entries);
        }
        Ok(chunk)
    }

    /// Generates chunks in parallel; errors are isolated per chunk.
    pub fn generate_batch(&self, coords: &[ChunkCoord], stage: Stage) -> Vec<Result<Chunk>> {
        self.run_parallel(coords, |c| self.generate(c, stage))
    }

    /// Warms the chunk store without copying data.
    pub fn prefetch(&self, coords: &[ChunkCoord], stage: Stage) -> Vec<Result<()>> {
        self.run_parallel(coords, |c| self.inner.with_chunk(c, stage, |_| ()))
    }

    /// Bedrock biome ID at world position `(x, y, z)`; only generates biomes.
    pub fn biome_at(&self, x: i32, y: i32, z: i32) -> Result<Option<u32>> {
        let coord = ChunkCoord::from_block(x, z);
        let (rx, rz) = (x.rem_euclid(SECTION_SIZE as i32) as usize, z.rem_euclid(SECTION_SIZE as i32) as usize);
        let mapper = &self.inner.shared.mapper;
        self.inner.with_chunk(coord, Stage::Biomes, |view| {
            let ry = usize::try_from(y - view.min_y()).ok()?;
            view.get_relative_biome(rx, ry, rz).map(|id| mapper.biome(id))
        })
    }

    /// Loot containers collected during feature generation.
    /// Only reads cached or generated chunks; never generates or recycles.
    pub fn loot_tables(&self, coord: ChunkCoord) -> Result<Vec<ChunkLootTable>> {
        if let Some(entries) = self.inner.cached_loot(coord) {
            return Ok(entries);
        }
        if let Some(entries) =
            self.inner.read_existing_chunk(coord, Stage::Features, extract_loot_tables)?
        {
            self.inner.remember_loot(coord, entries.clone());
            return Ok(entries);
        }
        Err(Error::Worldgen(chunkgen::Error::NotReady(ChunkPos::new(coord.x, coord.z))))
    }

    pub fn stats(&self) -> GeneratorStats {
        let c = &self.inner.counters;
        GeneratorStats {
            requests: c.requests.load(Ordering::Relaxed),
            biomes_requests: c.biomes.load(Ordering::Relaxed),
            terrain_requests: c.terrain.load(Ordering::Relaxed),
            features_requests: c.features.load(Ordering::Relaxed),
            errors: c.errors.load(Ordering::Relaxed),
            panics: c.panics.load(Ordering::Relaxed),
            store_recycles: c.recycles.load(Ordering::Relaxed),
            total_micros: c.micros.load(Ordering::Relaxed),
        }
    }

    /// Discards the internal chunk store immediately (frees memory).
    pub fn reset_store(&self) -> Result<()> {
        self.inner.recycle()
    }

    fn run_parallel<T: Send>(
        &self,
        coords: &[ChunkCoord],
        job: impl Fn(ChunkCoord) -> Result<T> + Sync,
    ) -> Vec<Result<T>> {
        let len = coords.len();
        let workers = self.inner.shared.config.worker_threads.min(len).max(1);
        let slots: Vec<Mutex<Option<Result<T>>>> = (0..len).map(|_| Mutex::new(None)).collect();
        let next = AtomicUsize::new(0);
        std::thread::scope(|scope| {
            for _ in 0..workers {
                scope.spawn(|| {
                    loop {
                        let i = next.fetch_add(1, Ordering::Relaxed);
                        if i >= len {
                            break;
                        }
                        let result = job(coords[i]);
                        *slots[i].lock().unwrap_or_else(PoisonError::into_inner) = Some(result);
                    }
                });
            }
        });
        slots
            .into_iter()
            .map(|slot| {
                slot.into_inner()
                    .unwrap_or_else(PoisonError::into_inner)
                    .unwrap_or_else(|| Err(Error::Panic("worker thread terminated".into())))
            })
            .collect()
    }
}