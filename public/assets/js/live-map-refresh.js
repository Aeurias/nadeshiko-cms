/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Refresh the live map while it is being viewed: every minute the
 * page is fetched again and only the map stage is swapped in, so
 * the scroll position and the selected layer survive. Nothing is
 * fetched while the tab is hidden; the next tick is scheduled
 * instead. The interval comes from data-refresh-ms on the page
 * wrapper, defaulting to 60 seconds.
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

    var swap = function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var next = doc.querySelector('.cms-map__stage-area');
        if (!next) {
            return;
        }

        var checked = area.querySelector('.cms-map__radio:checked');
        var checkedId = checked ? checked.id : '';
        area.replaceWith(next);
        area = next;

        if (checkedId) {
            var keep = area.querySelector('#' + checkedId);
            if (keep) {
                keep.checked = true;
            }
        }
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
