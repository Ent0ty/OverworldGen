//! Vanilla worldgen: `chunkgen` (Java) converted to Bedrock; `Stage::Features` resolves cross-chunk dependencies.

pub mod blob;
pub mod chunk;
pub mod config;
mod convert;
pub mod engine;
pub mod error;
pub mod generator;
pub mod layout;
pub mod mapping;
pub mod spec;
pub mod state;
pub mod storage;
pub mod types;

pub use chunk::{Chunk, Section};
pub use config::{DatapackSource, EngineConfig, MappingSource};
pub use engine::Engine;
pub use error::{Error, Result};
pub use generator::{ChunkLootTable, Generator, GeneratorStats};
pub use mapping::{Mapper, MappingReport, MappingTable, MissingBlockPolicy};
pub use spec::{Dimension, FlatLayer, GeneratorSpec, Preset};
pub use state::{BedrockState, BlockPalette, BlockStateId, StateValue};
pub use storage::Paletted;
pub use types::{ChunkCoord, Stage};