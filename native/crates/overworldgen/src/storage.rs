//! Paletted storage and Bedrock-style bit packing.

use std::collections::HashMap;

/// Fixed-length paletted `u32` storage (block state or biome IDs).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Paletted {
    palette: Vec<u32>,
    /// `None` ⇒ all cells use palette index 0.
    indices: Option<Box<[u16]>>,
    len: usize,
}

impl Paletted {
    /// Storage where all `len` cells have the same value.
    pub fn uniform(value: u32, len: usize) -> Self {
        Self {
            palette: vec![value],
            indices: None,
            len,
        }
    }

    /// Builds the palette from raw values (order = order of first occurrence).
    pub fn from_values(values: &[u32]) -> Self {
        const LINEAR_LIMIT: usize = 16;
        let mut palette: Vec<u32> = Vec::new();
        let mut indices: Vec<u16> = Vec::with_capacity(values.len());
        let mut map: Option<HashMap<u32, u16>> = None;
        let mut last = (u32::MAX, 0u16);
        let mut has_last = false;
        for &value in values {
            let index = if has_last && last.0 == value {
                last.1
            } else {
                let index = if let Some(map) = map.as_mut() {
                    match map.get(&value) {
                        Some(&i) => i,
                        None => {
                            let i = palette.len() as u16;
                            palette.push(value);
                            map.insert(value, i);
                            i
                        }
                    }
                } else {
                    match palette.iter().position(|&p| p == value) {
                        Some(i) => i as u16,
                        None => {
                            let i = palette.len() as u16;
                            palette.push(value);
                            if palette.len() >= LINEAR_LIMIT {
                                let mut built = HashMap::with_capacity(palette.len() * 2);
                                for (j, &p) in palette.iter().enumerate() {
                                    built.insert(p, j as u16);
                                }
                                map = Some(built);
                            }
                            i
                        }
                    }
                };
                last = (value, index);
                has_last = true;
                index
            };
            indices.push(index);
        }
        if palette.len() <= 1 {
            if palette.is_empty() {
                palette.push(0);
            }
            return Self {
                palette,
                indices: None,
                len: values.len(),
            };
        }
        Self {
            palette,
            indices: Some(indices.into_boxed_slice()),
            len: values.len(),
        }
    }

    /// Builds from palette and indices (e.g. when decoding). Validates the indices.
    pub fn from_parts(palette: Vec<u32>, indices: Option<Vec<u16>>, len: usize) -> Option<Self> {
        if palette.is_empty() {
            return None;
        }
        match indices {
            None => (palette.len() == 1).then_some(Self {
                palette,
                indices: None,
                len,
            }),
            Some(indices) => {
                if indices.len() != len || indices.iter().any(|&i| i as usize >= palette.len()) {
                    return None;
                }
                Some(Self {
                    palette,
                    indices: Some(indices.into_boxed_slice()),
                    len,
                })
            }
        }
    }

    pub const fn len(&self) -> usize {
        self.len
    }

    pub const fn is_empty(&self) -> bool {
        self.len == 0
    }

    pub fn palette(&self) -> &[u32] {
        &self.palette
    }

    /// All cells have the same value.
    pub fn is_uniform(&self) -> bool {
        self.indices.is_none()
    }

    /// Value of cell `i`.
    #[inline]
    pub fn get(&self, i: usize) -> u32 {
        match &self.indices {
            None => self.palette[0],
            Some(indices) => self.palette[indices[i] as usize],
        }
    }

    /// Palette index of cell `i`.
    #[inline]
    pub fn index_at(&self, i: usize) -> u16 {
        match &self.indices {
            None => 0,
            Some(indices) => indices[i],
        }
    }

    pub fn iter(&self) -> impl Iterator<Item = u32> + '_ {
        (0..self.len).map(|i| self.get(i))
    }
}

/// Bedrock bit width per palette size; `0` means uniform.
pub const fn bits_for_palette(palette_len: usize) -> u8 {
    match palette_len {
        0 | 1 => 0,
        2 => 1,
        3..=4 => 2,
        5..=8 => 3,
        9..=16 => 4,
        17..=32 => 5,
        33..=64 => 6,
        65..=256 => 8,
        _ => 16,
    }
}

/// Entries per 32-bit word (entries never cross word boundaries).
pub const fn entries_per_word(bits: u8) -> usize {
    32 / bits as usize
}

