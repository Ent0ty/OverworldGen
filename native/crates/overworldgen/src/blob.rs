//! `ChunkBlob v1` (little endian, 4-byte aligned) for transport over the C ABI.
//! ```text
//! Header (32 bytes)
//!   0  [u8;4] magic "OGB1"
//!   4  u16    version (= 1)
//!   6  u16    flags: bit0 = at least one section has a water layer
//!                    bit1 = biomes expanded to 16³ (otherwise native 4³)
//!   8  i32    chunk_x
//!  12  i32    chunk_z
//!  16  i32    min_y
//!  20  u16    section_count
//!  22  u8     stage (1 Biomes, 2 Terrain, 3 Features)
//!  23  u8     reserved (0)
//!  24  u64    palette_hash (see BlockPalette::hash)
//! Section × section_count
//!   i16 section_y | u8 layer_count (1|2) | u8 reserved
//!   Storage × layer_count   (blocks; optional water)
//!   Storage                 (biomes)
//! Storage
//!   u8 bits (0,1,2,3,4,5,6,8,16) | u8 reserved | u16 palette_len
//!   u32 × palette_len       (BlockStateId or Bedrock biome ID)
//!   u32 × word_count        (only when bits > 0; entry i in word i/(32/bits) at bit (i%(32/bits))*bits)
//! ```
//! Cell order: blocks/expanded biomes `(x<<8)|(z<<4)|y`, native biomes `(x<<4)|(z<<2)|y`.

use crate::chunk::{Chunk, Section};
use crate::error::{Error, Result};
use crate::layout::{BIOME_SECTION_SIZE, BIOMES_PER_SECTION, BLOCKS_PER_SECTION, biome_index};
use crate::storage::{Paletted, bits_for_palette, pack, unpack, word_count};
use crate::types::Stage;

pub const MAGIC: [u8; 4] = *b"OGB1";
pub const VERSION: u16 = 1;
pub const HEADER_LEN: usize = 32;

pub const FLAG_WATER_LAYER: u16 = 1;
pub const FLAG_BIOMES_EXPANDED: u16 = 2;

/// Section storage layers without a water layer.
const LAYER_COUNT_BLOCKS: u8 = 1;
/// Section storage layers with a water layer.
const LAYER_COUNT_BLOCKS_AND_WATER: u8 = 2;

/// Options for [`encode`].
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct BlobOptions {
    /// Expand biomes to 16×16×16 (Bedrock disk/PocketMine format). Default: `true`.
    pub expand_biomes: bool,
}

impl Default for BlobOptions {
    fn default() -> Self {
        Self { expand_biomes: true }
    }
}

fn write_storage(out: &mut Vec<u8>, palette: &[u32], indices: impl ExactSizeIterator<Item = u16>) {
    let bits = bits_for_palette(palette.len());
    out.push(bits);
    out.push(0);
    out.extend_from_slice(&(palette.len() as u16).to_le_bytes());
    for &p in palette {
        out.extend_from_slice(&p.to_le_bytes());
    }
    for word in pack(indices, bits) {
        out.extend_from_slice(&word.to_le_bytes());
    }
}

fn write_paletted(out: &mut Vec<u8>, storage: &Paletted) {
    write_storage(out, storage.palette(), (0..storage.len()).map(|i| storage.index_at(i)));
}

fn write_biomes_expanded(out: &mut Vec<u8>, storage: &Paletted) {
    let indices = (0..BLOCKS_PER_SECTION).map(|i| {
        let (x, z, y) = (i >> 8, (i >> 4) & 15, i & 15);
        storage.index_at(biome_index(x / BIOME_SECTION_SIZE, y / BIOME_SECTION_SIZE, z / BIOME_SECTION_SIZE))
    });
    write_storage(out, storage.palette(), indices);
}

