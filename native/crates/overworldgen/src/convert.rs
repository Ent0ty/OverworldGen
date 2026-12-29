//! Conversion of a chunkgen `ChunkView` (Java IDs) into a Bedrock-order [`Chunk`].

use std::sync::Arc;

use chunkgen::ChunkView;

use crate::chunk::{Chunk, Section};
use crate::layout::{BIOME_SECTION_SIZE, BIOMES_PER_SECTION, BLOCKS_PER_SECTION, SECTION_SIZE, biome_index, block_index};
use crate::mapping::Mapper;
use crate::storage::Paletted;
use crate::types::{ChunkCoord, Stage};

/// Range `[min_y, max_y)` in world Y that the output is cropped to.
pub(crate) type CropRange = Option<(i32, i32)>;

pub(crate) fn build_chunk(
    view: &ChunkView<'_>,
    mapper: &Arc<Mapper>,
    stage: Stage,
    crop: CropRange,
) -> Chunk {
    let java_min_y = view.min_y();
    let java_height = view.height();
    let (lo, hi) = match crop {
        Some((lo, hi)) => (lo.max(java_min_y), hi.min(java_min_y + java_height)),
        None => (java_min_y, java_min_y + java_height),
    };
    let first_section = lo.div_euclid(16);
    let last_section = (hi - 1).div_euclid(16);

    let air = mapper.air();
    let water = mapper.water();
    let mut sections = Vec::with_capacity((last_section - first_section + 1).max(0) as usize);
    let mut blocks = vec![air.0; BLOCKS_PER_SECTION];
    let mut waters = vec![air.0; BLOCKS_PER_SECTION];
    let mut biomes = vec![0u32; BIOMES_PER_SECTION];

    for section_y in first_section..=last_section {
        let base = (section_y * SECTION_SIZE as i32 - java_min_y) as usize; // relative to Java min_y
        debug_assert_eq!(base % SECTION_SIZE, 0);
        let mut any_water = false;

        view.with_relative_section(base / SECTION_SIZE, |section| match section {
            Some(section) => {
                for x in 0..SECTION_SIZE {
                    for z in 0..SECTION_SIZE {
                        for y in 0..SECTION_SIZE {
                            // `section.get_block` returns the Java state ID directly.
                            let (id, wl) = mapper.block(section.get_block(x, y, z));
                            let i = block_index(x, y, z);
                            blocks[i] = id.0;
                            if wl {
                                waters[i] = water.0;
                                any_water = true;
                            } else {
                                waters[i] = air.0;
                            }
                        }
                    }
                }

                for bx in 0..BIOME_SECTION_SIZE {
                    for bz in 0..BIOME_SECTION_SIZE {
                        for by in 0..BIOME_SECTION_SIZE {
                            biomes[biome_index(bx, by, bz)] =
                                mapper.biome(section.get_biome(bx, by, bz));
                        }
                    }
                }
            }
            None => {
                blocks.fill(air.0);
                biomes.fill(mapper.fallback_biome());
            }
        });

        sections.push(Section {
            y: section_y,
            blocks: Paletted::from_values(&blocks),
            water: any_water.then(|| Paletted::from_values(&waters)),
            biomes: Paletted::from_values(&biomes),
        });
    }

    let pos = view.pos();
    Chunk {
        coord: ChunkCoord::new(pos.0.x, pos.0.y),
        min_y: first_section * 16,
        height: (last_section - first_section + 1) * 16,
        stage,
        sections,
        mapper: Arc::clone(mapper),
    }
}