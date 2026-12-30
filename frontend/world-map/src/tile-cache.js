/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */
export function chooseEvictionKey(textures, protectedLevel) {
    var oldestKey = null;
    var oldestTime = Infinity;
    var fallbackKey = null;
    var fallbackTime = Infinity;
    textures.forEach(function (value, key) {
        if (value.used < fallbackTime) {
            fallbackTime = value.used;
            fallbackKey = key;
        }
        if (value.level <= protectedLevel) {
            return;
        }
        if (value.used < oldestTime) {
            oldestTime = value.used;
            oldestKey = key;
        }
    });
    return oldestKey || fallbackKey;
}
