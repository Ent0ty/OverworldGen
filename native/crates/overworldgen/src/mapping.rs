//! Java to Bedrock mapping from the generated table; [`Mapper`] builds a flat lookup per state ID.

use std::collections::{BTreeMap, HashMap};
use std::io::Read;
use std::path::Path;

use flate2::read::GzDecoder;
use serde::Deserialize;
use shulkr::registry::{Id, registries};
use shulkr::world::block::BlockState as JavaState;

use crate::error::{Error, Result};
use crate::state::{BedrockState, BlockPalette, BlockStateId, StateValue};

static EMBEDDED_TABLE: &[u8] = include_bytes!("../../../resources/mappings/table.json.gz");

/// Bit 31 in mapper entries: cell also contains water (second layer).
const WATERLOGGED_BIT: u32 = 1 << 31;

/// Java blocks that need a Bedrock water layer without a `waterlogged` property.
const IMPLICIT_WATER_BLOCKS: &[&str] = &[
    "minecraft:kelp",
    "minecraft:kelp_plant",
    "minecraft:seagrass",
    "minecraft:tall_seagrass",
    "minecraft:bubble_column",
];

/// What happens to Java block states without an entry in the mapping table?
#[derive(Clone, Copy, Debug, PartialEq, Eq, Default, serde::Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum MissingBlockPolicy {
    /// Replace with air.
    Air,
    /// Replace with stone (prevents holes in the terrain).
    #[default]
    Stone,
    /// Engine construction fails.
    Error,
}

#[derive(Debug, Deserialize)]
struct RawEntry {
    name: String,
    #[serde(default)]
    states: BTreeMap<String, StateValue>,
}

#[derive(Debug, Deserialize)]
struct RawTable {
    blocks: HashMap<String, RawEntry>,
    biomes: HashMap<String, u32>,
}

/// Loaded (not yet registry-bound) mapping table.
#[derive(Debug)]
pub struct MappingTable {
    blocks: HashMap<String, BedrockState>,
    biomes: HashMap<String, u32>,
}

impl MappingTable {
    /// The table embedded in the library.
    pub fn embedded() -> Result<Self> {
        Self::from_gz_bytes(EMBEDDED_TABLE)
    }

    pub fn from_gz_path(path: impl AsRef<Path>) -> Result<Self> {
        Self::from_gz_bytes(&std::fs::read(path)?)
    }

    pub fn from_gz_bytes(bytes: &[u8]) -> Result<Self> {
        let mut json = Vec::new();
        GzDecoder::new(bytes)
            .read_to_end(&mut json)
            .map_err(|e| Error::mapping(format!("cannot decompress table: {e}")))?;
        Self::from_json_bytes(&json)
    }

    pub fn from_json_bytes(json: &[u8]) -> Result<Self> {
        let raw: RawTable = serde_json::from_slice(json)
            .map_err(|e| Error::mapping(format!("cannot parse table: {e}")))?;
        Ok(Self {
            blocks: raw
                .blocks
                .into_iter()
                .map(|(k, v)| {
                    (
                        k,
                        BedrockState {
                            name: v.name,
                            states: v.states,
                        },
                    )
                })
                .collect(),
            biomes: raw.biomes,
        })
    }

    pub fn block_count(&self) -> usize {
        self.blocks.len()
    }

    pub fn biome_count(&self) -> usize {
        self.biomes.len()
    }
}

/// Mapper construction result: what is covered and what is not.
#[derive(Clone, Debug, Default, serde::Serialize)]
pub struct MappingReport {
    pub java_states: usize,
    pub mapped_states: usize,
    /// Java block states without a table entry (canonical keys, sorted).
    pub missing_states: Vec<String>,
    pub unique_bedrock_states: usize,
    pub waterlogged_states: usize,
    pub java_biomes: usize,
    pub mapped_biomes: usize,
    /// Java biomes without a table entry (e.g. from datapacks).
    pub missing_biomes: Vec<String>,
}

/// Registry-bound Java → Bedrock translation. Immutable, `Send + Sync`.
#[derive(Debug)]
pub struct Mapper {
    palette: BlockPalette,
    /// Index: Java `state_id`. Value: `BlockStateId | WATERLOGGED_BIT`.
    blocks: Vec<u32>,
    /// Index: Java biome ID. Value: Bedrock biome ID.
    biomes: Vec<u32>,
    biome_names: Vec<(String, u32)>,
    air: BlockStateId,
    water: BlockStateId,
    fallback_biome: u32,
    report: MappingReport,
}

fn java_key(state: &JavaState) -> String {
    let mut key = state.as_block().key().to_string();
    let mut props: Vec<String> = state
        .properties()
        .into_iter()
        .map(|(k, v)| format!("{k}={v}"))
        .collect();
    if !props.is_empty() {
        // Must match tools/generate_mappings.py: sort whole "k=v" strings.
        props.sort();
        key.push('[');
        key.push_str(&props.join(","));
        key.push(']');
    }
    key
}

