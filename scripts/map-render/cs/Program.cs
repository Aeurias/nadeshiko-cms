/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;

class Chunk { public uint Tag; public int Body; public int Size; }
class Tex { public int W, H; public byte[] Data; public bool Cutout; }
class Wmo { public float Tol = 128f; public float[] Verts; public float[] Uvs; public int[] Tris; public int[] TriTex; public int[] TriBlend; }
class Placement { public int Root; public float[] M; public float Xmin, Xmax, Ymin, Ymax; }

static class Program {
    const int TILE = 512;
    static uint Fc(string s) => ((uint)s[0] << 24) | ((uint)s[1] << 16) | ((uint)s[2] << 8) | s[3];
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
    static Wmo LoadM2(string wowRoot, string rel, Dictionary<string, int> texMap) {
        var empty = new Wmo { Verts = Array.Empty<float>(), Uvs = Array.Empty<float>(), Tris = Array.Empty<int>(), TriTex = Array.Empty<int>(), TriBlend = Array.Empty<int>() };
        try {
            string path = Path.Combine(wowRoot, rel.Replace('/', Path.DirectorySeparatorChar));
            if (!File.Exists(path)) return empty;
            byte[] d = File.ReadAllBytes(path);
            if (d.Length < 184 || BitConverter.ToUInt32(d, 0) != 0x3032444Du) return empty;
            int vc = U32(d, 60), vo = U32(d, 64);
            int tc = U32(d, 80), to = U32(d, 84);
            var tex = new int[tc];
            for (int i = 0; i < tc; i++) {
                int sl = U32(d, to + i * 16 + 8), so = U32(d, to + i * 16 + 12);
                if (so < 0 || sl <= 0 || so + sl > d.Length) { tex[i] = -1; continue; }
                string name = System.Text.Encoding.UTF8.GetString(d, so, sl).Split('\0')[0].ToLowerInvariant().Replace('\\', '/');
                tex[i] = texMap.TryGetValue(name, out int v) ? v : -1;
            }
            int lc = U32(d, 128), lo = U32(d, 132);
            string sp = path.Substring(0, path.Length - 3) + "00.skin";
            if (!File.Exists(sp)) return empty;
            byte[] sd = File.ReadAllBytes(sp);
            if (sd.Length < 44 || BitConverter.ToUInt32(sd, 0) != 0x4E494B53u) return empty;
            int lookupCount = U32(sd, 4), lookupOff = U32(sd, 8);
            int triCount = U32(sd, 12), triOff = U32(sd, 16);
            int secCount = U32(sd, 28), secOff = U32(sd, 32);
            if (vc <= 0 || vo + vc * 48 > d.Length) return empty;
            var verts = new float[vc * 3]; var uvs = new float[vc * 2];
            for (int i = 0; i < vc; i++) {
                int o = vo + i * 48;
                verts[i * 3] = BitConverter.ToSingle(d, o); verts[i * 3 + 1] = BitConverter.ToSingle(d, o + 4); verts[i * 3 + 2] = BitConverter.ToSingle(d, o + 8);
                uvs[i * 2] = BitConverter.ToSingle(d, o + 24); uvs[i * 2 + 1] = BitConverter.ToSingle(d, o + 28);
            }
            var tris = new List<int>(); var triTex = new List<int>(); var triBlend = new List<int>();
            for (int s = 0; s < secCount; s++) {
                int so = secOff + s * 48;
                if (so + 12 > sd.Length) break;
                int id = U16(sd, so);
                int isx = U16(sd, so + 8), icnt = U16(sd, so + 10);
                int lid = id;
                if (lc > 0 && lo >= 0 && id < lc && lo + id * 2 + 2 <= d.Length) lid = U16(d, lo + id * 2);
                int tid = lid < tex.Length ? tex[lid] : -1;
                if (tid < 0) continue;
                for (int j = isx; j + 2 < isx + icnt; j += 3) {
                    if (j + 2 >= triCount || triOff + (j + 2) * 2 + 2 > sd.Length) break;
                    int r0 = U16(sd, triOff + j * 2), r1 = U16(sd, triOff + (j + 1) * 2), r2 = U16(sd, triOff + (j + 2) * 2);
                    int a = r0, b = r1, c = r2;
                    if (lookupCount > 0 && lookupOff >= 0) {
                        if (r0 >= lookupCount || r1 >= lookupCount || r2 >= lookupCount) continue;
                        a = U16(sd, lookupOff + r0 * 2); b = U16(sd, lookupOff + r1 * 2); c = U16(sd, lookupOff + r2 * 2);
                    }
                    if (a >= vc || b >= vc || c >= vc) continue;
                    tris.Add(a); tris.Add(b); tris.Add(c); triTex.Add(tid); triBlend.Add(0);
                }
            }
            return new Wmo { Verts = verts, Uvs = uvs, Tris = tris.ToArray(), TriTex = triTex.ToArray(), TriBlend = triBlend.ToArray() };
        } catch {
            return empty;
        }
    }
    static Wmo LoadRoot(string wowRoot, string rel, Dictionary<string, int> texMap) {
        if (rel.EndsWith(".m2", StringComparison.OrdinalIgnoreCase)) return LoadM2(wowRoot, rel, texMap);
        string path = Path.Combine(wowRoot, rel.Replace('/', Path.DirectorySeparatorChar));
        byte[] data = File.ReadAllBytes(path);
        var top = ParseChunks(data, 0, data.Length);
        byte[] motx = Array.Empty<byte>();
        var cm = Find(top, TAG_MOTX); if (cm != null) motx = data.AsSpan(cm.Body, cm.Size).ToArray();
        int ngroup = 0; var ch = Find(top, TAG_MOHD);
        if (ch != null) ngroup = (int)BitConverter.ToUInt32(data, ch.Body + 4);
        int[] matTex = Array.Empty<int>();
        int[] matBlend = Array.Empty<int>();
        var ct = Find(top, TAG_MOMT);
        if (ct != null) {
            int n = ct.Size / 64; matTex = new int[n]; matBlend = new int[n];
            for (int i = 0; i < n; i++) {
                matBlend[i] = (int)BitConverter.ToUInt32(data, ct.Body + i * 64 + 8);
                int off = (int)BitConverter.ToUInt32(data, ct.Body + i * 64 + 12);
                int tid = -1;
                if (off >= 0 && off < motx.Length) {
                    int e = Array.IndexOf(motx, (byte)0, off); if (e < 0) e = motx.Length;
                    string name = System.Text.Encoding.UTF8.GetString(motx, off, e - off).ToLowerInvariant().Replace('\\', '/');
                    if (texMap.TryGetValue(name, out int v)) tid = v;
                }
                matTex[i] = tid;
            }
        }
        var verts = new List<float>(); var uvs = new List<float>(); var tris = new List<int>(); var triTex = new List<int>(); var triBlend = new List<int>();
        string basePath = path.Substring(0, path.Length - 4);
        bool caveShell = rel.Contains("kl_razorfen/");
        for (int gi = 0; gi < ngroup; gi++) {
            string gp = $"{basePath}_{gi:D3}.wmo";
            if (!File.Exists(gp)) continue;
            byte[] gd = File.ReadAllBytes(gp);
            var gtop = ParseChunks(gd, 0, gd.Length);
            var mogp = Find(gtop, TAG_MOGP); if (mogp == null) continue;
            uint flags = BitConverter.ToUInt32(gd, mogp.Body + 8);
            if ((flags & 0x0C000000u) != 0) continue;
            int isx = mogp.Body + 68, iex = Math.Min(mogp.Body + mogp.Size, gd.Length);
            if (isx >= iex) continue;
            var inner = ParseChunks(gd, isx, iex);
            var movt = Find(inner, TAG_MOVT); var motv = Find(inner, TAG_MOTV); var movi = Find(inner, TAG_MOVI); var mopy = Find(inner, TAG_MOPY);
            if (movt == null || movi == null || mopy == null) continue;
            int nv = movt.Size / 12; int vbase = verts.Count / 3;
            if (caveShell) {
                float mn = float.MaxValue, mx = float.MinValue;
                for (int i = 0; i < nv; i++) { float z = BitConverter.ToSingle(gd, movt.Body + i * 12 + 8); if (z < mn) mn = z; if (z > mx) mx = z; }
                if (mx - mn > 60f) continue;
            }
            for (int i = 0; i < nv; i++) {
                int o = movt.Body + i * 12;
                verts.Add(BitConverter.ToSingle(gd, o)); verts.Add(BitConverter.ToSingle(gd, o + 4)); verts.Add(BitConverter.ToSingle(gd, o + 8));
            }
            int nuv = motv != null ? Math.Min(motv.Size / 8, nv) : 0;
            for (int i = 0; i < nv; i++) {
                if (i < nuv) { int o = motv.Body + i * 8; uvs.Add(BitConverter.ToSingle(gd, o)); uvs.Add(BitConverter.ToSingle(gd, o + 4)); }
                else { uvs.Add(0.5f); uvs.Add(0.5f); }
            }
            int nt = Math.Min(movi.Size / 6, mopy.Size / 2);
            for (int t = 0; t < nt; t++) {
                int o = movi.Body + t * 6;
                int a = BitConverter.ToUInt16(gd, o), b = BitConverter.ToUInt16(gd, o + 2), c = BitConverter.ToUInt16(gd, o + 4);
                if (Math.Max(a, Math.Max(b, c)) >= nv) continue;
                int mid = gd[mopy.Body + t * 2 + 1];
                int tid = mid < matTex.Length ? matTex[mid] : -1;
                if (tid < 0) continue;
                tris.Add(vbase + a); tris.Add(vbase + b); tris.Add(vbase + c); triTex.Add(tid); triBlend.Add(mid < matBlend.Length ? matBlend[mid] : 0);
            }
        }
        return new Wmo { Tol = 128f, Verts = verts.ToArray(), Uvs = uvs.ToArray(), Tris = tris.ToArray(), TriTex = triTex.ToArray(), TriBlend = triBlend.ToArray() };
    }

