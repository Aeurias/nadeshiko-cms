# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
"""Convert dumped WoW icon RGBA files to the self-hosted armory icon set.

Reads the manifest produced by frontend/wotlk-armory/scripts/dump-icons.mjs,
keeps only the icons the shipped DBC exports reference, and writes WebP
files under public/assets/armory/icons. Missing references are reported.

Usage:
    python scripts/convert-armory-icons.py <dump-dir> [output-dir]
"""

import csv
import json
import re
import sys
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parent.parent
DBC_DIR = ROOT / "api" / "resources" / "armory" / "dbc"


def icon_name(texture: str) -> str:
    name = texture.lower().replace("interface\\icons\\", "").replace("interface\\spellbook\\", "")
    name = name.strip(" .")
    name = re.sub(r"\.(tga|blp)$", "", name)
    name = name.replace(" ", "_")
    name = re.sub(r"_+", "_", name)
    # Texture names come from client data, so never let them carry path
    # separators or traversal into the output file names.
    return re.sub(r"[^a-z0-9_-]", "", name)


def referenced_icons() -> set[str]:
    names = set()
    spell_icon = DBC_DIR / "SpellIcon_3.3.5_12340.csv"
    with spell_icon.open(newline="", encoding="utf-8") as handle:
        for row in csv.DictReader(handle):
            names.add(icon_name(row.get("TextureFilename") or ""))
    display_info = DBC_DIR / "ItemDisplayInfo_3.3.5_12340.csv"
    with display_info.open(newline="", encoding="utf-8") as handle:
        for row in csv.DictReader(handle):
            names.add(icon_name(row.get("InventoryIcon[0]") or ""))
    names.discard("")
    return names


def main() -> int:
    if len(sys.argv) < 2:
        print(__doc__)
        return 1
    dump_dir = Path(sys.argv[1])
    out_dir = Path(sys.argv[2]) if len(sys.argv) > 2 else ROOT / "public" / "assets" / "armory" / "icons"
    out_dir.mkdir(parents=True, exist_ok=True)

    manifest = {entry["name"]: entry for entry in json.loads((dump_dir / "manifest.json").read_text(encoding="utf-8"))}
    wanted = referenced_icons()
    written = 0
    for name in sorted(wanted):
        entry = manifest.get(name)
        if entry is None:
            continue
        raw = (dump_dir / f"{name}.rgba").read_bytes()
        image = Image.frombytes("RGBA", (entry["width"], entry["height"]), raw)
        if image.width != 64 or image.height != 64:
            image = image.resize((64, 64), Image.LANCZOS)
        image.save(out_dir / f"{name}.webp", "WEBP", quality=90, method=6)
        written += 1

    missing = sorted(wanted - manifest.keys())
    print(f"wrote {written} icons to {out_dir}")
    print(f"{len(missing)} referenced icons are absent from the client dump: {', '.join(missing[:20])}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
