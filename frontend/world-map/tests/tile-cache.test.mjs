/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */
import assert from "node:assert/strict";
import test from "node:test";
import { chooseEvictionKey } from "../src/tile-cache.js";

function cache(entries) {
    return new Map(entries.map(([key, used, level]) => [key, { used, level }]));
}

test("evicts the oldest unprotected tile first", () => {
    const textures = cache([
        ["11/0_0", 1, 11],
        ["13/1_1", 2, 13],
        ["13/2_2", 3, 13],
    ]);
    assert.equal(chooseEvictionKey(textures, 11), "13/1_1");
});

test("keeps home-level tiles over newer zoomed tiles", () => {
    const textures = cache([
        ["11/0_0", 1, 11],
        ["13/1_1", 2, 13],
    ]);
    assert.equal(chooseEvictionKey(textures, 11), "13/1_1");
});

test("falls back to the oldest tile when every tile is protected", () => {
    const textures = cache([
        ["11/0_0", 10, 11],
        ["11/1_0", 5, 11],
    ]);
    assert.equal(chooseEvictionKey(textures, 11), "11/1_0");
});
