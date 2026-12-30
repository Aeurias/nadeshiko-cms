/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;

class Chunk { public uint Tag; public int Body; public int Size; }
class Tex { public int W, H; public byte[] Data; public bool Cutout; }
class Wmo { public float[] Verts; public float[] Uvs; public int[] Tris; public int[] TriTex; public int[] TriBlend; }
class Placement { public int Root; public float[] M; public float Xmin, Xmax, Ymin, Ymax; }

struct Triangle {
    public float X0, Y0, Z0, X1, Y1, Z1, X2, Y2, Z2;
    public float Den, InvDen, E0x, E0y, E1x, E1y, W0Row, W1Row;
    public int Bx0, Bx1, By0, By1;
    public Tex Tex;
    public bool Cutout;
    public float Ua, Va, Ub, Vb, Uc, Vc;
    public float Shade;
}

class TileRenderer {
    const int TILE = 512;
    const float PX_PER_YARD = 1.92f;
    const float SHADE_X = -0.48f;
    const float SHADE_Y = -0.48f;
    const float SHADE_Z = 0.73f;

    public byte[] Color;
    public float[] Wbuf;
    public Tex[] TexArr;
    public float Ox, Oy;

    public bool TryBuildTriangle(Wmo wmo, Placement p, int ti, out Triangle t) {
        t = new Triangle();
        float[] verts = wmo.Verts;
        float[] uvs = wmo.Uvs;
        int[] tris = wmo.Tris;
        int[] ttex = wmo.TriTex;
        int[] tblend = wmo.TriBlend;
        float[] m = p.M;
        int i0 = tris[ti * 3] * 3;
        int i1 = tris[(ti * 3) + 1] * 3;
        int i2 = tris[(ti * 3) + 2] * 3;
        float ax = verts[i0], ay = verts[i0 + 1], az = verts[i0 + 2];
        float bx = verts[i1], by = verts[i1 + 1], bz = verts[i1 + 2];
        float cx = verts[i2], cy = verts[i2 + 1], cz = verts[i2 + 2];
        float x0 = (((m[0] + (m[3] * ax)) + (m[4] * ay)) + (m[5] * az)) - Ox;
        float y0 = (((m[1] + (m[6] * ax)) + (m[7] * ay)) + (m[8] * az)) - Oy;
        float z0 = ((m[2] + (m[9] * ax)) + (m[10] * ay)) + (m[11] * az);
        float x1 = (((m[0] + (m[3] * bx)) + (m[4] * by)) + (m[5] * bz)) - Ox;
        float y1 = (((m[1] + (m[6] * bx)) + (m[7] * by)) + (m[8] * bz)) - Oy;
        float z1 = ((m[2] + (m[9] * bx)) + (m[10] * by)) + (m[11] * bz);
        float x2 = (((m[0] + (m[3] * cx)) + (m[4] * cy)) + (m[5] * cz)) - Ox;
        float y2 = (((m[1] + (m[6] * cx)) + (m[7] * cy)) + (m[8] * cz)) - Oy;
        float z2 = ((m[2] + (m[9] * cx)) + (m[10] * cy)) + (m[11] * cz);
        float tminx = MathF.Min(x0, MathF.Min(x1, x2));
        float tmaxx = MathF.Max(x0, MathF.Max(x1, x2));
        float tminy = MathF.Min(y0, MathF.Min(y1, y2));
        float tmaxy = MathF.Max(y0, MathF.Max(y1, y2));
        if (tmaxx < 0 || tminx >= TILE || tmaxy < 0 || tminy >= TILE) return false;
        float den = ((y1 - y2) * (x0 - x2)) + ((x2 - x1) * (y0 - y2));
        if (MathF.Abs(den) < 1e-9f) return false;
        float rz0 = z0 * PX_PER_YARD, rz1 = z1 * PX_PER_YARD, rz2 = z2 * PX_PER_YARD;
        float ux = x1 - x0, uy = y1 - y0, uz = rz1 - rz0;
        float vx = x2 - x0, vy = y2 - y0, vz = rz2 - rz0;
        float nx = (uy * vz) - (uz * vy), ny = (uz * vx) - (ux * vz), nz = (ux * vy) - (uy * vx);
        if (nz < 0) { nx = -nx; ny = -ny; nz = -nz; }
        float nlen = MathF.Sqrt(((nx * nx) + (ny * ny)) + (nz * nz));
        if (nlen < 1e-9f) return false;
        float flatDen = MathF.Sqrt(((SHADE_X * SHADE_X) + (SHADE_Y * SHADE_Y)) + (SHADE_Z * SHADE_Z));
        float ndotl = (((nx * SHADE_X) + (ny * SHADE_Y)) + (nz * SHADE_Z)) / (nlen * flatDen);
        float flat = SHADE_Z / flatDen;
        float shade = 1.0f + ((0.85f * (ndotl / flat)) - 0.85f);
        shade = shade < 0.35f ? 0.35f : (shade > 1.55f ? 1.55f : shade);
        int bx0 = (int)MathF.Max(0, MathF.Floor(tminx));
        int bx1 = Math.Min(TILE - 1, (int)MathF.Ceiling(tmaxx));
        int by0 = (int)MathF.Max(0, MathF.Floor(tminy));
        int by1 = Math.Min(TILE - 1, (int)MathF.Ceiling(tmaxy));
        if (bx1 < bx0 || by1 < by0) return false;
        Tex tex = TexArr[ttex[ti]];
        if (tex == null) return false;
        int u0i = tris[ti * 3] * 2, u1i = tris[(ti * 3) + 1] * 2, u2i = tris[(ti * 3) + 2] * 2;
        float invden = 1.0f / den;
        t.X0 = x0; t.Y0 = y0; t.Z0 = z0; t.X1 = x1; t.Y1 = y1; t.Z1 = z1; t.X2 = x2; t.Y2 = y2; t.Z2 = z2;
        t.Den = den; t.InvDen = invden;
        t.E0x = (y1 - y2) * invden; t.E0y = (x2 - x1) * invden;
        t.E1x = (y2 - y0) * invden; t.E1y = (x0 - x2) * invden;
        t.Bx0 = bx0; t.Bx1 = bx1; t.By0 = by0; t.By1 = by1;
        t.Tex = tex;
        t.Cutout = tex.Cutout && tblend[ti] != 0;
        t.Ua = uvs[u0i]; t.Va = uvs[u0i + 1]; t.Ub = uvs[u1i]; t.Vb = uvs[u1i + 1];
        t.Uc = uvs[u2i]; t.Vc = uvs[u2i + 1];
        float gx0 = bx0 + 0.5f, gy0 = by0 + 0.5f;
        t.W0Row = (((y1 - y2) * (gx0 - x2)) + ((x2 - x1) * (gy0 - y2))) * invden;
        t.W1Row = (((y2 - y0) * (gx0 - x2)) + ((x0 - x2) * (gy0 - y2))) * invden;
        t.Shade = shade;
        return true;
    }

