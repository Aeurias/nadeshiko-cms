/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Boards tabs: the board anchors upgraded to a tablist so /boards
 * shows one board at a time instead of one long page. Without
 * JavaScript the anchors still jump to every board.
 */

(function () {
    var tabBar = document.querySelector('[data-board-tabs]');
    if (!tabBar) {
        return;
    }

    var tabs = Array.prototype.slice.call(tabBar.querySelectorAll('a[href^="#"]'));
    var panels = tabs.map(function (tab) {
        return document.getElementById(tab.getAttribute('href').slice(1));
    });
    if (tabs.length === 0 || panels.some(function (panel) { return panel === null; })) {
        return;
    }

    tabBar.setAttribute('role', 'tablist');
    tabs.forEach(function (tab, index) {
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', panels[index].id);
        panels[index].setAttribute('role', 'tabpanel');
        panels[index].setAttribute('aria-labelledby', tab.id);
    });

    var select = function (index, updateHash) {
        tabs.forEach(function (tab, tabIndex) {
            var active = tabIndex === index;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.setAttribute('tabindex', active ? '0' : '-1');
            panels[tabIndex].hidden = !active;
        });
        window.__cmsResponsiveRefresh?.();
        if (updateHash && window.history && window.history.replaceState) {
            window.history.replaceState(null, '', '#' + panels[index].id);
        }
    };

    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function (event) {
            event.preventDefault();
            select(index, true);
        });
        tab.addEventListener('keydown', function (event) {
            var next = null;
            if (event.key === 'ArrowRight') {
                next = (index + 1) % tabs.length;
            } else if (event.key === 'ArrowLeft') {
                next = (index - 1 + tabs.length) % tabs.length;
            } else if (event.key === 'Home') {
                next = 0;
            } else if (event.key === 'End') {
                next = tabs.length - 1;
            }
            if (next !== null) {
                event.preventDefault();
                select(next, true);
                tabs[next].focus();
            }
        });
    });

    var start = tabs.findIndex(function (tab) {
        return tab.getAttribute('href') === window.location.hash;
    });
    select(start === -1 ? 0 : start, false);
}());
