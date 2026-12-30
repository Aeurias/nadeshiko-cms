# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
"""Convert dumped WoW character-create sheets to the class and race icons.

Reads the dump produced by
frontend/wotlk-armory/scripts/dump-player-icons.mjs and writes the 18x18 WebP
icons under public/assets/img/wow/class and public/assets/img/wow/race.
The generated icons are Blizzard client art and stay gitignored.

Usage:
    python scripts/convert-player-icons.py <dump-dir> [output-dir]
"""

import json
import sys
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parent.parent
ICON_SIZE = 18
CELL = 64

CLASS_CELLS = {
    1: (0, 0),
    8: (0, 1),
    4: (0, 2),
    11: (0, 3),
    3: (1, 0),
    7: (1, 1),
    5: (1, 2),
    9: (1, 3),
    2: (2, 0),
    6: (2, 1),
}

RACE_COLUMNS = {
    1: 0,
    3: 1,
    7: 2,
    4: 3,
    11: 4,
    6: 0,
    5: 1,
    8: 2,
    2: 3,
    10: 4,
}


def load_sheet(dump_dir: Path, key: str, manifest: dict) -> Image.Image:
    entry = manifest[key]
    raw = (dump_dir / f"{key}.rgba").read_bytes()
    return Image.frombytes("RGBA", (entry["width"], entry["height"]), raw)


def crop_cell(sheet: Image.Image, row: int, col: int) -> Image.Image:
    box = (col * CELL, row * CELL, (col + 1) * CELL, (row + 1) * CELL)
    return sheet.crop(box).resize((ICON_SIZE, ICON_SIZE), Image.Resampling.LANCZOS)


def save_icon(image: Image.Image, path: Path) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    image.save(path, "WEBP", quality=90, method=6)


def clear_icons(directory: Path) -> None:
    directory.mkdir(parents=True, exist_ok=True)
    for old in directory.glob("*.webp"):
        old.unlink()


def main() -> int:
    if len(sys.argv) < 2:
        print(__doc__)
        return 1
    dump_dir = Path(sys.argv[1])
    asset_dir = Path(sys.argv[2]) if len(sys.argv) > 2 else ROOT / "public" / "assets" / "img" / "wow"
    manifest = json.loads((dump_dir / "manifest.json").read_text(encoding="utf-8"))

    clear_icons(asset_dir / "class")
    classes = load_sheet(dump_dir, "classes", manifest)
    for class_id, (row, col) in sorted(CLASS_CELLS.items()):
        save_icon(crop_cell(classes, row, col), asset_dir / "class" / f"{class_id}.webp")

    clear_icons(asset_dir / "race")
    races = load_sheet(dump_dir, "races", manifest)
    for race_id, col in sorted(RACE_COLUMNS.items()):
        for gender in (0, 1):
            row = gender * 2 + (1 if race_id in (2, 5, 6, 8, 10) else 0)
            save_icon(crop_cell(races, row, col), asset_dir / "race" / f"{race_id}-{gender}.webp")

    print(f"wrote {len(CLASS_CELLS)} class and {len(RACE_COLUMNS) * 2} race icons to {asset_dir}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
