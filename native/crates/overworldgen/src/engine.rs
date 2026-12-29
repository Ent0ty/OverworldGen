//! Process-wide entry point: configuration, datapack, mapping, generator management.

use std::collections::HashMap;
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::{Arc, Mutex, PoisonError, Weak};
use std::path::PathBuf;

use chunkgen::datapack::Datapack;
use chunkgen::{SuperflatPreset, WorldgenBuilder};

use crate::config::{DatapackSource, EngineConfig, MappingSource};
use crate::error::{Error, Result};
use crate::generator::{Generator, GeneratorInner};
use crate::mapping::{Mapper, MappingReport, MappingTable};
use crate::spec::GeneratorSpec;
use crate::state::BlockPalette;

/// Immutable state shared by all generators of an engine.
pub(crate) struct EngineShared {
    pub(crate) config: EngineConfig,
    pub(crate) datapack: Datapack,
    pub(crate) mapper: Arc<Mapper>,
    pub(crate) rayon_configured: bool,
    /// Shared generators per spec (weak refs release unused stores).
    pub(crate) generators: Mutex<HashMap<GeneratorSpec, Weak<GeneratorInner>>>,
}

/// The engine. Cheap to clone (`Arc`), `Send + Sync`.
///
/// ```no_run
/// use overworldgen::{Engine, EngineConfig, GeneratorSpec, ChunkCoord, Stage};
///
/// let engine = Engine::new(EngineConfig::default())?;
/// let generator = engine.generator(GeneratorSpec::overworld(12345))?;
/// let chunk = generator.generate(ChunkCoord::new(0, 0), Stage::Features)?;
/// if let Some(state) = chunk.block_state(0, 64, 0) {
///     println!("{state}");
/// }
/// # Ok::<(), overworldgen::Error>(())
/// ```
#[derive(Clone)]
pub struct Engine {
    shared: Arc<EngineShared>,
}

static DATAPACKS: Mutex<Vec<(DatapackSource, Datapack)>> = Mutex::new(Vec::new());

/// Caches datapacks per source (zips are extracted; chunkgen compares by path).
fn load_datapack(source: &DatapackSource) -> Result<Datapack> {
    let mut cache = DATAPACKS.lock().unwrap_or_else(PoisonError::into_inner);
    if let Some((_, pack)) = cache.iter().find(|(s, _)| s == source) {
        return Ok(pack.clone());
    }
    let datapack_error = |e: chunkgen::datapack::DatapackError| Error::config(format!("cannot load datapack: {e}"));
    let base_for = |base: &Option<PathBuf>, layered: bool| -> Result<Option<Datapack>> {
        match base {
            Some(p) => Ok(Some(Datapack::directory(p).map_err(datapack_error)?)),
            None if layered => Ok(Some(Datapack::builtin())),
            None => Ok(None),
        }
    };
    let pack = match source {
        DatapackSource::Builtin => Datapack::builtin(),
        DatapackSource::Directory { path, layered_over_builtin, base } => {
            let pack = Datapack::directory(path).map_err(datapack_error)?;
            match base_for(base, *layered_over_builtin)? {
                Some(b) => pack.layered_over(b),
                None => pack,
            }
        }
        DatapackSource::Zip { path, layered_over_builtin, base } => {
            let pack = Datapack::zip(path).map_err(datapack_error)?;
            match base_for(base, *layered_over_builtin)? {
                Some(b) => pack.layered_over(b),
                None => pack,
            }
        }
    };
    cache.push((source.clone(), pack.clone()));
    Ok(pack)
}

pub(crate) fn panic_message(payload: &(dyn std::any::Any + Send)) -> String {
    if let Some(s) = payload.downcast_ref::<&str>() {
        (*s).to_owned()
    } else if let Some(s) = payload.downcast_ref::<String>() {
        s.clone()
    } else {
        "unknown panic".to_owned()
    }
}

impl Engine {
    /// Builds the engine (loads datapack, mapping and registries; expensive, once per process).
    pub fn new(config: EngineConfig) -> Result<Self> {
        config.validate()?;
        let table = match &config.mapping {
            MappingSource::Embedded => MappingTable::embedded()?,
            MappingSource::File { path } => MappingTable::from_gz_path(path)?,
        };
        let datapack = load_datapack(&config.datapack)?;

        let rayon_configured = match config.rayon_threads {
            Some(n) => rayon::ThreadPoolBuilder::new()
                .num_threads(n)
                .thread_name(|i| format!("overworldgen-rayon-{i}"))
                .build_global()
                .is_ok(),
            None => false,
        };

        // First build loads chunkgen's registries; a void superflat world does this cheaply.
        let bootstrap = catch_unwind(AssertUnwindSafe(|| {
            WorldgenBuilder::new()
                .with_datapack(datapack.clone())
                .with_preset(SuperflatPreset::the_void())
                .build()
        }));
        match bootstrap {
            Ok(result) => {
                result?;
            }
            Err(payload) => return Err(Error::Panic(panic_message(payload.as_ref()))),
        }

        let mapper = Arc::new(Mapper::build(&table, config.missing_block, &config.fallback_biome)?);
        tracing::debug!(
            states = mapper.report().java_states,
            missing = mapper.report().missing_states.len(),
            "mapper ready"
        );

        Ok(Self {
            shared: Arc::new(EngineShared {
                config,
                datapack,
                mapper,
                rayon_configured,
                generators: Mutex::new(HashMap::new()),
            }),
        })
    }

    pub fn config(&self) -> &EngineConfig {
        &self.shared.config
    }

    /// Could the global Rayon pool be created as configured?
    pub fn rayon_configured(&self) -> bool {
        self.shared.rayon_configured
    }

    /// All Bedrock block states that chunks of this engine can contain.
    pub fn palette(&self) -> &BlockPalette {
        self.shared.mapper.palette()
    }

    /// Mapping table coverage (missing Java block states/biomes).
    pub fn mapping_report(&self) -> &MappingReport {
        self.shared.mapper.report()
    }

    pub fn mapper(&self) -> &Mapper {
        &self.shared.mapper
    }

    /// Compile-time path of the embedded vanilla data.
    pub fn builtin_datapack_dir() -> &'static str {
        shulkr_data::DATAPACK_DIR
    }

    /// Generator for `spec`; identical specs share one generator and chunk store.
    pub fn generator(&self, spec: GeneratorSpec) -> Result<Generator> {
        spec.validate()?;
        let mut map = self.shared.generators.lock().unwrap_or_else(PoisonError::into_inner);
        map.retain(|_, weak| weak.strong_count() > 0);
        if let Some(existing) = map.get(&spec).and_then(Weak::upgrade) {
            return Ok(Generator::from_inner(existing));
        }
        let inner = GeneratorInner::new(Arc::clone(&self.shared), spec.clone())?;
        map.insert(spec, Arc::downgrade(&inner));
        Ok(Generator::from_inner(inner))
    }

    /// Generator with its own chunk store (tests, reproducibility).
    pub fn isolated_generator(&self, spec: GeneratorSpec) -> Result<Generator> {
        spec.validate()?;
        Ok(Generator::from_inner(GeneratorInner::new(Arc::clone(&self.shared), spec)?))
    }
}