#!/usr/bin/env python3
"""Generate mappings from a pinned Geyser release and source commit."""

import argparse
import gzip
import hashlib
import io
import json
import urllib.request
import zipfile
from pathlib import Path

COMMIT = "81700ab543c1f4e9f9041f58dac4154ecb0d0c8b"
RELEASE = "2.1.0-build.1"
ARCHIVE_SHA256 = (
    "f837627ef75863461fbf51bd43c66a4292b6d7d719c7103284694da263f36600"
)
URL = (
    "https://github.com/GeyserMC/mappings-generator/releases/download/"
    f"{RELEASE}/mappings-v2.1.0-full.zip"
)
DOWNLOAD_TIMEOUT_SECONDS = 120
MAPPINGS_BASE_URL = (
    f"https://raw.githubusercontent.com/GeyserMC/mappings/{COMMIT}"
)


def fetch(url: str) -> bytes:
    """Read one version-pinned upstream resource."""
    with urllib.request.urlopen(
        url, timeout=DOWNLOAD_TIMEOUT_SECONDS
    ) as response:
        return response.read()


def canonical(state: str) -> str:
    """Sort whole "k=v" strings to match java_key in mapping.rs."""
    name, bracket, properties = state.partition("[")
    if not bracket:
        return name
    # Mirror java_key: bare brackets on empty properties stay empty.
    body = properties.removesuffix("]")
    if not body:
        return name + "[]"
    return name + "[" + ",".join(sorted(body.split(","))) + "]"


def generate(archive: bytes) -> dict:
    """Validate the release against the pinned commit; return the table."""
    if hashlib.sha256(archive).hexdigest() != ARCHIVE_SHA256:
        raise ValueError("Geyser archive checksum mismatch")
    with zipfile.ZipFile(io.BytesIO(archive)) as source:
        # The release carries Java keys that blocks.nbt omits; equality
        # with the pinned files ties them down without registry IDs.
        for name in ("blocks.nbt", "biomes.json"):
            original = fetch(f"{MAPPINGS_BASE_URL}/{name}")
            if source.read("mappings/" + name) != original:
                raise ValueError(
                    f"Geyser release does not match pinned {name}"
                )
        blocks = {}
        for java, entry in json.loads(
            source.read("data/blocks_debug.json")
        ).items():
            name = entry.get("bedrock_identifier", java.split("[")[0])
            if ":" not in name:
                name = "minecraft:" + name
            blocks[canonical(java)] = {
                "name": name,
                "states": entry.get("state", {}),
            }
        biomes = {
            name: value["bedrock_id"]
            for name, value in json.loads(
                source.read("mappings/biomes.json")
            ).items()
        }
    return {"blocks": blocks, "biomes": biomes}


def main() -> None:
    """Write a deterministic compressed table from a pinned archive."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--archive", type=Path)
    parser.add_argument(
        "--output",
        type=Path,
        default=Path(__file__).resolve().parent.parent
        / "resources/mappings/table.json.gz",
    )
    args = parser.parse_args()
    archive = args.archive.read_bytes() if args.archive else fetch(URL)
    table = generate(archive)
    encoded = json.dumps(table, sort_keys=True, separators=(",", ":")).encode()
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_bytes(gzip.compress(encoded, mtime=0))
    print(
        f"Wrote {len(table['blocks'])} block states and "
        f"{len(table['biomes'])} biomes"
    )


if __name__ == "__main__":
    main()
