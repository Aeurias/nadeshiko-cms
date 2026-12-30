# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
"""World of Warcraft 3.3.5a ADT/terrain decoder used by the map renderer."""

import json
import os
import struct
import sys
import tempfile
import time
from PIL import Image
import numpy as np

Image.MAX_IMAGE_PIXELS = None
ROOT = os.path.abspath(os.environ.get("WOW_CLIENT_DIR", os.path.join(tempfile.gettempdir(), "wow-client")))
TILE_WORLD = 533.333333333333
ORIGIN = 17066.6666666667

INDEX = {}
for root, dirs, files in os.walk(ROOT):
    for f in files:
        rel = os.path.relpath(os.path.join(root, f), ROOT).replace("\\", "/").lower()
        INDEX[rel] = os.path.join(root, f)

TEX_RAW = {}
TEX_SMALL = {}
PATTERN_CACHE = {}
ALPHA_CACHE = {}

def resolve_texture(name):
    key = name.replace("\\", "/").lower()
    if key in INDEX:
        return INDEX[key]
    base = key.split("/")[-1]
    for k, v in INDEX.items():
        if k.endswith("/" + base):
            return v
    return None

def texture_small(name, repeat_px):
    size = max(4, min(128, int(round(repeat_px * 3))))
    key = (name, size)
    if key in TEX_SMALL:
        return TEX_SMALL[key]
    path = resolve_texture(name)
    if not path:
        arr = np.full((size, size, 3), (255, 0, 255), dtype=np.float32)
        TEX_SMALL[key] = arr
        return arr
    im = Image.open(path).convert("RGB")
    im = im.resize((size, size), Image.LANCZOS)
    arr = np.asarray(im, dtype=np.float32)
    TEX_SMALL[key] = arr
    return arr

def sample_pattern(name, cw, ch):
    key = (name, cw, ch)
    pat = PATTERN_CACHE.get(key)
    if pat is not None:
        return pat
    repeat_px = max(cw, ch) / 8.0
    tex = texture_small(name, repeat_px)
    size = tex.shape[0]
    yy, xx = np.mgrid[0:ch, 0:cw].astype(np.float32)
    # 8 repeats across the chunk
    u = ((xx + 0.5) / cw * 8.0)
    v = ((yy + 0.5) / ch * 8.0)
    fu = (u % 1.0) * size - 0.5
    fv = (v % 1.0) * size - 0.5
    x0 = np.floor(fu).astype(np.int32)
    y0 = np.floor(fv).astype(np.int32)
    tx = (fu - x0).astype(np.float32)[..., None]
    ty = (fv - y0).astype(np.float32)[..., None]
    x0m = x0 % size; x1m = (x0 + 1) % size
    y0m = y0 % size; y1m = (y0 + 1) % size
    c00 = tex[y0m, x0m]; c10 = tex[y0m, x1m]
    c01 = tex[y1m, x0m]; c11 = tex[y1m, x1m]
    top = c00 * (1 - tx) + c10 * tx
    bot = c01 * (1 - tx) + c11 * tx
    pat = top * (1 - ty) + bot * ty
    PATTERN_CACHE[key] = pat.astype(np.float32)
    return PATTERN_CACHE[key]

def alpha_resized(a, cw, ch):
    key = (cw, ch)
    if key in ALPHA_CACHE:
        x0, x1, tx, y0, y1, ty = ALPHA_CACHE[key]
    else:
        yy, xx = np.mgrid[0:ch, 0:cw].astype(np.float32)
        su = (xx + 0.5) * 64.0 / cw - 0.5
        sv = (yy + 0.5) * 64.0 / ch - 0.5
        fx = np.floor(su).astype(np.int32)
        fy = np.floor(sv).astype(np.int32)
        x0 = np.clip(fx, 0, 63); x1 = np.clip(fx + 1, 0, 63)
        y0 = np.clip(fy, 0, 63); y1 = np.clip(fy + 1, 0, 63)
        tx = np.clip(su - fx, 0, 1).astype(np.float32)
        ty = np.clip(sv - fy, 0, 1).astype(np.float32)
        ALPHA_CACHE[key] = (x0, x1, tx, y0, y1, ty)
        x0, x1, tx, y0, y1, ty = ALPHA_CACHE[key]
    af = a.astype(np.float32) / 255.0
    top = af[y0, x0] * (1 - tx) + af[y0, x1] * tx
    bot = af[y1, x0] * (1 - tx) + af[y1, x1] * tx
    return top * (1 - ty) + bot * ty

