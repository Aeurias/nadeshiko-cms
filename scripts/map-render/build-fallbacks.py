# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
"""Build the no-WebGL fallback images from the rendered tile pyramids.

Level 11 only. 966x732 is all the <img> fallback needs, and stitching it
from the native level would take forever for a picture shown only when
WebGL2 is unavailable.

Usage:
    python scripts/map-render/build-fallbacks.py [maps-dir] [map-name ...]

Map names are azeroth, northrend and outland; all three are built when none
are passed.
"""

import math
import sys
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parent.parent.parent
FALLBACK_SIZE = (966, 732)
PYRAMIDS = {
    "azeroth": ("azeroth-hd_files", 73776, 55905, 17),
    "northrend": ("northrend-hd_files", 37031, 28061, 16),
    "outland": ("outland-hd_files", 36052, 27319, 16),
}
FALLBACK_LEVEL = 11


def build_fallback(maps_dir: Path, name: str, folder: str, width: int, height: int, max_level: int) -> Path:
    shift = max_level - FALLBACK_LEVEL
    level_width = math.ceil(width / (2**shift))
    level_height = math.ceil(height / (2**shift))
    root = maps_dir / folder / str(FALLBACK_LEVEL)
    first = root / "0_0.webp"
    if not first.exists():
        raise SystemExit(f"missing tile: {first}")
    with Image.open(first) as first_tile:
        tile_size = first_tile.size[0]
    cols = math.ceil(level_width / tile_size)
    rows = math.ceil(level_height / tile_size)
    # Every tile or nothing. Missing ones used to become black rectangles
    # and exit 0, so a half-copied pyramid looked finished.
    # half arsed job. It was not finished.
    missing = [
        root / f"{col}_{row}.webp"
        for row in range(rows)
        for col in range(cols)
        if not (root / f"{col}_{row}.webp").exists()
    ]
    if missing:
        raise SystemExit(
            f"incomplete tile level {FALLBACK_LEVEL} for {name}: "
            f"{len(missing)} of {cols * rows} tiles missing, first: {missing[0]}"
        )
    canvas = Image.new("RGB", (cols * tile_size, rows * tile_size), (0, 0, 0))
    for row in range(rows):
        for col in range(cols):
            tile_path = root / f"{col}_{row}.webp"
            with Image.open(tile_path) as tile:
                canvas.paste(tile.convert("RGB"), (col * tile_size, row * tile_size))
    output = maps_dir / f"{name}.webp"
    canvas.crop((0, 0, level_width, level_height)).resize(FALLBACK_SIZE, Image.Resampling.LANCZOS).save(
        output, "WEBP", quality=85, method=6
    )
    print(f"wrote {output} ({output.stat().st_size} bytes)")
    return output


def main() -> int:
    maps_dir = Path(sys.argv[1]) if len(sys.argv) > 1 else ROOT / "public" / "assets" / "img" / "maps"
    requested = sys.argv[2:]
    unknown = [name for name in requested if name not in PYRAMIDS]
    if unknown:
        raise SystemExit("unknown map: " + ", ".join(unknown))
    selected = requested or list(PYRAMIDS)
    for name in selected:
        folder, width, height, max_level = PYRAMIDS[name]
        build_fallback(maps_dir, name, folder, width, height, max_level)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
