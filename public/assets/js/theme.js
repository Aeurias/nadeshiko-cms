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

    function isExplicitTheme(preference) {
        return preference === 'light' || preference === 'dark';
    }

    function systemTheme(media) {
        return media && media.matches ? 'dark' : 'light';
    }

    function resolveTheme(preference, media) {
        if (isExplicitTheme(preference)) {
            return preference;
        }
        return systemTheme(media);
    }

    function listenThemeChange(media, apply) {
        if (!media) {
            return;
        }
        if (typeof media.addEventListener === 'function') {
            media.addEventListener('change', apply);
            return;
        }
        if (typeof media.addListener === 'function') {
            media.addListener(apply);
        }
    }

    function readPreference() {
        return (root.getAttribute('data-theme-preference') || '').toLowerCase();
    }

    function themeMedia() {
        return window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    }

    function initTheme() {
        var preference = readPreference();
        if (!preference) {
            return;
        }
        var media = themeMedia();
        var apply = function () {
            root.dataset.theme = resolveTheme(preference, media);
        };
        apply();
        if (preference !== 'system') {
            return;
        }
        listenThemeChange(media, apply);
    }

    initTheme();
}());
