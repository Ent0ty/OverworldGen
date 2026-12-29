//! Generator description: seed, dimension, preset.

use std::fmt;
use std::str::FromStr;

use chunkgen::{
    AmplifiedPreset, DebugPreset, LargeBiomesPreset, SingleBiomePreset, SuperflatPreset, WorldPreset,
    preset::DatapackPreset,
};
use serde::{Deserialize, Serialize};
use shulkr::util::Key;
use shulkr::world::block::BlockState as JavaState;

use crate::error::{Error, Result};

pub(crate) fn parse_key(text: &str) -> Result<Key> {
    Key::try_from(text.to_owned()).map_err(|e| Error::config(format!("invalid key {text:?}: {e}")))
}

/// World dimension.
#[derive(Clone, Debug, PartialEq, Eq, Hash)]
pub enum Dimension {
    Overworld,
    Nether,
    End,
    /// Datapack-defined dimension (`namespace:name`).
    Custom(String),
}

impl Dimension {
    pub(crate) fn key(&self) -> Result<Key> {
        match self {
            Dimension::Overworld => Ok(Key::vanilla("overworld")),
            Dimension::Nether => Ok(Key::vanilla("the_nether")),
            Dimension::End => Ok(Key::vanilla("the_end")),
            Dimension::Custom(k) => parse_key(k),
        }
    }

    /// Bedrock Y range `[min, max)` for this dimension.
    pub const fn bedrock_range(&self) -> Option<(i32, i32)> {
        match self {
            Dimension::Overworld => Some((-64, 320)),
            Dimension::Nether => Some((0, 128)),
            Dimension::End => Some((0, 256)),
            Dimension::Custom(_) => None,
        }
    }
}

impl fmt::Display for Dimension {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Dimension::Overworld => f.write_str("overworld"),
            Dimension::Nether => f.write_str("nether"),
            Dimension::End => f.write_str("end"),
            Dimension::Custom(k) => f.write_str(k),
        }
    }
}

impl FromStr for Dimension {
    type Err = Error;

    fn from_str(s: &str) -> Result<Self> {
        Ok(match s {
            "overworld" | "minecraft:overworld" => Dimension::Overworld,
            "nether" | "the_nether" | "minecraft:the_nether" => Dimension::Nether,
            "end" | "the_end" | "minecraft:the_end" => Dimension::End,
            other => {
                let key = parse_key(other)?;
                Dimension::Custom(key.to_string())
            }
        })
    }
}

impl Serialize for Dimension {
    fn serialize<S: serde::Serializer>(&self, s: S) -> std::result::Result<S::Ok, S::Error> {
        s.serialize_str(&self.to_string())
    }
}

impl<'de> Deserialize<'de> for Dimension {
    fn deserialize<D: serde::Deserializer<'de>>(d: D) -> std::result::Result<Self, D::Error> {
        let text = String::deserialize(d)?;
        text.parse().map_err(serde::de::Error::custom)
    }
}

/// A superflat layer (bottom to top).
#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct FlatLayer {
    /// Block key, e.g. `minecraft:dirt`.
    pub block: String,
    pub height: u32,
}

/// World preset (overworld only).
#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Default)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum Preset {
    #[default]
    Default,
    Amplified,
    LargeBiomes,
    SingleBiome {
        biome: String,
    },
    /// Named vanilla preset (e.g. `classic_flat`, `overworld`, `the_void`) or custom layers.
    Superflat {
        #[serde(default)]
        preset: Option<String>,
        #[serde(default)]
        layers: Vec<FlatLayer>,
        #[serde(default)]
        biome: Option<String>,
        #[serde(default)]
        features: bool,
        #[serde(default)]
        lakes: bool,
    },
    Debug,
    /// Preset from a datapack (`namespace:name`).
    Datapack {
        key: String,
    },
}

impl Preset {
    /// Requires loaded chunkgen registries.
    pub(crate) fn to_world_preset(&self) -> Result<WorldPreset> {
        Ok(match self {
            Preset::Default => WorldPreset::default(),
            Preset::Amplified => AmplifiedPreset::new().into(),
            Preset::LargeBiomes => LargeBiomesPreset::new().into(),
            Preset::SingleBiome { biome } => SingleBiomePreset::new(parse_key(biome)?).into(),
            Preset::Debug => DebugPreset::new().into(),
            Preset::Datapack { key } => DatapackPreset::new(parse_key(key)?).into(),
            Preset::Superflat { preset: Some(name), .. } => {
                SuperflatPreset::from_preset(parse_key(name)?).into()
            }
            Preset::Superflat { preset: None, layers, biome, features, lakes } => {
                if layers.is_empty() {
                    return Err(Error::config("superflat needs either `preset` or at least one layer"));
                }
                let mut builder = SuperflatPreset::builder().features(*features).lakes(*lakes);
                for layer in layers {
                    let state = JavaState::from_key(parse_key(&layer.block)?).ok_or_else(|| {
                        Error::config(format!("unknown block {:?} in superflat layers", layer.block))
                    })?;
                    builder = builder.layer(state, layer.height);
                }
                if let Some(biome) = biome {
                    builder = builder.biome(parse_key(biome)?);
                }
                builder.build().into()
            }
        })
    }
}