    public void DrawTriangle(Triangle t) {
        float w0row = t.W0Row, w1row = t.W1Row;
        for (int py = t.By0; py <= t.By1; py++) {
            int idxRow = py * TILE;
            float w0 = w0row, w1 = w1row;
            for (int px = t.Bx0; px <= t.Bx1; px++) {
                float w2 = (1.0f - w0) - w1;
                DrawPixel(t, idxRow, px, w0, w1, w2);
                w0 += t.E0x; w1 += t.E1x;
            }
            w0row += t.E0y; w1row += t.E1y;
        }
    }

    void DrawPixel(Triangle t, int idxRow, int px, float w0, float w1, float w2) {
        if (w0 < -1e-4f || w1 < -1e-4f || w2 < -1e-4f) return;
        float z = ((w0 * t.Z0) + (w1 * t.Z1)) + (w2 * t.Z2);
        int zidx = idxRow + px;
        if (z <= Wbuf[zidx]) return;
        if (!Sample(t, w0, w1, w2, out float sr, out float sg, out float sb)) return;
        int co = zidx * 3;
        Color[co] = Grade(sr, sg, sb, 0);
        Color[co + 1] = Grade(sr, sg, sb, 1);
        Color[co + 2] = Grade(sr, sg, sb, 2);
        Wbuf[zidx] = z;
    }

