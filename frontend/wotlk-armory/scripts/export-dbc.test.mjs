/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests for the armory DBC exporter.
 */
import assert from "node:assert/strict";
import { mkdtempSync, mkdirSync, rmSync, writeFileSync, readFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { csvCell, dbcDirectory, exportTables, parseDbc, toCsv, TABLES } from "./export-dbc.mjs";

/** Build a WDBC buffer: rows of int columns plus a string block. */
function buildDbc(rows, strings) {
    const fields = rows[0].length;
    const recordSize = fields * 4;
    const stringBlock = Buffer.concat([Buffer.alloc(1), ...strings.map((s) => Buffer.from(`${s}\0`, "utf8"))]);
    const header = Buffer.alloc(20);
    header.write("WDBC", 0, "latin1");
    header.writeUInt32LE(rows.length, 4);
    header.writeUInt32LE(fields, 8);
    header.writeUInt32LE(recordSize, 12);
    header.writeUInt32LE(stringBlock.length, 16);
    const body = Buffer.alloc(rows.length * recordSize);
    rows.forEach((row, r) => row.forEach((value, c) => body.writeInt32LE(value, r * recordSize + c * 4)));
    return Buffer.concat([header, body, stringBlock]);
}

test("parses records and resolves strings", () => {
    const buffer = buildDbc([[7, 1, -1]], ["Fireball"]);
    const parsed = parseDbc(buffer);
    assert.equal(parsed.fields, 3);
    assert.deepEqual(parsed.rows, [[7, 1, -1]]);
    assert.equal(parsed.string(1), "Fireball");
});

test("rejects files that are not WDBC", () => {
    assert.throws(() => parseDbc(Buffer.from("MPQ!")), /not a WDBC file/);
});

test("rejects an inconsistent header", () => {
    const buffer = buildDbc([[1]], []);
    buffer.writeUInt32LE(99, 8);
    assert.throws(() => parseDbc(buffer), /inconsistent WDBC header/);
});

test("quotes only cells that need it", () => {
    assert.equal(csvCell("plain"), "plain");
    assert.equal(csvCell("Blade, of Doom"), '"Blade, of Doom"');
    assert.equal(csvCell('say "hi"'), '"say ""hi"""');
    assert.equal(csvCell("two\nlines"), '"two\nlines"');
});

test("writes a header and signed values with LF endings", () => {
    const parsed = parseDbc(buildDbc([[5, -2, 1]], ["Sword"]));
    const csv = toCsv(parsed, [
        ["ID", 0, false],
        ["Value", 1, false],
        ["Name", 2, true],
    ]);
    assert.equal(csv, 'ID,Value,Name\n5,-2,Sword\n');
    assert.ok(!csv.includes("\r"));
});

test("finds DBFilesClient directly or inside a locale folder", () => {
    const root = mkdtempSync(join(tmpdir(), "dbc-"));
    try {
        mkdirSync(join(root, "DBFilesClient"));
        assert.equal(dbcDirectory(root), join(root, "DBFilesClient"));

        rmSync(join(root, "DBFilesClient"), { recursive: true });
        mkdirSync(join(root, "enUS", "DBFilesClient"), { recursive: true });
        assert.equal(dbcDirectory(root), join(root, "enUS", "DBFilesClient"));

        assert.throws(() => dbcDirectory(join(root, "missing")), /no DBFilesClient/);
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
});

test("exports every configured table", () => {
    const root = mkdtempSync(join(tmpdir(), "dbc-"));
    try {
        const source = join(root, "enUS", "DBFilesClient");
        mkdirSync(source, { recursive: true });
        const widest = Math.max(...Object.values(TABLES).flatMap(({ columns }) => columns.map(([, index]) => index)));
        const rows = [Array.from({ length: widest + 1 }, (_, i) => i), Array.from({ length: widest + 1 }, () => 0)];
        for (const table of Object.keys(TABLES)) {
            const fields = rows[0].length;
            const recordSize = fields * 4;
            const stringBlock = Buffer.from("\0Icon\0");
            const header = Buffer.alloc(20);
            header.write("WDBC", 0, "latin1");
            header.writeUInt32LE(rows.length, 4);
            header.writeUInt32LE(fields, 8);
            header.writeUInt32LE(recordSize, 12);
            header.writeUInt32LE(stringBlock.length, 16);
            const body = Buffer.alloc(rows.length * recordSize);
            rows.forEach((row, r) => row.forEach((value, c) => body.writeInt32LE(value, r * recordSize + c * 4)));
            writeFileSync(join(source, `${table}.dbc`), Buffer.concat([header, body, stringBlock]));
        }

        const out = join(root, "out");
        const written = exportTables(join(root, "enUS"), out);
        assert.equal(written.length, Object.keys(TABLES).length);
        const spell = readFileSync(join(out, "Spell_armory.csv"), "utf8").split("\n");
        assert.equal(spell[0], TABLES.Spell.columns.map(([name]) => name).join(","));
        const talent = readFileSync(join(out, "Talent_3.3.5_12340.csv"), "utf8").split("\n");
        assert.equal(talent[1].split(",")[1], "1");
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
});

test("names a missing DBC file", () => {
    const root = mkdtempSync(join(tmpdir(), "dbc-"));
    try {
        mkdirSync(join(root, "DBFilesClient"));
        assert.throws(() => exportTables(root, join(root, "out")), /missing Achievement\.dbc/);
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
});
