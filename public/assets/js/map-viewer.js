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

    function layerKey(stage) {
        var figure = stage.closest('.cms-map__layer');
        return figure ? (figure.getAttribute('data-layer') || '0') : '0';
    }

    function notifyClusters() {
        if (clusterFrame !== null) {
            return;
        }
        clusterFrame = window.requestAnimationFrame(function () {
            clusterFrame = null;
            if (typeof window.__cmsMapClustersRefresh === 'function') {
                window.__cmsMapClustersRefresh();
            }
        });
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
        ['pointerdown', 'mousedown', 'touchstart', 'click'].forEach(function (type) {
            marker.addEventListener(type, function (event) {
                event.stopPropagation();
            });
        });
    }

    function attachMarkers(viewer, markers) {
        var item = viewer.world.getItemAt(0);
        var contentSize = item.getContentSize();
        markers.forEach(function (marker) {
            var fx = parseFloat(marker.getAttribute('data-fx'));
            var fy = parseFloat(marker.getAttribute('data-fy'));
            if (!isFinite(fx) || !isFinite(fy)) {
                return;
            }
            protectMarker(marker);
            var imagePoint = new window.OpenSeadragon.Point(fx * contentSize.x, fy * contentSize.y);
            viewer.addOverlay(
                marker,
                item.imageToViewportCoordinates(imagePoint.x, imagePoint.y),
                window.OpenSeadragon.Placement.CENTER
            );
        });
    }

    function replaceMarkers(stage, markers) {
        var key = layerKey(stage);
        var viewer = viewers[key];
        var pool = stage.querySelector('.cms-map__marker-pool');
        if (stage.getAttribute('data-viewer-ready') === '1' && viewer && viewer.world.getItemCount() > 0) {
            stage.querySelectorAll('.cms-map__marker').forEach(function (marker) {
                var wrapper = marker.closest('.openseadragon-overlay-wrapper');
                viewer.removeOverlay(marker);
                if (wrapper && wrapper.parentNode) {
                    wrapper.parentNode.removeChild(wrapper);
                }
            });
            attachMarkers(viewer, markers);
        } else if (pool) {
            pool.replaceChildren();
            markers.forEach(function (marker) {
                pool.appendChild(marker);
            });
        }
    }

    function memberPoint(member) {
        var fx = parseFloat(member.getAttribute('data-fx'));
        var fy = parseFloat(member.getAttribute('data-fy'));
        if (!isFinite(fx) || !isFinite(fy)) {
            return null;
        }
        return { fx: fx, fy: fy, x: fx * 966, y: fy * 732 };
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
        var item = viewer.world.getItemAt(0);
        if (!item) {
            return null;
        }
        var contentSize = item.getContentSize();
        var sumX = 0;
        var sumY = 0;
        var alliance = false;
        var horde = false;
        var bots = 0;
        var names = [];
        var rows = [];
        var guids = [];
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
            var memberRow = member.querySelector('.cms-map__tip .cms-map__tip-player');
            if (!memberRow) {
                return;
            }
            var row = document.createElement(member.tagName === 'A' ? 'a' : 'span');
            row.className = 'cms-map__tip-player';
            if (member.tagName === 'A') {
                row.setAttribute('href', member.getAttribute('href'));
            }
            Array.prototype.slice.call(memberRow.childNodes).forEach(function (node) {
                row.appendChild(node.cloneNode(true));
            });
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
        var stage = cluster.closest('.cms-map__stage');
        if (stage && stage.getAttribute('data-link-characters') === '1') {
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
        protectMarker(marker);
        var imagePoint = new window.OpenSeadragon.Point(fx * contentSize.x, fy * contentSize.y);
        viewer.addOverlay(
            marker,
            item.imageToViewportCoordinates(imagePoint.x, imagePoint.y),
            window.OpenSeadragon.Placement.CENTER
        );
        return marker;
    }

    function removeDynamicGroups(state, viewer) {
        state.dynamic.forEach(function (marker) {
            try {
                viewer.removeOverlay(marker);
            } catch (error) {
                /* overlay may already be gone */
            }
            var wrapper = marker.closest('.openseadragon-overlay-wrapper');
            if (wrapper && wrapper.parentNode) {
                wrapper.parentNode.removeChild(wrapper);
            }
        });
        state.dynamic = [];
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
            return;
        }
        stage.setAttribute('data-group-state', signature);

        var pxPerStage = (stage.clientWidth / 966) * factor;
        var members = Array.prototype.slice.call(stage.querySelectorAll('.cms-map__marker--member'));
        stage.querySelectorAll('.cms-map__marker--cluster').forEach(function (cluster) {
            var clusterKey = cluster.getAttribute('data-cluster');
            if (!clusterKey) {
                return;
            }
            var memberList = members.filter(function (member) {
                return member.getAttribute('data-member-of') === clusterKey;
            });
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
                state = { signature: null, dynamic: [] };
                groupStates.set(cluster, state);
            }
            if (!force && state.signature === groupSignature) {
                return;
            }
            state.signature = groupSignature;
            removeDynamicGroups(state, viewer);
            memberList.forEach(function (member) {
                member.classList.remove('is-visible');
            });
            if (groups.length <= 1) {
                cluster.classList.remove('is-ungrouped');
                return;
            }
            closeCluster(cluster);
            cluster.classList.add('is-ungrouped');
            groups.forEach(function (group) {
                if (group.items.length === 1) {
                    group.items[0].el.classList.add('is-visible');
                    return;
                }
                var marker = addDynamicGroup(cluster, group, viewer);
                if (marker) {
                    state.dynamic.push(marker);
                }
            });
        });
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
            buttons.minus.disabled = atHome;
            buttons.reset.disabled = atHome;
            buttons.plus.disabled = zoom >= home * MAX_SCALE - 0.0001;
            stage.classList.toggle('is-zoomed', !atHome);
            updateStageGroups(stage, false);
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
