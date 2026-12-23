/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Bundles the armory 3D character viewer into
 * public/assets/js/wotlk-armory.js.
 */
import { build } from "esbuild";

await build({
	entryPoints: ["src/entry.ts"],
	bundle: true,
	minify: true,
	format: "iife",
	target: "es2020",
	outfile: "../../public/assets/js/wotlk-armory.js",
	logLevel: "info",
});
