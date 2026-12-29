//! Integration tests: all tests share one `Engine` (registries load once per process).

use std::collections::{BTreeSet, HashMap};
use std::sync::OnceLock;

use overworldgen::blob::{self, BlobOptions};
use overworldgen::{
    Chunk, ChunkCoord, Engine, EngineConfig, FlatLayer, Generator, GeneratorSpec, Preset, Stage,
};
use shulkr::world::block::BlockState as JavaState;

fn config() -> EngineConfig {
    EngineConfig {
        worker_threads: 4,
        store_recycle_after: None,
        ..EngineConfig::default()
    }
}

fn engine() -> &'static Engine {
    static ENGINE: OnceLock<Engine> = OnceLock::new();
    ENGINE.get_or_init(|| Engine::new(config()).expect("engine"))
}

fn flat(preset: &str) -> GeneratorSpec {
    GeneratorSpec::overworld(1).with_preset(Preset::Superflat {
        preset: Some(preset.into()),
        layers: vec![],
        biome: None,
        features: false,
        lakes: false,
    })
}

fn name(chunk: &Chunk, x: usize, y: i32, z: usize) -> &str {
    &chunk.block_state(x, y, z).expect("in range").name
}

#[test]
fn mapping_covers_java_registry() {
    let r = engine().mapping_report();
    println!(
        "java states: {}, mapped: {}, missing: {}, unique bedrock states: {}, waterlogged: {}",
        r.java_states, r.mapped_states, r.missing_states.len(), r.unique_bedrock_states, r.waterlogged_states
    );
    println!("missing (first 25): {:?}", &r.missing_states[..r.missing_states.len().min(25)]);
    println!("biomes: {}/{} missing {:?}", r.mapped_biomes, r.java_biomes, r.missing_biomes);
    assert_eq!(r.mapped_states + r.missing_states.len(), r.java_states);
    assert!(r.java_states > 25_000, "suspiciously small registry: {}", r.java_states);
    assert!(r.missing_biomes.is_empty(), "unmapped biomes: {:?}", r.missing_biomes);
    assert!(
        r.missing_states.is_empty(),
        "{} Java block states without Bedrock mapping, e.g. {:?}",
        r.missing_states.len(),
        &r.missing_states[..r.missing_states.len().min(10)]
    );
}

#[test]
fn mapped_states_are_valid_bedrock_states() {
    let path = concat!(env!("CARGO_MANIFEST_DIR"), "/../../resources/vanilla/block_states.json");
    let doc: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(path).unwrap()).unwrap();
    let blocks = doc["blocks"].as_object().unwrap();

    let (mut unknown_blocks, mut unknown_props, mut bad_values) = (BTreeSet::new(), BTreeSet::new(), BTreeSet::new());
    for (_, state) in engine().palette().iter() {
        let Some(allowed) = blocks.get(&state.name).and_then(|v| v.as_object()) else {
            unknown_blocks.insert(state.name.clone());
            continue;
        };
        for (prop, value) in &state.states {
            let Some(values) = allowed.get(prop).and_then(|v| v.as_array()) else {
                unknown_props.insert(format!("{}.{prop}", state.name));
                continue;
            };
            let ok = values.iter().any(|a| match (a, value) {
                (serde_json::Value::Bool(b), overworldgen::StateValue::Int(i)) => (*b as i64) == *i,
                (serde_json::Value::Bool(b), overworldgen::StateValue::Bool(c)) => b == c,
                (serde_json::Value::Number(n), overworldgen::StateValue::Int(i)) => n.as_i64() == Some(*i),
                (serde_json::Value::String(s), overworldgen::StateValue::String(t)) => s == t,
                _ => false,
            });
            if !ok {
                bad_values.insert(format!("{}.{prop}={value}", state.name));
            }
        }
    }
    println!("Bedrock block list: {} blocks (version {})", blocks.len(), doc["version"]);
    println!("unknown blocks ({}): {:?}", unknown_blocks.len(), unknown_blocks.iter().take(30).collect::<Vec<_>>());
    println!("unknown properties ({}): {:?}", unknown_props.len(), unknown_props.iter().take(30).collect::<Vec<_>>());
    println!("bad values ({}): {:?}", bad_values.len(), bad_values.iter().take(30).collect::<Vec<_>>());

    let total = engine().palette().len();
    let invalid = unknown_blocks.len() + unknown_props.len() + bad_values.len();
    assert!(total > 1000);
    // Table and Bedrock list come from different sources: deviations are only reported, with a bound.
    assert!(invalid * 100 <= total, "{invalid} of {total} palette entries are not valid Bedrock states");
}

