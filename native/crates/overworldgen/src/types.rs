//! Small value types: chunk coordinates and generation stages.

use chunkgen::ChunkStatus;
use serde::{Deserialize, Serialize};

use crate::layout::SECTION_SIZE;

/// Chunk coordinate (X/Z in chunks, not blocks).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, PartialOrd, Ord, Serialize, Deserialize)]
pub struct ChunkCoord {
    pub x: i32,
    pub z: i32,
}

impl ChunkCoord {
    pub const fn new(x: i32, z: i32) -> Self {
        Self { x, z }
    }

    /// Chunk containing the block `(block_x, block_z)`.
    pub const fn from_block(block_x: i32, block_z: i32) -> Self {
        Self {
            x: block_x.div_euclid(SECTION_SIZE as i32),
            z: block_z.div_euclid(SECTION_SIZE as i32),
        }
    }

    /// All chunks in the square `[self - radius, self + radius]`, x-major.
    pub fn square(self, radius: i32) -> impl Iterator<Item = ChunkCoord> {
        (self.x - radius..=self.x + radius)
            .flat_map(move |x| (self.z - radius..=self.z + radius).map(move |z| ChunkCoord::new(x, z)))
    }
}

/// Chunk generation stage. `Features` resolves cross-chunk dependencies via `chunkgen`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, PartialOrd, Ord, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Stage {
    /// Biomes only. Blocks are empty (air).
    Biomes = 1,
    /// Terrain without features (intermediate result).
    Terrain = 2,
    /// Final chunk including features and structures from neighbours.
    Features = 3,
}

impl Stage {
    pub(crate) const fn status(self) -> ChunkStatus {
        match self {
            Stage::Biomes => ChunkStatus::Biomes,
            Stage::Terrain => ChunkStatus::Terrain,
            Stage::Features => ChunkStatus::Features,
        }
    }

    /// Inverse of `stage as u8`.
    pub const fn from_u8(value: u8) -> Option<Stage> {
        if value == Stage::Biomes as u8 {
            Some(Stage::Biomes)
        } else if value == Stage::Terrain as u8 {
            Some(Stage::Terrain)
        } else if value == Stage::Features as u8 {
            Some(Stage::Features)
        } else {
            None
        }
    }

    /// Chunk radius that must be generated internally up to `Terrain`.
    pub const fn halo(self) -> i32 {
        match self {
            Stage::Biomes | Stage::Terrain => 0,
            Stage::Features => 2,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn block_to_chunk_handles_negatives() {
        assert_eq!(ChunkCoord::from_block(-1, 0), ChunkCoord::new(-1, 0));
        assert_eq!(ChunkCoord::from_block(-16, -17), ChunkCoord::new(-1, -2));
        assert_eq!(ChunkCoord::from_block(15, 16), ChunkCoord::new(0, 1));
    }

    #[test]
    fn square_has_expected_size() {
        assert_eq!(ChunkCoord::new(5, 5).square(2).count(), 25);
        assert_eq!(ChunkCoord::new(0, 0).square(0).count(), 1);
    }

    #[test]
    fn stage_roundtrip() {
        for s in [Stage::Biomes, Stage::Terrain, Stage::Features] {
            assert_eq!(Stage::from_u8(s as u8), Some(s));
        }
        assert_eq!(Stage::from_u8(0), None);
        assert_eq!(Stage::from_u8(4), None);
    }
}