    bool Sample(Triangle t, float w0, float w1, float w2, out float sr, out float sg, out float sb) {
        sr = sg = sb = 0f;
        float u = ((w0 * t.Ua) + (w1 * t.Ub)) + (w2 * t.Uc);
        float v = ((w0 * t.Va) + (w1 * t.Vb)) + (w2 * t.Vc);
        float uf = u - MathF.Floor(u), vf = v - MathF.Floor(v);
        int tw = t.Tex.W, th = t.Tex.H;
        float fx = uf * tw, fy = vf * th;
        int ix = (int)MathF.Floor(fx), iy = (int)MathF.Floor(fy);
        float tx_ = fx - ix, ty_ = fy - iy;
        ix %= tw; if (ix < 0) ix += tw;
        iy %= th; if (iy < 0) iy += th;
        int ix1 = (ix + 1) == tw ? 0 : (ix + 1), iy1 = (iy + 1) == th ? 0 : (iy + 1);
        int p00 = ((iy * tw) + ix) * 4, p10 = ((iy * tw) + ix1) * 4;
        int p01 = ((iy1 * tw) + ix) * 4, p11 = ((iy1 * tw) + ix1) * 4;
        float w00 = (1 - tx_) * (1 - ty_), w10 = tx_ * (1 - ty_);
        float w01 = (1 - tx_) * ty_, w11 = tx_ * ty_;
        byte[] td = t.Tex.Data;
        float a_ = (((td[p00 + 3] * w00) + (td[p10 + 3] * w10)) + (td[p01 + 3] * w01)) + (td[p11 + 3] * w11);
        if (t.Cutout && a_ < 127f) return false;
        sr = ((((td[p00] * w00) + (td[p10] * w10)) + (td[p01] * w01)) + (td[p11] * w11)) * t.Shade;
        sg = ((((td[p00 + 1] * w00) + (td[p10 + 1] * w10)) + (td[p01 + 1] * w01)) + (td[p11 + 1] * w11)) * t.Shade;
        sb = ((((td[p00 + 2] * w00) + (td[p10 + 2] * w10)) + (td[p01 + 2] * w01)) + (td[p11 + 2] * w11)) * t.Shade;
        return true;
    }

    public static byte Clamp(float v) => v <= 0 ? (byte)0 : (v >= 255 ? (byte)255 : (byte)v);

    public static byte Grade(float r, float g, float b, int ch) {
        float lum = ((r * 0.299f) + (g * 0.587f)) + (b * 0.114f);
        float gr = lum + ((r - lum) * 0.92f);
        float gg = lum + ((g - lum) * 0.92f);
        float gb = lum + ((b - lum) * 0.92f);
        gr = (255f * 0.70f) * MathF.Pow(MathF.Max(0f, MathF.Min(255f, gr)) / 255f, 0.768f);
        gg = (255f * 0.70f) * MathF.Pow(MathF.Max(0f, MathF.Min(255f, gg)) / 255f, 0.768f);
        gb = (255f * 0.70f) * MathF.Pow(MathF.Max(0f, MathF.Min(255f, gb)) / 255f, 0.768f);
        float lum2 = Math.Clamp((((gr * 0.299f) + (gg * 0.587f)) + (gb * 0.114f)) / 255f, 0f, 1f);
        float shadow = (1f - lum2) * (1f - lum2);
        float highlight = lum2 * lum2;
        float c = ch == 0 ? (gr + (highlight * 4.0f)) - (shadow * 1.0f)
                  : (ch == 1 ? (gg + (highlight * 1.0f)) + (shadow * 0.5f)
                  : (gb - (highlight * 2.5f)) + (shadow * 5.0f));
        return Clamp(c);
    }
}

static class Program {
    const int TILE = 512;
    static uint Fc(string s) => ((uint)s[0] << 24) | ((uint)s[1] << 16) | ((uint)s[2] << 8) | s[3];
    static string ResolveClientPath(string root, string rel) {
        string current = root;
        foreach (string part in rel.Replace('\\', '/').Split('/', StringSplitOptions.RemoveEmptyEntries)) {
            string candidate = Path.Combine(current, part);
            if (File.Exists(candidate) || Directory.Exists(candidate)) { current = candidate; continue; }
            if (!Directory.Exists(current)) return null;
            string match = null;
            foreach (string entry in Directory.EnumerateFileSystemEntries(current)) {
                if (string.Equals(Path.GetFileName(entry), part, StringComparison.OrdinalIgnoreCase)) { match = entry; break; }
            }
            if (match == null) return null;
            current = match;
        }
        return current;
    }
    static readonly uint TAG_MOTX = Fc("MOTX"), TAG_MOHD = Fc("MOHD"), TAG_MOMT = Fc("MOMT"), TAG_MOGP = Fc("MOGP"),
        TAG_MOVT = Fc("MOVT"), TAG_MOTV = Fc("MOTV"), TAG_MOVI = Fc("MOVI"), TAG_MOPY = Fc("MOPY");

    static List<Chunk> ParseChunks(byte[] buf, int start, int end) {
        var outList = new List<Chunk>();
        int pos = start;
        while (pos + 8 <= end) {
            uint tag = BitConverter.ToUInt32(buf, pos);
            int size = (int)BitConverter.ToUInt32(buf, pos + 4);
            int body = pos + 8;
            if (body + size > end || size < 0) break;
            outList.Add(new Chunk { Tag = tag, Body = body, Size = size });
            pos = body + size;
        }
        return outList;
    }

    static Chunk Find(List<Chunk> cs, uint tag) {
        for (int i = 0; i < cs.Count; i++) if (cs[i].Tag == tag) return cs[i];
        return null;
    }