impl Mapper {
    /// Builds the mapper. Assumes the chunkgen registries are loaded.
    pub fn build(
        table: &MappingTable,
        policy: MissingBlockPolicy,
        fallback_biome: &str,
    ) -> Result<Self> {
        let mut states: Vec<BedrockState> = Vec::new();
        let mut interned: HashMap<BedrockState, u32> = HashMap::new();
        let mut intern = |state: &BedrockState| -> u32 {
            if let Some(&id) = interned.get(state) {
                return id;
            }
            let id = states.len() as u32;
            states.push(state.clone());
            interned.insert(state.clone(), id);
            id
        };

        // Fixed points first so their IDs stay stably low: 0 = air.
        let air = BlockStateId(intern(&BedrockState::new("minecraft:air")));
        let stone = BlockStateId(intern(&BedrockState::new("minecraft:stone")));

        let all = JavaState::all();
        let max_id = all.iter().map(|s| s.state_id() as usize).max().unwrap_or(0);
        let fallback = match policy {
            MissingBlockPolicy::Stone => stone,
            _ => air,
        };
        let mut blocks = vec![fallback.0; max_id + 1];
        let mut report = MappingReport {
            java_states: all.len(),
            ..Default::default()
        };
        let mut water = None;

        for state in &all {
            let key = java_key(state);
            let mut value = match table.blocks.get(&key) {
                Some(bedrock) => {
                    report.mapped_states += 1;
                    intern(bedrock)
                }
                None => {
                    report.missing_states.push(key.clone());
                    fallback.0
                }
            };
            let block_name = state.as_block().key().to_string();
            let waterlogged = state
                .properties()
                .iter()
                .any(|&(k, v)| k == "waterlogged" && v == "true")
                || IMPLICIT_WATER_BLOCKS.contains(&block_name.as_str());
            if waterlogged {
                report.waterlogged_states += 1;
                value |= WATERLOGGED_BIT;
            }
            if key == "minecraft:water[level=0]" {
                water = table.blocks.get(&key).map(&mut intern);
            }
            blocks[state.state_id() as usize] = value;
        }
        report.missing_states.sort();

        if policy == MissingBlockPolicy::Error && !report.missing_states.is_empty() {
            return Err(Error::mapping(format!(
                "{} Java block states have no Bedrock mapping (first: {})",
                report.missing_states.len(),
                report.missing_states[0]
            )));
        }
        let water = BlockStateId(water.ok_or_else(|| {
            Error::mapping("mapping table has no entry for minecraft:water[level=0]")
        })?);

        let fallback_id = *table.biomes.get(fallback_biome).ok_or_else(|| {
            Error::mapping(format!("fallback biome {fallback_biome} is not in the mapping table"))
        })?;
        let biome_total = registries::BIOME.len();
        report.java_biomes = biome_total;
        let mut biomes = Vec::with_capacity(biome_total);
        let mut biome_names = Vec::with_capacity(biome_total);
        for id in 0..biome_total {
            let key = registries::BIOME
                .key_of(id as Id)
                .map(|k| k.to_string())
                .unwrap_or_default();
            let mapped = match table.biomes.get(&key) {
                Some(&bedrock) => {
                    report.mapped_biomes += 1;
                    bedrock
                }
                None => {
                    report.missing_biomes.push(key.clone());
                    fallback_id
                }
            };
            biomes.push(mapped);
            biome_names.push((key, mapped));
        }

        report.unique_bedrock_states = states.len();
        Ok(Self {
            palette: BlockPalette::from_states(states),
            blocks,
            biomes,
            biome_names,
            air,
            water,
            fallback_biome: fallback_id,
            report,
        })
    }

    /// Bedrock state and water flag for a Java `state_id`.
    #[inline]
    pub fn block(&self, java_state_id: u16) -> (BlockStateId, bool) {
        let v = self
            .blocks
            .get(java_state_id as usize)
            .copied()
            .unwrap_or(self.air.0);
        (BlockStateId(v & !WATERLOGGED_BIT), v & WATERLOGGED_BIT != 0)
    }

    /// Bedrock biome ID for a Java biome ID.
    #[inline]
    pub fn biome(&self, java_biome_id: u16) -> u32 {
        self.biomes
            .get(java_biome_id as usize)
            .copied()
            .unwrap_or(self.fallback_biome)
    }

    /// Bedrock biome ID used for unknown Java biomes.
    pub const fn fallback_biome(&self) -> u32 {
        self.fallback_biome
    }

    pub fn palette(&self) -> &BlockPalette {
        &self.palette
    }

    pub const fn air(&self) -> BlockStateId {
        self.air
    }

    /// Water source block used in the second layer for waterlogging.
    pub const fn water(&self) -> BlockStateId {
        self.water
    }

    pub fn report(&self) -> &MappingReport {
        &self.report
    }

    /// `(Java biome key, Bedrock biome ID)` per Java biome ID (index = Java ID).
    pub fn biomes(&self) -> &[(String, u32)] {
        &self.biome_names
    }

    /// Biomes as JSON `[{"java":"minecraft:plains","bedrock":1}, …]`.
    pub fn biomes_json(&self) -> Result<String> {
        let v: Vec<_> = self
            .biome_names
            .iter()
            .map(|(k, b)| serde_json::json!({"java": k, "bedrock": b}))
            .collect();
        serde_json::to_string(&v)
            .map_err(|e| Error::Mapping(format!("cannot serialize biomes: {e}")))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn embedded_table_parses() {
        let table = MappingTable::embedded().unwrap();
        assert!(table.block_count() > 30_000, "{}", table.block_count());
        assert!(table.biome_count() > 50);
        assert!(table.blocks.contains_key("minecraft:water[level=0]"));
        assert_eq!(table.biomes["minecraft:plains"], 1);
    }

    #[test]
    fn rejects_garbage() {
        assert!(MappingTable::from_gz_bytes(b"nope").is_err());
        assert!(MappingTable::from_json_bytes(b"{}").is_err());
    }

    #[test]
    fn canonical_sort_matches_python_generator() {
        // Python: sorted(["a1=x", "a=y"]) == ["a1=x", "a=y"]  ('1' < '=')
        let mut v = vec!["a=y".to_string(), "a1=x".to_string()];
        v.sort();
        assert_eq!(v, ["a1=x", "a=y"]);
    }
}