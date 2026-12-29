//! Bedrock section order `(x << 8) | (z << 4) | y`, matching the Bedrock `SubChunk` format.

/// Edge length of a section in blocks.
pub const SECTION_SIZE: usize = 16;
/// Blocks per section (16³).
pub const BLOCKS_PER_SECTION: usize = 4096;
/// Edge length of a biome cell in blocks.
pub const BIOME_SECTION_SIZE: usize = 4;
/// Biome cells per section at native resolution (4³).
pub const BIOMES_PER_SECTION: usize = 64;

/// Index of a block in a section. `x`, `y`, `z` each in `0..16`.
#[inline]
pub const fn block_index(x: usize, y: usize, z: usize) -> usize {
    (x << 8) | (z << 4) | y
}

/// Index of a biome cell (native 4³ resolution). `x`, `y`, `z` each in `0..4`.
#[inline]
pub const fn biome_index(x: usize, y: usize, z: usize) -> usize {
    (x << 4) | (z << 2) | y
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn indices_are_dense_and_unique() {
        let mut seen = vec![false; BLOCKS_PER_SECTION];
        for x in 0..16 {
            for z in 0..16 {
                for y in 0..16 {
                    let i = block_index(x, y, z);
                    assert!(!seen[i]);
                    seen[i] = true;
                }
            }
        }
        assert!(seen.iter().all(|s| *s));

        let mut seen = [false; BIOMES_PER_SECTION];
        for x in 0..4 {
            for z in 0..4 {
                for y in 0..4 {
                    let i = biome_index(x, y, z);
                    assert!(!seen[i]);
                    seen[i] = true;
                }
            }
        }
        assert!(seen.iter().all(|s| *s));
    }

    #[test]
    fn y_is_fastest_axis() {
        assert_eq!(block_index(0, 1, 0), 1);
        assert_eq!(block_index(0, 0, 1), 16);
        assert_eq!(block_index(1, 0, 0), 256);
    }
}