#[test]
fn waterlogging_goes_to_the_second_layer() {
    let mapper = engine().mapper();
    let state_of = |key: &str, waterlogged: Option<&str>| {
        JavaState::all()
            .into_iter()
            .find(|s| {
                s.as_block().key().to_string() == key
                    && waterlogged.is_none_or(|w| s.properties().contains(&("waterlogged", w)))
            })
            .unwrap_or_else(|| panic!("no java state for {key}"))
    };

    let (id, wl) = mapper.block(state_of("minecraft:oak_slab", Some("true")).state_id());
    assert!(wl, "waterlogged slab must have a water layer");
    assert!(engine().palette().get(id).unwrap().name.contains("slab"));

    let (_, wl) = mapper.block(state_of("minecraft:oak_slab", Some("false")).state_id());
    assert!(!wl);

    for key in ["minecraft:seagrass", "minecraft:tall_seagrass", "minecraft:kelp", "minecraft:bubble_column"] {
        let (_, wl) = mapper.block(state_of(key, None).state_id());
        assert!(wl, "{key} implies water");
    }

    let (id, wl) = mapper.block(state_of("minecraft:water", None).state_id());
    assert!(!wl);
    assert_eq!(id, mapper.water());
    assert_eq!(engine().palette().get(mapper.water()).unwrap().name, "minecraft:water");
    assert_eq!(engine().palette().get(mapper.air()).unwrap().name, "minecraft:air");
}

#[test]
fn palette_is_stable_and_exportable() {
    let a = engine().palette().hash();
    // Second engine (same configuration) -> identical palette.
    let other = Engine::new(config()).unwrap();
    assert_eq!(other.palette().hash(), a);
    assert_eq!(other.palette().len(), engine().palette().len());
    let json: serde_json::Value = serde_json::from_str(&engine().palette().to_json().unwrap()).unwrap();
    assert_eq!(json.as_array().unwrap().len(), engine().palette().len());
    assert_eq!(json[0]["name"], "minecraft:air");
}

#[test]
fn overworld_terrain_chunk_is_sane() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(42)).unwrap();
    let chunk = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();

    assert_eq!(chunk.coord(), ChunkCoord::new(0, 0));
    assert_eq!(chunk.stage(), Stage::Terrain);
    assert_eq!((chunk.min_y(), chunk.height(), chunk.max_y()), (-64, 384, 319));
    assert_eq!(chunk.sections().len(), 24);
    assert_eq!(chunk.sections()[0].y, -4);
    assert_eq!(chunk.sections()[23].y, 19);

    for x in 0..16 {
        for z in 0..16 {
            assert_eq!(name(&chunk, x, -64, z), "minecraft:bedrock", "({x},{z})");
        }
    }
    let top = chunk.top_block_y(8, 8).expect("terrain column");
    assert!((-60..320).contains(&top), "top = {top}");
    assert_eq!(name(&chunk, 8, 319, 8), "minecraft:air");
    assert!(chunk.non_air_count() > 20_000);
    assert!(chunk.block_state(0, 400, 0).is_none());
    assert!(chunk.block_state(16, 0, 0).is_none());

    let known: BTreeSet<u32> = engine().mapper().biomes().iter().map(|(_, id)| *id).collect();
    for s in chunk.sections() {
        for b in s.biomes.palette() {
            assert!(known.contains(b), "unknown bedrock biome {b}");
        }
    }
    let stats = g.stats();
    assert_eq!((stats.requests, stats.terrain_requests, stats.errors, stats.panics), (1, 1, 0, 0));
}

