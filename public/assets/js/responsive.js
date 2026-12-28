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

    function findHeaderParts() {
        var header = document.querySelector('[data-cms-header]');
        if (!header) {
            return null;
        }
        var button = header.querySelector('.cms-header__menu-button');
        var menu = header.querySelector('.cms-header__menu');
        if (!button || !menu) {
            return null;
        }
        return { header: header, button: button, menu: menu };
    }

    function setHeaderOpen(parts, open) {
        parts.header.classList.toggle('is-open', open);
        parts.button.setAttribute('aria-expanded', open ? 'true' : 'false');
        parts.button.textContent = open ? 'Close' : 'Menu';
    }

    function headerIsOpen(parts) {
        return parts.header.classList.contains('is-open');
    }

    function bindHeaderButton(parts) {
        parts.button.removeAttribute('hidden');
        parts.button.setAttribute('aria-expanded', 'false');
        parts.button.addEventListener('click', function () {
            setHeaderOpen(parts, !headerIsOpen(parts));
        });
    }

    function bindHeaderDocument(parts) {
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || !headerIsOpen(parts)) {
                return;
            }
            setHeaderOpen(parts, false);
            parts.button.focus();
        });
        document.addEventListener('click', function (event) {
            if (headerIsOpen(parts) && !parts.header.contains(event.target)) {
                setHeaderOpen(parts, false);
            }
        });
    }

    function linkInMenuClick(event) {
        return Boolean(event.target.closest) && Boolean(event.target.closest('a'));
    }

    function bindHeaderMenu(parts) {
        parts.menu.addEventListener('click', function (event) {
            if (linkInMenuClick(event)) {
                setHeaderOpen(parts, false);
            }
        });
        window.addEventListener('hashchange', function () {
            setHeaderOpen(parts, false);
        });
    }

    function bindHeaderViewport(parts) {
        var desktop = window.matchMedia ? window.matchMedia('(min-width: 960px)') : null;
        if (!desktop || typeof desktop.addEventListener !== 'function') {
            return;
        }
        desktop.addEventListener('change', function (event) {
            if (event.matches) {
                setHeaderOpen(parts, false);
            }
        });
    }

    function initHeader() {
        var parts = findHeaderParts();
        if (!parts) {
            return;
        }
        bindHeaderButton(parts);
        bindHeaderDocument(parts);
        bindHeaderMenu(parts);
        bindHeaderViewport(parts);
    }

    function tableHeaders(table) {
        return Array.prototype.map.call(table.querySelectorAll('thead th'), function (cell) {
            return (cell.textContent || '').trim();
        });
    }

    function labelCell(cell, text) {
        if (cell.getAttribute('data-label') || !text) {
            return;
        }
        cell.setAttribute('data-label', text);
    }

    function markEmptyCell(cell) {
        if (cell.querySelector('*')) {
            return;
        }
        if ((cell.textContent || '').trim()) {
            return;
        }
        cell.classList.add('is-empty');
    }

    function processTableRow(row, headers) {
        var aligned = row.children.length === headers.length;
        Array.prototype.forEach.call(row.children, function (cell, index) {
            if (aligned) {
                labelCell(cell, headers[index]);
            }
            markEmptyCell(cell);
        });
    }

    function processStackedTable(table) {
        var headers = tableHeaders(table);
        if (headers.length < 2) {
            return;
        }
        table.classList.add('cms-table--stack');
        Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (row) {
            processTableRow(row, headers);
        });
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
        Array.prototype.forEach.call(document.querySelectorAll(selector), processStackedTable);
    }

    function tableCaptionText(table) {
        var caption = table.querySelector('caption');
        return caption ? (caption.textContent || '').trim() : '';
    }

    function tableLabel(wrapper) {
        var table = wrapper.querySelector('table');
        if (!table) {
            return 'Table';
        }
        var text = tableCaptionText(table);
        if (text) {
            return text;
        }
        return (table.getAttribute('aria-label') || 'Table').trim();
    }

    var scrollResizeTimer = null;
    var scrollListenerAdded = false;

    function updateAllScrollRegions() {
        var wrappers = document.querySelectorAll('.cms-table-wrap, .cms-status__table-wrap, .cms-home__table-wrap');
        Array.prototype.forEach.call(wrappers, updateScrollRegion);
    }

    function markScrollRegion(wrapper) {
        if (wrapper.hasAttribute('role') || wrapper.hasAttribute('aria-label')) {
            return;
        }
        wrapper.setAttribute('role', 'region');
        wrapper.setAttribute('aria-label', tableLabel(wrapper) + ' (scrolls horizontally)');
        wrapper.dataset.cmsScrollRegion = '1';
    }

    function clearScrollRegion(wrapper) {
        wrapper.removeAttribute('tabindex');
        wrapper.removeAttribute('role');
        wrapper.removeAttribute('aria-label');
        delete wrapper.dataset.cmsScrollRegion;
    }

    function updateScrollRegion(wrapper) {
        var overflowing = wrapper.scrollWidth > wrapper.clientWidth + 1;
        if (overflowing) {
            wrapper.setAttribute('tabindex', '0');
            markScrollRegion(wrapper);
            return;
        }
        if (wrapper.dataset.cmsScrollRegion === '1') {
            clearScrollRegion(wrapper);
        }
    }

    function initScrollRegions() {
        var wrappers = document.querySelectorAll('.cms-table-wrap, .cms-status__table-wrap, .cms-home__table-wrap');
        if (!wrappers.length) {
            return;
        }
        updateAllScrollRegions();
        if (scrollListenerAdded) {
            return;
        }
        scrollListenerAdded = true;
        window.addEventListener('resize', function () {
            window.clearTimeout(scrollResizeTimer);
            scrollResizeTimer = window.setTimeout(updateAllScrollRegions, 150);
        });
    }

    var smallScreen = window.matchMedia ? window.matchMedia('(max-width: 1023px)') : null;
    var smallScreenReady = false;

    function smallScreenActive() {
        return !smallScreen || smallScreen.matches;
    }

    function refreshSmallScreenLayout() {
        initStackedTables();
        initScrollRegions();
    }

    function initSmallScreen() {
        if (smallScreenReady || !smallScreenActive()) {
            return;
        }
        smallScreenReady = true;
        refreshSmallScreenLayout();
    }

    // Armory tab swaps and boards tab changes replace or unhide
    // tables after load; rerun the labelling and region measures.
    window.__cmsResponsiveRefresh = function () {
        if (!smallScreenActive()) {
            return;
        }
        smallScreenReady = true;
        refreshSmallScreenLayout();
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
