#!/usr/bin/env python3
"""Create a clean AFRIK source ZIP without runtime logs, backups or secrets."""
from __future__ import annotations
import argparse
import os
import zipfile
from pathlib import Path

EXCLUDED_DIRS = {".git", ".idea", ".vscode", "node_modules", "__pycache__", ".venv", "venv"}
EXCLUDED_SUFFIXES = {".log", ".sql", ".dump", ".bak", ".backup", ".pem", ".key", ".p12", ".pfx", ".sqlite", ".sqlite3", ".db"}


def should_exclude(rel: Path, path: Path) -> bool:
    parts = rel.parts
    if any(part in EXCLUDED_DIRS for part in parts):
        return True
    if rel.as_posix() == ".env" or rel.name.startswith(".env.") and rel.name not in {".env.example", ".env.testing.example"}:
        return True
    if path.suffix.lower() in EXCLUDED_SUFFIXES:
        return True
    if parts and parts[0] == "storage":
        if len(parts) >= 2 and parts[1] == "logs":
            if not (len(parts) == 3 and rel.name == ".gitignore"):
                return True
        if len(parts) >= 2 and parts[1] == "app":
            allowed_placeholders = {
                ("storage", "app", ".gitignore"),
                ("storage", "app", "private", ".gitignore"),
                ("storage", "app", "public", ".gitignore"),
            }
            if tuple(parts) not in allowed_placeholders:
                return True
        if len(parts) >= 2 and parts[1] == "framework":
            if rel.name != ".gitignore":
                return True
    if parts[:2] == ("bootstrap", "cache") and path.suffix == ".php":
        return True
    if rel.as_posix().startswith("security/reports/") or rel.as_posix().startswith("security/.cache/"):
        return True
    return False


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--root", default=".")
    parser.add_argument("--output", required=True)
    args = parser.parse_args()
    root = Path(args.root).resolve()
    output = Path(args.output).resolve()
    if not (root / "artisan").is_file() or not (root / "app").is_dir():
        parser.error("--root must be an AFRIK Laravel project root")
    output.parent.mkdir(parents=True, exist_ok=True)
    count = 0
    with zipfile.ZipFile(output, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=6) as archive:
        for path in sorted(root.rglob("*")):
            if not path.is_file():
                continue
            rel = path.relative_to(root)
            if should_exclude(rel, path):
                continue
            if path.resolve() == output:
                continue
            archive.write(path, rel.as_posix())
            count += 1
    with zipfile.ZipFile(output) as archive:
        bad = archive.testzip()
        if bad:
            raise SystemExit(f"ZIP integrity check failed at {bad}")
    print(f"Created {output} with {count} files. Runtime logs, private storage, local backups, environment secrets and generated caches were excluded.")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
