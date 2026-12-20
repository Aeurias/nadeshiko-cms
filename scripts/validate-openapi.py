#!/usr/bin/env python3
# SPDX-License-Identifier: EUPL-1.2
# Copyright (c) 2026 Nadeshiko — Licensed under the EUPL.
"""Validate api/openapi.yaml structure and internal references.

Checks: parses as YAML, openapi 3.1.x, every operation has a
unique camelCase operationId and responses, and every local
$ref resolves inside the document. Prints a JSON summary.
"""

import json
import pathlib
import re
import sys

try:
    import yaml
except ImportError:
    print("PyYAML is required (pip install pyyaml==6.0.2).", file=sys.stderr)
    sys.exit(2)

root = pathlib.Path(__file__).resolve().parent.parent
spec_path = root / "api" / "openapi.yaml"
problems = []

try:
    doc = yaml.safe_load(spec_path.read_text(encoding="utf-8"))
except Exception as exc:  # noqa: BLE001 - CLI reporter, fixed categories only
    print(json.dumps({"error": "openapi_parse_failed", "detail": type(exc).__name__}))
    sys.exit(1)

if not isinstance(doc, dict) or not str(doc.get("openapi", "")).startswith("3.1"):
    problems.append("openapi version is not 3.1.x")

paths = doc.get("paths") if isinstance(doc, dict) else None
if not isinstance(paths, dict) or not paths:
    problems.append("paths missing or empty")
    paths = {}

operation_ids = []
operations = 0
for path, item in paths.items():
    if not isinstance(item, dict):
        problems.append(f"{path}: path item is not a map")
        continue
    for method, operation in item.items():
        if method.lower() not in {"get", "post", "put", "patch", "delete", "head", "options"}:
            continue
        operations += 1
        if not isinstance(operation, dict):
            problems.append(f"{path} {method}: operation is not a map")
            continue
        op_id = operation.get("operationId")
        if not isinstance(op_id, str) or re.fullmatch(r"[a-z][A-Za-z0-9]*", op_id) is None:
            problems.append(f"{path} {method}: operationId missing or not camelCase")
        else:
            operation_ids.append(op_id)
        if not isinstance(operation.get("responses"), dict) or not operation["responses"]:
            problems.append(f"{path} {method}: responses missing")

for op_id in sorted(set(operation_ids)):
    if operation_ids.count(op_id) > 1:
        problems.append(f"duplicate operationId: {op_id}")


def resolve_ref(ref):
    node = doc
    for part in ref[2:].split("/"):
        part = part.replace("~1", "/").replace("~0", "~")
        if not isinstance(node, dict) or part not in node:
            return False
        node = node[part]
    return True


def walk(node):
    if isinstance(node, dict):
        for key, value in node.items():
            if key == "$ref" and isinstance(value, str) and value.startswith("#/"):
                if not resolve_ref(value):
                    problems.append(f"unresolved ref: {value}")
            else:
                walk(value)
    elif isinstance(node, list):
        for value in node:
            walk(value)


walk(doc)

summary = {"paths": len(paths), "operations": operations, "problems": problems}
print(json.dumps(summary))
sys.exit(1 if problems else 0)