    static int U32(byte[] b, int o) => (int)BitConverter.ToUInt32(b, o);
    static int U16(byte[] b, int o) => (int)BitConverter.ToUInt16(b, o);

    static Wmo EmptyWmo() => new Wmo {
        Verts = Array.Empty<float>(), Uvs = Array.Empty<float>(),
        Tris = Array.Empty<int>(), TriTex = Array.Empty<int>(), TriBlend = Array.Empty<int>()
    };

    static int ResolveM2Texture(byte[] d, int to, int i, Dictionary<string, int> texMap) {
        int sl = U32(d, (to + (i * 16)) + 8);
        int so = U32(d, (to + (i * 16)) + 12);
        if (so < 0 || sl <= 0 || (so + sl) > d.Length) return -1;
        string name = System.Text.Encoding.UTF8.GetString(d, so, sl).Split('\0')[0].ToLowerInvariant().Replace('\\', '/');
        return texMap.TryGetValue(name, out int v) ? v : -1;
    }

    static int[] LoadM2Textures(byte[] d, int tc, int to, Dictionary<string, int> texMap) {
        var tex = new int[tc];
        for (int i = 0; i < tc; i++) tex[i] = ResolveM2Texture(d, to, i, texMap);
        return tex;
    }

    static float[] LoadM2VertData(byte[] d, int vo, int vc, int fieldOffset, int stride, int comps) {
        var values = new float[vc * comps];
        for (int i = 0; i < vc; i++) {
            int o = (vo + (i * stride)) + fieldOffset;
            for (int c = 0; c < comps; c++) values[(i * comps) + c] = BitConverter.ToSingle(d, o + (c * 4));
        }
        return values;
    }

    static int ResolveM2Lookup(byte[] sd, int lookupOff, int lookupCount, int r) {
        if (lookupCount <= 0 || lookupOff < 0 || r >= lookupCount) return r;
        return U16(sd, lookupOff + (r * 2));
    }

    static void AppendM2Section(byte[] sd, int secOff, int s, int lc, int lo, byte[] d, int[] tex,
            int lookupCount, int lookupOff, int triCount, int triOff,
            List<int> tris, List<int> triTex, List<int> triBlend) {
        int so = secOff + (s * 48);
        if ((so + 12) > sd.Length) return;
        int id = U16(sd, so);
        int isx = U16(sd, so + 8), icnt = U16(sd, so + 10);
        int lid = id;
        if (lc > 0 && lo >= 0 && id < lc && ((lo + (id * 2)) + 2) <= d.Length) lid = U16(d, lo + (id * 2));
        int tid = lid < tex.Length ? tex[lid] : -1;
        if (tid < 0) return;
        for (int j = isx; (j + 2) < (isx + icnt); j += 3) {
            if ((j + 2) >= triCount || ((triOff + ((j + 2) * 2)) + 2) > sd.Length) break;
            int r0 = U16(sd, triOff + (j * 2));
            int r1 = U16(sd, triOff + ((j + 1) * 2));
            int r2 = U16(sd, triOff + ((j + 2) * 2));
            if (lookupCount > 0 && lookupOff >= 0 && (r0 >= lookupCount || r1 >= lookupCount || r2 >= lookupCount)) continue;
            int a = ResolveM2Lookup(sd, lookupOff, lookupCount, r0);
            int b = ResolveM2Lookup(sd, lookupOff, lookupCount, r1);
            int c = ResolveM2Lookup(sd, lookupOff, lookupCount, r2);
            tris.Add(a); tris.Add(b); tris.Add(c);
            triTex.Add(tid); triBlend.Add(0);
        }
    }

    static void AppendM2Sections(byte[] sd, byte[] d, int[] tex, int lc, int lo, int lookupCount, int lookupOff,
            int triCount, int triOff, int secCount, int secOff, List<int> tris, List<int> triTex, List<int> triBlend) {
        for (int s = 0; s < secCount; s++) {
            AppendM2Section(sd, secOff, s, lc, lo, d, tex, lookupCount, lookupOff, triCount, triOff, tris, triTex, triBlend);
        }
    }

