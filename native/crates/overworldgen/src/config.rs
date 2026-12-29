//! Process-wide engine configuration.

use std::path::PathBuf;

use serde::{Deserialize, Serialize};

use crate::error::{Error, Result};
use crate::mapping::MissingBlockPolicy;

/// Datapack source. Process-wide: all engines share chunkgen's registries.
#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Default)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum DatapackSource {
    /// Embedded vanilla data (compile-time path); prefer [`DatapackSource::Directory`]
    /// for distribution.
    #[default]
    Builtin,
    /// Datapack directory; `layered_over_builtin` layers it over the vanilla data.
    Directory {
        path: PathBuf,
        #[serde(default = "yes")]
        layered_over_builtin: bool,
        #[serde(default)]
        base: Option<PathBuf>,
    },
    /// Datapack as a `.zip` (e.g. Terralith).
    Zip {
        path: PathBuf,
        #[serde(default = "yes")]
        layered_over_builtin: bool,
        #[serde(default)]
        base: Option<PathBuf>,
    },
}

const fn yes() -> bool {
    true
}

/// Source of the Java→Bedrock mapping table.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize, Default)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum MappingSource {
    /// Table embedded in the library (`resources/mappings/table.json.gz`).
    #[default]
    Embedded,
    /// Custom table in the same `.json.gz` format.
    File { path: PathBuf },
}

/// Engine configuration. All fields have defaults; `{}` is sufficient.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct EngineConfig {
    pub datapack: DatapackSource,
    pub mapping: MappingSource,
    /// Behavior for Java block states without a Bedrock mapping.
    pub missing_block: MissingBlockPolicy,
    /// Bedrock biome for Java biomes without a mapping (datapack biomes).
    pub fallback_biome: String,
    /// Rayon pool size; `None` = default. Only applies before the pool is initialized.
    pub rayon_threads: Option<usize>,
    /// Number of OS threads for `Generator::generate_batch` / `prefetch`.
    pub worker_threads: usize,
    /// Crop to the dimension's Bedrock height range (Nether: 256 → 128).
    pub crop_to_bedrock_height: bool,
    /// Clears the chunk store after this many `generate` calls; `None` never recycles.
    /// Metadata queries do not count. Recomputing neighbours can slightly change seams.
    pub store_recycle_after: Option<u64>,
}

impl Default for EngineConfig {
    fn default() -> Self {
        Self {
            datapack: DatapackSource::default(),
            mapping: MappingSource::default(),
            missing_block: MissingBlockPolicy::default(),
            fallback_biome: "minecraft:plains".to_owned(),
            rayon_threads: None,
            worker_threads: std::thread::available_parallelism().map_or(2, |n| n.get()),
            crop_to_bedrock_height: true,
            store_recycle_after: Some(2048),
        }
    }
}

impl EngineConfig {
    pub fn from_json(json: &str) -> Result<Self> {
        let json = if json.trim().is_empty() { "{}" } else { json };
        let config: Self =
            serde_json::from_str(json).map_err(|e| Error::config(format!("invalid engine config: {e}")))?;
        config.validate()?;
        Ok(config)
    }

    pub(crate) fn validate(&self) -> Result<()> {
        if self.worker_threads == 0 {
            return Err(Error::config("worker_threads must be at least 1"));
        }
        if self.rayon_threads == Some(0) {
            return Err(Error::config("rayon_threads must be at least 1"));
        }
        if self.store_recycle_after == Some(0) {
            return Err(Error::config("store_recycle_after must be at least 1"));
        }
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn empty_json_gives_defaults() {
        assert_eq!(EngineConfig::from_json("").unwrap(), EngineConfig::default());
        assert_eq!(EngineConfig::from_json("{}").unwrap(), EngineConfig::default());
    }

    #[test]
    fn overrides_and_validation() {
        let c = EngineConfig::from_json(
            r#"{"worker_threads":3,"datapack":{"type":"directory","path":"/tmp/x"},"missing_block":"air","store_recycle_after":null}"#,
        )
        .unwrap();
        assert_eq!(c.worker_threads, 3);
        assert_eq!(c.missing_block, MissingBlockPolicy::Air);
        assert_eq!(c.store_recycle_after, None);
        assert!(matches!(c.datapack, DatapackSource::Directory { layered_over_builtin: true, .. }));

        assert!(EngineConfig::from_json(r#"{"worker_threads":0}"#).is_err());
        assert!(EngineConfig::from_json(r#"{"unknown_field":1}"#).is_err());
        assert!(EngineConfig::from_json("not json").is_err());
    }
}