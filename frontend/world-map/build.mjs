/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Bundles the world map renderer into public/assets/js/world-map.js.
 */
import { build } from "esbuild";

await build({
	entryPoints: ["src/world-map.js"],
	bundle: true,
	minify: true,
	format: "iife",
	target: "es2020",
	outfile: "../../public/assets/js/world-map.js",
	banner: {
		js: "/* Copyright (c) 2026 Nadeshiko | Licensed under the EUPL. | SPDX-License-Identifier: EUPL-1.2 */",
	},
	logLevel: "info",
});
