/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Resolves the saved appearance preference into the data-theme
 * attribute the stylesheets read. The layout prints the admin's
 * choice as data-theme-preference on <html>: light and dark are used
 * as they are, and system follows the device's prefers-color-scheme,
 * including when the device setting changes. Nothing runs when the
 * attribute is absent, so pages without a preference stay light.
 */

(function () {
    var root = document.documentElement;
    if (root.classList) {
        root.classList.add('js');
    }
    var preference = (root.getAttribute('data-theme-preference') || '').toLowerCase();
    if (!preference) {
        return;
    }

    var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    var apply = function () {
        var theme = preference;
        if (theme !== 'light' && theme !== 'dark') {
            theme = media && media.matches ? 'dark' : 'light';
        }
        root.dataset.theme = theme;
    };

    apply();

    if (preference !== 'system' || !media) {
        return;
    }

    if (typeof media.addEventListener === 'function') {
        media.addEventListener('change', apply);
    } else if (typeof media.addListener === 'function') {
        media.addListener(apply);
    }
}());
