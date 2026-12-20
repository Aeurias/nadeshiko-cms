# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Fail when a Twig, CSS or shell file lacks the EUPL SPDX header.
#
# Rules:
# - Twig files under templates/ (and api/templates/ when present):
#   the SPDX line must appear in the first 20 lines.
# - CSS files under public/assets/css/: the SPDX line must appear
#   in the first 5 lines. Two copied files are allowlisted below.
# - Shell scripts under scripts/: the SPDX line must appear in
#   the first 10 lines.
#
# PHP files are checked by check-license-headers.sh instead.
# With file arguments, only those files are checked (Lefthook
# passes staged files). With no arguments, the trees above are
# scanned (CI). Offending files are printed, one per line.

from pathlib import Path
import sys

SPDX_LINE = "SPDX-License-Identifier: EUPL-1.2"

REPO_ROOT = Path(__file__).resolve().parent.parent

# Copied byte for byte from the main website repository and
# recorded in NOTICE section (a). Adding an SPDX comment would
# break the byte-identical claim, so the NOTICE entry covers
# these two files for licence purposes.
CSS_ALLOWLIST = {
    "public/assets/css/tokens.css",
    "public/assets/css/ui.css",
}

# Suffix rules as (head line limit, repository-relative prefixes).
# A file is only checked when its suffix matches and its path
# starts with one of the prefixes for that suffix.
RULES = {
    ".twig": (20, ("templates/", "api/templates/")),
    ".css": (5, ("public/assets/css/",)),
    ".sh": (10, ("scripts/",)),
}


def repo_relative(path: Path) -> str:
    """Return path as a repository-relative POSIX string when possible."""
    candidates = [path]
    if not path.is_absolute():
        candidates = [Path.cwd() / path, path]
    for candidate in candidates:
        try:
            return candidate.resolve().relative_to(REPO_ROOT).as_posix()
        except ValueError:
            continue
    return path.as_posix().replace("\\", "/")


def has_spdx_in_head(path: Path, limit: int) -> bool:
    try:
        with path.open(encoding="utf-8", errors="replace") as handle:
            for index, line in enumerate(handle):
                if index >= limit:
                    break
                if SPDX_LINE in line:
                    return True
    except OSError:
        return False
    return False


def check_file(path: Path) -> bool:
    """Return True when the file passes, or is out of scope."""
    rule = RULES.get(path.suffix.lower())
    if rule is None:
        return True
    limit, prefixes = rule
    relative = repo_relative(path)
    if path.suffix.lower() == ".css" and relative in CSS_ALLOWLIST:
        return True
    if not relative.startswith(prefixes):
        return True
    return has_spdx_in_head(path, limit)


def default_files() -> list[Path]:
    files: list[Path] = []
    for relative_dir in ("templates", "api/templates", "public/assets/css"):
        directory = REPO_ROOT / relative_dir
        if directory.is_dir():
            files.extend(sorted(directory.rglob("*.twig" if "templates" in relative_dir else "*.css")))
    scripts_dir = REPO_ROOT / "scripts"
    if scripts_dir.is_dir():
        files.extend(sorted(scripts_dir.glob("*.sh")))
    return files


def main(argv: list[str]) -> int:
    if argv:
        files = [Path(arg) for arg in argv]
    else:
        files = default_files()

    failures = []
    for path in files:
        if not path.is_file():
            continue
        if not check_file(path):
            failures.append(repo_relative(path))

    for relative in failures:
        limit = RULES[Path(relative).suffix.lower()][0]
        print(f"Missing EUPL header (first {limit} lines): {relative}")

    if failures:
        print(
            "Every Twig, CSS and shell file in scope must carry the "
            "EUPL header block near the top (see AGENTS.md)."
        )
        return 1

    print("All Twig, CSS and shell headers in scope are present.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