    static Tex LoadTex(string file, int w, int h) {
        byte[] d = File.ReadAllBytes(file);
        if (d.Length != w * h * 4) return null;
        byte amin = 255, amax = 0;
        for (int i = 0; i < d.Length; i += 4) { byte a = d[i + 3]; if (a < amin) amin = a; if (a > amax) amax = a; }
        return new Tex { W = w, H = h, Data = d, Cutout = amin < 127 && amax >= 127 };
    }

    static void Main(string[] args) {
        if (args.Length < 8) { Console.Error.WriteLine("usage: wow_root textures.tsv placements.tsv terrain_dir out_dir cols rows [threads]"); return; }
        string wowRoot = args[0], texTsv = args[1], placementsTsv = args[2], terrainDir = args[3], outDir = args[4];
        int cols = int.Parse(args[5]), rows = int.Parse(args[6]);
        int threads = args.Length > 7 ? int.Parse(args[7]) : 8;
        int rowMin = args.Length > 8 ? int.Parse(args[8]) : 0;
        int rowMax = args.Length > 9 ? int.Parse(args[9]) : rows - 1;
        Directory.CreateDirectory(outDir);
        var sw = Stopwatch.StartNew();

        var texMap = new Dictionary<string, int>();
        var texFiles = new List<(string path, int w, int h)>();
        foreach (var line in File.ReadLines(texTsv)) {
            var p = line.Split('\t'); if (p.Length < 4) continue;
            int id = texFiles.Count; texMap[p[0]] = id; texFiles.Add((p[1], int.Parse(p[2]), int.Parse(p[3])));
        }
        var texArr = new Tex[texFiles.Count];
        var placements = new List<Placement>();
        var rootNames = new List<string>(); var rootMap = new Dictionary<string, int>();
        foreach (var line in File.ReadLines(placementsTsv)) {
            var p = line.Split('\t'); if (p.Length < 3) continue;
            if (!rootMap.TryGetValue(p[0], out int rid)) { rid = rootNames.Count; rootMap[p[0]] = rid; rootNames.Add(p[0]); }
            var ms = p[1].Split(' ', StringSplitOptions.RemoveEmptyEntries); if (ms.Length != 12) continue;
            var bb = p[2].Split(' ', StringSplitOptions.RemoveEmptyEntries); if (bb.Length != 4) continue;
            var m = new float[12]; for (int i = 0; i < 12; i++) m[i] = float.Parse(ms[i], System.Globalization.CultureInfo.InvariantCulture);
            placements.Add(new Placement { Root = rid, M = m,
                Xmin = float.Parse(bb[0], System.Globalization.CultureInfo.InvariantCulture), Xmax = float.Parse(bb[1], System.Globalization.CultureInfo.InvariantCulture),
                Ymin = float.Parse(bb[2], System.Globalization.CultureInfo.InvariantCulture), Ymax = float.Parse(bb[3], System.Globalization.CultureInfo.InvariantCulture) });
        }
        var roots = new Wmo[rootNames.Count];
        Parallel.For(0, rootNames.Count, new ParallelOptions { MaxDegreeOfParallelism = threads }, i => {
            roots[i] = LoadRoot(wowRoot, rootNames[i], texMap);
        });
        long triTotal = 0; foreach (var r in roots) triTotal += r.Tris.Length / 3;
        var usedTex = new bool[texFiles.Count];
        foreach (var r in roots) foreach (int t in r.TriTex) if (t >= 0 && t < usedTex.Length) usedTex[t] = true;
        Parallel.For(0, texFiles.Count, new ParallelOptions { MaxDegreeOfParallelism = threads }, i => {
            if (!usedTex[i]) return;
            var tf = texFiles[i]; texArr[i] = LoadTex(tf.path, tf.w, tf.h);
        });
        int texLoaded = 0; foreach (bool u in usedTex) if (u) texLoaded++;
        Console.WriteLine($"placements {placements.Count} roots {roots.Length} tris {triTotal} textures {texLoaded}/{texFiles.Count} loaded {sw.Elapsed.TotalSeconds:F1}s");

        var index = new Dictionary<(int, int), List<int>>();
        for (int pi = 0; pi < placements.Count; pi++) {
            var p = placements[pi];
            if (p.Xmax < 0 || p.Ymax < 0) continue;
            int tx0 = (int)MathF.Floor(MathF.Max(0, p.Xmin) / TILE), tx1 = (int)MathF.Floor(p.Xmax / TILE);
            int ty0 = (int)MathF.Floor(MathF.Max(0, p.Ymin) / TILE), ty1 = (int)MathF.Floor(p.Ymax / TILE);
            tx0 = Math.Max(0, tx0); ty0 = Math.Max(0, ty0); tx1 = Math.Min(cols - 1, tx1); ty1 = Math.Min(rows - 1, ty1);
            for (int ty = ty0; ty <= ty1; ty++) for (int tx = tx0; tx <= tx1; tx++) {
                var key = (tx, ty); if (!index.TryGetValue(key, out var lst)) { lst = new List<int>(); index[key] = lst; }
                lst.Add(pi);
            }
        }
        var work = index.Keys.Where(k => k.Item2 >= rowMin && k.Item2 <= rowMax).OrderBy(k => k.Item1).ThenBy(k => k.Item2).ToArray();
        Console.WriteLine($"tiles with wmo {work.Length}");

        int jobCounter = 0, doneCounter = 0;
        var t0 = Stopwatch.StartNew();
        Parallel.For(0, threads, new ParallelOptions { MaxDegreeOfParallelism = threads }, worker => {
            float[] zbuf = new float[TILE * TILE];
            float[] wbuf = new float[TILE * TILE];
            while (true) {
                int wi = Interlocked.Increment(ref jobCounter) - 1;
                if (wi >= work.Length) break;
                var (tx, ty) = work[wi];
                string tpath = Path.Combine(terrainDir, $"{tx}_{ty}.rgb");
                byte[] color;
                if (File.Exists(tpath)) color = File.ReadAllBytes(tpath); else color = new byte[TILE * TILE * 3];
                if (color.Length != TILE * TILE * 3) color = new byte[TILE * TILE * 3];
                string hpath = Path.Combine(terrainDir, $"{tx}_{ty}.hgt");
                if (File.Exists(hpath)) {
                    byte[] hb = File.ReadAllBytes(hpath);
                    if (hb.Length == TILE * TILE * 4) Buffer.BlockCopy(hb, 0, zbuf, 0, hb.Length);
                    else Array.Fill(zbuf, -1.0e30f);
                } else Array.Fill(zbuf, -1.0e30f);
                Array.Fill(wbuf, -1.0e30f);
                float ox = tx * TILE, oy = ty * TILE;
                var plist = index[(tx, ty)];
                foreach (int pi in plist) {
                    var p = placements[pi];
                    if (p.Xmax < ox || p.Xmin >= ox + TILE || p.Ymax < oy || p.Ymin >= oy + TILE) continue;
                    var wmo = roots[p.Root]; var m = p.M; var verts = wmo.Verts; var uvs = wmo.Uvs; var tris = wmo.Tris; var ttex = wmo.TriTex; var tblend = wmo.TriBlend;
                    int ntri = ttex.Length;
                    for (int ti = 0; ti < ntri; ti++) {
                        int i0 = tris[ti * 3] * 3, i1 = tris[ti * 3 + 1] * 3, i2 = tris[ti * 3 + 2] * 3;
                        float ax = verts[i0], ay = verts[i0 + 1], az = verts[i0 + 2];
                        float bx = verts[i1], by = verts[i1 + 1], bz = verts[i1 + 2];
                        float cx = verts[i2], cy = verts[i2 + 1], cz = verts[i2 + 2];
                        float x0 = m[0] + m[3] * ax + m[4] * ay + m[5] * az - ox;
                        float y0 = m[1] + m[6] * ax + m[7] * ay + m[8] * az - oy;
                        float z0 = m[2] + m[9] * ax + m[10] * ay + m[11] * az;
                        float x1 = m[0] + m[3] * bx + m[4] * by + m[5] * bz - ox;
                        float y1 = m[1] + m[6] * bx + m[7] * by + m[8] * bz - oy;
                        float z1 = m[2] + m[9] * bx + m[10] * by + m[11] * bz;
                        float x2 = m[0] + m[3] * cx + m[4] * cy + m[5] * cz - ox;
                        float y2 = m[1] + m[6] * cx + m[7] * cy + m[8] * cz - oy;
                        float z2 = m[2] + m[9] * cx + m[10] * cy + m[11] * cz;
                        float tminx = MathF.Min(x0, MathF.Min(x1, x2)), tmaxx = MathF.Max(x0, MathF.Max(x1, x2));
                        float tminy = MathF.Min(y0, MathF.Min(y1, y2)), tmaxy = MathF.Max(y0, MathF.Max(y1, y2));
                        if (tmaxx < 0 || tminx >= TILE || tmaxy < 0 || tminy >= TILE) continue;
                        float den = (y1 - y2) * (x0 - x2) + (x2 - x1) * (y0 - y2);
                        if (MathF.Abs(den) < 1e-9f) continue;
                        const float PX_PER_YARD = 1.92f;
                        float rz0 = z0 * PX_PER_YARD, rz1 = z1 * PX_PER_YARD, rz2 = z2 * PX_PER_YARD;
                        float ux = x1 - x0, uy = y1 - y0, uz = rz1 - rz0;
                        float vx = x2 - x0, vy = y2 - y0, vz = rz2 - rz0;
                        float nx = uy * vz - uz * vy, ny = uz * vx - ux * vz, nz = ux * vy - uy * vx;
                        if (nz < 0) { nx = -nx; ny = -ny; nz = -nz; }
                        float nlen = MathF.Sqrt(nx * nx + ny * ny + nz * nz);
                        if (nlen < 1e-9f) continue;
                        float shade = 1.0f;
                        if (nz > 0f || nlen > 0f) {
                            float ndotl = (nx * -0.48f + ny * -0.48f + nz * 0.73f) / (nlen * MathF.Sqrt(0.48f * 0.48f + 0.48f * 0.48f + 0.73f * 0.73f));
                            float flat = 0.73f / MathF.Sqrt(0.48f * 0.48f + 0.48f * 0.48f + 0.73f * 0.73f);
                            shade = 1.0f + 0.85f * (ndotl / flat - 1.0f);
                            shade = shade < 0.35f ? 0.35f : shade > 1.55f ? 1.55f : shade;
                        }
                        int bx0 = (int)MathF.Max(0, MathF.Floor(tminx));
                        int bx1 = Math.Min(TILE - 1, (int)MathF.Ceiling(tmaxx));
                        int by0 = (int)MathF.Max(0, MathF.Floor(tminy));
                        int by1 = Math.Min(TILE - 1, (int)MathF.Ceiling(tmaxy));
                        if (bx1 < bx0 || by1 < by0) continue;
                        var tex = texArr[ttex[ti]]; if (tex == null) continue;
                        bool cutout = tex.Cutout && tblend[ti] != 0;
                        int u0i = tris[ti * 3] * 2, u1i = tris[ti * 3 + 1] * 2, u2i = tris[ti * 3 + 2] * 2;
                        float ua = uvs[u0i], va = uvs[u0i + 1], ub = uvs[u1i], vb = uvs[u1i + 1], uc = uvs[u2i], vc = uvs[u2i + 1];
                        float invden = 1.0f / den;
                        float e0x = (y1 - y2) * invden, e0y = (x2 - x1) * invden;
                        float e1x = (y2 - y0) * invden, e1y = (x0 - x2) * invden;
                        float gx0 = bx0 + 0.5f, gy0 = by0 + 0.5f;
                        float w0row = ((y1 - y2) * (gx0 - x2) + (x2 - x1) * (gy0 - y2)) * invden;
                        float w1row = ((y2 - y0) * (gx0 - x2) + (x0 - x2) * (gy0 - y2)) * invden;
                        byte[] td = tex.Data; int tw = tex.W, th = tex.H;
                        for (int py = by0; py <= by1; py++) {
                            int idxRow = py * TILE;
                            float w0 = w0row, w1 = w1row;
                            for (int px = bx0; px <= bx1; px++) {
                                float w2 = 1.0f - w0 - w1;
                                if (w0 >= -1e-4f && w1 >= -1e-4f && w2 >= -1e-4f) {
                                    float z = w0 * z0 + w1 * z1 + w2 * z2;
                                    int zidx = idxRow + px;
                                    if (z > wbuf[zidx]) {
                                        float u = w0 * ua + w1 * ub + w2 * uc;
                                        float v = w0 * va + w1 * vb + w2 * vc;
                                        float uf = u - MathF.Floor(u), vf = v - MathF.Floor(v);
                                        float fx = uf * tw, fy = vf * th;
                                        int ix = (int)MathF.Floor(fx), iy = (int)MathF.Floor(fy);
                                        float tx_ = fx - ix, ty_ = fy - iy;
                                        ix %= tw; if (ix < 0) ix += tw; iy %= th; if (iy < 0) iy += th;
                                        int ix1 = ix + 1 == tw ? 0 : ix + 1, iy1 = iy + 1 == th ? 0 : iy + 1;
                                        int p00 = (iy * tw + ix) * 4, p10 = (iy * tw + ix1) * 4, p01 = (iy1 * tw + ix) * 4, p11 = (iy1 * tw + ix1) * 4;
                                        float w00 = (1 - tx_) * (1 - ty_), w10 = tx_ * (1 - ty_), w01 = (1 - tx_) * ty_, w11 = tx_ * ty_;
                                        float a_ = td[p00 + 3] * w00 + td[p10 + 3] * w10 + td[p01 + 3] * w01 + td[p11 + 3] * w11;
                                        if (!cutout || a_ >= 127f) {
                                            int co = zidx * 3;
                                            float sr = (td[p00] * w00 + td[p10] * w10 + td[p01] * w01 + td[p11] * w11) * shade;
                                            float sg = (td[p00 + 1] * w00 + td[p10 + 1] * w10 + td[p01 + 1] * w01 + td[p11 + 1] * w11) * shade;
                                            float sb = (td[p00 + 2] * w00 + td[p10 + 2] * w10 + td[p01 + 2] * w01 + td[p11 + 2] * w11) * shade;
                                            color[co] = Grade(sr, sg, sb, 0);
                                            color[co + 1] = Grade(sr, sg, sb, 1);
                                            color[co + 2] = Grade(sr, sg, sb, 2);
                                            wbuf[zidx] = z;
                                        }
                                    }
                                }
                                w0 += e0x; w1 += e1x;
                            }
                            w0row += e0y; w1row += e1y;
                        }
                    }
                }
                File.WriteAllBytes(Path.Combine(outDir, $"{tx}_{ty}.rgb"), color);
                int dc = Interlocked.Increment(ref doneCounter);
                if (dc % 250 == 0) Console.WriteLine($"done {dc}/{work.Length} elapsed {t0.Elapsed.TotalSeconds:F1}s");
            }
        });
        Console.WriteLine($"all done {doneCounter}/{work.Length} threads {threads} elapsed {t0.Elapsed.TotalSeconds:F1}s");
    }
    static byte Clamp(float v) => v <= 0 ? (byte)0 : v >= 255 ? (byte)255 : (byte)v;
    static byte Grade(float r, float g, float b, int ch) {
        float lum = r * 0.299f + g * 0.587f + b * 0.114f;
        float gr = lum + (r - lum) * 0.92f;
        float gg = lum + (g - lum) * 0.92f;
        float gb = lum + (b - lum) * 0.92f;
        gr = 255f * 0.70f * MathF.Pow(MathF.Max(0f, MathF.Min(255f, gr)) / 255f, 0.768f);
        gg = 255f * 0.70f * MathF.Pow(MathF.Max(0f, MathF.Min(255f, gg)) / 255f, 0.768f);
        gb = 255f * 0.70f * MathF.Pow(MathF.Max(0f, MathF.Min(255f, gb)) / 255f, 0.768f);
        float lum2 = Math.Clamp((gr * 0.299f + gg * 0.587f + gb * 0.114f) / 255f, 0f, 1f);
        float shadow = (1f - lum2) * (1f - lum2);
        float highlight = lum2 * lum2;
        float c = ch == 0 ? gr + highlight * 4.0f - shadow * 1.0f
                  : ch == 1 ? gg + highlight * 1.0f + shadow * 0.5f
                  : gb - highlight * 2.5f + shadow * 5.0f;
        return Clamp(c);
    }
}
