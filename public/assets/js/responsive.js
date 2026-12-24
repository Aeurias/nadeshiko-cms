/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Small-screen behaviour: the header menu toggle, stacked table
 * labels and keyboard-scrollable table wrappers. Everything here is
 * additive; the layout and tables work without it.
 */

(function () {
    // The hiding rule in responsive.css keys off this class, set only
    // by this script: if it never loads, the menu stays expanded and
    // reachable instead of stranded hidden.
    document.documentElement.classList.add('responsive-ready');

    function initHeader() {
        var header = document.querySelector('[data-cms-header]');
        if (!header) {
            return;
        }

        var button = header.querySelector('.cms-header__menu-button');
        var menu = header.querySelector('.cms-header__menu');
        if (!button || !menu) {
            return;
        }
        button.removeAttribute('hidden');

        var setOpen = function (open) {
            header.classList.toggle('is-open', open);
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
            button.textContent = open ? 'Close' : 'Menu';
        };

        button.setAttribute('aria-expanded', 'false');
        button.addEventListener('click', function () {
            setOpen(!header.classList.contains('is-open'));
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && header.classList.contains('is-open')) {
                setOpen(false);
                button.focus();
            }
        });

        document.addEventListener('click', function (event) {
            if (header.classList.contains('is-open') && !header.contains(event.target)) {
                setOpen(false);
            }
        });

        menu.addEventListener('click', function (event) {
            if (event.target.closest && event.target.closest('a')) {
                setOpen(false);
            }
        });

        window.addEventListener('hashchange', function () {
            setOpen(false);
        });

        var desktop = window.matchMedia ? window.matchMedia('(min-width: 960px)') : null;
        if (desktop && typeof desktop.addEventListener === 'function') {
            desktop.addEventListener('change', function (event) {
                if (event.matches) {
                    setOpen(false);
                }
            });
        }
    }

    function initStackedTables() {
        var selector = [
            '.cms-sessions-table',
            '.cms-characters-table',
            '.cms-passkeys-table',
            '.cms-security-events-table',
            '.cms-armory-search-table',
            '.cms-armory-achievements-table'
        ].join(', ');

        Array.prototype.forEach.call(document.querySelectorAll(selector), function (table) {
            var headers = Array.prototype.map.call(table.querySelectorAll('thead th'), function (cell) {
                return (cell.textContent || '').trim();
            });
            if (headers.length < 2) {
                return;
            }

            table.classList.add('cms-table--stack');
            Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (row) {
                var aligned = row.children.length === headers.length;
                Array.prototype.forEach.call(row.children, function (cell, index) {
                    if (aligned && !cell.getAttribute('data-label') && headers[index]) {
                        cell.setAttribute('data-label', headers[index]);
                    }
                    if (!cell.querySelector('*') && !(cell.textContent || '').trim()) {
                        cell.classList.add('is-empty');
                    }
                });
            });
        });
    }

    function tableLabel(wrapper) {
        var table = wrapper.querySelector('table');
        if (!table) {
            return 'Table';
        }

        var caption = table.querySelector('caption');
        var text = caption ? (caption.textContent || '').trim() : '';
        if (!text) {
            text = (table.getAttribute('aria-label') || 'Table').trim();
        }
        return text;
    }

    var scrollListenerAdded = false;

    function initScrollRegions() {
        var wrappers = document.querySelectorAll('.cms-table-wrap, .cms-status__table-wrap, .cms-home__table-wrap');
        if (!wrappers.length) {
            return;
        }

        var update = function (wrapper) {
            var overflowing = wrapper.scrollWidth > wrapper.clientWidth + 1;
            var authored = wrapper.hasAttribute('role') || wrapper.hasAttribute('aria-label');
            if (overflowing) {
                wrapper.setAttribute('tabindex', '0');
                if (!authored) {
                    wrapper.setAttribute('role', 'region');
                    wrapper.setAttribute('aria-label', tableLabel(wrapper) + ' (scrolls horizontally)');
                    wrapper.dataset.cmsScrollRegion = '1';
                }
            } else if (wrapper.dataset.cmsScrollRegion === '1') {
                wrapper.removeAttribute('tabindex');
                wrapper.removeAttribute('role');
                wrapper.removeAttribute('aria-label');
                delete wrapper.dataset.cmsScrollRegion;
            }
        };

        var updateAll = function () {
            Array.prototype.forEach.call(wrappers, update);
        };

        updateAll();

        if (!scrollListenerAdded) {
            scrollListenerAdded = true;
            var timer = null;
            window.addEventListener('resize', function () {
                window.clearTimeout(timer);
                timer = window.setTimeout(updateAll, 150);
            });
        }
    }

    var smallScreen = window.matchMedia ? window.matchMedia('(max-width: 1023px)') : null;
    var smallScreenReady = false;

    function initSmallScreen() {
        if (smallScreenReady || (smallScreen && !smallScreen.matches)) {
            return;
        }
        smallScreenReady = true;
        initStackedTables();
        initScrollRegions();
    }

    // Armory tab swaps and boards tab changes replace or unhide
    // tables after load; rerun the labelling and region measures.
    window.__cmsResponsiveRefresh = function () {
        if (smallScreen && !smallScreen.matches) {
            return;
        }
        smallScreenReady = true;
        initStackedTables();
        initScrollRegions();
    };

    function init() {
        initHeader();
        initSmallScreen();
        if (smallScreen && typeof smallScreen.addEventListener === 'function') {
            smallScreen.addEventListener('change', function (event) {
                if (event.matches) {
                    initSmallScreen();
                }
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
