#!/usr/bin/env python3
# SPDX-License-Identifier: EUPL-1.2
# Copyright (c) 2026 Nadeshiko — Licensed under the EUPL.
"""Check relative Markdown links resolve to files in this repo.

Scans README.md, AGENTS.md, CONTRIBUTING.md, docs/,
.github/ and spikes/ Markdown for inline links. External URLs,
mail links, pure anchors, and site-root paths (app routes such
as /privacy) are skipped. Prints broken links and exits 1.
"""

import json
import pathlib
import re
import sys
import urllib.parse

root = pathlib.Path(__file__).resolve().parent.parent
link_re = re.compile(r"\[[^\]]*\]\(([^)\s]+)(?:\s+\"[^\"]*\")?\)")

candidates = [
    root / "README.md",
    root / "AGENTS.md",
    root / "CONTRIBUTING.md",
]
for folder in (root / "docs", root / ".github", root / "spikes"):
    if folder.is_dir():
        candidates.extend(sorted(folder.rglob("*.md")))

broken = []
checked = 0
for md_file in candidates:
    if not md_file.is_file():
        continue
    text = md_file.read_text(encoding="utf-8")
    for target in link_re.findall(text):
        if target.startswith(("http://", "https://", "mailto:", "#", "/")):
            continue
        local = urllib.parse.unquote(target.split("#")[0].split("?")[0])
        if local == "":
            continue
        checked += 1
        resolved = (md_file.parent / local).resolve()
        if not resolved.exists():
            broken.append(f"{md_file.relative_to(root)}: {target}")

print(json.dumps({"checked": checked, "broken": broken}))
sys.exit(1 if broken else 0)