    static Wmo LoadM2(string wowRoot, string rel, Dictionary<string, int> texMap) {
        try {
            string path = ResolveClientPath(wowRoot, rel);
            if (path == null || !File.Exists(path)) return EmptyWmo();
            byte[] d = File.ReadAllBytes(path);
            if (d.Length < 184 || BitConverter.ToUInt32(d, 0) != 0x3032444Du) return EmptyWmo();
            int vc = U32(d, 60), vo = U32(d, 64);
            int tc = U32(d, 80), to = U32(d, 84);
            int[] tex = LoadM2Textures(d, tc, to, texMap);
            int lc = U32(d, 128), lo = U32(d, 132);
            string sp = path.Substring(0, path.Length - 3) + "00.skin";
            if (!File.Exists(sp)) return EmptyWmo();
            byte[] sd = File.ReadAllBytes(sp);
            if (sd.Length < 44 || BitConverter.ToUInt32(sd, 0) != 0x4E494B53u) return EmptyWmo();
            int lookupCount = U32(sd, 4), lookupOff = U32(sd, 8);
            int triCount = U32(sd, 12), triOff = U32(sd, 16);
            int secCount = U32(sd, 28), secOff = U32(sd, 32);
            if (vc <= 0 || (vo + (vc * 48)) > d.Length) return EmptyWmo();
            float[] verts = LoadM2VertData(d, vo, vc, 0, 48, 3);
            float[] uvs = LoadM2VertData(d, vo, vc, 32, 48, 2);
            var tris = new List<int>(); var triTex = new List<int>(); var triBlend = new List<int>();
            AppendM2Sections(sd, d, tex, lc, lo, lookupCount, lookupOff, triCount, triOff, secCount, secOff, tris, triTex, triBlend);
            return new Wmo { Verts = verts, Uvs = uvs, Tris = tris.ToArray(), TriTex = triTex.ToArray(), TriBlend = triBlend.ToArray() };
        } catch {
            return EmptyWmo();
        }
    }

    static (int[] matTex, int[] matBlend) ReadWmoMaterials(byte[] data, List<Chunk> top, byte[] motx, Dictionary<string, int> texMap) {
        int[] matTex = Array.Empty<int>();
        int[] matBlend = Array.Empty<int>();
        Chunk ct = Find(top, TAG_MOMT);
        if (ct == null) return (matTex, matBlend);
        int n = ct.Size / 64;
        matTex = new int[n]; matBlend = new int[n];
        for (int i = 0; i < n; i++) {
            matBlend[i] = (int)BitConverter.ToUInt32(data, (ct.Body + (i * 64)) + 8);
            int off = (int)BitConverter.ToUInt32(data, (ct.Body + (i * 64)) + 12);
            int tid = -1;
            if (off >= 0 && off < motx.Length) {
                int e = Array.IndexOf(motx, (byte)0, off);
                if (e < 0) e = motx.Length;
                string name = System.Text.Encoding.UTF8.GetString(motx, off, e - off).ToLowerInvariant().Replace('\\', '/');
                if (texMap.TryGetValue(name, out int v)) tid = v;
            }
            matTex[i] = tid;
        }
        return (matTex, matBlend);
    }

    static bool IsCaveShell(byte[] gd, Chunk movt) {
        int nv = movt.Size / 12;
        float mn = float.MaxValue, mx = float.MinValue;
        for (int i = 0; i < nv; i++) {
            float z = BitConverter.ToSingle(gd, (movt.Body + (i * 12)) + 8);
            if (z < mn) mn = z;
            if (z > mx) mx = z;
        }
        return (mx - mn) > 60f;
    }

    static void AppendGroupVerts(byte[] gd, Chunk movt, Chunk motv, List<float> verts, List<float> uvs) {
        int nv = movt.Size / 12;
        int nuv = motv != null ? Math.Min(motv.Size / 8, nv) : 0;
        for (int i = 0; i < nv; i++) {
            int o = movt.Body + (i * 12);
            verts.Add(BitConverter.ToSingle(gd, o));
            verts.Add(BitConverter.ToSingle(gd, o + 4));
            verts.Add(BitConverter.ToSingle(gd, o + 8));
            int uo = motv != null && i < nuv ? motv.Body + (i * 8) : -1;
            if (uo >= 0) { uvs.Add(BitConverter.ToSingle(gd, uo)); uvs.Add(BitConverter.ToSingle(gd, uo + 4)); }
            else { uvs.Add(0.5f); uvs.Add(0.5f); }
        }
    }

    static void AppendGroupTris(byte[] gd, Chunk movi, Chunk mopy, int[] matTex, int[] matBlend, int vbase, int nv,
            List<int> tris, List<int> triTex, List<int> triBlend) {
        int nt = Math.Min(movi.Size / 6, mopy.Size / 2);
        for (int t = 0; t < nt; t++) {
            int o = movi.Body + (t * 6);
            int a = BitConverter.ToUInt16(gd, o), b = BitConverter.ToUInt16(gd, o + 2), c = BitConverter.ToUInt16(gd, o + 4);
            if (Math.Max(a, Math.Max(b, c)) >= nv) continue;
            int mid = gd[(mopy.Body + (t * 2)) + 1];
            int tid = mid < matTex.Length ? matTex[mid] : -1;
            if (tid < 0) continue;
            tris.Add(vbase + a); tris.Add(vbase + b); tris.Add(vbase + c);
            triTex.Add(tid); triBlend.Add(mid < matBlend.Length ? matBlend[mid] : 0);
        }
    }

