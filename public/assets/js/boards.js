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
    function nextBoardTab(key, index, count) {
        if (window.CmsTabNavigation && typeof window.CmsTabNavigation.target === 'function') {
            return window.CmsTabNavigation.target(key, index, count, false);
        }
        if (key === 'ArrowRight') return (index + 1) % count;
        if (key === 'ArrowLeft') return (index - 1 + count) % count;
        if (key === 'Home') return 0;
        if (key === 'End') return count - 1;
        return null;
    }

    function updateBoardHash(id) {
        if (!window.history || !window.history.replaceState) {
            return;
        }
        window.history.replaceState(null, '', '#' + id);
    }

    function selectBoardTab(tabs, panels, index, updateHash) {
        tabs.forEach(function (tab, tabIndex) {
            var active = tabIndex === index;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.setAttribute('tabindex', active ? '0' : '-1');
            panels[tabIndex].hidden = !active;
        });
        window.__cmsResponsiveRefresh?.();
        if (updateHash) {
            updateBoardHash(panels[index].id);
        }
    }

    function bindBoardTab(tab, index, tabs, panels) {
        tab.addEventListener('click', function (event) {
            event.preventDefault();
            selectBoardTab(tabs, panels, index, true);
        });
        tab.addEventListener('keydown', function (event) {
            var next = nextBoardTab(event.key, index, tabs.length);
            if (next === null) {
                return;
            }
            event.preventDefault();
            selectBoardTab(tabs, panels, next, true);
            tabs[next].focus();
        });
    }

    function setupBoardTablist(tabBar, tabs, panels) {
        tabBar.setAttribute('role', 'tablist');
        tabs.forEach(function (tab, index) {
            var panel = panels[index];
            tab.setAttribute('aria-controls', panel.id);
            tab.setAttribute('role', 'tab');
            panel.setAttribute('aria-labelledby', tab.id);
            panel.setAttribute('role', 'tabpanel');
            bindBoardTab(tab, index, tabs, panels);
        });
    }

    function validBoardTabs(tabs, panels) {
        return tabs.length > 0 && panels.every(function (panel) {
            return panel !== null;
        });
    }

    function initialBoardIndex(tabs) {
        return tabs.findIndex(function (tab) {
            return tab.getAttribute('href') === window.location.hash;
        });
    }

    function initBoardTabs() {
        var tabBar = document.querySelector('[data-board-tabs]');
        if (!tabBar) {
            return;
        }
        var tabs = Array.prototype.slice.call(tabBar.querySelectorAll('a[href^="#"]'));
        var panels = tabs.map(function (tab) {
            return document.getElementById(tab.getAttribute('href').slice(1));
        });
        if (!validBoardTabs(tabs, panels)) {
            return;
        }
        setupBoardTablist(tabBar, tabs, panels);
        var start = initialBoardIndex(tabs);
        selectBoardTab(tabs, panels, start === -1 ? 0 : start, false);
    }

    initBoardTabs();
}());
