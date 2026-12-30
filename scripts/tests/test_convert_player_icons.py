# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
"""Tests for scripts/convert-player-icons.py."""

import importlib.util
import json
import tempfile
import unittest
from pathlib import Path

from PIL import Image


def load_converter():
    path = Path(__file__).resolve().parent.parent / "convert-player-icons.py"
    spec = importlib.util.spec_from_file_location("convert_player_icons", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def cell_colour(row: int, col: int) -> tuple[int, int, int, int]:
    return (30 + row * 40, 30 + col * 40, 200 - row * 20, 255)


def make_sheet(cols: int, rows: int) -> Image.Image:
    sheet = Image.new("RGBA", (cols * 64, rows * 64), (0, 0, 0, 0))
    for row in range(rows):
        for col in range(cols):
            swatch = Image.new("RGBA", (64, 64), cell_colour(row, col))
            sheet.paste(swatch, (col * 64, row * 64))
    return sheet


class ConvertPlayerIconsTest(unittest.TestCase):
    def test_writes_mapped_icons_and_removes_stale_files(self) -> None:
        converter = load_converter()
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            dump = root / "dump"
            dump.mkdir()
            assets = root / "assets"
            stale = assets / "class" / "stale.webp"
            stale.parent.mkdir(parents=True)
            Image.new("RGB", (18, 18)).save(stale, "WEBP")
            classes = make_sheet(4, 3)
            races = make_sheet(5, 4)
            (dump / "classes.rgba").write_bytes(classes.tobytes())
            (dump / "races.rgba").write_bytes(races.tobytes())
            (dump / "manifest.json").write_text(
                json.dumps({"classes": {"width": 256, "height": 192}, "races": {"width": 320, "height": 256}}),
                encoding="utf-8",
            )

            argv = converter.sys.argv
            converter.sys.argv = ["convert-player-icons.py", str(dump), str(assets)]
            try:
                result = converter.main()
            finally:
                converter.sys.argv = argv

            self.assertEqual(result, 0)
            self.assertFalse(stale.exists())
            class_files = sorted((assets / "class").glob("*.webp"))
            race_files = sorted((assets / "race").glob("*.webp"))
            self.assertEqual(len(class_files), 10)
            self.assertEqual(len(race_files), 20)
            self.assertEqual([p.stem for p in class_files], sorted(str(i) for i in (1, 2, 3, 4, 5, 6, 7, 8, 9, 11)))
            self.assertEqual(
                sorted(p.name for p in race_files),
                sorted(f"{race}-{gender}.webp" for race in (1, 2, 3, 4, 5, 6, 7, 8, 10, 11) for gender in (0, 1)),
            )
            class_one = Image.open(assets / "class" / "1.webp").convert("RGBA")
            self.assertEqual(class_one.size, (18, 18))
            self.assert_icon_colour(class_one, cell_colour(0, 0))
            class_six = Image.open(assets / "class" / "6.webp").convert("RGBA")
            self.assert_icon_colour(class_six, cell_colour(2, 1))
            expected_race_cells = {
                (1, 0): (0, 0), (1, 1): (2, 0),
                (2, 0): (1, 3), (2, 1): (3, 3),
                (3, 0): (0, 1), (3, 1): (2, 1),
                (4, 0): (0, 3), (4, 1): (2, 3),
                (5, 0): (1, 1), (5, 1): (3, 1),
                (6, 0): (1, 0), (6, 1): (3, 0),
                (7, 0): (0, 2), (7, 1): (2, 2),
                (8, 0): (1, 2), (8, 1): (3, 2),
                (10, 0): (1, 4), (10, 1): (3, 4),
                (11, 0): (0, 4), (11, 1): (2, 4),
            }
            for (race_id, gender), (row, col) in expected_race_cells.items():
                icon = Image.open(assets / "race" / f"{race_id}-{gender}.webp").convert("RGBA")
                self.assert_icon_colour(icon, cell_colour(row, col))

    def assert_icon_colour(self, image: Image.Image, expected: tuple[int, int, int, int]) -> None:
        actual = image.getpixel((9, 9))
        for got, want in zip(actual, expected):
            self.assertLessEqual(abs(got - want), 20, f"{actual} != {expected}")


if __name__ == "__main__":
    unittest.main()