#[test]
fn negative_chunk_coordinates_work() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(42)).unwrap();
    let chunk = g.generate(ChunkCoord::new(-5, -7), Stage::Terrain).unwrap();
    assert_eq!(chunk.coord(), ChunkCoord::new(-5, -7));
    assert!(chunk.non_air_count() > 0);
}

#[test]
fn biomes_stage_has_biomes_but_no_blocks() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(42)).unwrap();
    let chunk = g.generate(ChunkCoord::new(2, 3), Stage::Biomes).unwrap();
    assert_eq!(chunk.stage(), Stage::Biomes);
    assert_eq!(chunk.non_air_count(), 0);
    let distinct: BTreeSet<u32> = chunk.sections().iter().flat_map(|s| s.biomes.palette().iter().copied()).collect();
    assert!(!distinct.is_empty());
}

#[test]
fn features_chunk_adds_content_on_top_of_terrain() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(42)).unwrap();
    let terrain = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    let full = g.generate(ChunkCoord::new(0, 0), Stage::Features).unwrap();
    assert_eq!(full.stage(), Stage::Features);
    assert_ne!(terrain.content_hash(), full.content_hash(), "features must change the chunk");
    assert_eq!(g.stats().features_requests, 1);
}

#[test]
fn biome_at_matches_chunk_biomes() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(42)).unwrap();
    let chunk = g.generate(ChunkCoord::new(-1, 2), Stage::Terrain).unwrap();
    for (x, y, z) in [(-16, 64, 32), (-1, 0, 47), (-9, -60, 40), (-3, 300, 35)] {
        let from_api = g.biome_at(x, y, z).unwrap();
        let from_chunk = chunk.biome_id(x.rem_euclid(16) as usize, y, z.rem_euclid(16) as usize);
        assert_eq!(from_api, from_chunk, "at ({x},{y},{z})");
        assert!(from_api.is_some());
    }
    assert_eq!(g.biome_at(0, 5000, 0).unwrap(), None);
    assert_eq!(g.biome_at(0, -5000, 0).unwrap(), None);
}

#[test]
fn same_seed_and_order_is_reproducible_and_seeds_differ() {
    let sequence = [ChunkCoord::new(0, 0), ChunkCoord::new(1, 0), ChunkCoord::new(0, 1)];
    let run = |seed| {
        let g = engine().isolated_generator(GeneratorSpec::overworld(seed)).unwrap();
        sequence.iter().map(|&c| g.generate(c, Stage::Features).unwrap().content_hash()).collect::<Vec<_>>()
    };
    let a = run(7);
    let b = run(7);
    let c = run(8);
    assert_eq!(a, b, "same seed + same request order must be identical");
    assert_ne!(a, c, "different seeds must differ");
}

#[test]
fn final_chunks_do_not_change_when_neighbours_are_generated() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(11)).unwrap();
    let p = ChunkCoord::new(3, -2);
    let before = g.generate(p, Stage::Features).unwrap().content_hash();

    // Bring everything up to distance 2 to Features: their feature passes may no longer change P.
    let ring: Vec<_> = p.square(2).filter(|&c| c != p).collect();
    for r in g.generate_batch(&ring, Stage::Features) {
        r.unwrap();
    }
    let after = g.generate(p, Stage::Features).unwrap().content_hash();
    assert_eq!(before, after, "a final chunk must be stable");
}

#[test]
fn parallel_batch_is_complete_and_matches_the_store() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(21)).unwrap();
    let coords: Vec<_> = ChunkCoord::new(0, 0).square(1).chain(ChunkCoord::new(5, 5).square(1)).collect();
    let results = g.generate_batch(&coords, Stage::Features);
    assert_eq!(results.len(), coords.len());

    let mut hashes = HashMap::new();
    for (coord, result) in coords.iter().zip(results) {
        let chunk = result.unwrap_or_else(|e| panic!("{coord:?}: {e}"));
        assert_eq!(chunk.coord(), *coord, "result order must match request order");
        assert_eq!(chunk.stage(), Stage::Features);
        hashes.insert(*coord, chunk.content_hash());
    }
    // Batch results must match what the store returns now.
    for (coord, hash) in &hashes {
        assert_eq!(g.generate(*coord, Stage::Features).unwrap().content_hash(), *hash, "{coord:?}");
    }
    assert!(g.stats().features_requests >= (coords.len() * 2) as u64);
}

