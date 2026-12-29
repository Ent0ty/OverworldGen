#!/usr/bin/env python3

import argparse
import json
import sys
import urllib.error
import urllib.request
from pathlib import Path
from typing import NoReturn

DOWNLOAD_TIMEOUT_SECONDS = 60
DEFAULT_OUTPUT_PATH = Path("resources/vanilla/block_states.json")
SOURCE_URL = (
    "https://raw.githubusercontent.com/Mojang/bedrock-samples/"
    "v{version}/metadata/vanilladata_modules/{file}"
)

PYTHON_TYPES = {"bool": bool, "int": int, "string": str}

VALUE_OVERRIDES = {
    "minecraft:activator_rail": {"rail_direction": [0, 1, 2, 3, 4, 5]},
    "minecraft:detector_rail": {"rail_direction": [0, 1, 2, 3, 4, 5]},
    "minecraft:golden_rail": {"rail_direction": [0, 1, 2, 3, 4, 5]},
    "minecraft:chorus_flower": {"age": [0, 1, 2, 3, 4, 5]},
    "minecraft:cocoa": {"age": [0, 1, 2]},
    "minecraft:frosted_ice": {"age": [0, 1, 2, 3]},
    "minecraft:nether_wart": {"age": [0, 1, 2, 3]},
}


def fail(message: str) -> NoReturn:
    sys.exit(f"error: {message}")


def load_source(args: argparse.Namespace, filename: str) -> dict:
    """Load a mojang-*.json file from --input or the samples repo."""
    if args.input is not None:
        path = Path(args.input) / filename
        if not path.is_file():
            fail(f"{path} not found")
        with path.open("r", encoding="utf-8") as handle:
            return json.load(handle)

    url = SOURCE_URL.format(version=args.version, file=filename)
    print(f"Downloading {url}")
    try:
        with urllib.request.urlopen(
            url, timeout=DOWNLOAD_TIMEOUT_SECONDS
        ) as response:
            return json.loads(response.read().decode("utf-8"))
    except (
        urllib.error.URLError,
        json.JSONDecodeError,
        OSError,
        UnicodeDecodeError,
    ) as error:
        fail(f"cannot download {url}: {error}")


def read_properties(source: dict) -> dict:
    properties: dict = {}

    for entry in source["block_properties"]:
        name = entry["name"]
        expected = PYTHON_TYPES.get(entry["type"])

        if expected is None:
            fail(f"property {name} has unknown type {entry['type']}")

        values = [value["value"] for value in entry["values"]]

        for value in values:
            if type(value) is not expected:
                fail(
                    f"property {name} declares {entry['type']} "
                    f"but has value {value!r}"
                )

        if len(values) == 0 or len(values) != len(set(values)):
            fail(f"property {name} has no values or duplicate values")

        if name in properties:
            fail(f"property {name} is declared twice")

        properties[name] = values

    return properties


def read_blocks(source: dict, properties: dict) -> dict:
    """Build {block_name: {property_name: [allowed values]}} per block."""
    blocks: dict = {}

    for item in source["data_items"]:
        name = item["name"]

        if name in blocks:
            fail(f"block {name} is declared twice")

        overrides = VALUE_OVERRIDES.get(name, {})
        states: dict = {}

        for entry in item["properties"]:
            property_name = entry["name"]

            if property_name not in properties:
                fail(f"block {name} uses undeclared property {property_name}")

            values = properties[property_name]

            if property_name in overrides:
                narrowed = overrides[property_name]

                if not set(narrowed) <= set(values):
                    fail(
                        f"override for {name}.{property_name} contains "
                        f"values Mojang does not list"
                    )

                values = narrowed

            states[property_name] = values

        blocks[name] = dict(sorted(states.items()))

    for name, overrides in VALUE_OVERRIDES.items():
        for property_name in overrides:
            if property_name not in blocks.get(name, {}):
                fail(
                    f"override {name}.{property_name} no longer matches "
                    f"Mojang's data, please review it"
                )

    return dict(sorted(blocks.items()))


def states_json(version: str, blocks: dict) -> str:
    entries = [
        "    "
        + json.dumps(name)
        + ": "
        + json.dumps(states, separators=(', ', ': '))
        for name, states in blocks.items()
    ]
    return (
        "{\n"
        f'  "version": {json.dumps(version)},\n'
        '  "blocks": {\n'
        + ",\n".join(entries)
        + "\n  }\n}\n"
    )


def write(path: Path, contents: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", encoding="utf-8", newline="\n") as handle:
        handle.write(contents)
    print(f"Wrote {path}")


def main() -> None:
    parser = argparse.ArgumentParser(
        description="Generate block_states.json from Mojang bedrock-samples"
    )
    parser.add_argument(
        "--version",
        required=True,
        help="bedrock-samples release tag without the v, e.g. 1.26.60.5",
    )
    parser.add_argument(
        "--input",
        help=(
            "use a local folder containing mojang-blocks.json "
            "instead of downloading"
        ),
    )
    parser.add_argument(
        "--output",
        default=str(DEFAULT_OUTPUT_PATH),
        help="output file path (default: resources/vanilla/block_states.json)",
    )
    args = parser.parse_args()

    block_source = load_source(args, "mojang-blocks.json")
    properties = read_properties(block_source)
    blocks = read_blocks(block_source, properties)

    write(Path(args.output), states_json(args.version, blocks))

    used_properties = sorted(
        {
            property_name
            for states in blocks.values()
            for property_name in states
        }
    )

    permutations = 0
    for states in blocks.values():
        count = 1
        for values in states.values():
            count *= len(values)
        permutations += count

    print(
        f"{len(blocks)} blocks, {len(used_properties)} properties, "
        f"{permutations} block state permutations"
    )


if __name__ == "__main__":
    main()