/// Encodes a chunk as a blob.
pub fn encode(chunk: &Chunk, options: BlobOptions) -> Vec<u8> {
    let has_water = chunk.sections().iter().any(|s| s.water.is_some());
    let mut flags = 0u16;
    if has_water {
        flags |= FLAG_WATER_LAYER;
    }
    if options.expand_biomes {
        flags |= FLAG_BIOMES_EXPANDED;
    }

    let mut out = Vec::with_capacity(HEADER_LEN + chunk.sections().len() * 2048);
    out.extend_from_slice(&MAGIC);
    out.extend_from_slice(&VERSION.to_le_bytes());
    out.extend_from_slice(&flags.to_le_bytes());
    out.extend_from_slice(&chunk.coord().x.to_le_bytes());
    out.extend_from_slice(&chunk.coord().z.to_le_bytes());
    out.extend_from_slice(&chunk.min_y().to_le_bytes());
    out.extend_from_slice(&(chunk.sections().len() as u16).to_le_bytes());
    out.push(chunk.stage() as u8);
    out.push(0);
    out.extend_from_slice(&chunk.palette().hash().to_le_bytes());
    debug_assert_eq!(out.len(), HEADER_LEN);

    for section in chunk.sections() {
        out.extend_from_slice(&(section.y as i16).to_le_bytes());
        let layer_count = if section.water.is_some() { LAYER_COUNT_BLOCKS_AND_WATER } else { LAYER_COUNT_BLOCKS };
        out.push(layer_count);
        out.push(0);
        write_paletted(&mut out, &section.blocks);
        if let Some(water) = &section.water {
            write_paletted(&mut out, water);
        }
        if options.expand_biomes {
            write_biomes_expanded(&mut out, &section.biomes);
        } else {
            write_paletted(&mut out, &section.biomes);
        }
    }
    out
}

/// Decoded header.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct BlobHeader {
    pub flags: u16,
    pub chunk_x: i32,
    pub chunk_z: i32,
    pub min_y: i32,
    pub section_count: u16,
    pub stage: Stage,
    pub palette_hash: u64,
}

/// Decoded blob (without palette; it comes from the engine).
#[derive(Clone, Debug)]
pub struct DecodedBlob {
    pub header: BlobHeader,
    pub sections: Vec<Section>,
}

struct Reader<'a> {
    data: &'a [u8],
    pos: usize,
}

impl<'a> Reader<'a> {
    fn take(&mut self, n: usize) -> Result<&'a [u8]> {
        let end = self.pos.checked_add(n).filter(|&e| e <= self.data.len());
        let end = end.ok_or_else(|| Error::Blob("unexpected end of data".into()))?;
        let slice = &self.data[self.pos..end];
        self.pos = end;
        Ok(slice)
    }
    fn u8(&mut self) -> Result<u8> {
        Ok(self.take(1)?[0])
    }
    fn array<const N: usize>(&mut self) -> Result<[u8; N]> {
        let mut out = [0u8; N];
        out.copy_from_slice(self.take(N)?);
        Ok(out)
    }
    fn u16(&mut self) -> Result<u16> {
        Ok(u16::from_le_bytes(self.array()?))
    }
    fn i16(&mut self) -> Result<i16> {
        Ok(i16::from_le_bytes(self.array()?))
    }
    fn u32(&mut self) -> Result<u32> {
        Ok(u32::from_le_bytes(self.array()?))
    }
    fn i32(&mut self) -> Result<i32> {
        Ok(i32::from_le_bytes(self.array()?))
    }
    fn u64(&mut self) -> Result<u64> {
        Ok(u64::from_le_bytes(self.array()?))
    }
}

fn read_storage(r: &mut Reader<'_>, len: usize) -> Result<Paletted> {
    let bits = r.u8()?;
    let _reserved = r.u8()?;
    let palette_len = r.u16()? as usize;
    if !matches!(bits, 0 | 1 | 2 | 3 | 4 | 5 | 6 | 8 | 16) || palette_len == 0 {
        return Err(Error::Blob(format!("invalid storage header (bits={bits}, palette={palette_len})")));
    }
    if bits != bits_for_palette(palette_len) {
        return Err(Error::Blob("bit width does not match palette size".into()));
    }
    let mut palette = Vec::with_capacity(palette_len);
    for _ in 0..palette_len {
        palette.push(r.u32()?);
    }
    let words = word_count(bits, len);
    let mut raw = Vec::with_capacity(words);
    for _ in 0..words {
        raw.push(r.u32()?);
    }
    let indices = if bits == 0 {
        None
    } else {
        Some(unpack(&raw, bits, len).ok_or_else(|| Error::Blob("bad word count".into()))?)
    };
    Paletted::from_parts(palette, indices, len).ok_or_else(|| Error::Blob("palette index out of range".into()))
}