#[test]
fn many_threads_requesting_the_same_chunk_agree() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(33)).unwrap();
    let hashes: Vec<u64> = std::thread::scope(|s| {
        let handles: Vec<_> = (0..6)
            .map(|_| {
                let g = g.clone();
                s.spawn(move || g.generate(ChunkCoord::new(0, 0), Stage::Features).unwrap().content_hash())
            })
            .collect();
        handles.into_iter().map(|h| h.join().unwrap()).collect()
    });
    assert!(hashes.windows(2).all(|w| w[0] == w[1]), "{hashes:?}");
}

#[test]
fn prefetch_warms_the_store_without_errors() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(5)).unwrap();
    let coords: Vec<_> = ChunkCoord::new(10, 10).square(1).collect();
    for r in g.prefetch(&coords, Stage::Terrain) {
        r.unwrap();
    }
    assert_eq!(g.stats().terrain_requests, 9);
}

/// Informational: how strongly does the result depend on request order?
/// (chunkgen/vanilla: overlapping feature writes depend on order.)
#[test]
#[ignore = "informational, slow"]
fn order_dependence_report() {
    let coords: Vec<_> = ChunkCoord::new(0, 0).square(1).collect();
    let hashes = |order: &[ChunkCoord]| {
        let g = engine().isolated_generator(GeneratorSpec::overworld(99)).unwrap();
        let mut map = HashMap::new();
        for &c in order {
            map.insert(c, g.generate(c, Stage::Features).unwrap().content_hash());
        }
        map
    };
    let forward = hashes(&coords);
    let mut reversed = coords.clone();
    reversed.reverse();
    let backward = hashes(&reversed);
    let differing = coords.iter().filter(|c| forward[c] != backward[c]).count();
    println!("{differing} of {} chunks differ between forward and reverse request order", coords.len());
}

#[test]
fn loot_tables_only_read_generated_chunks_and_survive_store_recycling() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(12345)).unwrap();
    assert!(g.loot_tables(ChunkCoord::new(1, 0)).is_err(), "must not generate on loot lookup");
    g.generate(ChunkCoord::new(0, 0), Stage::Features).unwrap();
    let loot = g.loot_tables(ChunkCoord::new(1, 0)).unwrap();
    assert!(
        loot.iter().any(|e| e.table == "minecraft:chests/ruined_portal"),
        "neighbor chunk loot missing: {loot:?}"
    );
    let stats = g.stats();
    assert_eq!(stats.requests, 1, "loot lookup must not generate chunks");
    assert_eq!(stats.store_recycles, 0);

    let cfg = EngineConfig { store_recycle_after: Some(1), ..config() };
    let recycling_engine = Engine::new(cfg).unwrap();
    let g = recycling_engine.isolated_generator(GeneratorSpec::overworld(12345)).unwrap();
    g.generate(ChunkCoord::new(0, 0), Stage::Features).unwrap();
    assert!(g.stats().store_recycles >= 1, "{:?}", g.stats());
    assert!(g.loot_tables(ChunkCoord::new(0, 0)).is_ok(), "metadata must survive recycling");
}

#[test]
fn store_recycling_keeps_terrain_deterministic() {
    let cfg = EngineConfig { store_recycle_after: Some(3), ..config() };
    let engine = Engine::new(cfg).unwrap();
    let g = engine.isolated_generator(GeneratorSpec::overworld(5)).unwrap();
    let first = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap().content_hash();
    for i in 1..8 {
        g.generate(ChunkCoord::new(i, 0), Stage::Terrain).unwrap();
    }
    assert!(g.stats().store_recycles >= 2, "{:?}", g.stats());
    let again = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap().content_hash();
    assert_eq!(first, again);

    g.reset_store().unwrap();
    assert_eq!(g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap().content_hash(), first);
}