def chunks(buf):
    pos = 0
    while pos + 8 <= len(buf):
        fcc = buf[pos:pos+4][::-1].decode("ascii", "replace")
        size = struct.unpack_from("<I", buf, pos + 4)[0]
        yield fcc, pos, pos + 8, size
        pos += 8 + size

def decode_alpha(raw, size, compressed):
    if compressed:
        out = bytearray()
        p = 0
        end = len(raw)
        while p < end and len(out) < 4096:
            header = raw[p]; p += 1
            count = header & 0x7F
            if count == 0:
                continue
            if header & 0x80:
                val = raw[p] if p < end else 0; p += 1
                out.extend([val] * count)
            else:
                out.extend(raw[p:p+count]); p += count
        arr = np.frombuffer(bytes(out[:4096]), dtype=np.uint8)
        if len(arr) < 4096:
            arr = np.pad(arr, (0, 4096 - len(arr)))
        return arr.reshape(64, 64)
    if size >= 4096:
        arr = np.frombuffer(raw[:4096], dtype=np.uint8)
        if len(arr) < 4096:
            arr = np.pad(arr, (0, 4096 - len(arr)))
        return arr.reshape(64, 64).copy()
    b = np.frombuffer(raw[:2048], dtype=np.uint8)
    if len(b) < 2048:
        b = np.pad(b, (0, 2048 - len(b)))
    inter = np.empty(4096, dtype=np.uint8)
    inter[0::2] = (b & 0x0F) * 17
    inter[1::2] = ((b >> 4) & 0x0F) * 17
    return inter.reshape(64, 64)

def parse_tile(path):
    data = open(path, "rb").read()
    mtex = []
    mcnks = []
    mh2o = None
    for fcc, pos, body, size in chunks(data):
        if fcc == "MTEX":
            mtex = [n.decode("utf-8", "replace") for n in data[body:body+size].split(b"\x00") if n]
        elif fcc == "MCNK":
            mcnks.append((pos, body, size))
        elif fcc == "MH2O":
            mh2o = data[body:body + size]
    return data, mtex, mcnks, mh2o