/// Seed, dimension and preset: uniquely identifies a world generation.
#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct GeneratorSpec {
    pub seed: i64,
    #[serde(default = "default_dimension")]
    pub dimension: Dimension,
    #[serde(default)]
    pub preset: Preset,
}

fn default_dimension() -> Dimension {
    Dimension::Overworld
}

impl GeneratorSpec {
    pub fn overworld(seed: i64) -> Self {
        Self { seed, dimension: Dimension::Overworld, preset: Preset::Default }
    }

    pub fn nether(seed: i64) -> Self {
        Self { seed, dimension: Dimension::Nether, preset: Preset::Default }
    }

    pub fn end(seed: i64) -> Self {
        Self { seed, dimension: Dimension::End, preset: Preset::Default }
    }

    #[must_use]
    pub fn with_preset(mut self, preset: Preset) -> Self {
        self.preset = preset;
        self
    }

    pub fn from_json(json: &str) -> Result<Self> {
        let spec: Self = serde_json::from_str(json).map_err(|e| Error::config(format!("invalid generator spec: {e}")))?;
        spec.validate()?;
        Ok(spec)
    }

    pub(crate) fn validate(&self) -> Result<()> {
        if self.dimension != Dimension::Overworld && self.preset != Preset::Default {
            return Err(Error::config(format!(
                "presets other than `default` only apply to the overworld (dimension is {})",
                self.dimension
            )));
        }
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dimension_parsing() {
        assert_eq!("overworld".parse::<Dimension>().unwrap(), Dimension::Overworld);
        assert_eq!("minecraft:the_nether".parse::<Dimension>().unwrap(), Dimension::Nether);
        assert_eq!("end".parse::<Dimension>().unwrap(), Dimension::End);
        assert_eq!(
            "terralith:skylands".parse::<Dimension>().unwrap(),
            Dimension::Custom("terralith:skylands".into())
        );
        assert!("Not A Key!".parse::<Dimension>().is_err());
    }

    #[test]
    fn spec_json_defaults_and_presets() {
        let s = GeneratorSpec::from_json(r#"{"seed": 5}"#).unwrap();
        assert_eq!(s, GeneratorSpec::overworld(5));

        let s = GeneratorSpec::from_json(
            r#"{"seed":-1,"dimension":"overworld","preset":{"type":"single_biome","biome":"minecraft:cherry_grove"}}"#,
        )
        .unwrap();
        assert_eq!(s.preset, Preset::SingleBiome { biome: "minecraft:cherry_grove".into() });

        let s = GeneratorSpec::from_json(
            r#"{"seed":1,"preset":{"type":"superflat","layers":[{"block":"minecraft:stone","height":3}],"features":true}}"#,
        )
        .unwrap();
        assert!(matches!(s.preset, Preset::Superflat { features: true, .. }));
    }

    #[test]
    fn spec_json_rejects_bad_input() {
        assert!(GeneratorSpec::from_json("{}").is_err()); // seed missing
        assert!(GeneratorSpec::from_json(r#"{"seed":1,"preset":{"type":"bogus"}}"#).is_err());
        assert!(GeneratorSpec::from_json(r#"{"seed":1,"dimension":"nether","preset":{"type":"amplified"}}"#).is_err());
    }

    #[test]
    fn spec_roundtrips_through_json() {
        let spec = GeneratorSpec::nether(9);
        let back = GeneratorSpec::from_json(&serde_json::to_string(&spec).unwrap()).unwrap();
        assert_eq!(spec, back);
    }

    #[test]
    fn bedrock_ranges() {
        assert_eq!(Dimension::Overworld.bedrock_range(), Some((-64, 320)));
        assert_eq!(Dimension::Nether.bedrock_range(), Some((0, 128)));
        assert_eq!(Dimension::Custom("a:b".into()).bedrock_range(), None);
    }
}