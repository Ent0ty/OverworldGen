use crate::world::worldgen::beardifier::Beardifier;

use crate::util::density_volume::DensityVolume;

pub fn block_pos_as_long(x: i32, y: i32, z: i32) -> i64 {
    ((i64::from(x) & 0x3FF_FFFF) << 38)
        | (i64::from(y) & 0xFFF)
        | ((i64::from(z) & 0x3FF_FFFF) << 12)
}

#[derive(Debug, Clone)]
pub struct CacheCell {
    pub volume: Option<DensityVolume>,
    pub buffer: Vec<f32>,
    pub value_key: i64,
    pub value: f32,
}

impl Default for CacheCell {
    fn default() -> Self {
        Self {
            volume: None,
            buffer: Vec::new(),
            value_key: 0,
            value: f32::NAN,
        }
    }
}

/// Upper bound for buffers kept in [`SamplerContext::pool`], so a context cannot hold on to
/// an unbounded amount of memory.
const MAX_POOLED_BUFFERS: usize = 64;

#[derive(Default)]
pub struct SamplerContext<'a> {
    pub beardifier: Option<&'a Beardifier>,
    pub cache_cells: Option<Vec<CacheCell>>,
    /// Recycled scratch buffers for volume sampling (see [`Self::take_buffer`]).
    pool: Vec<Vec<f32>>,
}

impl<'a> SamplerContext<'a> {
    pub const fn uncached() -> Self {
        Self {
            beardifier: None,
            cache_cells: None,
            pool: Vec::new(),
        }
    }

    pub const fn cached() -> Self {
        Self {
            beardifier: None,
            cache_cells: Some(Vec::new()),
            pool: Vec::new(),
        }
    }

    #[must_use]
    pub const fn with_beardifier(mut self, beardifier: Option<&'a Beardifier>) -> Self {
        self.beardifier = beardifier;
        self
    }

    /// Returns a zero-filled buffer of exactly `size` elements, reusing the allocation of a
    /// previously returned buffer when one is available. The contents are identical to
    /// `vec![0.0f32; size]`; only the allocation is saved.
    pub fn take_buffer(&mut self, size: usize) -> Vec<f32> {
        let mut buffer = self.pool.pop().unwrap_or_default();
        buffer.clear();
        buffer.resize(size, 0.0);
        buffer
    }

    /// Hands a buffer obtained from [`Self::take_buffer`] back for reuse.
    pub fn give_buffer(&mut self, buffer: Vec<f32>) {
        if self.pool.len() < MAX_POOLED_BUFFERS {
            self.pool.push(buffer);
        }
    }

    pub fn cache_cell(&mut self, id: usize) -> Option<&mut CacheCell> {
        let cells = self.cache_cells.as_mut()?;
        if id >= cells.len() {
            let new_size = (id + 1).div_ceil(16) * 16;
            cells.resize_with(new_size, CacheCell::default);
        }
        Some(&mut cells[id])
    }
}