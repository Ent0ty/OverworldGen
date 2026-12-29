//! Golden hashes must stay bit-for-bit unchanged; update with `GOLDEN_UPDATE=1 cargo test -p overworldgen --test golden`.

use std::path::PathBuf;
use std::sync::OnceLock;

use overworldgen::blob::{self, BlobOptions};
use overworldgen::state::Fnv64;
use overworldgen::{ChunkCoord, Engine, EngineConfig, GeneratorSpec, Preset, Stage};

fn engine() -> &'static Engine {
    static ENGINE: OnceLock<Engine> = OnceLock::new();
    ENGINE.get_or_init(|| {
        Engine::new(EngineConfig {
            worker_threads: 4,
            // Recycling would recompute neighbours and change seams: disabled for golden values.
            store_recycle_after: None,
            ..EngineConfig::default()
        })
        .expect("engine")
    })
}

fn golden_path() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("tests/golden/chunks.txt")
}

fn fnv(bytes: &[u8]) -> u64 {
    let mut h = Fnv64::new();
    h.write(bytes);
    h.finish()
}

struct Case {
    name: &'static str,
    spec: GeneratorSpec,
    stage: Stage,
    coords: Vec<ChunkCoord>,
}

fn cases() -> Vec<Case> {
    // Fixed mixed coordinates; ORDER matters (feature writes depend on it).
    let coords = |v: &[(i32, i32)]| v.iter().map(|&(x, z)| ChunkCoord::new(x, z)).collect::<Vec<_>>();
    let main = coords(&[(0, 0), (1, 0), (0, 1), (1, 1), (-3, 5), (10, -10), (-20, -20), (2, 2)]);
    let few = coords(&[(0, 0), (1, 0), (-4, 3), (7, 7)]);

    let flat = GeneratorSpec::overworld(1).with_preset(Preset::Superflat {
        preset: Some("classic_flat".into()),
        layers: vec![],
        biome: None,
        features: false,
        lakes: false,
    });

    vec![
        Case { name: "overworld-42-features", spec: GeneratorSpec::overworld(42), stage: Stage::Features, coords: main.clone() },
        Case { name: "overworld-12345-features", spec: GeneratorSpec::overworld(12345), stage: Stage::Features, coords: few.clone() },
        Case { name: "overworld--7-terrain", spec: GeneratorSpec::overworld(-7), stage: Stage::Terrain, coords: main.clone() },
        Case { name: "overworld-42-biomes", spec: GeneratorSpec::overworld(42), stage: Stage::Biomes, coords: main },
        Case { name: "amplified-5-features", spec: GeneratorSpec::overworld(5).with_preset(Preset::Amplified), stage: Stage::Features, coords: few.clone() },
        Case { name: "large_biomes-5-features", spec: GeneratorSpec::overworld(5).with_preset(Preset::LargeBiomes), stage: Stage::Features, coords: few.clone() },
        Case { name: "nether-9-features", spec: GeneratorSpec::nether(9), stage: Stage::Features, coords: few.clone() },
        Case { name: "end-9-features", spec: GeneratorSpec::end(9), stage: Stage::Features, coords: few },
        Case { name: "classic_flat-terrain", spec: flat, stage: Stage::Terrain, coords: coords(&[(0, 0), (-1, -1)]) },
    ]
}

/// Creates a fresh, isolated generator instance (own store) for each case
/// and returns one line per chunk.
fn run_all() -> Vec<String> {
    let mut lines = Vec::new();
    for case in cases() {
        let generator = engine().isolated_generator(case.spec.clone()).expect("generator");
        for &coord in &case.coords {
            let chunk = generator
                .generate(coord, case.stage)
                .unwrap_or_else(|e| panic!("{} {coord:?}: {e}", case.name));
            let expanded = blob::encode(&chunk, BlobOptions { expand_biomes: true });
            let native = blob::encode(&chunk, BlobOptions { expand_biomes: false });
            lines.push(format!(
                "{} {},{} {:?} content={:016x} blob={:016x} blob_native={:016x}",
                case.name,
                coord.x,
                coord.z,
                case.stage,
                chunk.content_hash(),
                fnv(&expanded),
                fnv(&native),
            ));
        }
    }
    lines
}

#[test]
fn chunks_match_golden_hashes() {
    let actual = run_all();
    let path = golden_path();

    if std::env::var_os("GOLDEN_UPDATE").is_some() {
        std::fs::create_dir_all(path.parent().unwrap()).unwrap();
        std::fs::write(&path, actual.join("\n") + "\n").unwrap();
        println!("golden file written: {} ({} chunks)", path.display(), actual.len());
        return;
    }

    let expected_text = std::fs::read_to_string(&path).unwrap_or_else(|_| {
        panic!(
            "golden file {} not found. Create it ON UNCHANGED CODE with: GOLDEN_UPDATE=1 cargo test -p overworldgen --test golden",
            path.display()
        )
    });
    let expected: Vec<&str> = expected_text.lines().collect();

    let mut diffs = Vec::new();
    if expected.len() != actual.len() {
        diffs.push(format!("line count differs: golden {} vs actual {}", expected.len(), actual.len()));
    }
    for (i, (e, a)) in expected.iter().zip(&actual).enumerate() {
        if e != a {
            diffs.push(format!("#{i}\n  golden: {e}\n  actual: {a}"));
        }
    }
    assert!(
        diffs.is_empty(),
        "{} of {} chunks differ from the golden hashes:\n{}",
        diffs.len(),
        actual.len(),
        diffs.join("\n")
    );
}

/// Sanity check: the test itself must be deterministic, otherwise golden values are worthless.
#[test]
fn golden_run_is_deterministic() {
    assert_eq!(run_all(), run_all());
}