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
    var hovered = null;

    function setOpen(wrapper, open) {
        wrapper.classList.toggle(OPEN, open);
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

    function position(wrapper) {
        var tip = wrapper.querySelector('.cms-map__tip');
        var stage = wrapper.closest('.cms-map__stage');
        if (!tip || !stage) {
            return;
        }
        window.requestAnimationFrame(function () {
            var tipRect = tip.getBoundingClientRect();
            var stageRect = stage.getBoundingClientRect();
            wrapper.classList.toggle(
                BELOW,
                tipRect.height > 0 && tipRect.top < stageRect.top + 4
            );
            tipRect = tip.getBoundingClientRect();
            var shift = 0;
            if (tipRect.right > stageRect.right - 4) {
                shift = stageRect.right - 4 - tipRect.right;
            }
            if (tipRect.left + shift < stageRect.left + 4) {
                shift = stageRect.left + 4 - tipRect.left;
            }
            tip.style.transform = shift === 0
                ? ''
                : 'translateX(calc(-50% + ' + shift + 'px))';
        });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.cms-map__marker-btn');
        if (button) {
            var wrapper = button.closest('.cms-map__marker');
            if (wrapper) {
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
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var open = document.querySelector('.cms-map__marker.' + OPEN);
        if (!open) {
            return;
        }
        setOpen(open, false);
        var button = open.querySelector('.cms-map__marker-btn');
        if (button) {
            button.focus();
        }
    });

    document.addEventListener('mouseover', function (event) {
        var wrapper = event.target.closest('.cms-map__marker');
        if (!wrapper || wrapper === hovered || wrapper.contains(event.relatedTarget)) {
            return;
        }
        hovered = wrapper;
        position(wrapper);
    });

    document.addEventListener('focusin', function (event) {
        var wrapper = event.target.closest('.cms-map__marker');
        if (wrapper) {
            position(wrapper);
        }
    });

    window.__cmsMapClustersRefresh = function () {
        document.querySelectorAll('.cms-map__marker.' + OPEN + ', .cms-map__marker:hover, .cms-map__marker:focus-within').forEach(position);
    };
})();
