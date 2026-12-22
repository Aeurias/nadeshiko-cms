/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Decodes every BLP in a World of Warcraft client's Interface\Icons
 * folder to raw RGBA files plus a manifest, ready for
 * scripts/convert-armory-icons.py. Usage:
 *   node scripts/dump-icons.mjs <icons-dir> <output-dir>
 */
import { readdirSync, readFileSync, writeFileSync, mkdirSync } from "node:fs";
import { join, parse } from "node:path";
import { parseBlp } from "@roboto_/wotlk-viewer-core";

const [iconsDir, outDir] = process.argv.slice(2);
if (!iconsDir || !outDir) {
    console.error("usage: node scripts/dump-icons.mjs <icons-dir> <output-dir>");
    process.exit(1);
}

mkdirSync(outDir, { recursive: true });
const manifest = [];
let failed = 0;
for (const entry of readdirSync(iconsDir)) {
    if (!entry.toLowerCase().endsWith(".blp")) {
        continue;
    }
    const name = parse(entry).name.toLowerCase();
    try {
        const image = parseBlp(readFileSync(join(iconsDir, entry)).buffer);
        writeFileSync(join(outDir, `${name}.rgba`), image.data);
        manifest.push({ name, width: image.width, height: image.height });
    } catch (error) {
        failed += 1;
        console.error(`skip ${entry}: ${error.message}`);
    }
}

writeFileSync(join(outDir, "manifest.json"), JSON.stringify(manifest));
console.log(`dumped ${manifest.length} icons, ${failed} failed`);