    static void AppendWmoGroup(string gp, bool caveShell, int[] matTex, int[] matBlend,
            List<float> verts, List<float> uvs, List<int> tris, List<int> triTex, List<int> triBlend) {
        if (!File.Exists(gp)) return;
        byte[] gd = File.ReadAllBytes(gp);
        var gtop = ParseChunks(gd, 0, gd.Length);
        Chunk mogp = Find(gtop, TAG_MOGP);
        if (mogp == null) return;
        uint flags = BitConverter.ToUInt32(gd, mogp.Body + 8);
        if ((flags & 0x0C000000u) != 0) return;
        int isx = mogp.Body + 68, iex = Math.Min(mogp.Body + mogp.Size, gd.Length);
        if (isx >= iex) return;
        var inner = ParseChunks(gd, isx, iex);
        Chunk movt = Find(inner, TAG_MOVT), motv = Find(inner, TAG_MOTV), movi = Find(inner, TAG_MOVI), mopy = Find(inner, TAG_MOPY);
        if (movt == null || movi == null || mopy == null) return;
        if (caveShell && IsCaveShell(gd, movt)) return;
        int nv = movt.Size / 12;
        int vbase = verts.Count / 3;
        AppendGroupVerts(gd, movt, motv, verts, uvs);
        AppendGroupTris(gd, movi, mopy, matTex, matBlend, vbase, nv, tris, triTex, triBlend);
    }

    static Wmo LoadRoot(string wowRoot, string rel, Dictionary<string, int> texMap) {
        try {
            return LoadRootUnsafe(wowRoot, rel, texMap);
        } catch (Exception ex) {
            Console.Error.WriteLine($"warn: root failed {rel}: {ex.Message}");
            return EmptyWmo();
        }
    }

    static Wmo LoadRootUnsafe(string wowRoot, string rel, Dictionary<string, int> texMap) {
        if (rel.EndsWith(".m2", StringComparison.OrdinalIgnoreCase)) return LoadM2(wowRoot, rel, texMap);
        string path = ResolveClientPath(wowRoot, rel);
        if (path == null) throw new FileNotFoundException(rel);
        byte[] data = File.ReadAllBytes(path);
        var top = ParseChunks(data, 0, data.Length);
        byte[] motx = Array.Empty<byte>();
        Chunk cm = Find(top, TAG_MOTX);
        if (cm != null) motx = data.AsSpan(cm.Body, cm.Size).ToArray();
        int ngroup = 0;
        Chunk ch = Find(top, TAG_MOHD);
        if (ch != null) ngroup = (int)BitConverter.ToUInt32(data, ch.Body + 4);
        var (matTex, matBlend) = ReadWmoMaterials(data, top, motx, texMap);
        var verts = new List<float>(); var uvs = new List<float>();
        var tris = new List<int>(); var triTex = new List<int>(); var triBlend = new List<int>();
        string basePath = path.Substring(0, path.Length - 4);
        bool caveShell = rel.Contains("kl_razorfen/");
        for (int gi = 0; gi < ngroup; gi++) {
            AppendWmoGroup($"{basePath}_{gi:D3}.wmo", caveShell, matTex, matBlend, verts, uvs, tris, triTex, triBlend);
        }
        return new Wmo { Verts = verts.ToArray(), Uvs = uvs.ToArray(), Tris = tris.ToArray(), TriTex = triTex.ToArray(), TriBlend = triBlend.ToArray() };
    }

    static Tex LoadTex(string file, int w, int h) {
        byte[] d;
        try {
            d = File.ReadAllBytes(file);
        } catch (Exception ex) {
            Console.Error.WriteLine($"warn: texture unreadable {file}: {ex.Message}");
            return null;
        }
        if (d.Length != (w * h * 4)) {
            Console.Error.WriteLine($"warn: texture size mismatch {file}: {d.Length} != {w * h * 4}");
            return null;
        }
        byte amin = 255, amax = 0;
        for (int i = 0; i < d.Length; i += 4) {
            byte a = d[i + 3];
            if (a < amin) amin = a;
            if (a > amax) amax = a;
        }
        return new Tex { W = w, H = h, Data = d, Cutout = amin < 127 && amax >= 127 };
    }

    static (Dictionary<string, int> texMap, List<(string path, int w, int h)> texFiles) ReadTextureTable(string texTsv) {
        var texMap = new Dictionary<string, int>();
        var texFiles = new List<(string path, int w, int h)>();
        foreach (var line in File.ReadLines(texTsv)) {
            var p = line.Split('\t');
            if (p.Length < 4) continue;
            int id = texFiles.Count;
            texMap[p[0]] = id;
            texFiles.Add((p[1], int.Parse(p[2]), int.Parse(p[3])));
        }
        return (texMap, texFiles);
    }

