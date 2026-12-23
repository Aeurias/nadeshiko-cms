/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Exports the armory DBC tables from an extracted World of Warcraft
 * 3.3.5a client as the CSV files the CMS reads. Run it once per client:
 * the output is Blizzard data and is gitignored, never committed.
 *
 * Usage:
 *   node scripts/export-dbc.mjs <client-dir> [output-dir]
 *
 * <client-dir> is the extracted client tree (the one the 3D viewer
 * uses) or any directory containing DBFilesClient. The default
 * output is api/resources/armory/dbc in the repository.
 */
import { existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const REPO_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "..", "..", "..");

/*
 * Every entry maps the CSV header the CMS expects to the DBC column
 * holding it, plus whether that column is a string-block offset.
 * Indices were verified against build 12340 binaries by matching the
 * exported values row by row (see the DBC section of docs/armory-3d.md).
 */
export const TABLES = {
    Achievement: {
        file: "Achievement_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["Title_lang[0]", 4, true],
            ["Description_lang[0]", 21, true],
            ["Category", 38, false],
            ["Points", 39, false],
            ["IconID", 42, false],
        ],
    },
    Achievement_Category: {
        file: "AchievementCategory_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["ParentID", 1, false],
            ["Name_lang[0]", 2, true],
        ],
    },
    GlyphProperties: {
        file: "GlyphProperties_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["SpellID", 1, false],
        ],
    },
    ItemDisplayInfo: {
        file: "ItemDisplayInfo_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["InventoryIcon[0]", 5, true],
        ],
    },
    Item: {
        file: "Item_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["ClassID", 1, false],
            ["SubclassID", 2, false],
            ["DisplayInfoID", 5, false],
        ],
    },
    SpellIcon: {
        file: "SpellIcon_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["TextureFilename", 1, true],
        ],
    },
    Talent: {
        file: "Talent_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["TabID", 1, false],
            ["TierID", 2, false],
            ["ColumnIndex", 3, false],
            ["SpellRank[0]", 4, false],
            ["SpellRank[1]", 5, false],
            ["SpellRank[2]", 6, false],
            ["SpellRank[3]", 7, false],
            ["SpellRank[4]", 8, false],
            ["PrereqTalent[0]", 13, false],
            ["PrereqTalent[1]", 14, false],
            ["PrereqTalent[2]", 15, false],
            ["PrereqRank[0]", 16, false],
            ["PrereqRank[1]", 17, false],
            ["PrereqRank[2]", 18, false],
        ],
    },
    TalentTab: {
        file: "TalentTab_3.3.5_12340.csv",
        columns: [
            ["ID", 0, false],
            ["Name_lang[0]", 1, true],
            ["SpellIconID", 18, false],
            ["ClassMask", 20, false],
        ],
    },
    Spell: {
        file: "Spell_armory.csv",
        columns: [
            ["ID", 0, false],
            ["Name_lang[0]", 136, true],
            ["Description_lang[0]", 170, true],
            ["SpellIconID", 133, false],
            ["EffectBasePoints[0]", 80, false],
            ["EffectBasePoints[1]", 81, false],
            ["EffectBasePoints[2]", 82, false],
            ["EffectDieSides[0]", 74, false],
            ["EffectDieSides[1]", 75, false],
            ["EffectDieSides[2]", 76, false],
        ],
    },
};

/**
 * Parse a WDBC file into records (signed 32-bit columns) and a
 * string-block reader.
 */
export function parseDbc(buffer) {
    if (buffer.length < 20 || buffer.toString("latin1", 0, 4) !== "WDBC") {
        throw new Error("not a WDBC file");
    }
    const records = buffer.readUInt32LE(4);
    const fields = buffer.readUInt32LE(8);
    const recordSize = buffer.readUInt32LE(12);
    const stringSize = buffer.readUInt32LE(16);
    if (fields === 0 || recordSize !== fields * 4 || records > (buffer.length - 20) / recordSize
        || 20 + records * recordSize + stringSize !== buffer.length) {
        throw new Error("inconsistent WDBC header");
    }

    const rows = [];
    for (let index = 0; index < records; index += 1) {
        const offset = 20 + index * recordSize;
        const row = [];
        for (let field = 0; field < fields; field += 1) {
            row.push(buffer.readInt32LE(offset + field * 4));
        }
        rows.push(row);
    }

    const stringBlock = buffer.subarray(20 + records * recordSize);
    const string = (offset) => {
        if (offset < 0 || offset >= stringBlock.length) {
            return "";
        }
        const end = stringBlock.indexOf(0, offset);
        return stringBlock.toString("utf8", offset, end === -1 ? stringBlock.length : end);
    };

    return { fields, rows, string };
}

/** Quote one CSV cell (RFC 4180 minimal quoting). */
export function csvCell(value) {
    const text = String(value);
    return /[",\r\n]/.test(text) ? `"${text.replaceAll('"', '""')}"` : text;
}

/** Render one table as CSV, with LF line endings and no BOM. */
export function toCsv(parsed, columns) {
    const lines = [columns.map(([name]) => csvCell(name)).join(",")];
    for (const row of parsed.rows) {
        lines.push(
            columns
                .map(([, index, isString]) => csvCell(isString ? parsed.string(row[index]) : row[index]))
                .join(","),
        );
    }
    return `${lines.join("\n")}\n`;
}

export function dbcDirectory(clientDir) {
    const direct = join(clientDir, "DBFilesClient");
    if (existsSync(direct)) {
        return direct;
    }
    const locale = existsSync(clientDir)
        ? readdirSync(clientDir, { withFileTypes: true }).find(
              (entry) => entry.isDirectory() && existsSync(join(clientDir, entry.name, "DBFilesClient")),
          )
        : undefined;
    if (locale) {
        return join(clientDir, locale.name, "DBFilesClient");
    }
    throw new Error(`no DBFilesClient found under ${clientDir}`);
}

export function exportTables(clientDir, outputDir) {
    const source = dbcDirectory(clientDir);
    mkdirSync(outputDir, { recursive: true });
    const written = [];
    for (const [table, { file, columns }] of Object.entries(TABLES)) {
        const dbcPath = join(source, `${table}.dbc`);
        if (!existsSync(dbcPath)) {
            throw new Error(`missing ${table}.dbc in ${source}`);
        }
        const parsed = parseDbc(readFileSync(dbcPath));
        const widest = Math.max(...columns.map(([, index]) => index));
        if (widest >= parsed.fields) {
            throw new Error(`${table}.dbc has ${parsed.fields} columns, schema needs ${widest + 1}`);
        }
        writeFileSync(join(outputDir, file), toCsv(parsed, columns));
        written.push(file);
    }
    return written;
}

const isMain = process.argv[1] !== undefined && resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
    const [clientDir, outputArg] = process.argv.slice(2);
    if (!clientDir) {
        console.error("usage: node scripts/export-dbc.mjs <client-dir> [output-dir]");
        process.exit(1);
    }
    const outputDir = outputArg ?? join(REPO_ROOT, "api", "resources", "armory", "dbc");
    const written = exportTables(clientDir, outputDir);
    console.log(`exported ${written.length} DBC tables to ${outputDir}`);
}