#[test]
fn shared_generators_are_deduplicated_per_spec() {
    let a = engine().generator(GeneratorSpec::overworld(77).with_preset(Preset::Debug)).unwrap();
    let b = engine().generator(GeneratorSpec::overworld(77).with_preset(Preset::Debug)).unwrap();
    let c = engine().generator(flat("the_void")).unwrap();
    a.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    assert_eq!(b.stats().requests, 1, "a and b must share one generator");
    assert_eq!(c.stats().requests, 0);
}

#[test]
fn nether_is_cropped_to_bedrock_height() {
    let g = engine().isolated_generator(GeneratorSpec::nether(1)).unwrap();
    let chunk = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    assert_eq!((chunk.min_y(), chunk.height(), chunk.max_y()), (0, 128, 127));
    assert_eq!(chunk.sections().len(), 8);
    for x in 0..16 {
        for z in 0..16 {
            assert_eq!(name(&chunk, x, 127, z), "minecraft:bedrock", "roof at ({x},{z})");
        }
    }
    assert!(chunk.block_state(0, 128, 0).is_none());
}

#[test]
fn nether_without_cropping_keeps_java_height() {
    let cfg = EngineConfig { crop_to_bedrock_height: false, ..config() };
    let engine = Engine::new(cfg).unwrap();
    let chunk = engine.isolated_generator(GeneratorSpec::nether(1)).unwrap().generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    assert_eq!(chunk.height(), 256);
}

#[test]
fn end_has_its_central_island() {
    let g = engine().isolated_generator(GeneratorSpec::end(1)).unwrap();
    let chunk = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    assert_eq!((chunk.min_y(), chunk.height()), (0, 256));
    let mut found = false;
    'outer: for x in 0..16 {
        for z in 0..16 {
            if let Some(top) = chunk.top_block_y(x, z)
                && name(&chunk, x, top, z) == "minecraft:end_stone"
            {
                found = true;
                break 'outer;
            }
        }
    }
    assert!(found, "no end stone in the origin chunk");
}

#[test]
fn superflat_named_preset() {
    let g = engine().isolated_generator(flat("classic_flat")).unwrap();
    let chunk = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    assert_eq!(name(&chunk, 4, -64, 4), "minecraft:bedrock");
    assert_eq!(name(&chunk, 4, -63, 4), "minecraft:dirt");
    assert_eq!(name(&chunk, 4, -62, 4), "minecraft:dirt");
    assert!(name(&chunk, 4, -61, 4).starts_with("minecraft:grass"), "{}", name(&chunk, 4, -61, 4));
    assert_eq!(name(&chunk, 4, -60, 4), "minecraft:air");
}

#[test]
fn superflat_custom_layers() {
    let spec = GeneratorSpec::overworld(1).with_preset(Preset::Superflat {
        preset: None,
        layers: vec![
            FlatLayer { block: "minecraft:stone".into(), height: 2 },
            FlatLayer { block: "minecraft:sand".into(), height: 1 },
        ],
        biome: Some("minecraft:desert".into()),
        features: false,
        lakes: false,
    });
    let g = engine().isolated_generator(spec).unwrap();
    let chunk = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    assert_eq!(name(&chunk, 0, -64, 0), "minecraft:stone");
    assert_eq!(name(&chunk, 0, -63, 0), "minecraft:stone");
    assert_eq!(name(&chunk, 0, -62, 0), "minecraft:sand");
    assert_eq!(name(&chunk, 0, -61, 0), "minecraft:air");
    assert_eq!(chunk.biome_id(0, -62, 0), Some(2), "desert = Bedrock biome 2");
}

#[test]
fn superflat_rejects_unknown_blocks() {
    let spec = GeneratorSpec::overworld(1).with_preset(Preset::Superflat {
        preset: None,
        layers: vec![FlatLayer { block: "minecraft:not_a_block".into(), height: 1 }],
        biome: None,
        features: false,
        lakes: false,
    });
    assert!(engine().isolated_generator(spec).is_err());
}