    static List<Placement> ReadPlacements(string placementsTsv, out List<string> rootNames) {
        var placements = new List<Placement>();
        rootNames = new List<string>();
        var rootMap = new Dictionary<string, int>();
        foreach (var line in File.ReadLines(placementsTsv)) {
            var p = line.Split('\t');
            if (p.Length < 3) continue;
            if (!rootMap.TryGetValue(p[0], out int rid)) {
                rid = rootNames.Count;
                rootMap[p[0]] = rid;
                rootNames.Add(p[0]);
            }
            var ms = p[1].Split(' ', StringSplitOptions.RemoveEmptyEntries);
            var bb = p[2].Split(' ', StringSplitOptions.RemoveEmptyEntries);
            if (ms.Length != 12 || bb.Length != 4) continue;
            var m = new float[12];
            for (int i = 0; i < 12; i++) m[i] = float.Parse(ms[i], CultureInfo.InvariantCulture);
            placements.Add(new Placement {
                Root = rid, M = m,
                Xmin = float.Parse(bb[0], CultureInfo.InvariantCulture),
                Xmax = float.Parse(bb[1], CultureInfo.InvariantCulture),
                Ymin = float.Parse(bb[2], CultureInfo.InvariantCulture),
                Ymax = float.Parse(bb[3], CultureInfo.InvariantCulture)
            });
        }
        return placements;
    }

    static Wmo[] LoadRoots(string wowRoot, List<string> rootNames, Dictionary<string, int> texMap, int threads) {
        var roots = new Wmo[rootNames.Count];
        Parallel.For(0, rootNames.Count, new ParallelOptions { MaxDegreeOfParallelism = threads }, i => {
            roots[i] = LoadRoot(wowRoot, rootNames[i], texMap);
        });
        return roots;
    }

    static long CountTriangles(Wmo[] roots) {
        long total = 0;
        foreach (var r in roots) total += r.Tris.Length / 3;
        return total;
    }

    static bool[] MarkUsedTextures(Wmo[] roots, int textureCount) {
        var usedTex = new bool[textureCount];
        foreach (var r in roots) {
            foreach (int t in r.TriTex) {
                if (t >= 0 && t < usedTex.Length) usedTex[t] = true;
            }
        }
        return usedTex;
    }

    static int LoadUsedTextures(Tex[] texArr, List<(string path, int w, int h)> texFiles, bool[] usedTex, int threads) {
        Parallel.For(0, texFiles.Count, new ParallelOptions { MaxDegreeOfParallelism = threads }, i => {
            if (!usedTex[i]) return;
            var tf = texFiles[i];
            texArr[i] = LoadTex(tf.path, tf.w, tf.h);
        });
        int loaded = 0;
        for (int i = 0; i < texFiles.Count; i++) {
            if (usedTex[i] && texArr[i] != null) loaded++;
        }
        return loaded;
    }

    static Dictionary<(int, int), List<int>> BuildPlacementIndex(List<Placement> placements, int cols, int rows) {
        var index = new Dictionary<(int, int), List<int>>();
        for (int pi = 0; pi < placements.Count; pi++) {
            var p = placements[pi];
            if (p.Xmax < 0 || p.Ymax < 0) continue;
            int tx0 = (int)MathF.Floor(MathF.Max(0, p.Xmin) / TILE);
            int tx1 = (int)MathF.Floor(p.Xmax / TILE);
            int ty0 = (int)MathF.Floor(MathF.Max(0, p.Ymin) / TILE);
            int ty1 = (int)MathF.Floor(p.Ymax / TILE);
            tx0 = Math.Max(0, tx0); ty0 = Math.Max(0, ty0);
            tx1 = Math.Min(cols - 1, tx1); ty1 = Math.Min(rows - 1, ty1);
            for (int ty = ty0; ty <= ty1; ty++) {
                for (int tx = tx0; tx <= tx1; tx++) {
                    var key = (tx, ty);
                    if (!index.TryGetValue(key, out var lst)) { lst = new List<int>(); index[key] = lst; }
                    lst.Add(pi);
                }
            }
        }
        return index;
    }

    static byte[] LoadTileColor(string terrainDir, int tx, int ty) {
        string tpath = Path.Combine(terrainDir, $"{tx}_{ty}.rgb");
        byte[] color = File.Exists(tpath) ? File.ReadAllBytes(tpath) : new byte[TILE * TILE * 3];
        return color.Length == (TILE * TILE * 3) ? color : new byte[TILE * TILE * 3];
    }

