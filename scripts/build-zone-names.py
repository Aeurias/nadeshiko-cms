# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Regenerate public/assets/data/zone-names.json from a 3.3.5a client
# AreaTable.dbc (enUS). Zone names are read from the English string
# slot (word 11 of each 144-byte record). Existing key order in the
# output file is preserved; only values are refreshed.

import json
import struct
import sys
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
OUTPUT = REPO_ROOT / "public" / "assets" / "data" / "zone-names.json"
ENGLISH_WORD = 11


def read_names(dbc_path: Path) -> dict[int, str]:
    data = dbc_path.read_bytes()
    magic, records, _fields, record_size, _strings = struct.unpack_from("<4sIIII", data, 0)
    if magic != b"WDBC":
        raise SystemExit(f"Not a DBC file: {dbc_path}")
    string_base = 20 + records * record_size

    def text(offset: int) -> str:
        if offset <= 0:
            return ""
        end = data.index(b"\x00", string_base + offset)
        return data[string_base + offset : end].decode("utf-8", errors="replace")

    names: dict[int, str] = {}
    for index in range(records):
        base = 20 + index * record_size
        area_id = struct.unpack_from("<I", data, base)[0]
        offset = struct.unpack_from("<I", data, base + ENGLISH_WORD * 4)[0]
        name = text(offset)
        if name:
            names[area_id] = name
    return names


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: build-zone-names.py <path-to-AreaTable.dbc>")
        return 2
    names = read_names(Path(sys.argv[1]))

    ordered: dict[str, str] = {}
    if OUTPUT.is_file():
        existing = json.loads(OUTPUT.read_text(encoding="utf-8"))
        for key in existing:
            area_id = int(key)
            if area_id in names:
                ordered[key] = names[area_id]
    for area_id in sorted(names):
        ordered.setdefault(str(area_id), names[area_id])

    OUTPUT.write_text(
        json.dumps(ordered, ensure_ascii=False, separators=(",", ":")),
        encoding="utf-8",
    )
    print(f"Wrote {len(ordered)} zone names to {OUTPUT}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