/// Decodes a blob (strict: any deviation is an error).
pub fn decode(data: &[u8]) -> Result<DecodedBlob> {
    let mut r = Reader { data, pos: 0 };
    if r.take(4)? != MAGIC {
        return Err(Error::Blob("bad magic".into()));
    }
    let version = r.u16()?;
    if version != VERSION {
        return Err(Error::Blob(format!("unsupported version {version}")));
    }
    let flags = r.u16()?;
    let chunk_x = r.i32()?;
    let chunk_z = r.i32()?;
    let min_y = r.i32()?;
    let section_count = r.u16()?;
    let stage = Stage::from_u8(r.u8()?).ok_or_else(|| Error::Blob("bad stage".into()))?;
    let _reserved = r.u8()?;
    let palette_hash = r.u64()?;

    let biome_len = if flags & FLAG_BIOMES_EXPANDED != 0 { BLOCKS_PER_SECTION } else { BIOMES_PER_SECTION };
    let mut sections = Vec::with_capacity(section_count as usize);
    for _ in 0..section_count {
        let y = r.i16()? as i32;
        let layers = r.u8()?;
        let _reserved = r.u8()?;
        if !(LAYER_COUNT_BLOCKS..=LAYER_COUNT_BLOCKS_AND_WATER).contains(&layers) {
            return Err(Error::Blob(format!("bad layer count {layers}")));
        }
        let blocks = read_storage(&mut r, BLOCKS_PER_SECTION)?;
        let water = if layers == LAYER_COUNT_BLOCKS_AND_WATER { Some(read_storage(&mut r, BLOCKS_PER_SECTION)?) } else { None };
        let biomes = read_storage(&mut r, biome_len)?;
        sections.push(Section { y, blocks, water, biomes });
    }
    if r.pos != data.len() {
        return Err(Error::Blob("trailing bytes".into()));
    }
    Ok(DecodedBlob {
        header: BlobHeader { flags, chunk_x, chunk_z, min_y, section_count, stage, palette_hash },
        sections,
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    // Roundtrip tests with real chunks live in `tests/engine.rs` (needs loaded registries).
    #[test]
    fn decode_rejects_garbage() {
        assert!(decode(b"").is_err());
        assert!(decode(b"XXXX").is_err());
        let mut bad = Vec::new();
        bad.extend_from_slice(&MAGIC);
        bad.extend_from_slice(&2u16.to_le_bytes());
        bad.extend_from_slice(&[0; 32]);
        assert!(matches!(decode(&bad), Err(Error::Blob(m)) if m.contains("version")));
    }

    #[test]
    fn storage_roundtrip() {
        let values: Vec<u32> = (0..4096).map(|i| 100 + (i % 7) as u32).collect();
        let p = Paletted::from_values(&values);
        let mut buf = Vec::new();
        write_paletted(&mut buf, &p);
        let mut r = Reader { data: &buf, pos: 0 };
        let back = read_storage(&mut r, 4096).unwrap();
        assert_eq!(r.pos, buf.len());
        assert_eq!(back.iter().collect::<Vec<_>>(), values);

        let u = Paletted::uniform(5, 4096);
        let mut buf = Vec::new();
        write_paletted(&mut buf, &u);
        assert_eq!(buf.len(), 4 + 4); // header + 1 palette entry, no words
        let mut r = Reader { data: &buf, pos: 0 };
        assert!(read_storage(&mut r, 4096).unwrap().is_uniform());
    }

    #[test]
    fn expanded_biomes_match_native() {
        let native: Vec<u32> = (0..64).map(|i| (i % 5) as u32).collect();
        let p = Paletted::from_values(&native);
        let mut buf = Vec::new();
        write_biomes_expanded(&mut buf, &p);
        let mut r = Reader { data: &buf, pos: 0 };
        let wide = read_storage(&mut r, 4096).unwrap();
        for x in 0..16 {
            for z in 0..16 {
                for y in 0..16 {
                    let i = (x << 8) | (z << 4) | y;
                    assert_eq!(wide.get(i), p.get(biome_index(x / 4, y / 4, z / 4)));
                }
            }
        }
    }
}