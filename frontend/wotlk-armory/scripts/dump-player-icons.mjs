/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Decodes the character-create class and race icon sheets from a World of
 * Warcraft client into raw RGBA files plus a manifest, ready for
 * scripts/convert-player-icons.py. Usage:
 *   node scripts/dump-player-icons.mjs <charactercreate-dir> <output-dir>
 */
import { existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { parseBlp } from "@roboto_/wotlk-viewer-core";

const [sourceDir, outDir] = process.argv.slice(2);
if (!sourceDir || !outDir) {
    console.error("usage: node scripts/dump-player-icons.mjs <charactercreate-dir> <output-dir>");
    process.exit(1);
}

const sheets = {
    classes: "UI-CHARACTERCREATE-CLASSES.BLP",
    races: "UI-CharacterCreate-Races.blp",
};

mkdirSync(outDir, { recursive: true });
const manifest = {};
for (const [key, fileName] of Object.entries(sheets)) {
    const path = join(sourceDir, fileName);
    if (!existsSync(path)) {
        console.error(`missing client texture: ${path}`);
        process.exit(1);
    }
    const image = parseBlp(readFileSync(path).buffer);
    writeFileSync(join(outDir, `${key}.rgba`), image.data);
    manifest[key] = { width: image.width, height: image.height };
    console.log(`dumped ${key}: ${image.width}x${image.height}`);
}
writeFileSync(join(outDir, "manifest.json"), JSON.stringify(manifest));
