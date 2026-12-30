# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
"""Tests for the map render scripts."""

import importlib.util
import struct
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

    def test_build_fallback_rejects_incomplete_level(self) -> None:
        module = load_script("build-fallbacks.py")
        with tempfile.TemporaryDirectory() as tmp:
            maps = Path(tmp)
            level_dir = maps / "outland-hd_files" / str(module.FALLBACK_LEVEL)
            level_dir.mkdir(parents=True)
            Image.new("RGB", (512, 512), (30, 60, 90)).save(level_dir / "0_0.webp", "WEBP")
            with self.assertRaises(SystemExit):
                module.build_fallback(maps, "outland", "outland-hd_files", 36052, 27319, 16)
            self.assertFalse((maps / "outland.webp").exists())

    def test_decode_alpha_compressed_and_4bit(self) -> None:
        module = load_script("adtmapper.py")
        compressed = module.decode_alpha(bytes([0x83, 200]), 4096, True)
        self.assertEqual(compressed.shape, (64, 64))
        self.assertEqual(tuple(int(v) for v in compressed[0, :4]), (200, 200, 200, 0))
        four_bit = module.decode_alpha(bytes([0xAB]), 2048, False)
        self.assertEqual(four_bit.shape, (64, 64))
        self.assertEqual(int(four_bit[0, 0]), 187)
        self.assertEqual(int(four_bit[0, 1]), 170)

    def test_chunk_heights_reads_flat_mcvt(self) -> None:
        module = load_script("adtmapper.py")
        data = bytearray(1024)
        offset = 0x80
        struct.pack_into("<145f", data, offset, *([10.0] * 145))
        struct.pack_into("<f", data, 0x70, 0.0)
        header = [0] * 17
        header[5] = offset
        heights = module.chunk_heights(bytes(data), 0, header, 32, 16)
        self.assertIsNotNone(heights)
        self.assertEqual(heights.shape, (16, 32))
        self.assertTrue((abs(heights - 10.0) < 1e-5).all())
        bad = list(header)
        bad[5] = 2000
        self.assertIsNone(module.chunk_heights(bytes(data), 0, bad, 32, 16))

    def test_build_map_writes_placements_without_m2_counter(self) -> None:
        module = load_script("wmo_prep.py")
        with tempfile.TemporaryDirectory() as tmp:
            old_work, old_jobs, old_placements = module.WORK, module.list_jobs, module.adt_placements
            module.WORK = tmp
            module.list_jobs = lambda mapid: [("Expansion01", "dummy.adt", "outland")]
            module.adt_placements = lambda folder, name, layer: []
            try:
                roots = module.build_map("outland")
            finally:
                module.WORK, module.list_jobs, module.adt_placements = old_work, old_jobs, old_placements
            self.assertEqual(roots, set())
            self.assertTrue((Path(tmp) / "outland" / "placements.tsv").exists())

    def test_build_fallbacks_accepts_selected_maps(self) -> None:
        module = load_script("build-fallbacks.py")
        with tempfile.TemporaryDirectory() as tmp:
            maps = Path(tmp)
            level_dir = maps / "outland-hd_files" / str(module.FALLBACK_LEVEL)
            level_dir.mkdir(parents=True)
            for row in range(2):
                for col in range(3):
                    Image.new("RGB", (512, 512), (30, 60, 90)).save(level_dir / f"{col}_{row}.webp", "WEBP")
            argv = module.sys.argv
            module.sys.argv = ["build-fallbacks.py", str(maps), "outland"]
            try:
                result = module.main()
            finally:
                module.sys.argv = argv
            self.assertEqual(result, 0)
            self.assertTrue((maps / "outland.webp").exists())
            self.assertFalse((maps / "azeroth.webp").exists())
            module.sys.argv = ["build-fallbacks.py", str(maps), "missing"]
            try:
                with self.assertRaises(SystemExit):
                    module.main()
            finally:
                module.sys.argv = argv

    def test_parse_only_bands(self) -> None:
        module = load_script("gen_map.py")
        self.assertIsNone(module.parse_only_bands(""))
        self.assertIsNone(module.parse_only_bands(" "))
        self.assertEqual(module.parse_only_bands("1,2,5"), {1, 2, 5})
        self.assertEqual(module.parse_only_bands("3"), {3})

    def test_gen_map_reports_incomplete_native_level(self) -> None:
        module = load_script("gen_map.py")
        old = (
            module._render_grid, module._patch_boxes, module._halo_context,
            module._parse_placements, module._band_ranges, module._band_complete,
            module._count_missing, module.build_mips,
        )
        mip_calls = []
        with tempfile.TemporaryDirectory() as tmp:
            module._render_grid = lambda mapid, target: (1.0, 1024, 1024, 10)
            module._patch_boxes = lambda *args: []
            module._halo_context = lambda *args: (None, None, None, None)
            module._parse_placements = lambda mapid: []
            module._band_ranges = lambda rows, band_rows, only: [(0, 0)]
            module._band_complete = lambda *args: True
            module._count_missing = lambda *args: 1
            module.build_mips = lambda *args: mip_calls.append("mips")
            try:
                result = module.gen_map("outland", tmp)
            finally:
                (
                    module._render_grid, module._patch_boxes, module._halo_context,
                    module._parse_placements, module._band_ranges, module._band_complete,
                    module._count_missing, module.build_mips,
                ) = old
        self.assertFalse(result)
        self.assertEqual([], mip_calls)


if __name__ == "__main__":
    unittest.main()
