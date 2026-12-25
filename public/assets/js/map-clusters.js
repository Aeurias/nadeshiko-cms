/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Grouped map markers: hovering previews the player list, and
 * clicking the dot latches the list open so one character can be
 * picked (rows link to the armory). Clicking the dot again, clicking
 * elsewhere, or pressing Escape closes it. A latched or hovered
 * list that would overflow the top of the stage flips below its
 * marker instead.
 */
(function () {
    var OPEN = 'is-open';
    var BELOW = 'is-below';
    var HOVER_INTENT = 'is-hover-intent';
    var LATCHING = 'is-latching';
    var HOVER_LATCH_MS = 750;
    var HOVER_CLOSE_MS = 180;
    document.documentElement.style.setProperty('--cms-map-hover-ms', HOVER_LATCH_MS + 'ms');
    var tipScroll = new WeakMap();
    var hoverWrapper = null;
    var openWrapper = null;
    var focusedWrapper = null;
    var hoverLatchTimer = null;
    var hoverCloseTimer = null;

    function scrollTip(tip, delta) {
        var max = tip.scrollHeight - tip.clientHeight;
        var state = tipScroll.get(tip);
        var base = state && state.frame ? state.target : tip.scrollTop;
        var target = Math.max(0, Math.min(max, base + delta));

        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            tip.scrollTop = target;
            return;
        }

        if (state && state.frame) {
            state.target = target;
            return;
        }

        state = { target: target, frame: 0 };
        tipScroll.set(tip, state);
        var step = function () {
            var distance = state.target - tip.scrollTop;
            if (Math.abs(distance) < 0.5) {
                tip.scrollTop = state.target;
                state.frame = 0;
                return;
            }
            tip.scrollTop += distance * 0.26;
            state.frame = window.requestAnimationFrame(step);
        };
        state.frame = window.requestAnimationFrame(step);
    }

    function setOpen(wrapper, open) {
        wrapper.classList.toggle(OPEN, open);
        if (open) {
            openWrapper = wrapper;
        } else if (openWrapper === wrapper) {
            openWrapper = null;
        }
        var button = wrapper.querySelector('.cms-map__marker-btn');
        if (button) {
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (open) {
            position(wrapper);
        }
    }

    function closeAll(except) {
        document.querySelectorAll('.cms-map__marker.' + OPEN).forEach(function (wrapper) {
            if (wrapper !== except) {
                setOpen(wrapper, false);
            }
        });
    }

    function isToggle(wrapper) {
        return !!wrapper.querySelector('.cms-map__marker-btn');
    }

    function clearHoverLatch() {
        if (hoverLatchTimer !== null) {
            window.clearTimeout(hoverLatchTimer);
            hoverLatchTimer = null;
        }
        if (hoverWrapper) {
            hoverWrapper.classList.remove(LATCHING);
        }
    }

    function clearHoverClose() {
        if (hoverCloseTimer !== null) {
            window.clearTimeout(hoverCloseTimer);
            hoverCloseTimer = null;
        }
    }

    function resetHoverIntent() {
        clearHoverLatch();
        clearHoverClose();
        if (hoverWrapper) {
            hoverWrapper.classList.remove(HOVER_INTENT);
            hoverWrapper.classList.remove(LATCHING);
            hoverWrapper = null;
        }
    }

    function enterToggle(wrapper, overTooltip) {
        if (!isToggle(wrapper)) {
            return;
        }
        if (hoverWrapper && hoverWrapper !== wrapper) {
            clearHoverLatch();
            clearHoverClose();
            hoverWrapper.classList.remove(HOVER_INTENT);
        }
        clearHoverClose();
        hoverWrapper = wrapper;
        wrapper.classList.add(HOVER_INTENT);
        if (overTooltip) {
            clearHoverLatch();
            return;
        }
        if (wrapper.classList.contains(OPEN)) {
            clearHoverLatch();
            return;
        }
        if (hoverLatchTimer === null) {
            wrapper.classList.add(LATCHING);
            hoverLatchTimer = window.setTimeout(function () {
                hoverLatchTimer = null;
                if (!wrapper.isConnected) {
                    return;
                }
                wrapper.classList.remove(LATCHING);
                wrapper.classList.remove(HOVER_INTENT);
                if (!wrapper.classList.contains(OPEN)) {
                    closeAll(wrapper);
                    setOpen(wrapper, true);
                }
            }, HOVER_LATCH_MS);
        }
    }

    function leaveToggle(wrapper) {
        if (!isToggle(wrapper) || hoverWrapper !== wrapper) {
            return;
        }
        clearHoverLatch();
        clearHoverClose();
        hoverCloseTimer = window.setTimeout(function () {
            hoverCloseTimer = null;
            wrapper.classList.remove(HOVER_INTENT);
            if (hoverWrapper === wrapper) {
                hoverWrapper = null;
            }
        }, HOVER_CLOSE_MS);
    }

    function ensureMemberTip(wrapper) {
        if (wrapper.querySelector('.cms-map__tip')) {
            return;
        }
        if (!wrapper.classList.contains('cms-map__marker--member')) {
            return;
        }
        var stage = wrapper.closest('.cms-map__stage');
        var linked = stage && stage.getAttribute('data-link-characters') === '1';
        var row = document.createElement('span');
        row.className = 'cms-map__tip-player';
        if (linked) {
            var name = document.createElement('strong');
            name.className = 'cms-map__tip-name';
            name.textContent = wrapper.getAttribute('data-name') || '';
            row.appendChild(name);
        }
        var meta = document.createElement('span');
        meta.className = 'cms-map__tip-meta';
        meta.textContent = wrapper.getAttribute('data-meta') || '';
        row.appendChild(meta);
        var tip = document.createElement('span');
        tip.className = 'cms-map__tip';
        tip.appendChild(row);
        wrapper.appendChild(tip);
    }

    function position(wrapper) {
        ensureMemberTip(wrapper);
        var tip = wrapper.querySelector('.cms-map__tip');
        var stage = wrapper.closest('.cms-map__stage');
        if (!tip || !stage) {
            return;
        }
        window.requestAnimationFrame(function () {
            tip.style.transform = '';
            wrapper.classList.remove(BELOW);
            var tipRect = tip.getBoundingClientRect();
            var stageRect = stage.getBoundingClientRect();
            if (tipRect.height === 0) {
                return;
            }
            if (tipRect.top < stageRect.top + 4) {
                wrapper.classList.add(BELOW);
                tipRect = tip.getBoundingClientRect();
            }
            var shiftX = 0;
            if (tipRect.right > stageRect.right - 4) {
                shiftX = stageRect.right - 4 - tipRect.right;
            }
            if (tipRect.left + shiftX < stageRect.left + 4) {
                shiftX = stageRect.left + 4 - tipRect.left;
            }
            var shiftY = 0;
            if (tipRect.bottom > stageRect.bottom - 4) {
                shiftY = stageRect.bottom - 4 - tipRect.bottom;
            }
            if (tipRect.top + shiftY < stageRect.top + 4) {
                shiftY = stageRect.top + 4 - tipRect.top;
            }
            if (shiftX !== 0 || shiftY !== 0) {
                tip.style.transform = 'translate(calc(-50% + ' + shiftX + 'px), ' + shiftY + 'px)';
            }
        });
    }

    // Capture so marker clicks are handled before the map viewer can cancel their default action.
    document.addEventListener('click', function (event) {
        var button = event.target.closest('.cms-map__marker-btn');
        if (button) {
            var wrapper = button.closest('.cms-map__marker');
            if (wrapper) {
                clearHoverLatch();
                resetHoverIntent();
                var open = !wrapper.classList.contains(OPEN);
                closeAll(wrapper);
                setOpen(wrapper, open);
            }
            return;
        }
        if (event.target.closest('a.cms-map__tip-player')) {
            return;
        }
        closeAll(null);
    }, true);

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var open = document.querySelector('.cms-map__marker.' + OPEN);
        if (!open) {
            return;
        }
        resetHoverIntent();
        setOpen(open, false);
        var button = open.querySelector('.cms-map__marker-btn');
        if (button) {
            button.focus();
        }
    });

    document.addEventListener('mouseover', function (event) {
        var wrapper = event.target.closest('.cms-map__marker');
        if (!wrapper || wrapper.contains(event.relatedTarget)) {
            return;
        }
        position(wrapper);
        enterToggle(wrapper, !!event.target.closest('.cms-map__tip'));
    });

    document.addEventListener('mouseout', function (event) {
        var wrapper = event.target.closest('.cms-map__marker');
        if (!wrapper || (event.relatedTarget && wrapper.contains(event.relatedTarget))) {
            return;
        }
        leaveToggle(wrapper);
    });

    document.addEventListener('focusin', function (event) {
        var wrapper = event.target.closest('.cms-map__marker');
        focusedWrapper = wrapper || null;
        if (wrapper) {
            position(wrapper);
        }
    });

    document.addEventListener('focusout', function (event) {
        if (focusedWrapper && focusedWrapper.contains(event.target)
            && !focusedWrapper.contains(event.relatedTarget)) {
            focusedWrapper = null;
        }
    });

    document.addEventListener('wheel', function (event) {
        var tip = event.target.closest('.cms-map__tip');
        if (!tip) {
            return;
        }
        var wrapper = tip.closest('.cms-map__marker');
        if (!wrapper) {
            return;
        }
        var visible = wrapper.classList.contains(OPEN)
            || wrapper.matches(':hover')
            || wrapper.contains(document.activeElement);
        if (!visible || tip.scrollHeight <= tip.clientHeight) {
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
        scrollTip(tip, delta * 0.35);
    }, { passive: false, capture: true });

    window.__cmsMapClustersHasActive = function () {
        return Boolean(openWrapper || hoverWrapper || focusedWrapper);
    };

    window.__cmsMapClustersRefresh = function () {
        if (openWrapper && openWrapper.isConnected) {
            position(openWrapper);
        }
        if (hoverWrapper && hoverWrapper.isConnected && hoverWrapper !== openWrapper) {
            position(hoverWrapper);
        }
        if (focusedWrapper && focusedWrapper.isConnected
            && focusedWrapper !== openWrapper && focusedWrapper !== hoverWrapper) {
            position(focusedWrapper);
        }
    };
})();
