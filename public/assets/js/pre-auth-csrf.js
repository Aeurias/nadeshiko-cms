/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Mirrors the current pre-auth CSRF cookie into open auth forms, so
 * concurrent first loads of an auth page still submit a token that
 * matches the cookie the browser kept.
 */

(function () {
    var cookiePrefix = '__Host-wow-csrf=';

    function currentCookieValue() {
        var cookies = document.cookie ? document.cookie.split('; ') : [];
        for (var index = 0; index < cookies.length; index += 1) {
            if (cookies[index].indexOf(cookiePrefix) === 0) {
                return cookies[index].slice(cookiePrefix.length);
            }
        }

        return '';
    }

    function sync() {
        var value = currentCookieValue();
        if (!value) {
            return;
        }

        var inputs = document.querySelectorAll('form input[name="_csrf"]');
        Array.prototype.forEach.call(inputs, function (input) {
            if (input.value && input.value.indexOf('.') === -1) {
                return;
            }

            input.value = value;
        });
    }

    sync();
    document.addEventListener('submit', sync, true);
}());