def parse_mh2o_instances(mh2o, idx):
    if not mh2o or idx * 12 + 12 > len(mh2o):
        return []
    offi, cnt, offa = struct.unpack_from("<III", mh2o, idx * 12)
    out = []
    for li in range(cnt):
        off = offi + li * 24
        if off + 24 > len(mh2o):
            break
        lt, lvf, minh, maxh, xo, yo, w, h, offe, offv = struct.unpack_from("<HHffBBBBII", mh2o, off)
        exists = None
        if offe:
            nbytes = (w * h + 7) // 8
            bits = mh2o[offe:offe + nbytes]
            exists = np.zeros((h, w), dtype=bool)
            for r in range(h):
                for c in range(w):
                    bit = r * w + c
                    if bit // 8 < len(bits):
                        exists[r, c] = bool(bits[bit // 8] & (1 << (bit % 8)))
        depth = None
        if offv and lvf in (0, 2, 3):
            nvert = (w + 1) * (h + 1)
            if lvf == 0:
                start = offv + 4 * nvert
            elif lvf == 2:
                start = offv
            else:
                start = offv + 4 * nvert + 4 * nvert
            raw = mh2o[start:start + nvert]
            if len(raw) == nvert:
                depth = np.frombuffer(raw, dtype=np.uint8).reshape(h + 1, w + 1).astype(np.float32)
        out.append({"lt": lt, "lvf": lvf, "xo": xo, "yo": yo, "w": w, "h": h,
                    "exists": exists, "depth": depth})
    return out

def mclq_instances(data, mc, body, chunk_idx):
    ofsL, sizeL = struct.unpack_from("<II", data, body + 0x60)
    if not ofsL or sizeL < 8 + 720:
        return []
    start = body + ofsL
    if start + 720 > len(data):
        return []
    raw = data[start:start + 720]
    verts = np.frombuffer(raw, dtype="<f4", count=162, offset=8).reshape(9, 9, 2)
    heights = verts[:, :, 1].astype(np.float32)
    flags = np.frombuffer(raw, dtype=np.uint8, count=64, offset=656).reshape(8, 8)
    types = flags & 0x0F
    active = types != 0x0F
    if not active.any():
        return []
    classes = types & 0x03
    lt_map = {0: 1, 1: 2, 2: 3, 3: 4}
    out = []
    for cls, lt in lt_map.items():
        mask = active & (classes == cls)
        if not mask.any():
            continue
        out.append({"lt": lt, "lvf": 0, "xo": 0, "yo": 0, "w": 8, "h": 8,
                    "exists": mask, "depth": None, "height": heights})
    return out

WATER_PALETTES = {
    2: ((20, 38, 58), (7, 16, 28)),   # ocean
    1: ((20, 38, 58), (9, 20, 34)),   # water
    5: ((20, 38, 58), (9, 20, 34)),   # slow water
    3: ((150, 92, 42), (72, 28, 10)),   # magma
    4: ((58, 86, 44), (24, 42, 22)),   # slime
}

FEL_LAVA_PALETTE = ((112, 184, 54), (28, 68, 28))

def apply_water(color, cw, ch, instances, return_mask=False, fel_lava=False, heights=None):
    land = np.ones((ch, cw), dtype=bool)
    if not instances:
        return (color, land) if return_mask else color
    if len(instances) == 1:
        inst = instances[0]
        if (inst["xo"] == 0 and inst["yo"] == 0 and inst["w"] == 8 and inst["h"] == 8
                and inst["exists"] is None and inst["depth"] is None and inst["lt"] in (1, 2, 5)):
            _, deep = WATER_PALETTES[inst["lt"]]
            water = np.empty_like(color)
            water[...] = np.array(deep, dtype=np.float32)
            return (water, np.zeros((ch, cw), dtype=bool)) if return_mask else water
    yy, xx = np.mgrid[0:ch, 0:cw].astype(np.float32)
    u = (xx + 0.5) / cw
    v = (yy + 0.5) / ch
    for inst in instances:
        lt = inst["lt"]
        w, h = inst["w"], inst["h"]
        if w <= 0 or h <= 0:
            continue
        col_lo = inst["xo"] / 8.0
        col_hi = (inst["xo"] + w) / 8.0
        row_lo = inst["yo"] / 8.0
        row_hi = (inst["yo"] + h) / 8.0
        inside = (u >= col_lo) & (u < col_hi) & (v >= row_lo) & (v < row_hi)
        if not inside.any():
            continue
        fx = (u - col_lo) / (col_hi - col_lo) * w
        fy = (v - row_lo) / (row_hi - row_lo) * h
        ci = np.clip(np.floor(fx).astype(np.int32), 0, w - 1)
        ri = np.clip(np.floor(fy).astype(np.int32), 0, h - 1)
        if inst["exists"] is not None:
            inside &= inst["exists"][ri, ci]
        depth = inst["depth"]
        surface = inst.get("height")
        depth_scale = 120.0
        if surface is not None and heights is not None:
            vx = np.clip(fx, 0, w)
            vy = np.clip(fy, 0, h)
            x0 = np.floor(vx).astype(np.int32); y0 = np.floor(vy).astype(np.int32)
            x1 = np.minimum(x0 + 1, w); y1 = np.minimum(y0 + 1, h)
            tx = (vx - x0).astype(np.float32); ty = (vy - y0).astype(np.float32)
            surf = (surface[y0, x0] * (1 - tx) * (1 - ty) + surface[y0, x1] * tx * (1 - ty) +
                    surface[y1, x0] * (1 - tx) * ty + surface[y1, x1] * tx * ty)
            d = np.clip(surf - heights, 0.0, 8.0)
            depth_scale = 5.0
        elif depth is not None:
            # bilinear sample depth vertices
            vx = np.clip(fx, 0, w)
            vy = np.clip(fy, 0, h)
            x0 = np.floor(vx).astype(np.int32); y0 = np.floor(vy).astype(np.int32)
            x1 = np.minimum(x0 + 1, w); y1 = np.minimum(y0 + 1, h)
            tx = (vx - x0).astype(np.float32); ty = (vy - y0).astype(np.float32)
            d = (depth[y0, x0] * (1 - tx) * (1 - ty) + depth[y0, x1] * tx * (1 - ty) +
                 depth[y1, x0] * (1 - tx) * ty + depth[y1, x1] * tx * ty)
        elif lt in (1, 2, 5) and inst["lvf"] == 2 and inst["depth"] is None:
            d = np.full((ch, cw), 255.0, dtype=np.float32)
        else:
            d = np.full((ch, cw), 0.0 if lt not in (1, 2, 5) else 20.0, dtype=np.float32)
        if fel_lava and lt == 3:
            shallow, deep = FEL_LAVA_PALETTE
        else:
            shallow, deep = WATER_PALETTES.get(lt, WATER_PALETTES[2])
        t = np.clip(d / depth_scale, 0.0, 1.0)
        water = (np.array(shallow, dtype=np.float32)[None, None, :] * (1 - t[..., None]) +
                 np.array(deep, dtype=np.float32)[None, None, :] * t[..., None])
        fel_water = fel_lava and lt == 3
        if fel_water:
            tf = np.ones_like(t)
        else:
            tf = np.clip(1.0 - t / 0.6, 0.0, 1.0) ** 1.4
        wav = (np.sin(u * 63.0 + np.sin(v * 37.0) * 1.6) * np.sin(v * 57.0 + np.sin(u * 29.0) * 1.2) * 0.65 +
               np.sin(u * 131.0 + v * 79.0) * np.sin(v * 113.0 - u * 61.0) * 0.35)
        if fel_water:
            water = water * (1.0 + wav[..., None] * 0.42)
            water = water + (np.maximum(wav, 0.0) * 0.7)[..., None] * np.array([10.0, 18.0, 6.0], dtype=np.float32)
        else:
            water = water * (1.0 + wav[..., None] * 0.34 * tf[..., None])
            water = water + (np.maximum(wav, 0.0) * tf)[..., None] * np.array([4.0, 7.0, 10.0], dtype=np.float32)
        mask = inside.astype(np.float32)
        color = color * (1.0 - inside[..., None].astype(np.float32)) + water * mask[..., None]
        land &= ~inside
    return (color, land) if return_mask else color


HILLSHADE_STRENGTH = 0.85
HILLSHADE_LIGHT = np.array([-0.48, -0.48, 0.73], dtype=np.float32)
HILLSHADE_LIGHT = HILLSHADE_LIGHT / np.linalg.norm(HILLSHADE_LIGHT)
GRADE_DESATURATE = 0.92
GRADE_GAMMA = 0.768
GRADE_BRIGHTNESS = 0.70
PADDING_TEXTURES = {
    "wetlandsdirt01.blp", "ghostlandsdirt02.blp", "burningsteppscharcoal01.blp",
    "darkshoresand3.blp", "silverpineshore.blp", "underwaterrock02.blp",
    "blastedlandsblack.blp",
}
GRID_CACHE = {}

def grade_color(color):
    lum = (color[..., 0:1] * 0.299 + color[..., 1:2] * 0.587 + color[..., 2:3] * 0.114)
    color = lum + (color - lum) * GRADE_DESATURATE
    color = 255.0 * GRADE_BRIGHTNESS * np.power(np.clip(color / 255.0, 0.0, 1.0), GRADE_GAMMA)
    lum2 = (color[..., 0:1] * 0.299 + color[..., 1:2] * 0.587 + color[..., 2:3] * 0.114) / 255.0
    lum2 = np.clip(lum2, 0.0, 1.0)
    shadow = (1.0 - lum2) ** 2
    highlight = lum2 ** 2
    color = color + np.concatenate([
        highlight * 4.0 - shadow * 1.0,
        highlight * 1.0 + shadow * 0.5,
        highlight * -2.5 + shadow * 5.0,
    ], axis=-1)
    return np.clip(color, 0.0, 255.0)

def grid_coords(cw, ch):
    key = (cw, ch)
    coords = GRID_CACHE.get(key)
    if coords is not None:
        return coords
    yy, xx = np.mgrid[0:ch, 0:cw].astype(np.float32)
    # outer vertices sit on the 9x9 grid; cell centres carry the inner MCVT values
    u = (xx + 0.5) / cw * 8.0
    v = (yy + 0.5) / ch * 8.0
    i0 = np.clip(np.floor(u).astype(np.int32), 0, 7)
    j0 = np.clip(np.floor(v).astype(np.int32), 0, 7)
    fu = u - np.floor(u)
    fv = v - np.floor(v)
    du = u - np.floor(u)
    dv = v - np.floor(v)
    weight = (1.0 - np.abs(du - 0.5) * 2.0) * (1.0 - np.abs(dv - 0.5) * 2.0)
    coords = ((i0, j0, fu, fv), i0, j0, weight)
    GRID_CACHE[key] = coords
    return coords

def chunk_heights(data, body, hdr, cw, ch):
    ofs = hdr[5]
    if ofs <= 0 or body + ofs + 580 > len(data):
        return None
    vals = np.frombuffer(data, dtype="<f4", count=145, offset=body + ofs).astype(np.float32)
    if not np.isfinite(vals).all():
        return None
    ypos = struct.unpack_from("<f", data, body + 0x70)[0]
    vals = vals + ypos
    outer = np.stack([vals[r * 17:r * 17 + 9] for r in range(9)])
    inner = np.stack([vals[r * 17 + 9:r * 17 + 17] for r in range(8)])
    (i0, j0, fu, fv), ci, cj, weight = grid_coords(cw, ch)
    h = (outer[j0, i0] * (1 - fu) * (1 - fv) + outer[j0, i0 + 1] * fu * (1 - fv) +
         outer[j0 + 1, i0] * (1 - fu) * fv + outer[j0 + 1, i0 + 1] * fu * fv)
    corners = 0.25 * (outer[cj, ci] + outer[cj, ci + 1] + outer[cj + 1, ci] + outer[cj + 1, ci + 1])
    return h + (inner[cj, ci] - corners) * weight

def chunk_hillshade(data, body, hdr, cw, ch):
    h = chunk_heights(data, body, hdr, cw, ch)
    if h is None:
        return None
    pixel_yards = (TILE_WORLD / 16.0) / max(cw, 1)
    gy, gx = np.gradient(h, pixel_yards)
    norm = np.sqrt(gx * gx + gy * gy + 1.0)
    ndotl = ((-gx) * HILLSHADE_LIGHT[0] + (-gy) * HILLSHADE_LIGHT[1] + HILLSHADE_LIGHT[2]) / norm
    flat = HILLSHADE_LIGHT[2]
    factor = 1.0 + HILLSHADE_STRENGTH * (ndotl / flat - 1.0)
    return np.clip(factor, 0.35, 1.55)[..., None]

def apply_hillshade(color, data, body, hdr, cw, ch):
    factor = chunk_hillshade(data, body, hdr, cw, ch)
    if factor is None:
        return color
    return color * factor

def apply_ocean_plane(color, heights, cw, ch, ocean_level):
    depth = np.clip(ocean_level - heights, 0.0, 255.0)
    inside = heights < ocean_level
    shallow, deep = WATER_PALETTES[2]
    t = np.clip(depth / 120.0, 0.0, 1.0)
    water = (np.array(shallow, dtype=np.float32)[None, None, :] * (1 - t[..., None]) +
             np.array(deep, dtype=np.float32)[None, None, :] * t[..., None])
    mask = inside.astype(np.float32)
    return color * (1.0 - inside[..., None].astype(np.float32)) + water * mask[..., None]

def render_tile(path, out_w, out_h, ocean_level=None, return_land_mask=False, return_height=False, return_flat=False):
    data, mtex, mcnks, mh2o = parse_tile(path)
    out = np.zeros((out_h, out_w, 3), dtype=np.float32)
    filled = np.zeros((out_h, out_w), dtype=bool)
    land_mask = np.zeros((out_h, out_w), dtype=bool)
    height = np.full((out_h, out_w), -10000.0, dtype=np.float32)
    flat_mask = np.zeros((out_h, out_w), dtype=bool)
    ex = [round(i * out_w / 16) for i in range(17)]
    ey = [round(i * out_h / 16) for i in range(17)]
    for pos, body, size in mcnks:
        mc = data[pos:pos + 8 + size]
        hdr = struct.unpack_from("<IIIIIIIIIIIIIIII", data, body)
        ix, iy, nl = hdr[1], hdr[2], hdr[3]
        x0, x1 = ex[ix], ex[ix + 1]
        y0, y1 = ey[iy], ey[iy + 1]
        cw, ch = x1 - x0, y1 - y0
        if cw <= 0 or ch <= 0:
            continue
        ofsMCLY, ofsMCAL, sizeMCAL = hdr[7], hdr[9], hdr[10]
        layers = []
        for i in range(nl):
            tid, flags, off, eff = struct.unpack_from("<IIII", mc, ofsMCLY + 8 + i * 16)
            layers.append((mtex[tid] if tid < len(mtex) else "", flags, off, eff))
        instances = parse_mh2o_instances(mh2o, iy * 16 + ix)
        if not instances:
            instances = mclq_instances(data, mc, body, iy * 16 + ix)
        if nl == 1:
            base = os.path.basename(layers[0][0].replace("\\", "/")).lower()
            if base in PADDING_TEXTURES and not instances:
                continue
        color = None
        mcal_data = ofsMCAL + 8
        for li, (texname, flags, off, eff) in enumerate(layers):
            pat = sample_pattern(texname, cw, ch)
            if li == 0:
                color = pat.copy()
                continue
            compressed = bool(flags & 0x200)
            next_off = layers[li + 1][2] if li + 1 < len(layers) else None
            if compressed:
                raw = mc[mcal_data + off: mcal_data + off + min(4096, sizeMCAL - off)]
                a = decode_alpha(raw, 4096, True)
            else:
                if next_off is not None and next_off > off:
                    asize = next_off - off
                else:
                    asize = max(2048, sizeMCAL - off)
                if asize >= 4096 or (flags & 0x200):
                    asize = 4096
                else:
                    asize = 2048
                raw = mc[mcal_data + off: mcal_data + off + asize]
                a = decode_alpha(raw, asize, False)
            af = alpha_resized(a, cw, ch)
            color = color * (1.0 - af[..., None]) + pat * af[..., None]
        if color is None:
            color = np.zeros((ch, cw, 3), dtype=np.float32)
        color = apply_hillshade(color, data, body, hdr, cw, ch)
        color = grade_color(color)
        hh = chunk_heights(data, body, hdr, cw, ch)
        if hh is not None:
            height[y0:y1, x0:x1] = hh
        if instances:
            fel = "Expansion01" in path.replace("\\", "/")
            color, land = apply_water(color, cw, ch, instances, return_mask=True, fel_lava=fel, heights=hh)
        else:
            land = np.ones((ch, cw), dtype=bool)
        out[y0:y1, x0:x1] = color
        filled[y0:y1, x0:x1] = True
        land_mask[y0:y1, x0:x1] = land
    if return_flat:
        flat_mask = ~filled
    if return_height:
        if return_flat:
            return out, filled, (land_mask if return_land_mask else None), height, flat_mask
        return out, filled, (land_mask if return_land_mask else None), height
    if return_land_mask:
        if return_flat:
            return out, filled, land_mask, flat_mask
        return out, filled, land_mask
    if return_flat:
        return out, filled, flat_mask
    return out, filled

def stage_xy(layer, x, y):
    if layer == "outland":
        s = 0.051446
        x -= 3070.0
        y -= 1265.0
        return 684.0 - y * s, 229.0 - x * s
    if layer == "northrend":
        s = 0.050085
        return 505.0 - y * s, 642.0 - x * s
    if layer == "az0":
        s = 0.025140
        return 757.0 - y * s, 295.0 - x * s
    if layer == "az1":
        s = 0.025140
        return 199.0 - y * s, 402.0 - x * s
    if layer == "az_eversong":
        s = 0.025140
        return 863.0 - (y + 6357.0) * s, 88.0 - (x - 10349.0) * s
    if layer == "az_azuremyst":
        s = 0.025140
        return 108.0 - (y + 13931.0) * s, 265.0 - (x + 3961.0) * s
    if layer == "azeroth":
        raise NotImplementedError
    raise ValueError(layer)

def inv_stage(layer, sx, sy):
    if layer == "outland":
        s = 0.051446
        x = (229.0 - sy) / s + 3070.0
        y = (684.0 - sx) / s + 1265.0
        return x, y
    if layer == "northrend":
        s = 0.050085
        x = (642.0 - sy) / s
        y = (505.0 - sx) / s
        return x, y
    raise ValueError(layer)

MAPS = {
    "outland": ("Expansion01",),
    "northrend": ("Northrend",),
}

def tile_is_filler(path):
    data, mtex, mcnks, mh2o = parse_tile(path)
    if not mtex or not mcnks:
        return True
    names = {os.path.basename(t.replace("\\", "/")).lower() for t in mtex}
    if not names.issubset(PADDING_TEXTURES):
        return False
    for pos, body, size in mcnks:
        if body + 20 > len(data):
            continue
        nl = struct.unpack_from("<I", data, body + 12)[0]
        if nl > 1:
            return False
    return True

def _render_one(job, return_height=False, return_flat=False):
    layer, factor, row, col, path = job
    if layer.startswith("az") and tile_is_filler(path):
        return None
    X_hi = ORIGIN - row * TILE_WORLD
    X_lo = ORIGIN - (row + 1) * TILE_WORLD
    Y_hi = ORIGIN - col * TILE_WORLD
    Y_lo = ORIGIN - (col + 1) * TILE_WORLD
    sx0, sy0 = stage_xy(layer, X_hi, Y_hi)
    sx1, sy1 = stage_xy(layer, X_lo, Y_lo)
    ax0 = min(sx0, sx1); ax1 = max(sx0, sx1)
    ay0 = min(sy0, sy1); ay1 = max(sy0, sy1)
    W = round(966 * factor); H = round(732 * factor)
    x0 = max(0, round(ax0 * factor)); x1 = min(W, round(ax1 * factor))
    y0 = max(0, round(ay0 * factor)); y1 = min(H, round(ay1 * factor))
    if x1 <= x0 or y1 <= y0:
        return None
    if layer.startswith("az") or layer == "northrend":
        rt = render_tile(path, x1 - x0, y1 - y0, return_land_mask=True, return_height=True, return_flat=return_flat)
        arr, filled, land, height = rt[:4]
        mask = land
        if return_height:
            out = (y0, x0, y1 - y0, x1 - x0, np.clip(arr, 0, 255).astype(np.uint8).tobytes(), mask.astype(np.uint8).tobytes(), height.astype("<f4").tobytes())
            return out + (rt[4].astype(np.uint8).tobytes(),) if return_flat else out
        out = (y0, x0, y1 - y0, x1 - x0, np.clip(arr, 0, 255).astype(np.uint8).tobytes(), mask.astype(np.uint8).tobytes())
        return out + (rt[3].astype(np.uint8).tobytes(),) if return_flat else out
    if return_height:
        if return_flat:
            arr, filled, _, height, flat = render_tile(path, x1 - x0, y1 - y0, return_height=True, return_flat=True)
            return (y0, x0, y1 - y0, x1 - x0, np.clip(arr, 0, 255).astype(np.uint8).tobytes(), None, height.astype("<f4").tobytes(), flat.astype(np.uint8).tobytes())
        arr, filled, _, height = render_tile(path, x1 - x0, y1 - y0, return_height=True)
        return (y0, x0, y1 - y0, x1 - x0, np.clip(arr, 0, 255).astype(np.uint8).tobytes(), None, height.astype("<f4").tobytes())
    if return_flat:
        arr, filled, flat = render_tile(path, x1 - x0, y1 - y0, return_flat=True)
        return (y0, x0, y1 - y0, x1 - x0, np.clip(arr, 0, 255).astype(np.uint8).tobytes(), flat.astype(np.uint8).tobytes())
    arr, filled = render_tile(path, x1 - x0, y1 - y0)
    return (y0, x0, y1 - y0, x1 - x0, np.clip(arr, 0, 255).astype(np.uint8).tobytes())

def render_continent(layer, map_folder, factor, out_path, workers=1):
    W = round(966 * factor); H = round(732 * factor)
    out = np.zeros((H, W, 3), dtype=np.uint8)
    map_dir = os.path.join(ROOT, "World", "Maps", map_folder)
    jobs = []
    for name in os.listdir(map_dir):
        if not name.lower().endswith(".adt"):
            continue
        parts = name[:-4].split("_")
        if len(parts) != 3:
            continue
        col, row = int(parts[1]), int(parts[2])
        jobs.append((layer, factor, row, col, os.path.join(map_dir, name)))
    jobs.sort()
    t0 = time.time()
    drawn = 0
    if workers <= 1:
        for i, job in enumerate(jobs):
            res = _render_one(job)
            if res is None:
                continue
            y0, x0, h, w, raw = res[:5]
            arr = np.frombuffer(raw, dtype=np.uint8).reshape(h, w, 3)
            if len(res) == 6:
                m = np.frombuffer(res[5], dtype=np.uint8).reshape(h, w).astype(bool)
                dst = out[y0:y0 + h, x0:x0 + w]
                dst[m] = arr[m]
            else:
                out[y0:y0 + h, x0:x0 + w] = arr
            drawn += 1
            if drawn % 50 == 0:
                print(f"  drawn={drawn}/{len(jobs)} elapsed={time.time()-t0:.1f}s", flush=True)
    else:
        import concurrent.futures as cf
        pending = set()
        with cf.ProcessPoolExecutor(max_workers=workers) as pool:
            it = iter(jobs)
            while True:
                while len(pending) < workers * 2:
                    try:
                        job = next(it)
                    except StopIteration:
                        break
                    pending.add(pool.submit(_render_one, job))
                if not pending:
                    break
                done, pending = cf.wait(pending, return_when=cf.FIRST_COMPLETED)
                for fut in done:
                    res = fut.result()
                    if res is None:
                        continue
                    y0, x0, h, w, raw = res
                    out[y0:y0 + h, x0:x0 + w] = np.frombuffer(raw, dtype=np.uint8).reshape(h, w, 3)
                    drawn += 1
                    if drawn % 100 == 0:
                        print(f"  drawn={drawn}/{len(jobs)} elapsed={time.time()-t0:.1f}s", flush=True)
    out_img = Image.fromarray(out)
    if out_path.lower().endswith(".webp"):
        out_img.save(out_path, "WEBP", quality=92, method=6)
    else:
        out_img.save(out_path)
    print("saved", out_path, W, H, "tiles", drawn, "time", round(time.time()-t0, 1))

if __name__ == "__main__":
    if sys.argv[1] == "tile":
        tile = sys.argv[2]
        out = sys.argv[3]
        px = int(sys.argv[4])
        arr, filled = render_tile(tile, px, px)
        Image.fromarray(np.clip(arr, 0, 255).astype(np.uint8)).save(out)
        print("saved", out, px)
    elif sys.argv[1] == "continent":
        layer = sys.argv[2]
        folder = sys.argv[3]
        factor = float(sys.argv[4])
        out = sys.argv[5]
        workers = int(sys.argv[6]) if len(sys.argv) > 6 else 1
        render_continent(layer, folder, factor, out, workers)
    else:
        raise SystemExit("usage: adtmapper.py tile <adt> <out> <px> | continent <layer> <folder> <factor> <out>")
