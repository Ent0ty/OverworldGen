//! The generation result: a chunk with Bedrock block states and biomes.

use std::sync::Arc;

use crate::layout::{BIOME_SECTION_SIZE, BIOMES_PER_SECTION, BLOCKS_PER_SECTION, SECTION_SIZE, biome_index, block_index};
use crate::mapping::Mapper;
use crate::state::{BedrockState, BlockPalette, BlockStateId, Fnv64};
use crate::storage::Paletted;
use crate::types::{ChunkCoord, Stage};

/// A 16×16×16 section.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Section {
    /// Section index in the world (`y_min / 16`), e.g. `-4` for Y −64…−49.
    pub y: i32,
    /// Blocks (layer 0), Bedrock order, entries = [`BlockStateId`].
    pub blocks: Paletted,
    /// Water layer (layer 1) for waterlogging, if any.
    pub water: Option<Paletted>,
    /// Biomes in native 4×4×4 resolution ([`biome_index`]), entries = Bedrock biome IDs.
    pub biomes: Paletted,
}

impl Section {
    /// Empty section (air only) with a uniform biome.
    pub fn empty(y: i32, air: BlockStateId, biome: u32) -> Self {
        Self {
            y,
            blocks: Paletted::uniform(air.0, BLOCKS_PER_SECTION),
            water: None,
            biomes: Paletted::uniform(biome, BIOMES_PER_SECTION),
        }
    }
}

/// A generated chunk, independent of chunkgen's internal store.
#[derive(Clone, Debug)]
pub struct Chunk {
    pub(crate) coord: ChunkCoord,
    pub(crate) min_y: i32,
    pub(crate) height: i32,
    pub(crate) stage: Stage,
    pub(crate) sections: Vec<Section>,
    pub(crate) mapper: Arc<Mapper>,
}

impl Chunk {
    pub const fn coord(&self) -> ChunkCoord {
        self.coord
    }

    /// Lowest world Y coordinate (inclusive).
    pub const fn min_y(&self) -> i32 {
        self.min_y
    }

    /// Height in blocks (multiple of 16).
    pub const fn height(&self) -> i32 {
        self.height
    }

    /// Highest world Y coordinate (inclusive).
    pub const fn max_y(&self) -> i32 {
        self.min_y + self.height - 1
    }

    /// Generation stage; only `Features` is final.
    pub const fn stage(&self) -> Stage {
        self.stage
    }

    pub fn sections(&self) -> &[Section] {
        &self.sections
    }

    /// The palette all [`BlockStateId`]s of this chunk refer to.
    pub fn palette(&self) -> &BlockPalette {
        self.mapper.palette()
    }

    fn locate(&self, x: usize, y: i32, z: usize) -> Option<(&Section, usize, usize, usize)> {
        if x >= SECTION_SIZE || z >= SECTION_SIZE || y < self.min_y || y > self.max_y() {
            return None;
        }
        let section_y = y.div_euclid(SECTION_SIZE as i32);
        let section = self.sections.iter().find(|s| s.y == section_y)?;
        Some((section, x, y.rem_euclid(SECTION_SIZE as i32) as usize, z))
    }

    /// Block state ID at the chunk-local position (`x`, `z` in `0..16`, `y` absolute).
    pub fn block_id(&self, x: usize, y: i32, z: usize) -> Option<BlockStateId> {
        let (s, x, ly, z) = self.locate(x, y, z)?;
        Some(BlockStateId(s.blocks.get(block_index(x, ly, z))))
    }

    /// Bedrock block state at the chunk-local position.
    pub fn block_state(&self, x: usize, y: i32, z: usize) -> Option<&BedrockState> {
        self.palette().get(self.block_id(x, y, z)?)
    }

    /// Does the cell also contain water (waterlogging, second layer)?
    pub fn is_waterlogged(&self, x: usize, y: i32, z: usize) -> bool {
        match self.locate(x, y, z) {
            Some((s, x, ly, z)) => s
                .water
                .as_ref()
                .is_some_and(|w| w.get(block_index(x, ly, z)) != self.mapper.air().0),
            None => false,
        }
    }

    /// Bedrock biome ID at the chunk-local position (4×4×4 resolution).
    pub fn biome_id(&self, x: usize, y: i32, z: usize) -> Option<u32> {
        let (s, x, ly, z) = self.locate(x, y, z)?;
        Some(s.biomes.get(biome_index(x / BIOME_SECTION_SIZE, ly / BIOME_SECTION_SIZE, z / BIOME_SECTION_SIZE)))
    }

    /// Y of the highest non-air block in the column or `None` (air only).
    pub fn top_block_y(&self, x: usize, z: usize) -> Option<i32> {
        let air = self.mapper.air();
        (self.min_y..=self.max_y())
            .rev()
            .find(|&y| self.block_id(x, y, z).is_some_and(|id| id != air))
    }

    /// Number of non-air blocks (layer 0).
    pub fn non_air_count(&self) -> usize {
        let air = self.mapper.air().0;
        self.sections
            .iter()
            .map(|s| {
                if s.blocks.is_uniform() {
                    if s.blocks.palette()[0] == air { 0 } else { BLOCKS_PER_SECTION }
                } else {
                    s.blocks.iter().filter(|&b| b != air).count()
                }
            })
            .sum()
    }

    /// Stable content hash; independent of palette order within a section.
    pub fn content_hash(&self) -> u64 {
        let mut h = Fnv64::new();
        h.write(&self.coord.x.to_le_bytes());
        h.write(&self.coord.z.to_le_bytes());
        h.write(&self.min_y.to_le_bytes());
        h.write(&self.palette().hash().to_le_bytes());
        for s in &self.sections {
            h.write(&s.y.to_le_bytes());
            for v in s.blocks.iter() {
                h.write(&v.to_le_bytes());
            }
            if let Some(w) = &s.water {
                h.write(b"W");
                for v in w.iter() {
                    h.write(&v.to_le_bytes());
                }
            }
            for v in s.biomes.iter() {
                h.write(&v.to_le_bytes());
            }
        }
        h.finish()
    }
}