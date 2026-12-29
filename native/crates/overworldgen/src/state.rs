//! Bedrock block states and the global palette.

use std::collections::BTreeMap;
use std::fmt;

use serde::{Deserialize, Serialize};

use crate::error::{Error, Result};

/// Value of a Bedrock block property.
#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, PartialOrd, Ord)]
#[serde(untagged)]
pub enum StateValue {
    Bool(bool),
    Int(i64),
    String(String),
}

impl fmt::Display for StateValue {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            StateValue::Bool(b) => write!(f, "{b}"),
            StateValue::Int(i) => write!(f, "{i}"),
            StateValue::String(s) => write!(f, "\"{s}\""),
        }
    }
}

/// A complete Bedrock block state: name plus properties (sorted alphabetically).
#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct BedrockState {
    pub name: String,
    #[serde(default)]
    pub states: BTreeMap<String, StateValue>,
}

impl BedrockState {
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            states: BTreeMap::new(),
        }
    }

    pub fn is_air(&self) -> bool {
        self.name == "minecraft:air"
    }
}

impl fmt::Display for BedrockState {
    /// Canonical representation, e.g. `minecraft:stone_slab[type="bottom"]`.
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.name)?;
        if !self.states.is_empty() {
            f.write_str("[")?;
            for (i, (k, v)) in self.states.iter().enumerate() {
                if i > 0 {
                    f.write_str(",")?;
                }
                write!(f, "{k}={v}")?;
            }
            f.write_str("]")?;
        }
        Ok(())
    }
}

/// Index into a [`BlockPalette`]; only valid for the palette it came from.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub struct BlockStateId(pub u32);

/// All unique Bedrock block states the engine can output.
#[derive(Clone, Debug)]
pub struct BlockPalette {
    states: Vec<BedrockState>,
    hash: u64,
}

impl BlockPalette {
    pub(crate) fn from_states(states: Vec<BedrockState>) -> Self {
        let mut hash = Fnv64::new();
        for state in &states {
            hash.write(state.to_string().as_bytes());
            hash.write(b"\n");
        }
        Self {
            states,
            hash: hash.finish(),
        }
    }

    pub fn len(&self) -> usize {
        self.states.len()
    }

    pub fn is_empty(&self) -> bool {
        self.states.is_empty()
    }

    pub fn get(&self, id: BlockStateId) -> Option<&BedrockState> {
        self.states.get(id.0 as usize)
    }

    pub fn iter(&self) -> impl Iterator<Item = (BlockStateId, &BedrockState)> {
        self.states
            .iter()
            .enumerate()
            .map(|(i, s)| (BlockStateId(i as u32), s))
    }

    /// 64-bit palette fingerprint (FNV-1a), also stored in blob headers.
    pub const fn hash(&self) -> u64 {
        self.hash
    }

    /// Palette as a JSON array `[{"name":…,"states":{…}}, …]`; the index is the `BlockStateId`.
    pub fn to_json(&self) -> Result<String> {
        serde_json::to_string(&self.states)
            .map_err(|e| Error::Mapping(format!("cannot serialize palette: {e}")))
    }
}

/// FNV-1a offset basis; stable across Rust versions.
const FNV_OFFSET_BASIS: u64 = 0xcbf2_9ce4_8422_2325;
/// FNV-1a prime.
const FNV_PRIME: u64 = 0x0000_0100_0000_01b3;

/// FNV-1a (64 bit), stable across Rust versions.
#[derive(Clone, Copy)]
pub struct Fnv64(u64);

impl Fnv64 {
    pub const fn new() -> Self {
        Self(FNV_OFFSET_BASIS)
    }

    pub fn write(&mut self, bytes: &[u8]) {
        for &b in bytes {
            self.0 ^= b as u64;
            self.0 = self.0.wrapping_mul(FNV_PRIME);
        }
    }

    pub const fn finish(&self) -> u64 {
        self.0
    }
}

impl Default for Fnv64 {
    fn default() -> Self {
        Self::new()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn display_is_canonical() {
        let mut s = BedrockState::new("minecraft:oak_log");
        assert_eq!(s.to_string(), "minecraft:oak_log");
        s.states.insert("pillar_axis".into(), StateValue::String("y".into()));
        s.states.insert("a_bit".into(), StateValue::Int(1));
        assert_eq!(s.to_string(), "minecraft:oak_log[a_bit=1,pillar_axis=\"y\"]");
    }

    #[test]
    fn untagged_values_parse() {
        let s: BedrockState =
            serde_json::from_str(r#"{"name":"x","states":{"a":1,"b":"s","c":true}}"#).unwrap();
        assert_eq!(s.states["a"], StateValue::Int(1));
        assert_eq!(s.states["b"], StateValue::String("s".into()));
        assert_eq!(s.states["c"], StateValue::Bool(true));
    }

    #[test]
    fn fnv_known_vector() {
        let mut h = Fnv64::new();
        h.write(b"a");
        assert_eq!(h.finish(), 0xaf63_dc4c_8601_ec8c);
    }

    #[test]
    fn palette_hash_depends_on_content_and_order() {
        let a = BlockPalette::from_states(vec![BedrockState::new("a"), BedrockState::new("b")]);
        let b = BlockPalette::from_states(vec![BedrockState::new("b"), BedrockState::new("a")]);
        assert_ne!(a.hash(), b.hash());
        assert_eq!(a.get(BlockStateId(1)).unwrap().name, "b");
    }
}