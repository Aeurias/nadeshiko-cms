/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Refresh the live map while it is being viewed: every minute the
 * page is fetched again and the map markers are updated in place so
 * the OpenSeadragon viewer, zoom, pan, scroll position and selected
 * layer survive without a black reload. Nothing is fetched while the
 * tab is hidden; the next tick is scheduled instead. The interval
 * comes from data-refresh-ms on the page wrapper, defaulting to 60
 * seconds.
 */
(function () {
    var wrapper = document.querySelector('[data-refresh-ms]');
    var area = document.querySelector('.cms-map__stage-area');
    if (!area || typeof window.fetch !== 'function' || typeof window.DOMParser !== 'function') {
        return;
    }

    var interval = parseInt(wrapper ? wrapper.getAttribute('data-refresh-ms') : '', 10);
    if (!interval || interval < 500) {
        interval = 60000;
    }

    var schedule = function () {
        window.setTimeout(refresh, interval);
    };

    var updateTabCounts = function (next) {
        var counts = {};
        next.querySelectorAll('.cms-map__tab').forEach(function (label) {
            var forId = label.getAttribute('for');
            var count = label.querySelector('.cms-map__tab-count');
            if (forId && count) {
                counts[forId] = count.textContent;
            }
        });
        area.querySelectorAll('.cms-map__tab').forEach(function (label) {
            var forId = label.getAttribute('for');
            var count = label.querySelector('.cms-map__tab-count');
            if (count && Object.prototype.hasOwnProperty.call(counts, forId)) {
                count.textContent = counts[forId];
            }
        });
    };

    var reopenCluster = function (openKey, memberOf) {
        if (!openKey) {
            return;
        }
        if (typeof window.__cmsMapViewerReopen === 'function'
            && window.__cmsMapViewerReopen(area, openKey, memberOf)) {
            return;
        }
        var reopened = area.querySelector('[data-cluster="' + openKey + '"]');
        if (!reopened && memberOf) {
            reopened = area.querySelector('.cms-map__marker--dynamic[data-member-of="' + memberOf + '"]');
        }
        if (!reopened) {
            return;
        }
        reopened.classList.add('is-open');
        var toggle = reopened.querySelector('.cms-map__marker-btn');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'true');
        }
        if (typeof window.__cmsMapClustersRefresh === 'function') {
            window.__cmsMapClustersRefresh();
        }
    };

    var updateHeadCount = function (doc) {
        var nextSub = doc.querySelector('[role="status"]');
        var currentSub = document.querySelector('[role="status"]');
        if (nextSub && currentSub && currentSub.querySelectorAll('*').length === 0) {
            currentSub.textContent = nextSub.textContent;
        }
    };

    var swap = function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var next = doc.querySelector('.cms-map__stage-area');
        if (!next) {
            return;
        }

        var openMarker = area.querySelector('.cms-map__marker.is-open');
        var openKey = openMarker ? openMarker.getAttribute('data-cluster') : '';
        var openMemberOf = openMarker ? openMarker.getAttribute('data-member-of') : '';

        updateHeadCount(doc);
        if (typeof window.__cmsMapViewerUpdate === 'function') {
            updateTabCounts(next);
            window.__cmsMapViewerUpdate(area, next);
        } else {
            var checked = area.querySelector('.cms-map__radio:checked');
            var checkedId = checked ? checked.id : '';
            var mapState = typeof window.__cmsMapViewerBeforeSwap === 'function'
                ? window.__cmsMapViewerBeforeSwap()
                : null;
            area.replaceWith(next);
            area = next;
            if (checkedId) {
                var keep = area.querySelector('#' + checkedId);
                if (keep) {
                    keep.checked = true;
                }
            }
            if (typeof window.__cmsMapViewerInit === 'function') {
                window.__cmsMapViewerInit(area, mapState);
            }
        }

        reopenCluster(openKey, openMemberOf);
    };

    var refresh = function () {
        if (document.visibilityState !== 'visible') {
            schedule();
            return;
        }

        fetch(window.location.pathname, {
            credentials: 'same-origin',
            headers: { Accept: 'text/html' },
        })
            .then(function (response) {
                return response.ok ? response.text() : '';
            })
            .then(function (html) {
                if (html) {
                    swap(html);
                }
            })
            .catch(function () {})
            .then(schedule);
    };

    schedule();
})();
