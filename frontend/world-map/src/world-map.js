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

    function clearNode(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function prefersReducedMotion() {
        return Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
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

    function fetchBitmap(url) {
        return window.fetch(url, { credentials: 'same-origin' })
            .then(function (response) { return response.ok ? response.blob() : null; })
            .then(function (blob) { return blob ? createImageBitmap(blob) : null; })
            .catch(function () { return null; });
    }

    function loadImageSource(url, done) {
        if (typeof createImageBitmap === 'function' && window.fetch) {
            fetchBitmap(url).then(done);
            return;
        }
        var img = new Image();
        img.onload = function () { done(img); };
        img.onerror = function () { done(null); };
        img.src = url;
    }

    function bindBitmapTexture(gl, source) {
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
        return tex;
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

    LayerState.prototype.clampAxis = function (value, viewport, marginStart, marginEnd, stageSize, scale) {
        var min = (viewport / 2 - marginStart) / scale;
        var max = stageSize - (viewport / 2 - marginEnd) / scale;
        return min > max ? (min + max) / 2 : clamp(value, min, max);
    };

    LayerState.prototype.clampCamera = function (cam) {
        if (this.cssW <= 0 || this.cssH <= 0) {
            return cam;
        }
        var m = this.config.margins;
        var home = this.homeScale();
        cam.s = clamp(cam.s, home, home * MAX_SCALE);
        cam.cx = this.clampAxis(cam.cx, this.cssW, m.left, m.right, STAGE_W, cam.s);
        cam.cy = this.clampAxis(cam.cy, this.cssH, m.top, m.bottom, STAGE_H, cam.s);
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

    LayerState.prototype.createTileBuffers = function (gl) {
        this.tileBuf = gl.createBuffer();
        this.tileVao = gl.createVertexArray();
        gl.bindVertexArray(this.tileVao);
        gl.bindBuffer(gl.ARRAY_BUFFER, this.tileBuf);
        gl.enableVertexAttribArray(0);
        gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 16, 0);
        gl.enableVertexAttribArray(1);
        gl.vertexAttribPointer(1, 2, gl.FLOAT, false, 16, 8);
        gl.bindVertexArray(null);
    };

    LayerState.prototype.createMarkerBuffers = function (gl) {
        this.markerBuf = gl.createBuffer();
        this.markerVao = gl.createVertexArray();
        gl.bindVertexArray(this.markerVao);
        var quadBuf = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, quadBuf);
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 1, -1, -1, 1, 1, 1]), gl.STATIC_DRAW);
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
    };

    LayerState.prototype.hasCanvasSupport = function () {
        return Boolean(this.canvas) && typeof WebGL2RenderingContext !== 'undefined';
    };

    LayerState.prototype.initPrograms = function (gl) {
        var tileProg = makeProgram(gl, TILE_VS, TILE_FS);
        var markerProg = makeProgram(gl, MARKER_VS, MARKER_FS);
        if (!tileProg || !markerProg) {
            return false;
        }
        this.tileProg = tileProg;
        this.markerProg = markerProg;
        return true;
    };

    LayerState.prototype.enableControls = function () {
        this.stageEl.classList.add('is-webgl');
        if (this.controlsEl) {
            this.controlsEl.hidden = false;
        }
        this.canvas.addEventListener('webglcontextlost', this.onContextLost.bind(this));
    };

    LayerState.prototype.setupContext = function () {
        if (!this.hasCanvasSupport()) {
            return false;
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
        if (!this.initPrograms(gl)) {
            return false;
        }
        this.gl = gl;
        return true;
    };

    function devicePixelRatio() {
        var ratio = window.devicePixelRatio || 1;
        return clamp(ratio, 1, 2);
    }

    LayerState.prototype.initGL = function () {
        if (this.gl) {
            return true;
        }
        if (!this.setupContext()) {
            return false;
        }
        this.dpr = devicePixelRatio();
        this.createTileBuffers(this.gl);
        this.createMarkerBuffers(this.gl);
        this.enableControls();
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

    LayerState.prototype.setCanvasSize = function (w, h) {
        var cw = Math.round(w * this.dpr);
        var ch = Math.round(h * this.dpr);
        if (this.canvas.width !== cw || this.canvas.height !== ch) {
            this.canvas.width = cw;
            this.canvas.height = ch;
        }
    };

    LayerState.prototype.restoreCameraAfterResize = function (wasHome) {
        if (wasHome) {
            this.cam = this.homeCamera();
            return;
        }
        this.clampCamera(this.cam);
        if (this.target) {
            this.clampCamera(this.target);
        }
    };

    LayerState.prototype.isHomeCamera = function () {
        return !this.target && Math.abs(this.cam.s - this.home) <= this.home * 0.001;
    };

    function hasPositiveSize(w, h) {
        return w > 0 && h > 0;
    }

    LayerState.prototype.sizeChanged = function (w, h) {
        return w !== this.cssW || h !== this.cssH;
    };

    LayerState.prototype.resize = function () {
        var rect = this.stageEl.getBoundingClientRect();
        var w = Math.round(rect.width);
        var h = Math.round(rect.height);
        if (!hasPositiveSize(w, h)) {
            return false;
        }
        var changed = this.sizeChanged(w, h);
        var wasHome = this.isHomeCamera();
        this.cssW = w;
        this.cssH = h;
        this.home = this.homeScale();
        this.setCanvasSize(w, h);
        if (changed) {
            this.restoreCameraAfterResize(wasHome);
        }
        return changed;
    };

    LayerState.prototype.isTileLoading = function (key) {
        return this.pendingLoads.has(key) || this.inFlight.has(key);
    };

    LayerState.prototype.isTileDone = function (key) {
        return this.textures.has(key) || this.readyKeys.has(key) || this.failedTiles.has(key);
    };

    LayerState.prototype.scheduleTiles = function (level, want) {
        for (var i = 0; i < want.length; i++) {
            var key = level + '/' + want[i].col + '_' + want[i].row;
            if (!this.isTileLoading(key) && !this.isTileDone(key)) {
                this.pendingLoads.set(key, { level: level, col: want[i].col, row: want[i].row, dist: want[i].dist });
            }
        }
        this.pumpLoads();
    };

    LayerState.prototype.startLoad = function (key, job) {
        this.pendingLoads.delete(key);
        this.inFlight.add(key);
        this.activeLoads++;
        this.loadTile(job, key);
    };

    LayerState.prototype.startPendingLoads = function (entries) {
        for (var i = 0; i < entries.length && this.activeLoads < MAX_CONCURRENT_LOADS; i++) {
            this.startLoad(entries[i][0], entries[i][1]);
        }
    };

    LayerState.prototype.pumpLoads = function () {
        if (!this.pendingLoads.size || this.activeLoads >= MAX_CONCURRENT_LOADS) {
            return;
        }
        var entries = Array.from(this.pendingLoads.entries());
        entries.sort(function (a, b) { return a[1].dist - b[1].dist; });
        this.startPendingLoads(entries);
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
        loadImageSource(url, function (bitmap) {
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
        });
    };

    LayerState.prototype.evictOldestTexture = function (gl) {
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
    };

    LayerState.prototype.uploadTexture = function (entry) {
        this.readyKeys.delete(entry.key);
        this.textures.set(entry.key, {
            tex: bindBitmapTexture(this.gl, entry.source),
            used: performance.now()
        });
        while (this.textures.size > TEX_CACHE_MAX) {
            this.evictOldestTexture(this.gl);
        }
    };

    LayerState.prototype.ensureSingleTexture = function () {
        if (this.singleState !== 0) {
            return;
        }
        this.singleState = 1;
        var self = this;
        loadImageSource(this.assetUrl(this.config.image), function (source) {
            if (source) {
                self.uploadQueue.push({ key: 'single', source: source, single: true });
                self.requestRender();
            }
        });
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

    LayerState.prototype.tilePlan = function () {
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
        return {
            level: level,
            maxLevel: maxLevel,
            dims: dims,
            ix0: ix0,
            iy0: iy0,
            ix1: ix1,
            iy1: iy1,
            cols: cols,
            rows: rows,
            c0: clamp(Math.floor(ix0 / TILE), 0, cols - 1),
            c1: clamp(Math.floor(Math.max(ix1 - 1, ix0) / TILE), 0, cols - 1),
            r0: clamp(Math.floor(iy0 / TILE), 0, rows - 1),
            r1: clamp(Math.floor(Math.max(iy1 - 1, iy0) / TILE), 0, rows - 1),
            cx: (vis.x0 + vis.x1) / 2 * toImgX,
            cy: (vis.y0 + vis.y1) / 2 * toImgY
        };
    };

    LayerState.prototype.collectTileWants = function (plan, want, missing) {
        var tcx = want.col * TILE + TILE / 2;
        var tcy = want.row * TILE + TILE / 2;
        want.dist = (tcx - plan.cx) * (tcx - plan.cx) + (tcy - plan.cy) * (tcy - plan.cy);
        this.wants.push(want);
        if (!this.textures.has(plan.level + '/' + want.col + '_' + want.row)) {
            missing.push({ col: want.col, row: want.row });
        }
    };

    LayerState.prototype.collectPlanWants = function (plan) {
        var missing = [];
        this.wants = [];
        for (var r = plan.r0; r <= plan.r1; r++) {
            for (var c = plan.c0; c <= plan.c1; c++) {
                this.collectTileWants(plan, { col: c, row: r, dist: 0 }, missing);
            }
        }
        return missing;
    };

    LayerState.prototype.drawTileRow = function (plan, row, quad) {
        for (var c = plan.c0; c <= plan.c1; c++) {
            this.drawTile(plan.level, c, row, plan.dims, quad);
        }
    };

    LayerState.prototype.drawPyramidTiles = function (quad, verts, draws) {
        var plan = this.tilePlan();
        var missing = this.collectPlanWants(plan);
        this.scheduleTiles(plan.level, this.wants);
        if (missing.length) {
            this.drawAncestorTiles(plan, quad);
        }
        for (var r = plan.r0; r <= plan.r1; r++) {
            this.drawTileRow(plan, r, quad);
        }
    };

    LayerState.prototype.ancestorRange = function (plan, a) {
        var factor = Math.pow(2, plan.level - a);
        var dims = this.levelDims(a, plan.maxLevel);
        var cols = Math.ceil(dims.w / TILE);
        var rows = Math.ceil(dims.h / TILE);
        var ax0 = plan.ix0 / factor;
        var ay0 = plan.iy0 / factor;
        var ax1 = plan.ix1 / factor;
        var ay1 = plan.iy1 / factor;
        return {
            dims: dims,
            col0: clamp(Math.floor(ax0 / TILE), 0, cols - 1),
            col1: clamp(Math.floor(Math.max(ax1 - 1, ax0) / TILE), 0, cols - 1),
            row0: clamp(Math.floor(ay0 / TILE), 0, rows - 1),
            row1: clamp(Math.floor(Math.max(ay1 - 1, ay0) / TILE), 0, rows - 1)
        };
    };

    LayerState.prototype.drawAncestorRow = function (a, range, row, quad, want) {
        for (var ac = range.col0; ac <= range.col1; ac++) {
            want.push({ col: ac, row: row, dist: 1e12 });
            this.drawTile(a, ac, row, range.dims, quad);
        }
    };

    LayerState.prototype.drawAncestorLevel = function (plan, a, quad) {
        var range = this.ancestorRange(plan, a);
        var want = [];
        for (var ar = range.row0; ar <= range.row1; ar++) {
            this.drawAncestorRow(a, range, ar, quad, want);
        }
        if (a === plan.level - 1) {
            this.scheduleTiles(a, want);
        }
    };

    LayerState.prototype.drawAncestorTiles = function (plan, quad) {
        for (var a = plan.level - 1; a >= 0; a--) {
            this.drawAncestorLevel(plan, a, quad);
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

    LayerState.prototype.captureDataAnchors = function () {
        return {
            latched: this.anchorOf(this.latchedNode),
            hover: this.anchorOf(this.hoverNode)
        };
    };

    LayerState.prototype.findAnchorNode = function (anchor) {
        return anchor ? this.findNodeByAnchor(anchor.guid, anchor.size) : null;
    };

    LayerState.prototype.restoreDataAnchors = function (anchors) {
        this.latchedNode = this.findAnchorNode(anchors.latched);
        this.hoverNode = this.findAnchorNode(anchors.hover);
        if (this.latchedNode) {
            this.showTooltip(this.latchedNode);
            return;
        }
        if (this.hoverNode) {
            this.showTooltip(this.hoverNode);
            return;
        }
        this.hideTooltip();
    };

    LayerState.prototype.setData = function (players) {
        var anchors = this.captureDataAnchors();
        this.players = players;
        this.playerCount = players.length;
        this.bucket = null;
        this.listDirty = true;
        this.hoverNode = null;
        this.tipShownFor = null;
        this.rebuildNodes(true);
        this.uploadMarkersSoon();
        this.restoreDataAnchors(anchors);
        this.refreshOpenPlayersList();
        this.requestRender();
    };

    LayerState.prototype.refreshOpenPlayersList = function () {
        var details = this.stageEl.querySelector('.cms-map__players');
        if (details && details.open) {
            this.buildPlayersList();
        }
    };

    LayerState.prototype.nodeHasGuid = function (node, guid) {
        for (var j = 0; j < node.members.length; j++) {
            if (this.players[node.members[j]].guid === guid) {
                return true;
            }
        }
        return false;
    };

    LayerState.prototype.findNodeWithSize = function (guid, size) {
        for (var i = 0; i < this.nodes.length; i++) {
            var node = this.nodes[i];
            if (node.members.length === size && this.nodeHasGuid(node, guid)) {
                return node;
            }
        }
        return null;
    };

    LayerState.prototype.findAnyNode = function (guid) {
        for (var i = 0; i < this.nodes.length; i++) {
            if (this.nodeHasGuid(this.nodes[i], guid)) {
                return this.nodes[i];
            }
        }
        return null;
    };

    LayerState.prototype.findNodeByAnchor = function (guid, size) {
        return this.findNodeWithSize(guid, size) || this.findAnyNode(guid);
    };

    LayerState.prototype.anchorOf = function (node) {
        if (!node || !node.members.length) {
            return null;
        }
        var first = this.players[node.members[0]];
        return first ? { guid: first.guid, size: node.members.length } : null;
    };

    function playerFactionCounts(p) {
        var horde = p.faction === 1;
        return {
            alliance: horde ? 0 : 1,
            horde: horde ? 1 : 0,
            bots: p.isBot ? 1 : 0
        };
    }

    LayerState.prototype.scanCandidateCell = function (list, nodes, sx, sy, best) {
        for (var q = 0; q < list.length; q++) {
            var cand = nodes[list[q]];
            var ddx = cand.sumPx / cand.members.length - sx;
            var ddy = cand.sumPy / cand.members.length - sy;
            var dist = Math.sqrt(ddx * ddx + ddy * ddy);
            if (dist < best.dist) {
                best.dist = dist;
                best.node = cand;
            }
        }
    };

    LayerState.prototype.findNearestNode = function (nodes, grid, sx, sy) {
        var best = { node: null, dist: GAP_PX };
        var gx = Math.floor(sx / GAP_PX);
        var gy = Math.floor(sy / GAP_PX);
        for (var dx = -1; dx <= 1; dx++) {
            for (var dy = -1; dy <= 1; dy++) {
                var list = grid.get((gx + dx) + ',' + (gy + dy));
                if (list) {
                    this.scanCandidateCell(list, nodes, sx, sy, best);
                }
            }
        }
        return best.node;
    };

    LayerState.prototype.indexNode = function (grid, index, sx, sy) {
        var key = Math.floor(sx / GAP_PX) + ',' + Math.floor(sy / GAP_PX);
        if (!grid.has(key)) {
            grid.set(key, []);
        }
        grid.get(key).push(index);
    };

    LayerState.prototype.addNode = function (nodes, grid, p, sx, sy) {
        var counts = playerFactionCounts(p);
        nodes.push({
            x: p.x, y: p.y, sumX: p.x, sumY: p.y, sumPx: sx, sumPy: sy,
            members: [nodes.length],
            alliance: counts.alliance,
            horde: counts.horde,
            bots: counts.bots
        });
        this.indexNode(grid, nodes.length - 1, sx, sy);
    };

    LayerState.prototype.mergeIntoNode = function (node, p, index, sx, sy) {
        var counts = playerFactionCounts(p);
        node.members.push(index);
        node.sumX += p.x;
        node.sumY += p.y;
        node.sumPx += sx;
        node.sumPy += sy;
        node.alliance += counts.alliance;
        node.horde += counts.horde;
        node.bots += counts.bots;
    };

    LayerState.prototype.bucketForScale = function () {
        return Math.round(Math.log2(Math.max(this.cam.s, 1e-6)) * 2);
    };

    LayerState.prototype.addPlayerNode = function (nodes, grid, p, index) {
        var sx = p.x * this.cam.s;
        var sy = p.y * this.cam.s;
        var best = this.findNearestNode(nodes, grid, sx, sy);
        if (best) {
            this.mergeIntoNode(best, p, index, sx, sy);
            return;
        }
        this.addNode(nodes, grid, p, sx, sy);
    };

    LayerState.prototype.buildNodeList = function () {
        var nodes = [];
        var grid = new Map();
        this.gridCell = Math.max(GAP_PX / this.cam.s, 0.5);
        for (var i = 0; i < this.players.length; i++) {
            this.addPlayerNode(nodes, grid, this.players[i], i);
        }
        return nodes;
    };

    LayerState.prototype.nodeAnchors = function () {
        return {
            hover: this.anchorOf(this.hoverNode),
            latched: this.anchorOf(this.latchedNode),
            tip: this.anchorOf(this.tipShownFor)
        };
    };

    LayerState.prototype.shouldHideOrphanedTip = function (tipAnchor) {
        return Boolean(tipAnchor) && !this.tipShownFor && !this.latchedNode && !this.hoverNode;
    };

    LayerState.prototype.restoreNodeAnchors = function (anchors) {
        this.hoverNode = this.findAnchorNode(anchors.hover);
        this.latchedNode = this.findAnchorNode(anchors.latched);
        this.tipShownFor = this.findAnchorNode(anchors.tip);
        if (this.shouldHideOrphanedTip(anchors.tip)) {
            this.hideTooltip();
        }
    };

    LayerState.prototype.rebuildNodes = function (force) {
        var bucket = this.bucketForScale();
        if (!force && bucket === this.bucket) {
            return false;
        }
        var anchors = force ? null : this.nodeAnchors();
        this.bucket = bucket;
        this.finishNodes(this.buildNodeList(), anchors);
        return true;
    };

    LayerState.prototype.finishNodes = function (nodes, anchors) {
        for (var n = 0; n < nodes.length; n++) {
            var nd = nodes[n];
            nd.x = nd.sumX / nd.members.length;
            nd.y = nd.sumY / nd.members.length;
        }
        this.nodes = nodes;
        this.buildHitGrid();
        if (anchors) {
            this.restoreNodeAnchors(anchors);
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

    LayerState.prototype.closestInCell = function (list, cssX, cssY, best) {
        for (var q = 0; q < list.length; q++) {
            var node = this.nodes[list[q]];
            var sp = this.stageToCss(node.x, node.y);
            var dist = Math.sqrt((sp[0] - cssX) * (sp[0] - cssX) + (sp[1] - cssY) * (sp[1] - cssY));
            if (dist < best.dist) {
                best.dist = dist;
                best.node = node;
            }
        }
    };

    LayerState.prototype.hitTest = function (cssX, cssY) {
        var stage = this.cssToStage(cssX, cssY);
        var gx = Math.floor(stage[0] / this.gridCell);
        var gy = Math.floor(stage[1] / this.gridCell);
        var best = { node: null, dist: 10 };
        for (var dx = -1; dx <= 1; dx++) {
            for (var dy = -1; dy <= 1; dy++) {
                var list = this.grid.get((gx + dx) + ',' + (gy + dy));
                if (list) {
                    this.closestInCell(list, cssX, cssY, best);
                }
            }
        }
        return best.node;
    };

    LayerState.prototype.uploadMarkersSoon = function () {
        this.markerDirty = true;
    };

    function markerBotOnly(node) {
        return node.bots === node.members.length && node.members.length > 0;
    }

    function markerHalfSize(node) {
        return markerBotOnly(node) ? 2.8 : 4.2;
    }

    function markerMixed(node) {
        return node.alliance > 0 && node.horde > 0 ? 1 : 0;
    }

    LayerState.prototype.markerColor = function (node) {
        if (markerMixed(node)) {
            return COLOR_ALLIANCE;
        }
        if (node.horde > 0) {
            return COLOR_HORDE;
        }
        return COLOR_ALLIANCE;
    };

    LayerState.prototype.markerHighlight = function (node) {
        if (node === this.latchedNode) {
            return 2;
        }
        if (node === this.hoverNode) {
            return this.latchTimer ? 3 : 1;
        }
        return 0;
    };

    LayerState.prototype.packMarker = function (data, off, node) {
        var color = this.markerColor(node);
        data[off++] = node.x;
        data[off++] = node.y;
        data[off++] = color[0];
        data[off++] = color[1];
        data[off++] = color[2];
        data[off++] = markerHalfSize(node) * this.dpr;
        data[off++] = this.markerHighlight(node);
        data[off++] = markerMixed(node);
        data[off++] = markerBotOnly(node) ? 1 : 0;
        return off;
    };

    LayerState.prototype.uploadMarkers = function () {
        var gl = this.gl;
        if (!gl || !this.nodes.length) {
            return;
        }
        var data = new Float32Array(this.nodes.length * 9);
        var off = 0;
        for (var i = 0; i < this.nodes.length; i++) {
            off = this.packMarker(data, off, this.nodes[i]);
        }
        gl.bindBuffer(gl.ARRAY_BUFFER, this.markerBuf);
        gl.bufferData(gl.ARRAY_BUFFER, data, gl.DYNAMIC_DRAW);
        this.markerDirty = false;
    };

    LayerState.prototype.markerLatchProgress = function () {
        if (this.latchTimer && this.hoverNode) {
            return clamp((performance.now() - this.latchStart) / HOVER_LATCH_MS, 0, 1);
        }
        return 0;
    };

    LayerState.prototype.drawMarkerBatch = function () {
        var gl = this.gl;
        gl.useProgram(this.markerProg);
        gl.uniform2f(gl.getUniformLocation(this.markerProg, 'uCenter'), this.cam.cx, this.cam.cy);
        gl.uniform2f(gl.getUniformLocation(this.markerProg, 'uScale'), 2 * this.cam.s / this.cssW, 2 * this.cam.s / this.cssH);
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uInvScale'), 1 / (this.cam.s * this.dpr));
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uPad'), 10 * this.dpr);
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uLatchProgress'), this.markerLatchProgress());
        gl.uniform1f(gl.getUniformLocation(this.markerProg, 'uDpr'), this.dpr);
        gl.bindVertexArray(this.markerVao);
        gl.enable(gl.BLEND);
        gl.blendFunc(gl.SRC_ALPHA, gl.ONE_MINUS_SRC_ALPHA);
        gl.drawArraysInstanced(gl.TRIANGLE_STRIP, 0, 4, this.nodes.length);
        gl.disable(gl.BLEND);
        gl.bindVertexArray(null);
    };

    LayerState.prototype.drawMarkers = function () {
        if (!this.nodes.length) {
            return;
        }
        if (this.markerDirty) {
            this.uploadMarkers();
        }
        this.drawMarkerBatch();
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

    LayerState.prototype.tipMetaText = function (p, linked) {
        if (!linked) {
            return p.race + ' ' + p.cls;
        }
        return 'Lvl ' + p.level + ' · ' + p.race + ' ' + p.cls + ' · ' + p.zone + (p.isBot ? ' · bot' : '');
    };

    LayerState.prototype.buildTipRow = function (p, linked) {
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
        meta.textContent = this.tipMetaText(p, linked);
        row.appendChild(meta);
        return row;
    };

    LayerState.prototype.buildTipRows = function (node) {
        var tip = this.ensureTooltip();
        clearNode(tip);
        var linked = this.stageEl.getAttribute('data-link-characters') === '1';
        for (var i = 0; i < node.members.length; i++) {
            tip.appendChild(this.buildTipRow(this.players[node.members[i]], linked));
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

    LayerState.prototype.resetTipOffset = function (tip, sp) {
        tip.style.transform = '';
        tip.classList.remove('is-below');
        tip.style.left = sp[0] + 'px';
        tip.style.top = sp[1] + 'px';
    };

    LayerState.prototype.tooltipAnchor = function (node) {
        if (!this.tipEl || !node) {
            return null;
        }
        return this.stageToCss(node.x, node.y);
    };

    LayerState.prototype.tipHasSize = function (tip) {
        return tip.getBoundingClientRect().height !== 0 && this.cssW > 0;
    };

    function tooltipTop(sp, below, tipRect) {
        return below ? sp[1] + 6 : sp[1] - tipRect.height - 6;
    }

    LayerState.prototype.positionTooltip = function (node) {
        var sp = this.tooltipAnchor(node);
        if (!sp) {
            return;
        }
        var tip = this.tipEl;
        this.resetTipOffset(tip, sp);
        var tipRect = tip.getBoundingClientRect();
        if (!this.tipHasSize(tip)) {
            return;
        }
        var below = sp[1] - tipRect.height - 6 < 4;
        if (below) {
            tip.classList.add('is-below');
            tipRect = tip.getBoundingClientRect();
        }
        tip.style.transform = 'none';
        tip.style.left = clamp(sp[0] - tipRect.width / 2, 4, Math.max(4, this.cssW - tipRect.width - 4)) + 'px';
        tip.style.top = clamp(tooltipTop(sp, below, tipRect), 4, Math.max(4, this.cssH - tipRect.height - 4)) + 'px';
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

    function normalisedWheelDelta(event, pageHeight) {
        if (event.deltaMode === 1) {
            return event.deltaY * 16;
        }
        if (event.deltaMode === 2) {
            return event.deltaY * pageHeight;
        }
        return event.deltaY;
    }

    LayerState.prototype.stepTipScroll = function () {
        var tip = this.tipEl;
        if (!tip) {
            this.tipScrollFrame = 0;
            return;
        }
        var distance = this.tipScrollTarget - tip.scrollTop;
        if (Math.abs(distance) < 0.5) {
            tip.scrollTop = this.tipScrollTarget;
            this.tipScrollFrame = 0;
            return;
        }
        tip.scrollTop += distance * 0.26;
        this.tipScrollFrame = window.requestAnimationFrame(this.stepTipScroll.bind(this));
    };

    LayerState.prototype.startTipScroll = function (target) {
        if (this.tipScrollFrame) {
            this.tipScrollTarget = target;
            return;
        }
        this.tipScrollTarget = target;
        this.tipScrollFrame = window.requestAnimationFrame(this.stepTipScroll.bind(this));
    };

    LayerState.prototype.onTipWheel = function (event) {
        var tip = this.tipEl;
        if (!tip || tip.scrollHeight <= tip.clientHeight) {
            this.zoomFromWheel(event);
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        var target = clamp(tip.scrollTop + normalisedWheelDelta(event, tip.clientHeight) * 0.35, 0, tip.scrollHeight - tip.clientHeight);
        if (prefersReducedMotion()) {
            tip.scrollTop = target;
            return;
        }
        this.startTipScroll(target);
    };

    LayerState.prototype.handleHoverCleared = function () {
        if (this.latchedNode) {
            this.showTooltip(this.latchedNode);
        } else {
            this.hideTooltip();
        }
        this.requestRender();
    };

    LayerState.prototype.scheduleLatch = function (node) {
        var self = this;
        this.latchStart = performance.now();
        this.latchTimer = window.setTimeout(function () {
            self.latchTimer = 0;
            if (self.hoverNode === node) {
                self.latchedNode = node;
            }
            self.markerDirty = true;
            self.requestRender();
        }, HOVER_LATCH_MS);
    };

    LayerState.prototype.handleHoverNode = function (node) {
        this.showTooltip(node);
        if (this.latchedNode === node || node.members.length === 1) {
            this.requestRender();
            return;
        }
        this.scheduleLatch(node);
        this.requestRender();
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
            this.handleHoverCleared();
            return;
        }
        this.handleHoverNode(node);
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

    LayerState.prototype.zoomButtonState = function () {
        var cam = this.target || this.cam;
        var home = this.homeScale();
        return {
            atHome: cam.s <= home * 1.0001,
            atMax: cam.s >= home * MAX_SCALE * 0.9999
        };
    };

    LayerState.prototype.updateZoomButton = function (state, btn) {
        var action = btn.getAttribute('data-map-zoom');
        if (action === 'in') {
            btn.disabled = state.atMax;
            return;
        }
        if (action === 'out' || action === 'reset') {
            btn.disabled = state.atHome;
        }
    };

    LayerState.prototype.ensureZoomButtons = function () {
        if (!this.zoomButtons) {
            this.zoomButtons = Array.prototype.slice.call(this.controlsEl.querySelectorAll('.cms-map__zoom-btn'));
        }
    };

    LayerState.prototype.buttonStateUnchanged = function (state) {
        return state.atHome === this.lastAtHome && state.atMax === this.lastAtMax;
    };

    LayerState.prototype.updateButtons = function () {
        if (!this.controlsEl) {
            return;
        }
        this.ensureZoomButtons();
        var state = this.zoomButtonState();
        if (this.buttonStateUnchanged(state)) {
            return;
        }
        this.lastAtHome = state.atHome;
        this.lastAtMax = state.atMax;
        this.zoomButtons.forEach(this.updateZoomButton.bind(this, state), this);
        this.stageEl.classList.toggle('is-zoomed', !state.atHome);
    };

    LayerState.prototype.animationSettled = function () {
        return Math.abs(this.target.s - this.cam.s) < 0.0005
            && Math.abs(this.target.cx - this.cam.cx) < 0.05
            && Math.abs(this.target.cy - this.cam.cy) < 0.05;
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
        if (!this.animationSettled()) {
            return true;
        }
        this.cam = { cx: this.target.cx, cy: this.target.cy, s: this.target.s };
        this.target = null;
        return false;
    };

    LayerState.prototype.shouldRebuildBucket = function (now, animating) {
        var bucket = this.bucketForScale();
        return bucket !== this.bucket && (!animating || now - this.lastBucketAt >= 100);
    };

    LayerState.prototype.clearOrphanedLatch = function () {
        if (this.latchedNode && this.nodes.indexOf(this.latchedNode) === -1) {
            this.latchedNode = null;
            this.hideTooltip();
        }
    };

    LayerState.prototype.rebuildForBucket = function (now) {
        this.lastBucketAt = now;
        var changed = this.rebuildNodes(false);
        if (!changed) {
            return false;
        }
        this.markerDirty = true;
        this.clearOrphanedLatch();
        return true;
    };

    LayerState.prototype.maybeRebuildBucket = function (now, animating) {
        if (!this.players.length) {
            return false;
        }
        if (!this.shouldRebuildBucket(now, animating)) {
            return false;
        }
        return this.rebuildForBucket(now);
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
        this.singleTex = bindBitmapTexture(this.gl, source);
    };

    LayerState.prototype.tipVisible = function () {
        return Boolean(this.tipEl) && this.tipEl.classList.contains('is-visible');
    };

    LayerState.prototype.latchedTipShown = function () {
        return Boolean(this.latchedNode) && this.tipShownFor === this.latchedNode;
    };

    LayerState.prototype.openTooltipNode = function () {
        if (!this.tipVisible()) {
            return null;
        }
        if (this.latchedTipShown()) {
            return this.latchedNode;
        }
        return this.hoverNode;
    };

    LayerState.prototype.repositionOpenTooltip = function () {
        var shown = this.openTooltipNode();
        if (shown) {
            this.positionTooltip(shown);
        }
    };

    LayerState.prototype.updateAnimation = function (now) {
        var dt = this.lastFrame ? now - this.lastFrame : 16;
        this.lastFrame = now;
        return this.advanceAnimation(dt);
    };

    LayerState.prototype.ensureSized = function () {
        if (this.cssW > 0) {
            return true;
        }
        return this.resize();
    };

    LayerState.prototype.clampCameras = function () {
        this.clampCamera(this.cam);
        if (this.target) {
            this.clampCamera(this.target);
        }
    };

    LayerState.prototype.shouldContinueFrames = function (animating, bucketChanged) {
        return animating || Boolean(this.latchTimer) || this.uploadQueue.length > 0 || bucketChanged;
    };

    LayerState.prototype.drawScene = function () {
        if (this.gl) {
            this.processUploads();
        }
        this.repositionOpenTooltip();
        this.updateButtons();
    };

    LayerState.prototype.frame = function (now) {
        this.raf = 0;
        if (this.destroyed) {
            return;
        }
        var animating = this.updateAnimation(now);
        var bucketChanged = this.maybeRebuildBucket(now, animating);
        if (!this.ensureSized()) {
            return;
        }
        this.clampCameras();
        this.drawScene();
        if (this.shouldContinueFrames(animating, bucketChanged)) {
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

    LayerState.prototype.handleMiddleButton = function () {
        this.target = null;
        this.cancelLatch();
        this.hideTooltip();
        this.goHome();
    };

    LayerState.prototype.startPinch = function () {
        if (this.drag && this.drag.mode === 'box') {
            this.drag = null;
            this.hideSelectBox();
        }
        var pts = Array.from(this.pointers.values());
        var rect = this.canvas.getBoundingClientRect();
        var midCss = [(pts[0].x + pts[1].x) / 2 - rect.left, (pts[0].y + pts[1].y) / 2 - rect.top];
        this.pinch = {
            dist: Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y),
            midStage: this.cssToStage(midCss[0], midCss[1]),
            midCss: midCss,
            startCam: { cx: this.cam.cx, cy: this.cam.cy, s: this.cam.s }
        };
        this.drag = null;
        this.cancelLatch();
    };

    LayerState.prototype.startBoxDrag = function (event) {
        event.preventDefault();
        var start = this.canvasPos(event);
        this.cancelLatch();
        this.hideTooltip();
        this.drag = {
            mode: 'box',
            startX: start[0],
            startY: start[1],
            lastX: start[0],
            lastY: start[1],
            moved: 0
        };
        this.showSelectBox(start[0], start[1], start[0], start[1]);
        this.canvas.style.cursor = 'crosshair';
    };

    LayerState.prototype.startPanDrag = function (event) {
        var pos = this.canvasPos(event);
        this.drag = {
            startX: event.clientX,
            startY: event.clientY,
            lastX: event.clientX,
            lastY: event.clientY,
            moved: 0,
            startCam: { cx: this.cam.cx, cy: this.cam.cy, s: this.cam.s },
            node: this.hitTest(pos[0], pos[1])
        };
        this.canvas.style.cursor = 'grabbing';
    };

    LayerState.prototype.handlePointerDown = function (event) {
        if (event.button === 1) {
            event.preventDefault();
            this.handleMiddleButton();
            return;
        }
        this.canvas.setPointerCapture(event.pointerId);
        this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        this.target = null;
        if (this.pointers.size === 2) {
            this.startPinch();
            return;
        }
        if (event.button === 2) {
            this.startBoxDrag(event);
            return;
        }
        this.startPanDrag(event);
    };

    LayerState.prototype.updatePointerPosition = function (event) {
        if (this.pointers.has(event.pointerId)) {
            this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        }
    };

    LayerState.prototype.movePinch = function () {
        var pts = Array.from(this.pointers.values());
        var rect = this.canvas.getBoundingClientRect();
        var dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y);
        var midCss = [(pts[0].x + pts[1].x) / 2 - rect.left, (pts[0].y + pts[1].y) / 2 - rect.top];
        if (this.pinch.dist <= 0 || dist <= 0) {
            return;
        }
        var home = this.homeScale();
        var newS = clamp(this.pinch.startCam.s * dist / this.pinch.dist, home, home * MAX_SCALE);
        this.cam.s = newS;
        this.cam.cx = this.pinch.midStage[0] - (midCss[0] - this.cssW / 2) / newS;
        this.cam.cy = this.pinch.midStage[1] - (midCss[1] - this.cssH / 2) / newS;
        this.clampCamera(this.cam);
        this.requestRender();
    };

    LayerState.prototype.moveBoxDrag = function (pos) {
        var boxDx = pos[0] - this.drag.lastX;
        var boxDy = pos[1] - this.drag.lastY;
        this.drag.moved += Math.abs(boxDx) + Math.abs(boxDy);
        this.drag.lastX = pos[0];
        this.drag.lastY = pos[1];
        this.showSelectBox(this.drag.startX, this.drag.startY, pos[0], pos[1]);
    };

    LayerState.prototype.movePanDrag = function (event, pos) {
        var dx = event.clientX - this.drag.lastX;
        var dy = event.clientY - this.drag.lastY;
        this.drag.moved += Math.abs(dx) + Math.abs(dy);
        this.drag.lastX = event.clientX;
        this.drag.lastY = event.clientY;
        if (this.drag.moved > 3) {
            this.cam.cx -= dx / this.cam.s;
            this.cam.cy -= dy / this.cam.s;
            this.clampCamera(this.cam);
            this.setHover(null, pos[0], pos[1]);
            this.requestRender();
        }
    };

    LayerState.prototype.moveDrag = function (event, pos) {
        if (this.drag.mode === 'box') {
            this.moveBoxDrag(pos);
            return;
        }
        this.movePanDrag(event, pos);
    };

    LayerState.prototype.updateHoverAt = function (pos) {
        var node = this.hitTest(pos[0], pos[1]);
        this.canvas.style.cursor = node ? 'pointer' : 'grab';
        this.setHover(node, pos[0], pos[1]);
    };

    LayerState.prototype.hoverIfIdle = function (pos) {
        if (!this.pointers.size) {
            this.updateHoverAt(pos);
        }
    };

    LayerState.prototype.handlePointerMove = function (event) {
        var pos = this.canvasPos(event);
        this.updatePointerPosition(event);
        if (this.pinch && this.pointers.size >= 2) {
            this.movePinch();
            return;
        }
        if (this.drag) {
            this.moveDrag(event, pos);
            return;
        }
        this.hoverIfIdle(pos);
    };

    LayerState.prototype.finishBoxDrag = function (event, drag) {
        this.hideSelectBox();
        this.cancelLatch();
        if (event.type !== 'pointercancel') {
            var end = this.canvasPos(event);
            this.zoomToSelection(drag.startX, drag.startY, end[0], end[1]);
        }
    };

    LayerState.prototype.activateSingleNode = function (node) {
        var p = this.players[node.members[0]];
        if (!this.playerLinkable(p)) {
            return;
        }
        window.location.href = '/armory/character/' + p.guid;
    };

    LayerState.prototype.activateDragNode = function (node) {
        if (node.members.length === 1) {
            this.activateSingleNode(node);
            return;
        }
        if (this.latchedNode === node) {
            this.closeLatched();
            return;
        }
        this.cancelLatch();
        this.cancelClose();
        this.latchedNode = node;
        this.markerDirty = true;
        this.showTooltip(node);
        this.requestRender();
    };

    LayerState.prototype.finishNodeDrag = function (drag) {
        if (drag.moved > 3) {
            return;
        }
        if (drag.node) {
            this.activateDragNode(drag.node);
            return;
        }
        this.closeLatched();
    };

    LayerState.prototype.finishDrag = function (event, drag, wasPinch) {
        if (!drag || wasPinch) {
            this.hideSelectBox();
            return;
        }
        if (drag.mode === 'box') {
            this.finishBoxDrag(event, drag);
            return;
        }
        this.finishNodeDrag(drag);
    };

    LayerState.prototype.handlePointerEnd = function (event) {
        var wasPinch = Boolean(this.pinch);
        this.pointers.delete(event.pointerId);
        if (this.pointers.size < 2) {
            this.pinch = null;
        }
        if (this.pointers.size !== 0) {
            return;
        }
        this.canvas.style.cursor = '';
        var drag = this.drag;
        this.drag = null;
        this.finishDrag(event, drag, wasPinch);
    };

    LayerState.prototype.handlePointerLeave = function () {
        if (!this.pointers.size) {
            this.scheduleClosePreview();
        }
    };

    function panByKey(state, dx, dy) {
        state.target = null;
        state.cam.cx += dx / state.cam.s;
        state.cam.cy += dy / state.cam.s;
    }

    function zoomKey(state, factor) {
        state.zoomByAt(factor, state.cssW / 2, state.cssH / 2, true);
    }

    var KEY_ACTIONS = {
        ArrowLeft: function (state) { panByKey(state, -80, 0); },
        ArrowRight: function (state) { panByKey(state, 80, 0); },
        ArrowUp: function (state) { panByKey(state, 0, -80); },
        ArrowDown: function (state) { panByKey(state, 0, 80); },
        '+': function (state) { zoomKey(state, STEP); },
        '=': function (state) { zoomKey(state, STEP); },
        '-': function (state) { zoomKey(state, 1 / STEP); },
        '_': function (state) { zoomKey(state, 1 / STEP); },
        '0': function (state) { state.goHome(); },
        'Home': function (state) { state.goHome(); },
        'Escape': function (state) { state.closeLatched(); }
    };

    LayerState.prototype.handleKey = function (event) {
        var action = KEY_ACTIONS[event.key];
        if (!action) {
            return false;
        }
        action(this);
        event.preventDefault();
        this.clampCamera(this.cam);
        this.requestRender();
        return true;
    };

    LayerState.prototype.closeLatchedIfAny = function () {
        if (this.latchedNode) {
            this.closeLatched();
        }
    };

    LayerState.prototype.closeHoverTipIfAny = function () {
        if (this.tipShownFor && this.tipShownFor !== this.latchedNode) {
            this.hideTooltip();
        }
    };

    LayerState.prototype.cancelBoxDrag = function () {
        if (this.drag && this.drag.mode === 'box') {
            this.drag = null;
            this.hideSelectBox();
        }
    };

    LayerState.prototype.handleEscapeKey = function () {
        this.closeLatchedIfAny();
        this.closeHoverTipIfAny();
        this.cancelBoxDrag();
    };

    LayerState.prototype.handleDocumentKey = function (event) {
        if (event.key === 'Escape') {
            this.handleEscapeKey();
        }
    };

    LayerState.prototype.applyZoomAction = function (action) {
        if (action === 'in') {
            zoomKey(this, STEP);
            return;
        }
        if (action === 'out') {
            zoomKey(this, 1 / STEP);
            return;
        }
        if (action === 'reset') {
            this.goHome();
        }
    };

    LayerState.prototype.handleZoomClick = function (event) {
        var btn = event.target.closest('[data-map-zoom]');
        if (!btn || btn.disabled) {
            return;
        }
        this.applyZoomAction(btn.getAttribute('data-map-zoom'));
    };

    LayerState.prototype.bindCanvasInput = function () {
        var self = this;
        var canvas = this.canvas;
        canvas.addEventListener('pointerdown', function (event) { self.handlePointerDown(event); });
        canvas.addEventListener('contextmenu', function (event) { event.preventDefault(); });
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
        canvas.addEventListener('pointermove', function (event) { self.handlePointerMove(event); });
        canvas.addEventListener('pointerup', function (event) { self.handlePointerEnd(event); });
        canvas.addEventListener('pointercancel', function (event) { self.handlePointerEnd(event); });
        canvas.addEventListener('pointerleave', function () { self.handlePointerLeave(); });
        canvas.addEventListener('wheel', function (event) { self.zoomFromWheel(event); }, { passive: false });
        canvas.addEventListener('keydown', function (event) { self.handleKey(event); });
    };

    LayerState.prototype.bindDocumentEvents = function () {
        var self = this;
        document.addEventListener('keydown', function (event) { self.handleDocumentKey(event); });
        document.addEventListener('pointerdown', function (event) {
            if (!self.stageEl.contains(event.target) && self.latchedNode) {
                self.closeLatched();
            }
        }, true);
    };

    LayerState.prototype.bindControls = function () {
        if (!this.controlsEl) {
            return;
        }
        var self = this;
        this.controlsEl.addEventListener('click', function (event) { self.handleZoomClick(event); });
    };

    LayerState.prototype.bindPlayerPanel = function () {
        var self = this;
        var details = this.stageEl.querySelector('.cms-map__players');
        if (!details) {
            return;
        }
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
    };

    LayerState.prototype.bindInput = function () {
        this.bindCanvasInput();
        this.bindDocumentEvents();
        this.bindControls();
        this.bindPlayerPanel();
    };

    LayerState.prototype.playerListText = function (p, linked) {
        if (!linked) {
            return p.race + ' ' + p.cls;
        }
        return p.name + ' · Lvl ' + p.level + ' ' + p.race + ' ' + p.cls + ', ' + p.zone + (p.isBot ? ' (bot)' : '');
    };

    LayerState.prototype.buildPlayerButton = function (p) {
        var linked = this.stageEl.getAttribute('data-link-characters') === '1';
        var linkable = this.playerLinkable(p);
        var textEl = document.createElement(linkable ? 'a' : 'span');
        textEl.className = 'ui-button cms-map__player-button';
        if (linkable) {
            textEl.setAttribute('href', '/armory/character/' + p.guid);
        }
        textEl.setAttribute('data-no-prefetch', '');
        textEl.textContent = this.playerListText(p, linked);
        return textEl;
    };

    LayerState.prototype.buildPlayerListItem = function (p) {
        var item = document.createElement('li');
        item.appendChild(this.buildPlayerButton(p));
        return item;
    };

    LayerState.prototype.shouldBuildPlayerList = function (list) {
        if (!list) {
            return false;
        }
        return this.listDirty || !this.listBuilt;
    };

    LayerState.prototype.buildPlayersList = function () {
        var list = this.stageEl.querySelector('[data-players-list]');
        if (!this.shouldBuildPlayerList(list)) {
            return;
        }
        clearNode(list);
        var frag = document.createDocumentFragment();
        for (var i = 0; i < this.players.length; i++) {
            frag.appendChild(this.buildPlayerListItem(this.players[i]));
        }
        list.appendChild(frag);
        this.listBuilt = true;
        this.listDirty = false;
    };

    function dictValue(list, index) {
        return list[index] || '';
    }

    function decodePlayer(row, dicts) {
        return {
            guid: row[0],
            x: row[1],
            y: row[2],
            faction: row[3],
            isBot: Boolean(row[4]),
            level: row[5],
            name: row[6],
            race: dictValue(dicts.races, row[7]),
            cls: dictValue(dicts.classes, row[8]),
            zone: dictValue(dicts.zones, row[9])
        };
    }

    function decodePlayers(layerPayload, dicts) {
        var rows = layerPayload.players || [];
        var players = new Array(rows.length);
        for (var i = 0; i < rows.length; i++) {
            players[i] = decodePlayer(rows[i], dicts);
        }
        return players;
    }

    function createLayerState(stageEl) {
        var state = new LayerState(stageEl);
        if (!state.initGL()) {
            return null;
        }
        state.resize();
        state.cam = state.homeCamera();
        state.bindInput();
        return state;
    }

    function collectStates(root) {
        var states = [];
        var byIndex = {};
        root.querySelectorAll('.cms-map__stage').forEach(function (stageEl) {
            var state = createLayerState(stageEl);
            if (state) {
                states.push(state);
                byIndex[state.index] = state;
            }
        });
        return { states: states, byIndex: byIndex };
    }

    function resizeObservedState(state) {
        if (state.resize()) {
            state.bucket = null;
            state.requestRender();
        }
    }

    function observeResize(states) {
        if (typeof ResizeObserver !== 'function') {
            return;
        }
        var observer = new ResizeObserver(function () {
            states.forEach(resizeObservedState);
        });
        states.forEach(function (state) {
            observer.observe(state.stageEl);
        });
    }

    function dataUrlFor(root) {
        var firstStage = root.querySelector('.cms-map__stage');
        return firstStage ? firstStage.getAttribute('data-data-url') : '/map/data.json';
    }

    function refreshInterval(root) {
        var wrapper = root.closest('[data-refresh-ms]') || document.querySelector('[data-refresh-ms]');
        if (!wrapper) {
            return 0;
        }
        return parseInt(wrapper.getAttribute('data-refresh-ms'), 10) || 0;
    }

    function tabCountText(layerPayload) {
        if (layerPayload.players) {
            return String(layerPayload.players.length);
        }
        return String(layerPayload.count || 0);
    }

    function layerAriaLabel(layerPayload) {
        var total = layerPayload.players ? layerPayload.players.length : 0;
        return (layerPayload.name || '') + ' map with ' + total + ' players';
    }

    function applyLayerPayload(root, state, layerPayload, dicts) {
        state.setData(decodePlayers(layerPayload, dicts));
        var countEl = root.querySelector('[data-tab-count="' + layerPayload.index + '"]');
        if (countEl) {
            countEl.textContent = tabCountText(layerPayload);
        }
        state.canvas.setAttribute('aria-label', layerAriaLabel(layerPayload));
    }

    function applyLayerData(root, byIndex, layers, dicts) {
        layers.forEach(function (layerPayload) {
            var state = byIndex[String(layerPayload.index)];
            if (state) {
                applyLayerPayload(root, state, layerPayload, dicts);
            }
        });
    }

    function createInstanceItem(inst) {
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
        return li;
    }

    function instanceRegion(root) {
        var container = root.closest('.cms-map') || root;
        var section = container.querySelector('.cms-map__instances');
        if (!section) {
            return null;
        }
        return { section: section, list: section.querySelector('.cms-map__instance-list') };
    }

    function applyInstances(root, instances) {
        var region = instanceRegion(root);
        if (!region || !region.list) {
            return;
        }
        var rows = instances || [];
        clearNode(region.list);
        rows.forEach(function (inst) {
            region.list.appendChild(createInstanceItem(inst));
        });
        region.section.hidden = rows.length === 0;
    }

    function applyStageFlags(root, data) {
        var linkCharacters = data.link_characters === true ? '1' : '0';
        var linkBots = data.link_bots === true ? '1' : '0';
        root.querySelectorAll('.cms-map__stage').forEach(function (stage) {
            stage.setAttribute('data-link-characters', linkCharacters);
            stage.setAttribute('data-link-bots', linkBots);
        });
    }

    function applyMapData(root, byIndex, data) {
        applyStageFlags(root, data);
        var dicts = data.dicts || { races: [], classes: [], zones: [] };
        applyLayerData(root, byIndex, data.layers || [], dicts);
        applyInstances(root, data.instances);
    }

    function createMapFetcher(root, byIndex, dataUrl) {
        return function () {
            return window.fetch(dataUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (data) {
                if (data) {
                    applyMapData(root, byIndex, data);
                }
            }).catch(function () {});
        };
    }

    function scheduleRefresh(fetchData, interval) {
        if (interval <= 0) {
            return;
        }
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

    function isMapRadio(target) {
        return Boolean(target) && Boolean(target.classList) && target.classList.contains('cms-map__radio');
    }

    function resizeStateOnTab(state) {
        state.resize();
        if (state.cssW > 0) {
            state.requestRender();
        }
    }

    function handleRadioChange(event, states) {
        if (!isMapRadio(event.target)) {
            return;
        }
        window.requestAnimationFrame(function () {
            states.forEach(resizeStateOnTab);
        });
    }

    function bindRadioChange(states) {
        document.addEventListener('change', function (event) {
            handleRadioChange(event, states);
        });
    }

    function renderVisibleStates(states) {
        states.forEach(function (state) {
            if (state.cssW > 0) {
                state.requestRender();
            }
        });
    }

    function initRoot(root) {
        var built = collectStates(root);
        if (!built.states.length) {
            return built;
        }
        observeResize(built.states);
        var fetchData = createMapFetcher(root, built.byIndex, dataUrlFor(root));
        fetchData();
        scheduleRefresh(fetchData, refreshInterval(root));
        bindRadioChange(built.states);
        renderVisibleStates(built.states);
        return built;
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
