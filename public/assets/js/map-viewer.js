/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * OpenSeadragon world map viewer. Azeroth uses a static tile pyramid
 * (azeroth-hd.dzi); Outland and Northrend use the existing image
 * sources. Markers stay DOM overlays so the cluster latch and tooltips
 * keep their markup and behaviour.
 */
(function () {
    function showStaticFallback(stage) {
        if (!stage || stage.classList.contains('is-static-fallback')) {
            return;
        }
        stage.classList.add('is-static-fallback');
        stage.setAttribute('data-viewer-failed', '1');
        var pool = stage.querySelector('.cms-map__marker-pool');
        if (pool) {
            pool.hidden = false;
            pool.querySelectorAll('.cms-map__marker').forEach(function (marker) {
                var fx = parseFloat(marker.getAttribute('data-fx'));
                var fy = parseFloat(marker.getAttribute('data-fy'));
                if (isFinite(fx)) {
                    marker.style.left = (fx * 100) + '%';
                }
                if (isFinite(fy)) {
                    marker.style.top = (fy * 100) + '%';
                }
            });
        }
        if (!stage.querySelector('.cms-map__fallback')) {
            var note = document.createElement('p');
            note.className = 'cms-map__fallback';
            note.textContent = 'The interactive map could not be loaded. Showing the basic map.';
            stage.appendChild(note);
        }
    }

    if (typeof window.OpenSeadragon === 'undefined') {
        window.__cmsMapViewerInit = function (root) {
            (root || document).querySelectorAll('.cms-map__stage').forEach(showStaticFallback);
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () {
                document.querySelectorAll('.cms-map__stage').forEach(showStaticFallback);
            });
        } else {
            document.querySelectorAll('.cms-map__stage').forEach(showStaticFallback);
        }
        return;
    }

    var MAX_SCALE = 6;
    var STEP = 1.25;
    var UNGROUP_GAP = 8;
    var VIEWPORT_MARGINS = {
        '0': { top: 40, left: 40, bottom: 20, right: 0 },
        '1': { top: 0, left: 0, bottom: 50, right: 20 },
        '2': { top: 0, left: 40, bottom: 50, right: 0 }
    };
    var groupStates = new WeakMap();
    var SOURCES = {
        '0': { tileSource: '/assets/img/maps/azeroth-hd.dzi' },
        '1': { tileSource: { type: 'image', url: '/assets/img/maps/outland.jpg' } },
        '2': { tileSource: { type: 'image', url: '/assets/img/maps/northrend.jpg' } }
    };
    var viewers = {};
    var savedBounds = {};
    var clusterFrame = null;
    var protectedMarkers = new WeakSet();
    var attachedMarkers = new WeakSet();
    var markerPoints = new WeakMap();
    var groupUpdateTimer = null;
    var pendingGroupStage = null;
    var lastGroupUpdateAt = 0;
    var GROUP_UPDATE_INTERVAL = 80;

    function layerKey(stage) {
        var figure = stage.closest('.cms-map__layer');
        return figure ? (figure.getAttribute('data-layer') || '0') : '0';
    }

    function notifyClusters() {
        if (clusterFrame !== null) {
            return;
        }
        if (typeof window.__cmsMapClustersHasActive === 'function'
            && !window.__cmsMapClustersHasActive()) {
            return;
        }
        clusterFrame = window.requestAnimationFrame(function () {
            clusterFrame = null;
            if (typeof window.__cmsMapClustersRefresh === 'function') {
                window.__cmsMapClustersRefresh();
            }
        });
    }

    function clockMs() {
        return window.performance && typeof window.performance.now === 'function'
            ? window.performance.now()
            : Date.now();
    }

    function queueStageGroups(stage) {
        var now = clockMs();
        if (now - lastGroupUpdateAt >= GROUP_UPDATE_INTERVAL) {
            if (groupUpdateTimer !== null) {
                window.clearTimeout(groupUpdateTimer);
                groupUpdateTimer = null;
            }
            pendingGroupStage = null;
            lastGroupUpdateAt = now;
            updateStageGroups(stage, false);
            return;
        }
        pendingGroupStage = stage;
        if (groupUpdateTimer === null) {
            groupUpdateTimer = window.setTimeout(function () {
                groupUpdateTimer = null;
                var pending = pendingGroupStage;
                pendingGroupStage = null;
                if (pending) {
                    lastGroupUpdateAt = clockMs();
                    updateStageGroups(pending, false);
                }
            }, Math.max(0, GROUP_UPDATE_INTERVAL - (now - lastGroupUpdateAt)));
        }
    }

    function makeButton(label, title) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'cms-map__zoom-btn';
        button.textContent = label;
        button.setAttribute('aria-label', title);
        button.title = title;
        return button;
    }

    function protectMarker(marker) {
        if (protectedMarkers.has(marker)) {
            return;
        }
        protectedMarkers.add(marker);
        ['pointerdown', 'mousedown', 'touchstart', 'click'].forEach(function (type) {
            marker.addEventListener(type, function (event) {
                event.stopPropagation();
            }, type === 'touchstart' ? { passive: true } : undefined);
        });
    }

    function addMarkerOverlay(viewer, marker) {
        if (!viewer || !marker || attachedMarkers.has(marker)) {
            return false;
        }
        var item = viewer.world.getItemAt(0);
        if (!item) {
            return false;
        }
        var fx = parseFloat(marker.getAttribute('data-fx'));
        var fy = parseFloat(marker.getAttribute('data-fy'));
        if (!isFinite(fx) || !isFinite(fy)) {
            return false;
        }
        var contentSize = item.getContentSize();
        protectMarker(marker);
        viewer.addOverlay({
            element: marker,
            location: item.imageToViewportCoordinates(new window.OpenSeadragon.Point(fx * contentSize.x, fy * contentSize.y)),
            placement: window.OpenSeadragon.Placement.CENTER,
            checkResize: false
        });
        attachedMarkers.add(marker);
        return true;
    }

    function removeMarkerOverlay(viewer, marker, pool) {
        if (!marker) {
            return;
        }
        if (attachedMarkers.has(marker)) {
            try {
                viewer.removeOverlay(marker);
            } catch (error) {
                /* overlay may already be gone */
            }
            attachedMarkers.delete(marker);
        }
        var wrapper = marker.closest('.openseadragon-overlay-wrapper');
        if (wrapper && wrapper.parentNode) {
            wrapper.parentNode.removeChild(wrapper);
        }
        if (pool && marker.parentNode !== pool) {
            pool.appendChild(marker);
        }
    }

    function attachMarkers(viewer, markers) {
        markers.forEach(function (marker) {
            if (!marker.classList.contains('cms-map__marker--member')) {
                addMarkerOverlay(viewer, marker);
            }
        });
    }

    function replaceMarkers(stage, markers) {
        var key = layerKey(stage);
        var viewer = viewers[key];
        var pool = stage.querySelector('.cms-map__marker-pool');
        if (stage.getAttribute('data-viewer-ready') === '1' && viewer && viewer.world.getItemCount() > 0) {
            stage.querySelectorAll('.cms-map__marker').forEach(function (marker) {
                removeMarkerOverlay(viewer, marker);
            });
            stage.querySelectorAll('.openseadragon-overlay-wrapper').forEach(function (wrapper) {
                if (wrapper.parentNode) {
                    wrapper.parentNode.removeChild(wrapper);
                }
            });
            if (pool) {
                pool.replaceChildren();
                markers.forEach(function (marker) {
                    pool.appendChild(marker);
                });
                attachMarkers(viewer, markers);
            }
        } else if (pool) {
            pool.replaceChildren();
            markers.forEach(function (marker) {
                pool.appendChild(marker);
            });
        }
    }

    function memberPoint(member) {
        if (markerPoints.has(member)) {
            return markerPoints.get(member);
        }
        var fx = parseFloat(member.getAttribute('data-fx'));
        var fy = parseFloat(member.getAttribute('data-fy'));
        var point = null;
        if (isFinite(fx) && isFinite(fy)) {
            point = { fx: fx, fy: fy, x: fx * 966, y: fy * 732 };
        }
        markerPoints.set(member, point);
        return point;
    }

    function groupMembers(members, pxPerStage) {
        var points = [];
        members.forEach(function (member, index) {
            var point = memberPoint(member);
            if (point) {
                points.push({ el: member, index: index, point: point });
            }
        });
        var groups = [];
        points.forEach(function (item) {
            var screenX = item.point.x * pxPerStage;
            var screenY = item.point.y * pxPerStage;
            var best = null;
            var bestDistance = UNGROUP_GAP;
            groups.forEach(function (group) {
                var dx = group.cx - screenX;
                var dy = group.cy - screenY;
                var distance = Math.sqrt(dx * dx + dy * dy);
                if (distance < bestDistance) {
                    bestDistance = distance;
                    best = group;
                }
            });
            if (best) {
                best.items.push(item);
                best.sumX += screenX;
                best.sumY += screenY;
                best.cx = best.sumX / best.items.length;
                best.cy = best.sumY / best.items.length;
            } else {
                groups.push({ items: [item], sumX: screenX, sumY: screenY, cx: screenX, cy: screenY });
            }
        });
        return groups;
    }

    function addDynamicGroup(cluster, group, viewer) {
        if (!viewer.world.getItemAt(0)) {
            return null;
        }
        var sumX = 0;
        var sumY = 0;
        var alliance = false;
        var horde = false;
        var bots = 0;
        var names = [];
        var rows = [];
        var guids = [];
        var stage = cluster.closest('.cms-map__stage');
        var linked = stage && stage.getAttribute('data-link-characters') === '1';
        group.items.forEach(function (entry) {
            var href = entry.el.getAttribute('href') || '';
            var guidMatch = href.match(/character\/(\d+)/);
            var guid = entry.el.getAttribute('data-guid') || (guidMatch ? guidMatch[1] : '');
            if (guid) {
                guids.push(guid);
            }
            var member = entry.el;
            sumX += entry.point.x;
            sumY += entry.point.y;
            if (member.classList.contains('cms-map__marker--horde')) {
                horde = true;
            } else if (member.classList.contains('cms-map__marker--alliance')) {
                alliance = true;
            }
            if (member.classList.contains('cms-map__marker--bot')) {
                bots++;
            }
            var label = member.getAttribute('aria-label') || '';
            names.push(label.replace(/ - open the armory page$/, ''));
            var row = document.createElement(member.tagName === 'A' ? 'a' : 'span');
            row.className = 'cms-map__tip-player';
            if (member.tagName === 'A') {
                row.setAttribute('href', member.getAttribute('href'));
            }
            if (linked) {
                var strong = document.createElement('strong');
                strong.className = 'cms-map__tip-name';
                strong.textContent = member.getAttribute('data-name') || label.replace(/ - open the armory page$/, '');
                row.appendChild(strong);
            }
            var meta = document.createElement('span');
            meta.className = 'cms-map__tip-meta';
            meta.textContent = member.getAttribute('data-meta') || '';
            row.appendChild(meta);
            rows.push(row);
        });
        if (group.items.length === 0) {
            return null;
        }
        var botOnly = bots === group.items.length;
        var marker = document.createElement('span');
        marker.className = 'cms-map__marker cms-map__marker--dynamic'
            + (alliance && horde ? ' cms-map__marker--mixed' : (horde ? ' cms-map__marker--horde' : ' cms-map__marker--alliance'))
            + (botOnly ? ' cms-map__marker--bot' : '');
        var parentKey = cluster.getAttribute('data-cluster') || '';
        marker.setAttribute('data-cluster', parentKey + ':sub:' + guids.sort().join(','));
        marker.setAttribute('data-member-of', parentKey);
        var fx = (sumX / group.items.length) / 966;
        var fy = (sumY / group.items.length) / 732;
        marker.setAttribute('data-fx', fx.toFixed(6));
        marker.setAttribute('data-fy', fy.toFixed(6));
        if (linked) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'cms-map__marker-btn';
            button.setAttribute('aria-expanded', 'false');
            button.setAttribute('aria-haspopup', 'true');
            button.setAttribute('aria-label', names.join(', ') + ' - ' + group.items.length + ' players, show player list');
            marker.appendChild(button);
        } else {
            marker.setAttribute('tabindex', '0');
            marker.setAttribute('aria-label', names.join(', '));
        }
        var tip = document.createElement('span');
        tip.className = 'cms-map__tip';
        rows.forEach(function (row) {
            tip.appendChild(row);
        });
        marker.appendChild(tip);
        addMarkerOverlay(viewer, marker);
        return marker;
    }

    function removeDynamicGroups(state, viewer) {
        state.dynamic.forEach(function (marker) {
            removeMarkerOverlay(viewer, marker);
        });
        state.dynamic = [];
    }

    function updateVisibleOverlays(stage, force) {
        var key = layerKey(stage);
        var viewer = viewers[key];
        if (!viewer || !viewer.viewport || stage.getAttribute('data-viewer-ready') !== '1') {
            return;
        }
        var item = viewer.world.getItemAt(0);
        if (!item) {
            return;
        }
        var bounds = viewer.viewport.getBounds(true);
        var signature = [
            bounds.x.toFixed(4),
            bounds.y.toFixed(4),
            bounds.width.toFixed(4),
            bounds.height.toFixed(4),
            viewer.viewport.getZoom().toFixed(4),
            stage.clientWidth
        ].join(':');
        if (!force && stage.getAttribute('data-view-state') === signature) {
            return;
        }
        stage.setAttribute('data-view-state', signature);
        var contentSize = item.getContentSize();
        var rect = item.viewportToImageRectangle(bounds);
        var scaleX = rect.width / Math.max(1, stage.clientWidth);
        var scaleY = rect.height / Math.max(1, stage.clientHeight);
        var marginX = scaleX * 70 + contentSize.x * 0.01;
        var marginY = scaleY * 70 + contentSize.y * 0.01;
        var left = rect.x - marginX;
        var right = rect.x + rect.width + marginX;
        var top = rect.y - marginY;
        var bottom = rect.y + rect.height + marginY;
        var pool = stage.querySelector('.cms-map__marker-pool');
        var candidates = [];
        stage.querySelectorAll('.cms-map__marker--cluster').forEach(function (cluster) {
            candidates.push(cluster);
            var state = groupStates.get(cluster);
            if (state) {
                state.visible.forEach(function (member) {
                    candidates.push(member);
                });
                state.dynamic.forEach(function (dynamic) {
                    candidates.push(dynamic);
                });
            }
        });
        candidates.forEach(function (marker) {
            var isDynamic = marker.classList.contains('cms-map__marker--dynamic');
            var keepPool = isDynamic ? null : pool;
            if (marker.classList.contains('is-ungrouped')
                || (marker.classList.contains('cms-map__marker--member') && !marker.classList.contains('is-visible'))) {
                removeMarkerOverlay(viewer, marker, keepPool);
                return;
            }
            if (marker.classList.contains('is-open')) {
                if (!attachedMarkers.has(marker)) {
                    addMarkerOverlay(viewer, marker);
                }
                return;
            }
            var point = memberPoint(marker);
            if (!point) {
                removeMarkerOverlay(viewer, marker, keepPool);
                return;
            }
            var x = point.fx * contentSize.x;
            var y = point.fy * contentSize.y;
            var inView = x >= left && x <= right && y >= top && y <= bottom;
            if (inView) {
                if (!attachedMarkers.has(marker)) {
                    addMarkerOverlay(viewer, marker);
                }
            } else if (attachedMarkers.has(marker)) {
                removeMarkerOverlay(viewer, marker, keepPool);
            }
        });
    }

    function closeCluster(cluster) {
        if (!cluster.classList.contains('is-open')) {
            return;
        }
        cluster.classList.remove('is-open');
        var button = cluster.querySelector('.cms-map__marker-btn');
        if (button) {
            button.setAttribute('aria-expanded', 'false');
        }
    }

    function updateStageGroups(stage, force) {
        var key = layerKey(stage);
        var viewer = viewers[key];
        if (!viewer || !viewer.viewport || stage.getAttribute('data-viewer-ready') !== '1') {
            return;
        }
        var homeZoom = viewer.viewport.getHomeZoom();
        var factor = homeZoom > 0 ? viewer.viewport.getZoom() / homeZoom : 1;
        var signature = factor.toFixed(4) + ':' + stage.clientWidth;
        if (!force && stage.getAttribute('data-group-state') === signature) {
            updateVisibleOverlays(stage, false);
            return;
        }
        stage.setAttribute('data-group-state', signature);

        var pxPerStage = (stage.clientWidth / 966) * factor;
        var pool = stage.querySelector('.cms-map__marker-pool');
        var membersByCluster = {};
        stage.querySelectorAll('.cms-map__marker--member').forEach(function (member) {
            var parentKey = member.getAttribute('data-member-of') || '';
            if (parentKey === '') {
                return;
            }
            if (!membersByCluster[parentKey]) {
                membersByCluster[parentKey] = [];
            }
            membersByCluster[parentKey].push(member);
        });
        stage.querySelectorAll('.cms-map__marker--cluster').forEach(function (cluster) {
            var clusterKey = cluster.getAttribute('data-cluster');
            if (!clusterKey) {
                return;
            }
            var memberList = membersByCluster[clusterKey] || [];
            if (memberList.length === 0) {
                return;
            }
            var groups = groupMembers(memberList, pxPerStage);
            var groupSignature = groups.map(function (group) {
                return group.items.map(function (item) {
                    return item.index;
                }).join(',');
            }).join('|');
            var state = groupStates.get(cluster);
            if (!state) {
                state = { signature: null, dynamic: [], visible: [] };
                groupStates.set(cluster, state);
            }
            if (!force && state.signature === groupSignature) {
                return;
            }
            state.signature = groupSignature;
            removeDynamicGroups(state, viewer);
            state.visible.forEach(function (marker) {
                removeMarkerOverlay(viewer, marker, pool);
                marker.classList.remove('is-visible');
            });
            state.visible = [];
            memberList.forEach(function (member) {
                member.classList.remove('is-visible');
            });
            if (groups.length <= 1) {
                if (!attachedMarkers.has(cluster)) {
                    addMarkerOverlay(viewer, cluster);
                }
                cluster.classList.remove('is-ungrouped');
                return;
            }
            closeCluster(cluster);
            removeMarkerOverlay(viewer, cluster, pool);
            cluster.classList.add('is-ungrouped');
            groups.forEach(function (group) {
                if (group.items.length === 1) {
                    var member = group.items[0].el;
                    member.classList.add('is-visible');
                    if (addMarkerOverlay(viewer, member)) {
                        state.visible.push(member);
                    }
                    return;
                }
                var marker = addDynamicGroup(cluster, group, viewer);
                if (marker) {
                    state.dynamic.push(marker);
                }
            });
        });
        updateVisibleOverlays(stage, true);
    }

    function updateGroups(force) {
        document.querySelectorAll('.cms-map__stage').forEach(function (stage) {
            updateStageGroups(stage, force);
        });
    }

    function initStage(stage) {
        if (!stage || stage.getAttribute('data-viewer-ready') === '1') {
            return;
        }
        if (stage.offsetParent === null) {
            return;
        }
        var viewerEl = stage.querySelector('.cms-map__viewer');
        if (!viewerEl || viewerEl.getAttribute('data-viewer-loaded') === '1') {
            return;
        }
        var key = layerKey(stage);
        var source = SOURCES[key] || SOURCES['0'];
        var margins = VIEWPORT_MARGINS[key] || VIEWPORT_MARGINS['0'];
        viewerEl.setAttribute('data-viewer-loaded', '1');

        var viewer = window.OpenSeadragon({
            element: viewerEl,
            prefixUrl: '',
            tileSources: source.tileSource,
            showNavigationControl: false,
            showNavigator: false,
            showFullPageControl: false,
            showRotationControl: false,
            showSequenceControl: false,
            viewportMargins: margins,
            animationTime: 0.35,
            zoomPerScroll: 1.18,
            minZoomImageRatio: 1,
            maxZoomPixelRatio: 12,
            visibilityRatio: 1,
            constrainDuringPan: true,
            gestureSettingsMouse: {
                dragToPan: true,
                scrollToZoom: true,
                clickToZoom: false,
                dblClickToZoom: false,
                pinchToZoom: false,
                zoomToRefPoint: true,
                flickEnabled: false
            },
            gestureSettingsTouch: {
                dragToPan: true,
                scrollToZoom: false,
                clickToZoom: false,
                dblClickToZoom: false,
                pinchToZoom: true,
                zoomToRefPoint: true,
                flickEnabled: true
            }
        });
        viewers[key] = viewer;

        var controls = document.createElement('div');
        controls.className = 'cms-map__zoom';
        controls.setAttribute('role', 'group');
        controls.setAttribute('aria-label', 'Map zoom');
        var minus = makeButton('\u2212', 'Zoom out');
        var plus = makeButton('+', 'Zoom in');
        var reset = makeButton('Reset', 'Reset map zoom');
        controls.appendChild(minus);
        controls.appendChild(plus);
        controls.appendChild(reset);
        stage.appendChild(controls);
        var buttons = { minus: minus, plus: plus, reset: reset };

        function updateButtons() {
            var zoom = viewer.viewport.getZoom();
            var home = viewer.viewport.getHomeZoom();
            var atHome = zoom <= home + 0.0001;
            var atMax = zoom >= home * MAX_SCALE - 0.0001;
            if (buttons.minus.disabled !== atHome) {
                buttons.minus.disabled = atHome;
                buttons.reset.disabled = atHome;
            }
            if (buttons.plus.disabled !== atMax) {
                buttons.plus.disabled = atMax;
            }
            if (stage.classList.contains('is-zoomed') === atHome) {
                stage.classList.toggle('is-zoomed', !atHome);
            }
            queueStageGroups(stage);
        }

        plus.addEventListener('click', function () {
            viewer.viewport.zoomBy(STEP);
        });
        minus.addEventListener('click', function () {
            viewer.viewport.zoomBy(1 / STEP);
        });
        reset.addEventListener('click', function () {
            viewer.viewport.goHome();
        });

        viewer.addHandler('open-failed', function () {
            showStaticFallback(stage);
        });
        viewer.addHandler('open', function () {
            var pool = stage.querySelector('.cms-map__marker-pool');
            if (pool) {
                attachMarkers(viewer, Array.prototype.slice.call(pool.querySelectorAll('.cms-map__marker')));
            }

            var homeZoom = viewer.viewport.getHomeZoom();
            viewer.viewport.minZoomLevel = homeZoom;
            viewer.viewport.maxZoomLevel = homeZoom * MAX_SCALE;
            if (savedBounds[key]) {
                var bounds = savedBounds[key];
                viewer.viewport.fitBounds(new window.OpenSeadragon.Rect(bounds[0], bounds[1], bounds[2], bounds[3]), true);
            } else {
                viewer.viewport.goHome(true);
            }
            viewer.viewport.applyConstraints(true);
            stage.setAttribute('data-viewer-ready', '1');
            updateButtons();
            updateStageGroups(stage, true);
            notifyClusters();
        });
        viewer.addHandler('animation', function () {
            updateButtons();
            notifyClusters();
        });
        viewer.addHandler('update-viewport', function () {
            updateButtons();
            notifyClusters();
        });
    }

    function initVisible(root) {
        (root || document).querySelectorAll('.cms-map__stage').forEach(initStage);
    }

    function snapshotBounds() {
        var out = {};
        Object.keys(viewers).forEach(function (key) {
            try {
                var bounds = viewers[key].viewport.getBounds(true);
                out[key] = [bounds.x, bounds.y, bounds.width, bounds.height];
            } catch (error) {
                /* viewer may not be ready yet */
            }
        });
        return out;
    }

    function destroyViewers() {
        Object.keys(viewers).forEach(function (key) {
            try {
                viewers[key].destroy();
            } catch (error) {
                /* viewer may already be torn down */
            }
        });
        viewers = {};
    }

    window.__cmsMapViewerBeforeSwap = function () {
        var bounds = snapshotBounds();
        destroyViewers();
        return bounds;
    };

    window.__cmsMapViewerInit = function (root, bounds) {
        if (bounds) {
            savedBounds = bounds;
        }
        initVisible(root);
    };

    window.__cmsMapViewerReopen = function (root, key, memberOf) {
        if (!key) {
            return false;
        }
        var candidates = Array.prototype.slice.call(root.querySelectorAll('[data-cluster="' + key + '"]'));
        var target = candidates.find(function (marker) {
            return !marker.classList.contains('cms-map__marker--cluster');
        }) || candidates[0] || null;
        if (!target && memberOf) {
            target = root.querySelector('.cms-map__marker--dynamic[data-member-of="' + memberOf + '"]');
        }
        if (!target) {
            return false;
        }
        target.classList.add('is-open');
        var toggle = target.querySelector('.cms-map__marker-btn');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'true');
        }
        if (typeof window.__cmsMapClustersRefresh === 'function') {
            window.__cmsMapClustersRefresh();
        }
        return true;
    };

    window.__cmsMapViewerUpdate = function (root, nextRoot) {
        var nextLayers = {};
        nextRoot.querySelectorAll('.cms-map__layer[data-layer]').forEach(function (layer) {
            nextLayers[layer.getAttribute('data-layer')] = layer;
        });
        root.querySelectorAll('.cms-map__stage').forEach(function (stage) {
            var nextLayer = nextLayers[layerKey(stage)];
            if (!nextLayer) {
                return;
            }
            var nextPool = nextLayer.querySelector('.cms-map__marker-pool');
            var markers = nextPool
                ? Array.prototype.slice.call(nextPool.querySelectorAll('.cms-map__marker'))
                : [];
            replaceMarkers(stage, markers);
            updateStageGroups(stage, true);
        });
        notifyClusters();
    };

    document.addEventListener('change', function (event) {
        if (!event.target || !event.target.classList || !event.target.classList.contains('cms-map__radio')) {
            return;
        }
        initVisible(document);
        window.requestAnimationFrame(function () {
            Object.keys(viewers).forEach(function (key) {
                var viewer = viewers[key];
                var stage = viewer && viewer.container ? viewer.container.closest('.cms-map__stage') : null;
                if (stage && stage.offsetParent !== null) {
                    viewer.forceResize();
                    updateStageGroups(stage, true);
                }
            });
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initVisible(document);
        });
    } else {
        initVisible(document);
    }
})();
