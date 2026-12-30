# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
"""Tests for the map render scripts."""

import importlib.util
import tempfile
import unittest
from pathlib import Path

from PIL import Image

SCRIPT_DIR = Path(__file__).resolve().parent.parent / "map-render"


def load_script(name: str):
    spec = importlib.util.spec_from_file_location(name.replace("-", "_"), SCRIPT_DIR / name)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class MapRenderScriptsTest(unittest.TestCase):
    def test_build_fallback_writes_overview_from_tiles(self) -> None:
        module = load_script("build-fallbacks.py")
        with tempfile.TemporaryDirectory() as tmp:
            maps = Path(tmp)
            level_dir = maps / "test-hd_files" / str(module.FALLBACK_LEVEL)
            level_dir.mkdir(parents=True)
            Image.new("RGB", (512, 512), (30, 60, 90)).save(level_dir / "0_0.webp", "WEBP")
            output = module.build_fallback(maps, "test", "test-hd_files", 1000, 800, 12)
            self.assertTrue(output.exists())
            with Image.open(output) as image:
                self.assertEqual(image.size, module.FALLBACK_SIZE)

    def test_build_fallback_rejects_missing_tiles(self) -> None:
        module = load_script("build-fallbacks.py")
        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(SystemExit):
                module.build_fallback(Path(tmp), "test", "missing-hd_files", 1000, 800, 12)

    def test_parse_only_bands(self) -> None:
        module = load_script("gen_map.py")
        self.assertIsNone(module.parse_only_bands(""))
        self.assertIsNone(module.parse_only_bands(" "))
        self.assertEqual(module.parse_only_bands("1,2,5"), {1, 2, 5})
        self.assertEqual(module.parse_only_bands("3"), {3})


if __name__ == "__main__":
    unittest.main()
