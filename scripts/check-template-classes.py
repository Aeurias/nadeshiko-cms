#!/usr/bin/env python3
# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Report template classes that no CSS selector styles.
#
# Scans class="..." tokens in Twig templates and class selectors in
# the CSS files, then prints every template class with no matching
# rule. The reverse direction is not checked: a CSS class may exist
# for a state no template renders yet.
#
# Usage: check-template-classes.py [--css DIR] [TEMPLATE ...]
# With no TEMPLATE arguments, every file under templates/ is checked.
# TEMPLATE may be a file or a directory. CI and the table work pass
# the edited templates explicitly.
#
# Exit code 0 when every class has a rule, 1 when a gap is found.

from __future__ import annotations

import argparse
import re
import sys
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_TEMPLATES = REPO_ROOT / "templates"
DEFAULT_CSS = REPO_ROOT / "public" / "assets" / "css"

CLASS_ATTRIBUTE = re.compile(r"""class\s*=\s*(["'])(.*?)\1""", re.DOTALL)
VALID_CLASS = re.compile(r"^[A-Za-z_][A-Za-z0-9_-]*$")
CSS_COMMENT = re.compile(r"/\*.*?\*/", re.DOTALL)
CSS_CLASS = re.compile(r"\.([A-Za-z_][A-Za-z0-9_-]*)")


def template_files(targets: list[str]) -> list[Path]:
    if not targets:
        return sorted(DEFAULT_TEMPLATES.rglob("*.twig"))

    files: list[Path] = []
    for target in targets:
        path = Path(target)
        if path.is_dir():
            files.extend(sorted(path.rglob("*.twig")))
        elif path.is_file():
            files.append(path)
        else:
            raise SystemExit(f"No such template or directory: {target}")
    return files


def template_classes(path: Path) -> set[str]:
    text = path.read_text(encoding="utf-8")
    classes: set[str] = set()
    for _quote, value in CLASS_ATTRIBUTE.findall(text):
        for token in value.split():
            if VALID_CLASS.match(token):
                classes.add(token)
    return classes


def css_classes(directory: Path) -> set[str]:
    classes: set[str] = set()
    for path in sorted(directory.glob("*.css")):
        text = path.read_text(encoding="utf-8")
        text = CSS_COMMENT.sub("", text)
        classes.update(CSS_CLASS.findall(text))
    return classes


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--css", default=str(DEFAULT_CSS), help="directory holding the CSS files")
    parser.add_argument("templates", nargs="*", help="template files or directories to check")
    arguments = parser.parse_args()

    styled = css_classes(Path(arguments.css))
    gap = False

    for path in template_files(arguments.templates):
        missing = sorted(template_classes(path) - styled)
        if not missing:
            continue
        gap = True
        try:
            label = path.resolve().relative_to(REPO_ROOT).as_posix()
        except ValueError:
            label = path.as_posix()
        print(f"{label}:")
        for name in missing:
            print(f"  .{name}")

    if gap:
        print("Classes without a CSS rule found. Add the rule or drop the class.")
        return 1

    print("OK: every template class has a CSS rule.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