    static void DrawTilePlacements(TileRenderer renderer, int tx, int ty, List<Placement> placements,
            Wmo[] roots, Dictionary<(int, int), List<int>> index) {
        float ox = tx * TILE, oy = ty * TILE;
        renderer.Ox = ox; renderer.Oy = oy;
        if (!index.TryGetValue((tx, ty), out var plist)) return;
        foreach (int pi in plist) {
            var p = placements[pi];
            if (p.Xmax < ox || p.Xmin >= (ox + TILE) || p.Ymax < oy || p.Ymin >= (oy + TILE)) continue;
            var wmo = roots[p.Root];
            int ntri = wmo.TriTex.Length;
            for (int ti = 0; ti < ntri; ti++) {
                if (renderer.TryBuildTriangle(wmo, p, ti, out Triangle t)) renderer.DrawTriangle(t);
            }
        }
    }

    static void RenderTile(int tx, int ty, string terrainDir, string outDir, List<Placement> placements,
            Wmo[] roots, Dictionary<(int, int), List<int>> index, Tex[] texArr) {
        float[] wbuf = new float[TILE * TILE];
        byte[] color = LoadTileColor(terrainDir, tx, ty);
        Array.Fill(wbuf, -1.0e30f);
        var renderer = new TileRenderer { Color = color, Wbuf = wbuf, TexArr = texArr };
        DrawTilePlacements(renderer, tx, ty, placements, roots, index);
        File.WriteAllBytes(Path.Combine(outDir, $"{tx}_{ty}.rgb"), color);
    }

    static void RenderAllTiles((int tx, int ty)[] work, string terrainDir, string outDir, List<Placement> placements,
            Wmo[] roots, Dictionary<(int, int), List<int>> index, Tex[] texArr, int threads, Stopwatch t0) {
        int jobCounter = 0, doneCounter = 0;
        Parallel.For(0, threads, new ParallelOptions { MaxDegreeOfParallelism = threads }, worker => {
            while (true) {
                int wi = Interlocked.Increment(ref jobCounter) - 1;
                if (wi >= work.Length) break;
                var (tx, ty) = work[wi];
                RenderTile(tx, ty, terrainDir, outDir, placements, roots, index, texArr);
                int dc = Interlocked.Increment(ref doneCounter);
                if (dc % 250 == 0) Console.WriteLine($"done {dc}/{work.Length} elapsed {t0.Elapsed.TotalSeconds:F1}s");
            }
        });
    }

    static void Main(string[] args) {
        if (args.Length < 8) {
            Console.Error.WriteLine("usage: wow_root textures.tsv placements.tsv terrain_dir out_dir cols rows [threads]");
            return;
        }
        string wowRoot = args[0], texTsv = args[1], placementsTsv = args[2], terrainDir = args[3], outDir = args[4];
        int cols = int.Parse(args[5]), rows = int.Parse(args[6]);
        int threads = args.Length > 7 ? int.Parse(args[7]) : 8;
        int rowMin = args.Length > 8 ? int.Parse(args[8]) : 0;
        int rowMax = args.Length > 9 ? int.Parse(args[9]) : rows - 1;
        Directory.CreateDirectory(outDir);
        var sw = Stopwatch.StartNew();
        var (texMap, texFiles) = ReadTextureTable(texTsv);
        var placements = ReadPlacements(placementsTsv, out var rootNames);
        Wmo[] roots = LoadRoots(wowRoot, rootNames, texMap, threads);
        long triTotal = CountTriangles(roots);
        bool[] usedTex = MarkUsedTextures(roots, texFiles.Count);
        var texArr = new Tex[texFiles.Count];
        int texUsed = 0;
        foreach (bool u in usedTex) if (u) texUsed++;
        int texLoaded = LoadUsedTextures(texArr, texFiles, usedTex, threads);
        Console.WriteLine($"placements {placements.Count} roots {roots.Length} tris {triTotal} textures {texLoaded}/{texUsed} used loaded {sw.Elapsed.TotalSeconds:F1}s");
        var index = BuildPlacementIndex(placements, cols, rows);
        var work = index.Keys.Where(k => k.Item2 >= rowMin && k.Item2 <= rowMax).OrderBy(k => k.Item1).ThenBy(k => k.Item2).ToArray();
        Console.WriteLine($"tiles with wmo {work.Length}");
        var t0 = Stopwatch.StartNew();
        RenderAllTiles(work, terrainDir, outDir, placements, roots, index, texArr, threads, t0);
        Console.WriteLine($"all done {work.Length}/{work.Length} threads {threads} elapsed {t0.Elapsed.TotalSeconds:F1}s");
    }
}