/// Number of 32-bit words for `len` entries at `bits` bits per entry.
pub const fn word_count(bits: u8, len: usize) -> usize {
    if bits == 0 {
        0
    } else {
        len.div_ceil(entries_per_word(bits))
    }
}

/// Packs palette indices into 32-bit words (little endian in the caller's memory).
pub fn pack(indices: impl ExactSizeIterator<Item = u16>, bits: u8) -> Vec<u32> {
    if bits == 0 {
        return Vec::new();
    }
    let per_word = entries_per_word(bits);
    let mut words = vec![0u32; word_count(bits, indices.len())];
    for (i, index) in indices.enumerate() {
        words[i / per_word] |= (index as u32) << ((i % per_word) * bits as usize);
    }
    words
}

/// Counterpart of [`pack`].
pub fn unpack(words: &[u32], bits: u8, len: usize) -> Option<Vec<u16>> {
    if bits == 0 {
        return Some(vec![0; len]);
    }
    if words.len() != word_count(bits, len) {
        return None;
    }
    let per_word = entries_per_word(bits);
    let mask = if bits >= 16 { 0xFFFF } else { (1u32 << bits) - 1 };
    Some(
        (0..len)
            .map(|i| ((words[i / per_word] >> ((i % per_word) * bits as usize)) & mask) as u16)
            .collect(),
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn uniform_and_values() {
        let u = Paletted::uniform(7, 4096);
        assert!(u.is_uniform());
        assert_eq!(u.get(4095), 7);

        let p = Paletted::from_values(&[5, 5, 9, 5, 9, 11]);
        assert_eq!(p.palette(), &[5, 9, 11]);
        assert_eq!(p.iter().collect::<Vec<_>>(), vec![5, 5, 9, 5, 9, 11]);
        assert!(!p.is_uniform());

        let single = Paletted::from_values(&[3, 3, 3]);
        assert!(single.is_uniform());
        assert_eq!(single.palette(), &[3]);
    }

    #[test]
    fn from_parts_validates() {
        assert!(Paletted::from_parts(vec![], None, 4).is_none());
        assert!(Paletted::from_parts(vec![1, 2], None, 4).is_none());
        assert!(Paletted::from_parts(vec![1, 2], Some(vec![0, 1, 2, 0]), 4).is_none());
        assert!(Paletted::from_parts(vec![1, 2], Some(vec![0, 1, 1, 0]), 4).is_some());
    }

    #[test]
    fn bit_widths_match_bedrock() {
        assert_eq!(bits_for_palette(1), 0);
        assert_eq!(bits_for_palette(2), 1);
        assert_eq!(bits_for_palette(4), 2);
        assert_eq!(bits_for_palette(5), 3);
        assert_eq!(bits_for_palette(9), 4);
        assert_eq!(bits_for_palette(17), 5);
        assert_eq!(bits_for_palette(33), 6);
        assert_eq!(bits_for_palette(65), 8);
        assert_eq!(bits_for_palette(257), 16);
    }

    #[test]
    fn pack_unpack_roundtrip_all_widths() {
        for (palette_len, bits) in [(2, 1u8), (4, 2), (8, 3), (16, 4), (32, 5), (64, 6), (256, 8), (1000, 16)] {
            let values: Vec<u16> = (0..4096).map(|i| ((i * 7 + 3) % palette_len) as u16).collect();
            let words = pack(values.iter().copied(), bits);
            assert_eq!(words.len(), word_count(bits, 4096), "bits={bits}");
            assert_eq!(unpack(&words, bits, 4096).unwrap(), values, "bits={bits}");
        }
    }

    #[test]
    fn word_counts_match_bedrock_sizes() {
        // 4096 blocks: 1 bit => 128 words, 4 bits => 512, 16 bits => 2048; 3 bits => 10 per word => 410.
        assert_eq!(word_count(1, 4096), 128);
        assert_eq!(word_count(3, 4096), 410);
        assert_eq!(word_count(4, 4096), 512);
        assert_eq!(word_count(16, 4096), 2048);
        assert_eq!(word_count(2, 64), 4);
    }

    #[test]
    fn unpack_rejects_wrong_length() {
        assert!(unpack(&[0; 3], 4, 4096).is_none());
    }
}