#[test]
fn single_biome_preset() {
    let spec = GeneratorSpec::overworld(3).with_preset(Preset::SingleBiome { biome: "minecraft:cherry_grove".into() });
    let g = engine().isolated_generator(spec).unwrap();
    let chunk = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    let ids: BTreeSet<u32> = chunk.sections().iter().flat_map(|s| s.biomes.palette().iter().copied()).collect();
    assert_eq!(ids, BTreeSet::from([192]), "cherry_grove = Bedrock biome 192");
    assert_eq!(g.biome_at(100, 70, -100).unwrap(), Some(192));
}

#[test]
fn preset_on_other_dimensions_is_rejected() {
    let mut spec = GeneratorSpec::nether(1);
    spec.preset = Preset::Amplified;
    assert!(engine().generator(spec).is_err());
}

fn assert_blob_matches(chunk: &Chunk, generator: &Generator) {
    for expand in [true, false] {
        let bytes = blob::encode(chunk, BlobOptions { expand_biomes: expand });
        let decoded = blob::decode(&bytes).unwrap();
        let h = decoded.header;
        assert_eq!((h.chunk_x, h.chunk_z, h.min_y), (chunk.coord().x, chunk.coord().z, chunk.min_y()));
        assert_eq!(h.stage, chunk.stage());
        assert_eq!(h.palette_hash, generator_palette_hash(generator));
        assert_eq!(decoded.sections.len(), chunk.sections().len());
        for (a, b) in decoded.sections.iter().zip(chunk.sections()) {
            assert_eq!(a.y, b.y);
            assert_eq!(a.blocks.iter().collect::<Vec<_>>(), b.blocks.iter().collect::<Vec<_>>());
            assert_eq!(a.water.as_ref().map(|w| w.iter().collect::<Vec<_>>()), b.water.as_ref().map(|w| w.iter().collect::<Vec<_>>()));
            if expand {
                assert_eq!(a.biomes.len(), 4096);
                for i in 0..4096usize {
                    let (x, z, y) = (i >> 8, (i >> 4) & 15, i & 15);
                    assert_eq!(a.biomes.get(i), b.biomes.get(overworldgen::layout::biome_index(x / 4, y / 4, z / 4)));
                }
            } else {
                assert_eq!(a.biomes.iter().collect::<Vec<_>>(), b.biomes.iter().collect::<Vec<_>>());
            }
        }
    }
}

fn generator_palette_hash(_g: &Generator) -> u64 {
    engine().palette().hash()
}

#[test]
fn blob_roundtrip_flat_world() {
    let g = engine().isolated_generator(flat("classic_flat")).unwrap();
    let chunk = g.generate(ChunkCoord::new(-3, 4), Stage::Terrain).unwrap();
    assert_blob_matches(&chunk, &g);
}

#[test]
fn blob_roundtrip_real_terrain_with_water() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(42)).unwrap();
    // Scan a few candidates for a chunk with a water layer (ocean/river).
    let candidates: Vec<_> = ChunkCoord::new(0, 0).square(3).collect();
    let chunks: Vec<Chunk> = g.generate_batch(&candidates, Stage::Terrain).into_iter().map(|r| r.unwrap()).collect();
    let with_water = chunks.iter().any(|c| c.sections().iter().any(|s| s.water.is_some()));
    println!("water layer present in the sampled region: {with_water}");
    for chunk in chunks.iter().take(3).chain(chunks.iter().filter(|c| c.sections().iter().any(|s| s.water.is_some())).take(1)) {
        assert_blob_matches(chunk, &g);
    }
}

#[test]
fn blob_size_is_reasonable() {
    let g = engine().isolated_generator(GeneratorSpec::overworld(42)).unwrap();
    let chunk = g.generate(ChunkCoord::new(0, 0), Stage::Terrain).unwrap();
    let bytes = blob::encode(&chunk, BlobOptions::default());
    println!("terrain blob: {} KiB", bytes.len() / 1024);
    assert!(bytes.len() < 400 * 1024);
}