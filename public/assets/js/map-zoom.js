/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Zoom and pan for the world map stages. The pan layer grows in
 * percentages so the percentage-placed markers stay aligned while
 * the background sheet is drawn from its high-resolution source.
 */
(function () {
    var MIN_SCALE = 1;
    var MAX_SCALE = 6;
    var STEP = 1.25;
    var states = {};

    function layerKey(stage) {
        var figure = stage.closest('.cms-map__layer');
        return figure ? (figure.getAttribute('data-layer') || '0') : '0';
    }

    function notifyClusters() {
        if (typeof window.__cmsMapClustersRefresh === 'function') {
            window.__cmsMapClustersRefresh();
        }
    }

    function clamp(stage, state) {
        var rect = stage.getBoundingClientRect();
        if (rect.width === 0 || rect.height === 0) {
            return;
        }
        if (state.scale <= MIN_SCALE) {
            state.scale = MIN_SCALE;
            state.tx = 0;
            state.ty = 0;
            return;
        }
        var minX = rect.width * (1 - state.scale);
        var minY = rect.height * (1 - state.scale);
        state.tx = Math.max(minX, Math.min(0, state.tx));
        state.ty = Math.max(minY, Math.min(0, state.ty));
    }

    function apply(stage, pan, state, buttons) {
        pan.style.width = (state.scale * 100) + '%';
        pan.style.height = (state.scale * 100) + '%';
        pan.style.left = state.tx + 'px';
        pan.style.top = state.ty + 'px';
        stage.classList.toggle('is-zoomed', state.scale > MIN_SCALE);
        buttons.minus.disabled = state.scale <= MIN_SCALE + 0.001;
        buttons.reset.disabled = state.scale <= MIN_SCALE + 0.001;
        buttons.plus.disabled = state.scale >= MAX_SCALE - 0.001;
    }

    function zoomAt(stage, pan, state, buttons, factor, clientX, clientY) {
        var rect = stage.getBoundingClientRect();
        if (rect.width === 0 || rect.height === 0) {
            return;
        }
        var pointX = clientX - rect.left;
        var pointY = clientY - rect.top;
        var oldW = rect.width * state.scale;
        var oldH = rect.height * state.scale;
        var fx = oldW > 0 ? (pointX - state.tx) / oldW : 0.5;
        var fy = oldH > 0 ? (pointY - state.ty) / oldH : 0.5;
        var next = Math.max(MIN_SCALE, Math.min(MAX_SCALE, state.scale * factor));
        if (Math.abs(next - state.scale) < 0.001) {
            return;
        }
        state.scale = next;
        state.tx = pointX - fx * rect.width * next;
        state.ty = pointY - fy * rect.height * next;
        clamp(stage, state);
        apply(stage, pan, state, buttons);
        notifyClusters();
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

    function initStage(stage) {
        if (stage.getAttribute('data-zoom-ready') === '1') {
            return;
        }
        var pan = stage.querySelector('.cms-map__pan');
        if (!pan) {
            return;
        }
        stage.setAttribute('data-zoom-ready', '1');
        var key = layerKey(stage);
        var state = states[key] || { scale: MIN_SCALE, tx: 0, ty: 0 };
        states[key] = state;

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

        var suppressClick = false;
        var drag = null;

        function sync() {
            clamp(stage, state);
            apply(stage, pan, state, buttons);
        }

        function zoomCentre(factor) {
            var rect = stage.getBoundingClientRect();
            zoomAt(stage, pan, state, buttons, factor, rect.left + rect.width / 2, rect.top + rect.height / 2);
        }

        plus.addEventListener('click', function () {
            zoomCentre(STEP);
        });
        minus.addEventListener('click', function () {
            zoomCentre(1 / STEP);
        });
        reset.addEventListener('click', function () {
            state.scale = MIN_SCALE;
            state.tx = 0;
            state.ty = 0;
            sync();
            notifyClusters();
        });

        stage.addEventListener('wheel', function (event) {
            if (event.deltaY === 0) {
                return;
            }
            var zoomIn = event.deltaY < 0;
            if (!zoomIn && state.scale <= MIN_SCALE) {
                return;
            }
            event.preventDefault();
            var factor = Math.exp(-event.deltaY * 0.0015);
            factor = Math.max(0.5, Math.min(2, factor));
            zoomAt(stage, pan, state, buttons, factor, event.clientX, event.clientY);
        }, { passive: false });

        stage.addEventListener('pointerdown', function (event) {
            if (event.pointerType === 'mouse' && event.button !== 0) {
                return;
            }
            if (event.target.closest('.cms-map__zoom')) {
                return;
            }
            if (state.scale <= MIN_SCALE) {
                return;
            }
            drag = {
                id: event.pointerId,
                x: event.clientX,
                y: event.clientY,
                tx: state.tx,
                ty: state.ty,
                moved: false,
                captured: false
            };
        });

        stage.addEventListener('pointermove', function (event) {
            if (!drag || drag.id !== event.pointerId) {
                return;
            }
            var dx = event.clientX - drag.x;
            var dy = event.clientY - drag.y;
            if (!drag.moved && Math.abs(dx) + Math.abs(dy) < 4) {
                return;
            }
            if (!drag.captured) {
                drag.moved = true;
                drag.captured = true;
                try {
                    stage.setPointerCapture(event.pointerId);
                } catch (error) {
                    /* pointer capture is unavailable on some synthetic pointers */
                }
            }
            stage.classList.add('is-panning');
            state.tx = drag.tx + dx;
            state.ty = drag.ty + dy;
            clamp(stage, state);
            apply(stage, pan, state, buttons);
            event.preventDefault();
        });

        function endDrag(event) {
            if (!drag || event.pointerId !== drag.id) {
                return;
            }
            var moved = drag.moved;
            var captured = drag.captured;
            drag = null;
            stage.classList.remove('is-panning');
            if (captured) {
                try {
                    stage.releasePointerCapture(event.pointerId);
                } catch (error) {
                    /* pointer capture may already be released */
                }
            }
            if (moved) {
                notifyClusters();
                suppressClick = true;
                window.setTimeout(function () {
                    suppressClick = false;
                }, 0);
            }
        }

        stage.addEventListener('pointerup', endDrag);
        stage.addEventListener('pointercancel', endDrag);

        stage.addEventListener('click', function (event) {
            if (suppressClick) {
                event.preventDefault();
                event.stopPropagation();
                suppressClick = false;
            }
        }, true);

        stage.__cmsMapZoomSync = sync;
        sync();
    }

    function init() {
        document.querySelectorAll('.cms-map__stage').forEach(initStage);
    }

    window.__cmsMapZoomRefresh = init;

    window.addEventListener('resize', function () {
        document.querySelectorAll('.cms-map__stage[data-zoom-ready]').forEach(function (stage) {
            if (stage.__cmsMapZoomSync) {
                stage.__cmsMapZoomSync();
            }
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
