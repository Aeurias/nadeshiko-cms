/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * World map renderer: one WebGL2 canvas per layer draws the tile
 * pyramid (Azeroth) or single sheet (Outland, Northrend) and every
 * marker as an instanced quad, so pan and zoom stay on the display
 * refresh rate with thousands of players online. Marker data comes
 * from /map/data.json and refreshes in place every minute on /map.
 * Clustering is precomputed per zoom bucket from typed arrays; the
 * only DOM tooltip is built lazily for the hovered or latched node.
 */
(function () {
    'use strict';

    var STAGE_W = 966;
    var STAGE_H = 732;
    var MAX_SCALE = 6;
    var STEP = 1.25;
    var GAP_PX = 8;
    var HOVER_LATCH_MS = 750;
    var HOVER_CLOSE_MS = 180;
    var TILE = 512;
    var TEX_CACHE_MAX = 160;
    var UPLOADS_PER_FRAME = 2;
    var MAX_CONCURRENT_LOADS = 6;

    var LAYERS = {
        '0': {
            margins: { top: 40, left: 40, bottom: 20, right: 0 },
            pyramid: { base: '/assets/img/maps/azeroth-hd_files', width: 6992, height: 5298, format: 'webp' }
        },
        '1': {
            margins: { top: 0, left: 0, bottom: 50, right: 20 },
            image: '/assets/img/maps/outland.jpg'
        },
        '2': {
            margins: { top: 0, left: 40, bottom: 50, right: 0 },
            image: '/assets/img/maps/northrend.jpg'
        }
    };

    var COLOR_ALLIANCE = [0.357, 0.608, 1.0];
    var COLOR_HORDE = [1.0, 0.353, 0.306];

    function clamp(value, min, max) {
        return value < min ? min : (value > max ? max : value);
    }

    function compileShader(gl, type, source) {
        var shader = gl.createShader(type);
        gl.shaderSource(shader, source);
        gl.compileShader(shader);
        if (!gl.getShaderParameter(shader, gl.COMPILE_STATUS)) {
            gl.deleteShader(shader);
            return null;
        }
        return shader;
    }

    function makeProgram(gl, vertexSource, fragmentSource) {
        var vs = compileShader(gl, gl.VERTEX_SHADER, vertexSource);
        var fs = compileShader(gl, gl.FRAGMENT_SHADER, fragmentSource);
        if (!vs || !fs) {
            return null;
        }
        var prog = gl.createProgram();
        gl.attachShader(prog, vs);
        gl.attachShader(prog, fs);
        gl.linkProgram(prog);
        gl.deleteShader(vs);
        gl.deleteShader(fs);
        if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) {
            gl.deleteProgram(prog);
            return null;
        }
        return prog;
    }

    var TILE_VS = [
        '#version 300 es',
        'layout(location=0) in vec2 aPos;',
        'layout(location=1) in vec2 aUv;',
        'uniform vec2 uCenter;',
        'uniform vec2 uScale;',
        'out vec2 vUv;',
        'void main(){',
        '  vUv = aUv;',
        '  vec2 d = aPos - uCenter;',
        '  gl_Position = vec4(d.x * uScale.x, -d.y * uScale.y, 0.0, 1.0);',
        '}'
    ].join('\n');

    var TILE_FS = [
        '#version 300 es',
        'precision mediump float;',
        'in vec2 vUv;',
        'uniform sampler2D uTex;',
        'out vec4 fragColor;',
        'void main(){ fragColor = texture(uTex, vUv); }'
    ].join('\n');

    var MARKER_VS = [
        '#version 300 es',
        'layout(location=0) in vec2 aCorner;',
        'layout(location=1) in vec2 aCenter;',
        'layout(location=2) in vec3 aColor;',
        'layout(location=3) in vec4 aInfo;',
        'uniform vec2 uCenter;',
        'uniform vec2 uScale;',
        'uniform float uInvScale;',
        'uniform float uPad;',
        'out vec2 vLocal;',
        'out vec3 vColor;',
        'out vec4 vInfo;',
        'void main(){',
        '  float extent = aInfo.x + uPad;',
        '  vec2 pos = aCenter + aCorner * extent * uInvScale;',
        '  vec2 d = pos - uCenter;',
        '  gl_Position = vec4(d.x * uScale.x, -d.y * uScale.y, 0.0, 1.0);',
        '  vLocal = aCorner * extent;',
        '  vColor = aColor;',
        '  vInfo = aInfo;',
        '}'
    ].join('\n');

    var MARKER_FS = [
        '#version 300 es',
        'precision mediump float;',
        'in vec2 vLocal;',
        'in vec3 vColor;',
        'in vec4 vInfo;',
        'uniform float uLatchProgress;',
        'uniform float uDpr;',
        'out vec4 fragColor;',
        'void main(){',
        '  float halfSize = vInfo.x;',
        '  float d = length(vLocal);',
        '  float r = halfSize;',
        '  float border = vInfo.w > 0.5 ? r * 0.25 : uDpr;',
        '  float hl = vInfo.y;',
        '  vec3 col = vColor;',
        '  if (vInfo.z > 0.5 && vLocal.x > 0.0) { col = vec3(1.0, 0.353, 0.306); }',
        '  float aa = max(fwidth(d), 0.0001) * 0.65;',
        '  float cover = 1.0 - smoothstep(r - aa, r + aa, d);',
        '  if (hl >= 0.5) {',
        '    float band = smoothstep(r + 2.0 * uDpr - aa, r + 2.0 * uDpr + aa, d) * (1.0 - smoothstep(r + 4.0 * uDpr - aa, r + 4.0 * uDpr + aa, d));',
        '    if (hl > 2.5) {',
        '      float frac = atan(vLocal.x, -vLocal.y) / 6.2831853;',
        '      if (frac < 0.0) frac += 1.0;',
        '      if (frac > uLatchProgress) band = 0.0;',
        '      if (band > 0.003) { fragColor = vec4(vec3(0.631, 0.631, 0.659), band); return; }',
        '    } else if (hl > 1.5 && band > 0.003) {',
        '      fragColor = vec4(vec3(0.631, 0.631, 0.659), band);',
        '      return;',
        '    }',
        '  }',
        '  if (d <= r + aa) {',
        '    float fill = 1.0 - smoothstep(r - border - aa, r - border + aa, d);',
        '    vec3 dotCol = mix(vec3(0.0), col, fill);',
        '    if (cover <= 0.003) discard;',
        '    fragColor = vec4(dotCol, cover);',
        '    return;',
        '  }',
        '  float shade = 0.5 * (1.0 - smoothstep(r + border - aa, r + border + aa, d));',
        '  if (shade <= 0.003) discard;',
        '  fragColor = vec4(vec3(0.0), shade);',
        '}'
    ].join('\n');

    function LayerState(stageEl) {
        this.stageEl = stageEl;
        this.index = stageEl.getAttribute('data-map-layer') || '0';
        this.config = LAYERS[this.index] || LAYERS['0'];
        this.assetVersion = stageEl.getAttribute('data-asset-version') || '';
        this.canvas = stageEl.querySelector('.cms-map__canvas');
        this.controlsEl = stageEl.querySelector('.cms-map__zoom');
        this.gl = null;
        this.tileProg = null;
        this.markerProg = null;
        this.tileVao = null;
        this.markerVao = null;
        this.tileBuf = null;
        this.markerBuf = null;
        this.cssW = 0;
        this.cssH = 0;
        this.dpr = 1;
        this.home = 1;
        this.cam = { cx: STAGE_W / 2, cy: STAGE_H / 2, s: 1 };
        this.target = null;
        this.raf = 0;
        this.lastFrame = 0;
        this.lastBucketAt = 0;
        this.players = [];
        this.playerCount = 0;
        this.nodes = [];
        this.bucket = null;
        this.grid = new Map();
        this.gridCell = 16;
        this.hoverNode = null;
        this.latchedNode = null;
        this.latchTimer = 0;
        this.latchStart = 0;
        this.closeTimer = 0;
        this.tipEl = null;
        this.tipShownFor = null;
        this.listBuilt = false;
        this.listDirty = true;
        this.textures = new Map();
        this.pendingLoads = new Map();
        this.inFlight = new Set();
        this.readyKeys = new Set();
        this.failedTiles = new Set();
        this.uploadQueue = [];
        this.activeLoads = 0;
        this.singleTex = null;
        this.singleState = 0;
        this.pointers = new Map();
        this.drag = null;
        this.pinch = null;
        this.boxEl = null;
        this.destroyed = false;
    }

    LayerState.prototype.homeScale = function () {
        var m = this.config.margins;
        var w = this.cssW - m.left - m.right;
        var h = this.cssH - m.top - m.bottom;
        if (w <= 0 || h <= 0) {
            return Math.min(this.cssW / STAGE_W, this.cssH / STAGE_H) || 1;
        }
        return Math.min(w / STAGE_W, h / STAGE_H);
    };

    LayerState.prototype.clampCamera = function (cam) {
        if (this.cssW <= 0 || this.cssH <= 0) {
            return cam;
        }
        var m = this.config.margins;
        var home = this.homeScale();
        cam.s = clamp(cam.s, home, home * MAX_SCALE);
        var visW = this.cssW / cam.s;
        var visH = this.cssH / cam.s;
        var minX = (this.cssW / 2 - m.left) / cam.s;
        var maxX = STAGE_W - (this.cssW / 2 - m.right) / cam.s;
        var minY = (this.cssH / 2 - m.top) / cam.s;
        var maxY = STAGE_H - (this.cssH / 2 - m.bottom) / cam.s;
        cam.cx = minX > maxX ? (minX + maxX) / 2 : clamp(cam.cx, minX, maxX);
        cam.cy = minY > maxY ? (minY + maxY) / 2 : clamp(cam.cy, minY, maxY);
        return cam;
    };

    LayerState.prototype.homeCamera = function () {
        var cam = { cx: STAGE_W / 2, cy: STAGE_H / 2, s: this.homeScale() };
        return this.clampCamera(cam);
    };

    LayerState.prototype.stageToCss = function (x, y) {
        return [
            (x - this.cam.cx) * this.cam.s + this.cssW / 2,
            (y - this.cam.cy) * this.cam.s + this.cssH / 2
        ];
    };

    LayerState.prototype.cssToStage = function (px, py) {
        return [
            (px - this.cssW / 2) / this.cam.s + this.cam.cx,
            (py - this.cssH / 2) / this.cam.s + this.cam.cy
        ];
    };

    LayerState.prototype.initGL = function () {
        if (this.gl || !this.canvas || typeof WebGL2RenderingContext === 'undefined') {
            return Boolean(this.gl);
        }
        var gl = this.canvas.getContext('webgl2', {
            alpha: false,
            antialias: true,
            depth: false,
            stencil: false,
            powerPreference: 'high-performance'
        });
        if (!gl) {
            return false;
        }
        var tileProg = makeProgram(gl, TILE_VS, TILE_FS);
        var markerProg = makeProgram(gl, MARKER_VS, MARKER_FS);
        if (!tileProg || !markerProg) {
            return false;
        }
        this.gl = gl;
        this.tileProg = tileProg;
        this.markerProg = markerProg;
        // Render at 2x minimum so the canvas is supersampled on 1x
        // displays: circle edges stay round and tiles stay crisp after
        // the browser downscales the canvas to its CSS size.
        this.dpr = 2;

        this.tileBuf = gl.createBuffer();
        this.tileVao = gl.createVertexArray();
        gl.bindVertexArray(this.tileVao);
        gl.bindBuffer(gl.ARRAY_BUFFER, this.tileBuf);
        gl.enableVertexAttribArray(0);
        gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 16, 0);
        gl.enableVertexAttribArray(1);
        gl.vertexAttribPointer(1, 2, gl.FLOAT, false, 16, 8);
        gl.bindVertexArray(null);

        this.markerBuf = gl.createBuffer();
        this.markerVao = gl.createVertexArray();
        gl.bindVertexArray(this.markerVao);
        var quad = new Float32Array([-1, -1, 1, -1, -1, 1, 1, 1]);
        var quadBuf = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, quadBuf);
        gl.bufferData(gl.ARRAY_BUFFER, quad, gl.STATIC_DRAW);
        gl.enableVertexAttribArray(0);
        gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 0, 0);
        gl.bindBuffer(gl.ARRAY_BUFFER, this.markerBuf);
        gl.enableVertexAttribArray(1);
        gl.vertexAttribPointer(1, 2, gl.FLOAT, false, 36, 0);
        gl.vertexAttribDivisor(1, 1);
        gl.enableVertexAttribArray(2);
        gl.vertexAttribPointer(2, 3, gl.FLOAT, false, 36, 8);
        gl.vertexAttribDivisor(2, 1);
        gl.enableVertexAttribArray(3);
        gl.vertexAttribPointer(3, 4, gl.FLOAT, false, 36, 20);
        gl.vertexAttribDivisor(3, 1);
        gl.bindVertexArray(null);
        this.quadBuf = quadBuf;

        this.stageEl.classList.add('is-webgl');
        if (this.controlsEl) {
            this.controlsEl.hidden = false;
        }
        this.canvas.addEventListener('webglcontextlost', this.onContextLost.bind(this));
        return true;
    };

    LayerState.prototype.onContextLost = function (event) {
        event.preventDefault();
        this.stageEl.classList.remove('is-webgl');
        if (this.raf) {
            window.cancelAnimationFrame(this.raf);
            this.raf = 0;
        }
        this.gl = null;
    };

    LayerState.prototype.resize = function () {
        var rect = this.stageEl.getBoundingClientRect();
        var w = Math.round(rect.width);
        var h = Math.round(rect.height);
        if (w <= 0 || h <= 0) {
            return false;
        }
        var changed = w !== this.cssW || h !== this.cssH;
        var wasHome = !this.target && Math.abs(this.cam.s - this.home) <= this.home * 0.001;
        this.cssW = w;
        this.cssH = h;
        this.home = this.homeScale();
        var cw = Math.round(w * this.dpr);
        var ch = Math.round(h * this.dpr);
        if (this.canvas.width !== cw || this.canvas.height !== ch) {
            this.canvas.width = cw;
            this.canvas.height = ch;
        }
        if (changed) {
            if (wasHome) {
                this.cam = this.homeCamera();
            } else {
                this.clampCamera(this.cam);
                if (this.target) {
                    this.clampCamera(this.target);
                }
            }
        }
        return changed;
    };

    LayerState.prototype.scheduleTiles = function (level, want) {
        for (var i = 0; i < want.length; i++) {
            var key = level + '/' + want[i].col + '_' + want[i].row;
            if (!this.textures.has(key) && !this.pendingLoads.has(key) && !this.inFlight.has(key) && !this.readyKeys.has(key) && !this.failedTiles.has(key)) {
                this.pendingLoads.set(key, { level: level, col: want[i].col, row: want[i].row, dist: want[i].dist });
            }
        }
        this.pumpLoads();
    };

    LayerState.prototype.pumpLoads = function () {
        if (!this.pendingLoads.size || this.activeLoads >= MAX_CONCURRENT_LOADS) {
            return;
        }
        var entries = Array.from(this.pendingLoads.entries());
        entries.sort(function (a, b) { return a[1].dist - b[1].dist; });
        for (var i = 0; i < entries.length && this.activeLoads < MAX_CONCURRENT_LOADS; i++) {
            var key = entries[i][0];
            var job = entries[i][1];
            this.pendingLoads.delete(key);
            this.inFlight.add(key);
            this.activeLoads++;
            this.loadTile(job, key);
        }
    };

    LayerState.prototype.assetUrl = function (url) {
        if (!this.assetVersion) {
            return url;
        }
        return url + (url.indexOf('?') === -1 ? '?' : '&') + 'v=' + encodeURIComponent(this.assetVersion);
    };

    LayerState.prototype.loadTile = function (job, key) {
        var self = this;
        var url = this.assetUrl(this.config.pyramid.base + '/' + job.level + '/' + job.col + '_' + job.row + '.' + this.config.pyramid.format);
        var done = function (bitmap) {
            self.activeLoads--;
            self.inFlight.delete(key);
            if (bitmap) {
                self.readyKeys.add(key);
                self.uploadQueue.push({ key: key, source: bitmap });
                self.requestRender();
            } else {
                self.failedTiles.add(key);
            }
            self.pumpLoads();
        };
        if (typeof createImageBitmap === 'function' && window.fetch) {
            window.fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.blob() : null; })
                .then(function (blob) { return blob ? createImageBitmap(blob) : null; })
                .then(done)
                .catch(function () { done(null); });
        } else {
            var img = new Image();
            img.onload = function () { done(img); };
            img.onerror = function () { done(null); };
            img.src = url;
        }
    };

    LayerState.prototype.uploadTexture = function (entry) {
        var gl = this.gl;
        var tex = gl.createTexture();
        gl.bindTexture(gl.TEXTURE_2D, tex);
        gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, entry.source);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
        if (entry.source.close) {
            entry.source.close();
        }
        this.readyKeys.delete(entry.key);
        this.textures.set(entry.key, { tex: tex, used: performance.now() });
        while (this.textures.size > TEX_CACHE_MAX) {
            var oldestKey = null;
            var oldestTime = Infinity;
            this.textures.forEach(function (value, key) {
                if (value.used < oldestTime) {
                    oldestTime = value.used;
                    oldestKey = key;
                }
            });
            var victim = this.textures.get(oldestKey);
            gl.deleteTexture(victim.tex);
            this.textures.delete(oldestKey);
        }
    };

    LayerState.prototype.ensureSingleTexture = function () {
        if (this.singleState !== 0) {
            return;
        }
        this.singleState = 1;
        var self = this;
        var done = function (source) {
            if (source) {
                self.uploadQueue.push({ key: 'single', source: source, single: true });
                self.requestRender();
            }
        };
        if (typeof createImageBitmap === 'function' && window.fetch) {
            window.fetch(this.assetUrl(this.config.image), { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.blob() : null; })
                .then(function (blob) { return blob ? createImageBitmap(blob) : null; })
                .then(done)
                .catch(function () { done(null); });
        } else {
            var img = new Image();
            img.onload = function () { done(img); };
            img.onerror = function () { done(null); };
            img.src = this.assetUrl(this.config.image);
        }
    };

    LayerState.prototype.pyramidLevel = function (maxLevel) {
        var p = this.config.pyramid;
        var renderedWidth = STAGE_W * Math.max(this.cam.s, 0.0001) * this.dpr;
        var ratio = p.width / Math.max(renderedWidth, 1);
        var shift = Math.floor(Math.log2(Math.max(ratio / 0.95, 1)));
        return clamp(maxLevel - shift, 0, maxLevel);
    };

    LayerState.prototype.levelDims = function (level, maxLevel) {
        var p = this.config.pyramid;
        var shift = maxLevel - level;
        return {
            w: Math.ceil(p.width / Math.pow(2, shift)),
            h: Math.ceil(p.height / Math.pow(2, shift))
        };
    };

    LayerState.prototype.drawTiles = function () {
        var verts = [];
        var draws = [];
        var addQuad = function (x0, y0, x1, y1, u0, vTop, u1, vBottom, tex) {
            draws.push({ tex: tex, at: (verts.length / 4) });
            verts.push(x0, y0, u0, vTop, x1, y0, u1, vTop, x0, y1, u0, vBottom, x1, y1, u1, vBottom);
        }.bind(this);

        if (this.config.pyramid) {
            this.drawPyramidTiles(addQuad, verts, draws);
        } else {
            this.drawSingleTile(addQuad);
        }
        if (draws.length) {
            this.flushTileBatch(draws, verts);
        }
    };

    LayerState.prototype.drawPyramidTiles = function (quad, verts, draws) {
        var p = this.config.pyramid;
        var maxLevel = Math.ceil(Math.log2(Math.max(p.width, p.height)));
        var level = this.pyramidLevel(maxLevel);
        var dims = this.levelDims(level, maxLevel);
        var cols = Math.ceil(dims.w / TILE);
        var rows = Math.ceil(dims.h / TILE);
        var vis = this.visibleStageRect();
        var toImgX = dims.w / STAGE_W;
        var toImgY = dims.h / STAGE_H;
        var ix0 = Math.max(0, vis.x0 * toImgX);
        var iy0 = Math.max(0, vis.y0 * toImgY);
        var ix1 = Math.min(dims.w, vis.x1 * toImgX);
        var iy1 = Math.min(dims.h, vis.y1 * toImgY);
        var c0 = clamp(Math.floor(ix0 / TILE), 0, cols - 1);
        var c1 = clamp(Math.floor(Math.max(ix1 - 1, ix0) / TILE), 0, cols - 1);
        var r0 = clamp(Math.floor(iy0 / TILE), 0, rows - 1);
        var r1 = clamp(Math.floor(Math.max(iy1 - 1, iy0) / TILE), 0, rows - 1);
        var cxImg = (vis.x0 + vis.x1) / 2 * toImgX;
        var cyImg = (vis.y0 + vis.y1) / 2 * toImgY;
        var want = [];
        var missing = [];
        for (var r = r0; r <= r1; r++) {
            for (var c = c0; c <= c1; c++) {
                var tcx = c * TILE + TILE / 2;
                var tcy = r * TILE + TILE / 2;
                var dist = (tcx - cxImg) * (tcx - cxImg) + (tcy - cyImg) * (tcy - cyImg);
                want.push({ col: c, row: r, dist: dist });
                if (!this.textures.has(level + '/' + c + '_' + r)) {
                    missing.push({ col: c, row: r });
                }
            }
        }
        this.scheduleTiles(level, want);
        if (missing.length) {
            this.drawAncestorTiles(level, maxLevel, ix0, iy0, ix1, iy1, quad);
        }
        for (var r2 = r0; r2 <= r1; r2++) {
            for (var c2 = c0; c2 <= c1; c2++) {
                this.drawTile(level, c2, r2, dims, quad);
            }
        }
    };

    LayerState.prototype.drawAncestorTiles = function (level, maxLevel, ix0, iy0, ix1, iy1, quad) {
        for (var a = level - 1; a >= 0; a--) {
            var factor = Math.pow(2, level - a);
            var adims = this.levelDims(a, maxLevel);
            var acols = Math.ceil(adims.w / TILE);
            var arows = Math.ceil(adims.h / TILE);
            var ax0 = ix0 / factor;
            var ay0 = iy0 / factor;
            var ax1 = ix1 / factor;
            var ay1 = iy1 / factor;
            var acol0 = clamp(Math.floor(ax0 / TILE), 0, acols - 1);
            var acol1 = clamp(Math.floor(Math.max(ax1 - 1, ax0) / TILE), 0, acols - 1);
            var arow0 = clamp(Math.floor(ay0 / TILE), 0, arows - 1);
            var arow1 = clamp(Math.floor(Math.max(ay1 - 1, ay0) / TILE), 0, arows - 1);
            var awant = [];
            for (var ar = arow0; ar <= arow1; ar++) {
                for (var ac = acol0; ac <= acol1; ac++) {
                    awant.push({ col: ac, row: ar, dist: 1e12 });
                    this.drawTile(a, ac, ar, adims, quad);
                }
            }
            if (a === level - 1) {
                this.scheduleTiles(a, awant);
            }
        }
    };

    LayerState.prototype.drawTile = function (level, col, row, dims, quad) {
        var entry = this.textures.get(level + '/' + col + '_' + row);
        if (!entry) {
            return;
        }
        entry.used = performance.now();
        quad(
            col * TILE * (STAGE_W / dims.w), row * TILE * (STAGE_H / dims.h),
            Math.min((col + 1) * TILE, dims.w) * (STAGE_W / dims.w),
            Math.min((row + 1) * TILE, dims.h) * (STAGE_H / dims.h),
            0, 0, 1, 1,
            entry.tex
        );
    };

    LayerState.prototype.drawSingleTile = function (quad) {
        this.ensureSingleTexture();
        if (this.singleTex) {
            quad(0, 0, STAGE_W, STAGE_H, 0, 0, 1, 1, this.singleTex);
        }
    };

    LayerState.prototype.flushTileBatch = function (draws, verts) {
        var gl = this.gl;
        var cam = this.cam;
        gl.useProgram(this.tileProg);
        gl.uniform2f(gl.getUniformLocation(this.tileProg, 'uCenter'), cam.cx, cam.cy);
        gl.uniform2f(gl.getUniformLocation(this.tileProg, 'uScale'), 2 * cam.s / this.cssW, 2 * cam.s / this.cssH);
        gl.uniform1i(gl.getUniformLocation(this.tileProg, 'uTex'), 0);
        gl.bindVertexArray(this.tileVao);
        gl.bindBuffer(gl.ARRAY_BUFFER, this.tileBuf);
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array(verts), gl.DYNAMIC_DRAW);
        gl.enable(gl.BLEND);
        gl.blendFunc(gl.SRC_ALPHA, gl.ONE_MINUS_SRC_ALPHA);
        for (var i = 0; i < draws.length; i++) {
            var start = draws[i].at;
            var next = i + 1 < draws.length ? draws[i + 1].at : verts.length / 4;
            gl.activeTexture(gl.TEXTURE0);
            gl.bindTexture(gl.TEXTURE_2D, draws[i].tex);
            gl.drawArrays(gl.TRIANGLE_STRIP, start, next - start);
        }
        gl.disable(gl.BLEND);
        gl.bindVertexArray(null);
    };

    LayerState.prototype.visibleStageRect = function () {
        var visW = this.cssW / this.cam.s;
        var visH = this.cssH / this.cam.s;
        return {
            x0: this.cam.cx - visW / 2,
            y0: this.cam.cy - visH / 2,
            x1: this.cam.cx + visW / 2,
            y1: this.cam.cy + visH / 2
        };
    };

    LayerState.prototype.setData = function (players) {
        var anchorFor = function (node) {
            if (!node || !node.members.length) {
                return null;
            }
            var player = this.players[node.members[0]];
            return player ? { guid: player.guid, size: node.members.length } : null;
        }.bind(this);
        var latchedAnchor = anchorFor(this.latchedNode);
        var hoverAnchor = anchorFor(this.hoverNode);
        this.players = players;
        this.playerCount = players.length;
        this.bucket = null;
        this.listDirty = true;
        this.hoverNode = null;
        this.tipShownFor = null;
        this.rebuildNodes(true);
        this.uploadMarkersSoon();
        this.latchedNode = latchedAnchor ? this.findNodeByAnchor(latchedAnchor.guid, latchedAnchor.size) : null;
        this.hoverNode = hoverAnchor ? this.findNodeByAnchor(hoverAnchor.guid, hoverAnchor.size) : null;
        if (this.latchedNode) {
            this.showTooltip(this.latchedNode);
        } else if (this.hoverNode) {
            this.showTooltip(this.hoverNode);
        } else {
            this.hideTooltip();
        }
        this.requestRender();
    };

    LayerState.prototype.findNodeByAnchor = function (guid, size) {
        for (var i = 0; i < this.nodes.length; i++) {
            var node = this.nodes[i];
            if (node.members.length !== size) {
                continue;
            }
            for (var j = 0; j < node.members.length; j++) {
                if (this.players[node.members[j]].guid === guid) {
                    return node;
                }
            }
        }
        for (var k = 0; k < this.nodes.length; k++) {
            var any = this.nodes[k];
            for (var m = 0; m < any.members.length; m++) {
                if (this.players[any.members[m]].guid === guid) {
                    return any;
                }
            }
        }
        return null;
    };

    LayerState.prototype.anchorOf = function (node) {
        if (!node || !node.members.length) {
            return null;
        }
        var first = this.players[node.members[0]];
        return first ? { guid: first.guid, size: node.members.length } : null;
    };

    LayerState.prototype.findNearestNode = function (nodes, grid, sx, sy) {
        var best = null;
        var bestDist = GAP_PX;
        var gx = Math.floor(sx / GAP_PX);
        var gy = Math.floor(sy / GAP_PX);
        for (var dx = -1; dx <= 1; dx++) {
            for (var dy = -1; dy <= 1; dy++) {
                var list = grid.get((gx + dx) + ',' + (gy + dy));
                if (!list) {
                    continue;
                }
                for (var q = 0; q < list.length; q++) {
                    var cand = nodes[list[q]];
                    var ddx = cand.sumPx / cand.members.length - sx;
                    var ddy = cand.sumPy / cand.members.length - sy;
                    var dist = Math.sqrt(ddx * ddx + ddy * ddy);
                    if (dist < bestDist) {
                        bestDist = dist;
                        best = cand;
                    }
                }
            }
        }
        return best;
    };

    LayerState.prototype.addNode = function (nodes, grid, p, sx, sy) {
        var node = {
            x: p.x, y: p.y, sumX: p.x, sumY: p.y, sumPx: sx, sumPy: sy,
            members: [nodes.length],
            alliance: p.faction === 1 ? 0 : 1,
            horde: p.faction === 1 ? 1 : 0,
            bots: p.isBot ? 1 : 0
        };
        nodes.push(node);
        var key = Math.floor(sx / GAP_PX) + ',' + Math.floor(sy / GAP_PX);
        if (!grid.has(key)) {
            grid.set(key, []);
        }
        grid.get(key).push(nodes.length - 1);
    };

    LayerState.prototype.rebuildNodes = function (force) {
        var bucket = Math.round(Math.log2(Math.max(this.cam.s, 1e-6)) * 2);
        if (!force && bucket === this.bucket) {
            return false;
        }
        var hoverAnchor = force ? null : this.anchorOf(this.hoverNode);
        var latchedAnchor = force ? null : this.anchorOf(this.latchedNode);
        var tipAnchor = force ? null : this.anchorOf(this.tipShownFor);
        this.bucket = bucket;
        var pxPerStage = this.cam.s;
        var nodes = [];
        var grid = new Map();
        this.gridCell = Math.max(GAP_PX / pxPerStage, 0.5);
        for (var i = 0; i < this.players.length; i++) {
            var p = this.players[i];
            var sx = p.x * pxPerStage;
            var sy = p.y * pxPerStage;
            var best = this.findNearestNode(nodes, grid, sx, sy);
            if (best) {
                best.members.push(i);
                best.sumX += p.x;
                best.sumY += p.y;
                best.sumPx += sx;
                best.sumPy += sy;
                best.alliance += p.faction === 1 ? 0 : 1;
                best.horde += p.faction === 1 ? 1 : 0;
                best.bots += p.isBot ? 1 : 0;
            } else {
                this.addNode(nodes, grid, p, sx, sy);
            }
        }
        this.finishNodes(nodes, force, hoverAnchor, latchedAnchor, tipAnchor);
        return true;
    };

    LayerState.prototype.finishNodes = function (nodes, force, hoverAnchor, latchedAnchor, tipAnchor) {
        for (var n = 0; n < nodes.length; n++) {
            var nd = nodes[n];
            nd.x = nd.sumX / nd.members.length;
            nd.y = nd.sumY / nd.members.length;
        }
        this.nodes = nodes;
        this.buildHitGrid();
        if (force) {
            return;
        }
        this.hoverNode = hoverAnchor ? this.findNodeByAnchor(hoverAnchor.guid, hoverAnchor.size) : null;
        this.latchedNode = latchedAnchor ? this.findNodeByAnchor(latchedAnchor.guid, latchedAnchor.size) : null;
        this.tipShownFor = tipAnchor ? this.findNodeByAnchor(tipAnchor.guid, tipAnchor.size) : null;
        if (tipAnchor && !this.tipShownFor && !this.latchedNode && !this.hoverNode) {
            this.hideTooltip();
        }
    };

    LayerState.prototype.buildHitGrid = function () {
        this.grid = new Map();
        var cell = Math.max(24 / Math.max(this.cam.s, 1e-6), 1);
        this.gridCell = cell;
        for (var i = 0; i < this.nodes.length; i++) {
            var node = this.nodes[i];
            var gx = Math.floor(node.x / cell);
            var gy = Math.floor(node.y / cell);
            var key = gx + ',' + gy;
            if (!this.grid.has(key)) {
                this.grid.set(key, []);
            }
            this.grid.get(key).push(i);
        }
    };

    LayerState.prototype.hitTest = function (cssX, cssY) {
        var stage = this.cssToStage(cssX, cssY);
        var gx = Math.floor(stage[0] / this.gridCell);
        var gy = Math.floor(stage[1] / this.gridCell);
        var best = null;
        var bestDist = 10;
        for (var dx = -1; dx <= 1; dx++) {
            for (var dy = -1; dy <= 1; dy++) {
                var list = this.grid.get((gx + dx) + ',' + (gy + dy));
                if (!list) {
                    continue;
                }
                for (var q = 0; q < list.length; q++) {
                    var node = this.nodes[list[q]];
                    var sp = this.stageToCss(node.x, node.y);
                    var ddx = sp[0] - cssX;
                    var ddy = sp[1] - cssY;
                    var dist = Math.sqrt(ddx * ddx + ddy * ddy);
                    if (dist < bestDist) {
                        bestDist = dist;
                        best = node;
                    }
                }
            }
        }
        return best;
    };

    LayerState.prototype.uploadMarkersSoon = function () {
        this.markerDirty = true;
    };

    LayerState.prototype.uploadMarkers = function () {
        var gl = this.gl;
        if (!gl || !this.nodes.length) {
            return;
        }
        var data = new Float32Array(this.nodes.length * 9);
        var off = 0;
        for (var i = 0; i < this.nodes.length; i++) {
            var node = this.nodes[i];
            var botOnly = node.bots === node.members.length && node.members.length > 0;
            var half = botOnly ? 2.8 : 4.2;
            var mixed = node.alliance > 0 && node.horde > 0 ? 1 : 0;
            var hl = 0;
            if (node === this.latchedNode) {
                hl = 2;
            } else if (node === this.hoverNode) {
                hl = this.latchTimer ? 3 : 1;
            }
            var color;
            if (mixed) {
                color = COLOR_ALLIANCE;
            } else if (node.horde > 0) {
                color = COLOR_HORDE;
            } else {
                color = COLOR_ALLIANCE;
            }
            data[off++] = node.x;
            data[off++] = node.y;
            data[off++] = color[0];
            data[off++] = color[1];
            data[off++] = color[2];
            data[off++] = half * this.dpr;
            data[off++] = hl;
            data[off++] = mixed;
            data[off++] = botOnly ? 1 : 0;
        }
        gl.bindBuffer(gl.ARRAY_BUFFER, this.markerBuf);
        gl.bufferData(gl.ARRAY_BUFFER, data, gl.DYNAMIC_DRAW);
        this.markerDirty = false;
    };

    LayerState.prototype.drawMarkers = function () {
        if (!this.nodes.length) {
            return;
        }
        if (this.markerDirty) {
            this.uploadMarkers();
        }
        var gl = this.gl;
        gl.useProgram(this.markerProg);
        gl.uniform2f(gl.getUniformLocation(this.markerProg, 'uCenter'), this.cam.cx, this.cam.cy);
        gl.uniform2f(gl.getUniformLocation(this.markerProg, 'uScale'), 2 * this.cam.s / this.cssW, 2 * this.cam.s / this.cssH);
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uInvScale'), 1 / (this.cam.s * this.dpr));
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uPad'), 10 * this.dpr);
        var progress = 0;
        if (this.latchTimer && this.hoverNode) {
            progress = clamp((performance.now() - this.latchStart) / HOVER_LATCH_MS, 0, 1);
        }
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uLatchProgress'), progress);
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uDpr'), this.dpr);
        gl.bindVertexArray(this.markerVao);
        gl.enable(gl.BLEND);
        gl.blendFunc(gl.SRC_ALPHA, gl.ONE_MINUS_SRC_ALPHA);
        gl.drawArraysInstanced(gl.TRIANGLE_STRIP, 0, 4, this.nodes.length);
        gl.disable(gl.BLEND);
        gl.bindVertexArray(null);
    };

    LayerState.prototype.ensureTooltip = function () {
        if (!this.tipEl) {
            var tip = document.createElement('div');
            tip.className = 'cms-map__tip cms-map__tip--canvas';
            tip.setAttribute('role', 'tooltip');
            var self = this;
            tip.addEventListener('pointerenter', function () {
                self.cancelClose();
                self.cancelLatch();
            });
            tip.addEventListener('pointerleave', function () {
                self.scheduleClosePreview();
            });
            tip.addEventListener('wheel', function (event) {
                self.onTipWheel(event);
            }, { passive: false });
            this.stageEl.appendChild(tip);
            this.tipEl = tip;
        }
        return this.tipEl;
    };

    LayerState.prototype.playerLinkable = function (p) {
        var linked = this.stageEl.getAttribute('data-link-characters') === '1';
        if (!linked) {
            return false;
        }
        var linkBots = this.stageEl.getAttribute('data-link-bots') === '1';
        return linkBots || !p.isBot;
    };

    LayerState.prototype.buildTipRows = function (node) {
        var tip = this.ensureTooltip();
        while (tip.firstChild) {
            tip.removeChild(tip.firstChild);
        }
        var linked = this.stageEl.getAttribute('data-link-characters') === '1';
        for (var i = 0; i < node.members.length; i++) {
            var p = this.players[node.members[i]];
            var linkable = this.playerLinkable(p);
            var row = document.createElement(linkable ? 'a' : 'span');
            row.className = 'cms-map__tip-player';
            if (linkable) {
                row.setAttribute('href', '/armory/character/' + p.guid);
            }
            if (linked) {
                var strong = document.createElement('strong');
                strong.className = 'cms-map__tip-name';
                strong.textContent = p.name;
                row.appendChild(strong);
            }
            var meta = document.createElement('span');
            meta.className = 'cms-map__tip-meta';
            if (linked) {
                meta.textContent = 'Lvl ' + p.level + ' · ' + p.race + ' ' + p.cls + ' · ' + p.zone + (linked && p.isBot ? ' · bot' : '');
            } else {
                meta.textContent = p.race + ' ' + p.cls;
            }
            row.appendChild(meta);
            tip.appendChild(row);
        }
        tip.scrollTop = 0;
    };

    LayerState.prototype.showTooltip = function (node) {
        var tip = this.ensureTooltip();
        if (this.tipShownFor !== node) {
            this.buildTipRows(node);
            this.tipShownFor = node;
        }
        tip.classList.add('is-visible');
        tip.classList.toggle('is-dimmed', Boolean(this.latchedNode && node !== this.latchedNode && this.hoverNode));
        this.positionTooltip(node);
    };

    LayerState.prototype.hideTooltip = function () {
        if (this.tipEl) {
            this.tipEl.classList.remove('is-visible');
        }
        this.tipShownFor = null;
    };

    LayerState.prototype.positionTooltip = function (node) {
        if (!this.tipEl || !node) {
            return;
        }
        var sp = this.stageToCss(node.x, node.y);
        var tip = this.tipEl;
        tip.style.transform = '';
        tip.classList.remove('is-below');
        tip.style.left = sp[0] + 'px';
        tip.style.top = sp[1] + 'px';
        var tipRect = tip.getBoundingClientRect();
        if (tipRect.height === 0 || this.cssW <= 0) {
            return;
        }
        var below = sp[1] - tipRect.height - 6 < 4;
        if (below) {
            tip.classList.add('is-below');
            tipRect = tip.getBoundingClientRect();
        }
        var desiredLeft = clamp(sp[0] - tipRect.width / 2, 4, Math.max(4, this.cssW - tipRect.width - 4));
        var desiredTop = below ? sp[1] + 6 : sp[1] - tipRect.height - 6;
        desiredTop = clamp(desiredTop, 4, Math.max(4, this.cssH - tipRect.height - 4));
        tip.style.transform = 'none';
        tip.style.left = desiredLeft + 'px';
        tip.style.top = desiredTop + 'px';
    };

    LayerState.prototype.cancelLatch = function () {
        if (this.latchTimer) {
            window.clearTimeout(this.latchTimer);
            this.latchTimer = 0;
        }
        if (this.hoverNode) {
            this.markerDirty = true;
        }
    };

    LayerState.prototype.cancelClose = function () {
        if (this.closeTimer) {
            window.clearTimeout(this.closeTimer);
            this.closeTimer = 0;
        }
    };

    LayerState.prototype.scheduleClosePreview = function () {
        this.cancelLatch();
        this.cancelClose();
        var self = this;
        this.closeTimer = window.setTimeout(function () {
            self.closeTimer = 0;
            self.hoverNode = null;
            if (self.latchedNode) {
                self.showTooltip(self.latchedNode);
            } else {
                self.hideTooltip();
            }
            self.markerDirty = true;
            self.requestRender();
        }, HOVER_CLOSE_MS);
    };

    LayerState.prototype.onTipWheel = function (event) {
        var tip = this.tipEl;
        if (!tip || tip.scrollHeight <= tip.clientHeight) {
            this.zoomFromWheel(event);
            return;
        }
        var delta = event.deltaY;
        if (event.deltaMode === 1) {
            delta *= 16;
        } else if (event.deltaMode === 2) {
            delta *= tip.clientHeight;
        }
        event.preventDefault();
        event.stopPropagation();
        var target = clamp(tip.scrollTop + delta * 0.35, 0, tip.scrollHeight - tip.clientHeight);
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            tip.scrollTop = target;
            return;
        }
        if (this.tipScrollFrame) {
            this.tipScrollTarget = target;
            return;
        }
        this.tipScrollTarget = target;
        var self = this;
        var step = function () {
            var el = self.tipEl;
            if (!el) {
                self.tipScrollFrame = 0;
                return;
            }
            var distance = self.tipScrollTarget - el.scrollTop;
            if (Math.abs(distance) < 0.5) {
                el.scrollTop = self.tipScrollTarget;
                self.tipScrollFrame = 0;
                return;
            }
            el.scrollTop += distance * 0.26;
            self.tipScrollFrame = window.requestAnimationFrame(step);
        };
        this.tipScrollFrame = window.requestAnimationFrame(step);
    };

    LayerState.prototype.setHover = function (node, cssX, cssY) {
        if (node === this.hoverNode) {
            return;
        }
        if (this.closeTimer) {
            window.clearTimeout(this.closeTimer);
            this.closeTimer = 0;
        }
        this.cancelLatch();
        this.hoverNode = node;
        this.markerDirty = true;
        if (!node) {
            if (!this.latchedNode) {
                this.hideTooltip();
            } else {
                this.showTooltip(this.latchedNode);
            }
            this.requestRender();
            return;
        }
        if (node.members.length === 1) {
            this.showTooltip(node);
            this.requestRender();
            return;
        }
        this.showTooltip(node);
        if (this.latchedNode === node) {
            this.requestRender();
            return;
        }
        var self = this;
        this.latchStart = performance.now();
        this.latchTimer = window.setTimeout(function () {
            self.latchTimer = 0;
            if (self.hoverNode === node && !self.latchedNode) {
                self.latchedNode = node;
            } else if (self.hoverNode === node) {
                self.latchedNode = node;
            }
            self.markerDirty = true;
            self.requestRender();
        }, HOVER_LATCH_MS);
        this.requestRender();
    };

    LayerState.prototype.closeLatched = function () {
        this.latchedNode = null;
        this.hideTooltip();
        this.markerDirty = true;
        this.requestRender();
    };

    LayerState.prototype.zoomByAt = function (factor, cssX, cssY, animate) {
        var base = this.target || this.cam;
        var home = this.homeScale();
        var newS = clamp(base.s * factor, home, home * MAX_SCALE);
        if (newS === base.s) {
            return;
        }
        var stagePt = this.cssToStageWith(base, cssX, cssY);
        var next = { cx: base.cx, cy: base.cy, s: newS };
        next.cx = stagePt[0] - (cssX - this.cssW / 2) / newS;
        next.cy = stagePt[1] - (cssY - this.cssH / 2) / newS;
        this.clampCamera(next);
        if (animate) {
            this.target = next;
        } else {
            this.cam = next;
            this.target = null;
        }
        this.requestRender();
    };

    LayerState.prototype.cssToStageWith = function (cam, px, py) {
        return [
            (px - this.cssW / 2) / cam.s + cam.cx,
            (py - this.cssH / 2) / cam.s + cam.cy
        ];
    };

    LayerState.prototype.goHome = function () {
        this.target = this.homeCamera();
        this.requestRender();
    };

    LayerState.prototype.updateButtons = function () {
        if (!this.controlsEl) {
            return;
        }
        if (!this.zoomButtons) {
            this.zoomButtons = Array.prototype.slice.call(this.controlsEl.querySelectorAll('.cms-map__zoom-btn'));
        }
        var cam = this.target || this.cam;
        var home = this.homeScale();
        var atHome = cam.s <= home * 1.0001;
        var atMax = cam.s >= home * MAX_SCALE * 0.9999;
        if (atHome === this.lastAtHome && atMax === this.lastAtMax) {
            return;
        }
        this.lastAtHome = atHome;
        this.lastAtMax = atMax;
        this.zoomButtons.forEach(function (btn) {
            var action = btn.getAttribute('data-map-zoom');
            if (action === 'in') {
                btn.disabled = atMax;
            } else if (action === 'out' || action === 'reset') {
                btn.disabled = atHome;
            }
        });
        this.stageEl.classList.toggle('is-zoomed', !atHome);
    };

    LayerState.prototype.advanceAnimation = function (dt) {
        if (!this.target) {
            return false;
        }
        var alpha = 1 - Math.exp(-dt / 90);
        this.cam.cx += (this.target.cx - this.cam.cx) * alpha;
        this.cam.cy += (this.target.cy - this.cam.cy) * alpha;
        this.cam.s += (this.target.s - this.cam.s) * alpha;
        this.clampCamera(this.cam);
        var settled = Math.abs(this.target.s - this.cam.s) < 0.0005
            && Math.abs(this.target.cx - this.cam.cx) < 0.05
            && Math.abs(this.target.cy - this.cam.cy) < 0.05;
        if (!settled) {
            return true;
        }
        this.cam = { cx: this.target.cx, cy: this.target.cy, s: this.target.s };
        this.target = null;
        return false;
    };

    LayerState.prototype.maybeRebuildBucket = function (now, animating) {
        if (!this.players.length) {
            return false;
        }
        var bucket = Math.round(Math.log2(Math.max(this.cam.s, 1e-6)) * 2);
        if (bucket === this.bucket || (animating && now - this.lastBucketAt < 100)) {
            return false;
        }
        this.lastBucketAt = now;
        var changed = this.rebuildNodes(false);
        if (!changed) {
            return false;
        }
        this.markerDirty = true;
        if (this.latchedNode && this.nodes.indexOf(this.latchedNode) === -1) {
            this.latchedNode = null;
            this.hideTooltip();
        }
        return true;
    };

    LayerState.prototype.processUploads = function () {
        var gl = this.gl;
        var uploads = 0;
        while (this.uploadQueue.length && uploads < UPLOADS_PER_FRAME) {
            var entry = this.uploadQueue.shift();
            if (entry.single) {
                this.uploadSingle(entry.source);
            } else {
                this.uploadTexture(entry);
            }
            uploads++;
        }
        gl.viewport(0, 0, this.canvas.width, this.canvas.height);
        gl.clearColor(0, 0, 0, 1);
        gl.clear(gl.COLOR_BUFFER_BIT);
        this.drawTiles();
        this.drawMarkers();
    };

    LayerState.prototype.uploadSingle = function (source) {
        var gl = this.gl;
        var tex = gl.createTexture();
        gl.bindTexture(gl.TEXTURE_2D, tex);
        gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, source);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
        if (source.close) {
            source.close();
        }
        this.singleTex = tex;
    };

    LayerState.prototype.repositionOpenTooltip = function () {
        if (!this.tipEl || !this.tipEl.classList.contains('is-visible')) {
            return;
        }
        var shown = this.latchedNode && this.tipShownFor === this.latchedNode ? this.latchedNode : this.hoverNode;
        if (shown) {
            this.positionTooltip(shown);
        }
    };

    LayerState.prototype.frame = function (now) {
        this.raf = 0;
        if (this.destroyed) {
            return;
        }
        var dt = this.lastFrame ? now - this.lastFrame : 16;
        this.lastFrame = now;
        var animating = this.advanceAnimation(dt);
        var bucketChanged = this.maybeRebuildBucket(now, animating);
        if (this.cssW <= 0 && !this.resize()) {
            return;
        }
        this.clampCamera(this.cam);
        if (this.target) {
            this.clampCamera(this.target);
        }
        if (this.gl) {
            this.processUploads();
        }
        this.repositionOpenTooltip();
        this.updateButtons();
        var latching = Boolean(this.latchTimer);
        if (animating || latching || this.uploadQueue.length || bucketChanged) {
            this.requestRender();
        }
    };

    LayerState.prototype.requestRender = function () {
        if (this.raf || this.destroyed) {
            return;
        }
        var self = this;
        this.raf = window.requestAnimationFrame(function (now) {
            self.frame(now);
        });
    };

    LayerState.prototype.canvasPos = function (event) {
        var rect = this.canvas.getBoundingClientRect();
        return [event.clientX - rect.left, event.clientY - rect.top];
    };

    LayerState.prototype.selectBoxEl = function () {
        if (!this.boxEl) {
            this.boxEl = document.createElement('div');
            this.boxEl.className = 'cms-map__select';
            this.boxEl.setAttribute('aria-hidden', 'true');
            this.stageEl.appendChild(this.boxEl);
        }
        return this.boxEl;
    };

    LayerState.prototype.showSelectBox = function (x0, y0, x1, y1) {
        var el = this.selectBoxEl();
        el.style.left = Math.min(x0, x1) + 'px';
        el.style.top = Math.min(y0, y1) + 'px';
        el.style.width = Math.abs(x1 - x0) + 'px';
        el.style.height = Math.abs(y1 - y0) + 'px';
        el.classList.add('is-visible');
    };

    LayerState.prototype.hideSelectBox = function () {
        if (this.boxEl) {
            this.boxEl.classList.remove('is-visible');
        }
    };

    LayerState.prototype.zoomToSelection = function (x0, y0, x1, y1) {
        var left = Math.min(x0, x1);
        var top = Math.min(y0, y1);
        var right = Math.max(x0, x1);
        var bottom = Math.max(y0, y1);
        if (right - left < 6 || bottom - top < 6) {
            return false;
        }
        var p0 = this.cssToStage(left, top);
        var p1 = this.cssToStage(right, bottom);
        var width = Math.max(p1[0] - p0[0], 1e-6);
        var height = Math.max(p1[1] - p0[1], 1e-6);
        var home = this.homeScale();
        var next = {
            cx: (p0[0] + p1[0]) / 2,
            cy: (p0[1] + p1[1]) / 2,
            s: clamp(Math.min(this.cssW / width, this.cssH / height), home, home * MAX_SCALE)
        };
        this.clampCamera(next);
        this.target = next;
        this.requestRender();
        return true;
    };

    LayerState.prototype.zoomFromWheel = function (event) {
        event.preventDefault();
        var delta = event.deltaY;
        if (event.deltaMode === 1) {
            delta *= 16;
        } else if (event.deltaMode === 2) {
            delta *= this.cssH;
        }
        var factor = Math.exp(-delta * 0.0015);
        var pos = this.canvasPos(event);
        this.zoomByAt(factor, pos[0], pos[1], true);
    };

    LayerState.prototype.bindInput = function () {
        var self = this;
        var canvas = this.canvas;

        canvas.addEventListener('pointerdown', function (event) {
            if (event.button === 1) {
                event.preventDefault();
                self.target = null;
                self.cancelLatch();
                self.hideTooltip();
                self.goHome();
                return;
            }
            canvas.setPointerCapture(event.pointerId);
            self.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
            self.target = null;
            if (self.pointers.size === 2) {
                if (self.drag && self.drag.mode === 'box') {
                    self.drag = null;
                    self.hideSelectBox();
                }
                var pts = Array.from(self.pointers.values());
                var rect = canvas.getBoundingClientRect();
                var midCss = [(pts[0].x + pts[1].x) / 2 - rect.left, (pts[0].y + pts[1].y) / 2 - rect.top];
                self.pinch = {
                    dist: Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y),
                    midStage: self.cssToStage(midCss[0], midCss[1]),
                    midCss: midCss,
                    startCam: { cx: self.cam.cx, cy: self.cam.cy, s: self.cam.s }
                };
                self.drag = null;
                self.cancelLatch();
                return;
            }
            if (event.button === 2) {
                event.preventDefault();
                var start = self.canvasPos(event);
                self.cancelLatch();
                self.hideTooltip();
                self.drag = {
                    mode: 'box',
                    startX: start[0],
                    startY: start[1],
                    lastX: start[0],
                    lastY: start[1],
                    moved: 0
                };
                self.showSelectBox(start[0], start[1], start[0], start[1]);
                canvas.style.cursor = 'crosshair';
                return;
            }
            self.drag = {
                startX: event.clientX,
                startY: event.clientY,
                lastX: event.clientX,
                lastY: event.clientY,
                moved: 0,
                startCam: { cx: self.cam.cx, cy: self.cam.cy, s: self.cam.s },
                node: self.hitTest(self.canvasPos(event)[0], self.canvasPos(event)[1])
            };
            canvas.style.cursor = 'grabbing';
        });

        canvas.addEventListener('contextmenu', function (event) {
            event.preventDefault();
        });

        canvas.addEventListener('mousedown', function (event) {
            if (event.button === 1 || event.button === 2) {
                event.preventDefault();
            }
        });

        canvas.addEventListener('auxclick', function (event) {
            if (event.button === 1) {
                event.preventDefault();
            }
        });

        canvas.addEventListener('pointermove', function (event) {
            var pos = self.canvasPos(event);
            if (self.pointers.has(event.pointerId)) {
                self.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
            }
            if (self.pinch && self.pointers.size >= 2) {
                var pts = Array.from(self.pointers.values());
                var rect = canvas.getBoundingClientRect();
                var dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y);
                var midCss = [(pts[0].x + pts[1].x) / 2 - rect.left, (pts[0].y + pts[1].y) / 2 - rect.top];
                if (self.pinch.dist > 0 && dist > 0) {
                    var home = self.homeScale();
                    var newS = clamp(self.pinch.startCam.s * dist / self.pinch.dist, home, home * MAX_SCALE);
                    self.cam.s = newS;
                    self.cam.cx = self.pinch.midStage[0] - (midCss[0] - self.cssW / 2) / newS;
                    self.cam.cy = self.pinch.midStage[1] - (midCss[1] - self.cssH / 2) / newS;
                    self.clampCamera(self.cam);
                    self.requestRender();
                }
                return;
            }
            if (self.drag && self.drag.mode === 'box' && self.pointers.size === 1) {
                var boxDx = pos[0] - self.drag.lastX;
                var boxDy = pos[1] - self.drag.lastY;
                self.drag.moved += Math.abs(boxDx) + Math.abs(boxDy);
                self.drag.lastX = pos[0];
                self.drag.lastY = pos[1];
                self.showSelectBox(self.drag.startX, self.drag.startY, pos[0], pos[1]);
                return;
            }
            if (self.drag && self.pointers.size === 1) {
                var dx = event.clientX - self.drag.lastX;
                var dy = event.clientY - self.drag.lastY;
                self.drag.moved += Math.abs(dx) + Math.abs(dy);
                self.drag.lastX = event.clientX;
                self.drag.lastY = event.clientY;
                if (self.drag.moved > 3) {
                    self.cam.cx -= dx / self.cam.s;
                    self.cam.cy -= dy / self.cam.s;
                    self.clampCamera(self.cam);
                    self.setHover(null, pos[0], pos[1]);
                    self.requestRender();
                }
                return;
            }
            if (!self.pointers.size) {
                var node = self.hitTest(pos[0], pos[1]);
                canvas.style.cursor = node ? 'pointer' : 'grab';
                self.setHover(node, pos[0], pos[1]);
            }
        });

        function endPointer(event) {
            var wasPinch = Boolean(self.pinch);
            self.pointers.delete(event.pointerId);
            if (self.pointers.size < 2) {
                self.pinch = null;
            }
            if (self.pointers.size === 0) {
                canvas.style.cursor = '';
                var drag = self.drag;
                self.drag = null;
                if (!drag || wasPinch) {
                    self.hideSelectBox();
                    return;
                }
                if (drag.mode === 'box') {
                    self.hideSelectBox();
                    self.cancelLatch();
                    if (event.type !== 'pointercancel') {
                        var end = self.canvasPos(event);
                        self.zoomToSelection(drag.startX, drag.startY, end[0], end[1]);
                    }
                    return;
                }
                if (drag.moved <= 3 && drag.node) {
                    var node = drag.node;
                    if (node.members.length === 1) {
                        var p = self.players[node.members[0]];
                        if (self.playerLinkable(p)) {
                            window.location.href = '/armory/character/' + p.guid;
                            return;
                        }
                    } else if (self.latchedNode === node) {
                        self.closeLatched();
                    } else {
                        self.cancelLatch();
                        self.cancelClose();
                        self.latchedNode = node;
                        self.markerDirty = true;
                        self.showTooltip(node);
                        self.requestRender();
                    }
                } else if (drag.moved <= 3 && !drag.node) {
                    self.closeLatched();
                }
            }
        }
        canvas.addEventListener('pointerup', endPointer);
        canvas.addEventListener('pointercancel', endPointer);

        canvas.addEventListener('pointerleave', function () {
            if (!self.pointers.size) {
                self.scheduleClosePreview();
            }
        });

        canvas.addEventListener('wheel', function (event) {
            self.zoomFromWheel(event);
        }, { passive: false });

        canvas.addEventListener('keydown', function (event) {
            var stepStage = 80 / self.cam.s;
            var handled = true;
            if (event.key === 'ArrowLeft') {
                self.target = null;
                self.cam.cx -= stepStage;
            } else if (event.key === 'ArrowRight') {
                self.target = null;
                self.cam.cx += stepStage;
            } else if (event.key === 'ArrowUp') {
                self.target = null;
                self.cam.cy -= stepStage;
            } else if (event.key === 'ArrowDown') {
                self.target = null;
                self.cam.cy += stepStage;
            } else if (event.key === '+' || event.key === '=') {
                self.zoomByAt(STEP, self.cssW / 2, self.cssH / 2, true);
            } else if (event.key === '-' || event.key === '_') {
                self.zoomByAt(1 / STEP, self.cssW / 2, self.cssH / 2, true);
            } else if (event.key === '0' || event.key === 'Home') {
                self.goHome();
            } else if (event.key === 'Escape') {
                self.closeLatched();
            } else {
                handled = false;
            }
            if (handled) {
                event.preventDefault();
                self.clampCamera(self.cam);
                self.requestRender();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && self.latchedNode) {
                self.closeLatched();
            }
            if (event.key === 'Escape' && self.tipShownFor && self.tipShownFor !== self.latchedNode) {
                self.hideTooltip();
            }
            if (event.key === 'Escape' && self.drag && self.drag.mode === 'box') {
                self.drag = null;
                self.hideSelectBox();
            }
        });

        document.addEventListener('pointerdown', function (event) {
            if (!self.stageEl.contains(event.target) && self.latchedNode) {
                self.closeLatched();
            }
        }, true);

        if (this.controlsEl) {
            this.controlsEl.addEventListener('click', function (event) {
                var btn = event.target.closest('[data-map-zoom]');
                if (!btn || btn.disabled) {
                    return;
                }
                var action = btn.getAttribute('data-map-zoom');
                if (action === 'in') {
                    self.zoomByAt(STEP, self.cssW / 2, self.cssH / 2, true);
                } else if (action === 'out') {
                    self.zoomByAt(1 / STEP, self.cssW / 2, self.cssH / 2, true);
                } else if (action === 'reset') {
                    self.goHome();
                }
            });
        }

        var details = this.stageEl.querySelector('.cms-map__players');
        if (details) {
            details.addEventListener('toggle', function () {
                if (details.open) {
                    self.buildPlayersList();
                }
            });
            document.addEventListener('pointerdown', function (event) {
                if (details.open && !details.contains(event.target)) {
                    details.open = false;
                }
            });
        }
    };

    LayerState.prototype.buildPlayersList = function () {
        var list = this.stageEl.querySelector('[data-players-list]');
        if (!list || (!this.listDirty && this.listBuilt)) {
            return;
        }
        while (list.firstChild) {
            list.removeChild(list.firstChild);
        }
        var linked = this.stageEl.getAttribute('data-link-characters') === '1';
        var frag = document.createDocumentFragment();
        for (var i = 0; i < this.players.length; i++) {
            var p = this.players[i];
            var item = document.createElement('li');
            var linkable = this.playerLinkable(p);
            var textEl = document.createElement(linkable ? 'a' : 'span');
            textEl.className = 'ui-button cms-map__player-button';
            if (linkable) {
                textEl.setAttribute('href', '/armory/character/' + p.guid);
            }
            textEl.setAttribute('data-no-prefetch', '');
            if (linked) {
                textEl.textContent = p.name + ' · Lvl ' + p.level + ' ' + p.race + ' ' + p.cls + ', ' + p.zone + (linked && p.isBot ? ' (bot)' : '');
            } else {
                textEl.textContent = p.race + ' ' + p.cls;
            }
            item.appendChild(textEl);
            frag.appendChild(item);
        }
        list.appendChild(frag);
        this.listBuilt = true;
        this.listDirty = false;
    };

    function decodePlayers(layerPayload, dicts) {
        var rows = layerPayload.players || [];
        var players = new Array(rows.length);
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            players[i] = {
                guid: r[0],
                x: r[1],
                y: r[2],
                faction: r[3],
                isBot: Boolean(r[4]),
                level: r[5],
                name: r[6],
                race: dicts.races[r[7]] || '',
                cls: dicts.classes[r[8]] || '',
                zone: dicts.zones[r[9]] || ''
            };
        }
        return players;
    }

    function initRoot(root) {
        var states = [];
        var byIndex = {};
        root.querySelectorAll('.cms-map__stage').forEach(function (stageEl) {
            var state = new LayerState(stageEl);
            if (!state.initGL()) {
                return;
            }
            state.resize();
            state.cam = state.homeCamera();
            state.bindInput();
            states.push(state);
            byIndex[state.index] = state;
        });
        if (!states.length) {
            return { states: states, byIndex: byIndex };
        }

        var resizeObserver = null;
        if (typeof ResizeObserver === 'function') {
            resizeObserver = new ResizeObserver(function () {
                states.forEach(function (state) {
                    if (state.resize()) {
                        state.bucket = null;
                        state.requestRender();
                    }
                });
            });
            states.forEach(function (state) {
                resizeObserver.observe(state.stageEl);
            });
        }

        var firstStage = root.querySelector('.cms-map__stage');
        var dataUrl = firstStage ? firstStage.getAttribute('data-data-url') : '/map/data.json';
        var wrapper = root.closest('[data-refresh-ms]') || document.querySelector('[data-refresh-ms]');
        var interval = 0;
        if (wrapper) {
            interval = parseInt(wrapper.getAttribute('data-refresh-ms'), 10) || 0;
        }

        var applyData = function (data) {
            var dicts = data.dicts || { races: [], classes: [], zones: [] };
            (data.layers || []).forEach(function (layerPayload) {
                var state = byIndex[String(layerPayload.index)];
                if (!state) {
                    return;
                }
                state.setData(decodePlayers(layerPayload, dicts));
                var countEl = root.querySelector('[data-tab-count="' + layerPayload.index + '"]');
                if (countEl) {
                    countEl.textContent = String(layerPayload.players ? layerPayload.players.length : layerPayload.count || 0);
                }
                state.canvas.setAttribute('aria-label', (layerPayload.name || '') + ' map with ' + (layerPayload.players ? layerPayload.players.length : 0) + ' players');
            });
            var instancesList = document.querySelector('.cms-map__instance-list');
            if (instancesList && data.instances) {
                while (instancesList.firstChild) {
                    instancesList.removeChild(instancesList.firstChild);
                }
                data.instances.forEach(function (inst) {
                    var li = document.createElement('li');
                    li.className = 'cms-map__instance' + (inst.is_bot ? ' cms-map__instance--bot' : '');
                    var name = document.createElement('span');
                    name.className = 'cms-map__instance-name';
                    name.textContent = inst.name;
                    var zone = document.createElement('span');
                    zone.className = 'cms-map__instance-zone';
                    zone.textContent = inst.zone;
                    li.appendChild(name);
                    li.appendChild(zone);
                    instancesList.appendChild(li);
                });
            }
        };

        var fetchData = function () {
            return window.fetch(dataUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (data) {
                if (data) {
                    applyData(data);
                }
            }).catch(function () {});
        };

        fetchData();
        if (interval > 0) {
            var schedule = function () {
                window.setTimeout(function () {
                    if (document.visibilityState !== 'visible') {
                        schedule();
                        return;
                    }
                    fetchData().then(schedule, schedule);
                }, interval);
            };
            schedule();
        }

        var radioChange = function (event) {
            if (!event.target || !event.target.classList || !event.target.classList.contains('cms-map__radio')) {
                return;
            }
            window.requestAnimationFrame(function () {
                states.forEach(function (state) {
                    state.resize();
                    if (state.cssW > 0) {
                        state.requestRender();
                    }
                });
            });
        };
        document.addEventListener('change', radioChange);

        states.forEach(function (state) {
            if (state.cssW > 0) {
                state.requestRender();
            }
        });
        return { states: states, byIndex: byIndex };
    }

    function init() {
        document.querySelectorAll('.cms-map__stage-area').forEach(function (area) {
            initRoot(area);
        });
        if (!document.querySelector('.cms-map__stage-area')) {
            document.querySelectorAll('.cms-map__stage').forEach(function (stageEl) {
                var holder = document.createElement('div');
                holder.className = 'cms-map__stage-area';
                stageEl.parentNode.insertBefore(holder, stageEl);
                holder.appendChild(stageEl);
                initRoot(holder);
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
