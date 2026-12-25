# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Build the OpenSeadragon Deep Zoom tile pyramid for the Azeroth map
# from public/assets/img/maps/azeroth-hd.webp.

from pathlib import Path
import math
import sys

from PIL import Image

REPO_ROOT = Path(__file__).resolve().parent.parent
MAPS_DIR = REPO_ROOT / "public" / "assets" / "img" / "maps"
SOURCE = MAPS_DIR / "azeroth-hd.webp"
OUTPUT_DIR = MAPS_DIR / "azeroth-hd_files"
DZI = MAPS_DIR / "azeroth-hd.dzi"
TILE_SIZE = 512
QUALITY = 85


def main() -> int:
    if not SOURCE.is_file():
        print(f"Missing source image: {SOURCE}", file=sys.stderr)
        return 1
    image = Image.open(SOURCE).convert("RGB")
    width, height = image.size
    max_level = math.ceil(math.log2(max(width, height)))
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)
    total_bytes = 0
    tile_count = 0
    for level in range(max_level + 1):
        divisor = 1 << (max_level - level)
        level_width = (width + divisor - 1) // divisor
        level_height = (height + divisor - 1) // divisor
        level_image = (
            image.resize((level_width, level_height), Image.LANCZOS)
            if (level_width, level_height) != (width, height)
            else image
        )
        level_dir = OUTPUT_DIR / str(level)
        level_dir.mkdir(parents=True, exist_ok=True)
        cols = (level_width + TILE_SIZE - 1) // TILE_SIZE
        rows = (level_height + TILE_SIZE - 1) // TILE_SIZE
        for x in range(cols):
            for y in range(rows):
                tile = level_image.crop(
                    (
                        x * TILE_SIZE,
                        y * TILE_SIZE,
                        min((x + 1) * TILE_SIZE, level_width),
                        min((y + 1) * TILE_SIZE, level_height),
                    )
                )
                tile_path = level_dir / f"{x}_{y}.webp"
                tile.save(tile_path, "WEBP", quality=QUALITY, method=6)
                total_bytes += tile_path.stat().st_size
                tile_count += 1
    DZI.write_text(
        '<?xml version="1.0" encoding="utf-8"?>\n'
        '<Image xmlns="http://schemas.microsoft.com/deepzoom/2008" '
        f'TileSize="{TILE_SIZE}" Overlap="0" Format="webp">\n'
        f'  <Size Width="{width}" Height="{height}"/>\n'
        "</Image>\n",
        encoding="utf-8",
        newline="\n",
    )
    print(
        f"{width}x{height} max_level={max_level} tiles={tile_count} "
        f"total={total_bytes} bytes"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
