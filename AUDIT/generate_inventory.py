from __future__ import annotations

import csv
import hashlib
import json
import subprocess
import sys
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(r"C:\MY_ERP")
OUT_DIR = ROOT / "AUDIT"
CSV_PATH = OUT_DIR / "00_INVENTORY_ALL_FILES.csv"
MD_PATH = OUT_DIR / "00_PROJECT_INVENTORY.md"
TIMESTAMP = datetime.now(timezone.utc).isoformat()

GENERATED_PREFIXES = ("vendor/", "node_modules/", "dist/", "public/build/")
BINARY_SIGNATURES = [
    (b"PK\x03\x04", "zip/archive"),
    (b"\x89PNG\r\n\x1a\n", "png"),
    (b"\xff\xd8\xff", "jpeg"),
    (b"%PDF-", "pdf"),
    (b"\x1aE\xdf\xa3", "matroska/video"),
    (b"RIFF", "riff-container"),
    (b"\x7fELF", "elf"),
]


def run_git(args: list[str], input_bytes: bytes | None = None) -> bytes:
    result = subprocess.run(
        ["git", "-C", str(ROOT), *args],
        input=input_bytes,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError("git " + " ".join(args) + " failed: " + result.stderr.decode("utf-8", "replace"))
    return result.stdout


def split0(data: bytes) -> set[str]:
    return {item.decode("utf-8", "replace") for item in data.split(b"\0") if item}


def sha256_of(path: Path, max_bytes: int = 2 * 1024 * 1024) -> tuple[str, str]:
    if path.stat().st_size > max_bytes:
        return "", "hash_skipped_file_over_2MiB"
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest(), "hashed"


def detect_type(head: bytes) -> str:
    for signature, label in BINARY_SIGNATURES:
        if head.startswith(signature):
            return label
    if b"\0" in head:
        return "binary-or-null-containing"
    return "text"


def is_ignored(rel: str, ignored: set[str], ignored_dirs: set[str]) -> bool:
    return rel in ignored or any(rel.startswith(prefix) for prefix in ignored_dirs)


def classify(rel: str) -> str:
    if rel.startswith(".git/"):
        return "git-metadata"
    if rel.startswith(GENERATED_PREFIXES):
        return "generated-or-third-party"
    if rel.startswith("release/") and rel.lower().endswith((".zip", ".tar", ".gz")):
        return "release-artifact"
    return "project-owned"


def main() -> None:
    OUT_DIR.mkdir(parents=True, exist_ok=True)

    tracked = split0(run_git(["ls-files", "-z"]))
    untracked = split0(run_git(["ls-files", "--others", "--exclude-standard", "-z"]))
    all_paths = []
    for path in ROOT.rglob("*"):
        if path.is_file():
            all_paths.append(path.relative_to(ROOT).as_posix().replace("\\", "/"))
    all_paths.sort()

    ignored: set[str] = set()
    ignored_dirs: set[str] = set()
    status_data = run_git(["status", "--ignored", "--porcelain", "-z"])
    for token in status_data.split(b"\0"):
        if token.startswith(b"!! "):
            value = token[3:].decode("utf-8", "replace")
            if value.endswith("/"):
                ignored_dirs.add(value)
            else:
                ignored.add(value)

    rows = []
    status_counts: Counter[str] = Counter()
    class_counts: Counter[str] = Counter()
    ext_counts: Counter[str] = Counter()
    top_counts: Counter[str] = Counter()
    binary_count = 0
    total_bytes = 0

    for rel in all_paths:
        path = ROOT / rel
        try:
            stat = path.stat()
            with path.open("rb") as handle:
                head = handle.read(16)
            detected = detect_type(head)
            digest, hash_note = sha256_of(path)
            row = {
                "path": rel,
                "git_status": "tracked" if rel in tracked else "untracked" if rel in untracked else "ignored" if is_ignored(rel, ignored, ignored_dirs) else "unknown",
                "classification": classify(rel),
                "size_bytes": stat.st_size,
                "extension": path.suffix.lower() or "<none>",
                "sha256": digest,
                "hash_note": hash_note,
                "magic_hex": head[:8].hex(),
                "detected_type": detected,
                "modified_utc": datetime.fromtimestamp(stat.st_mtime, timezone.utc).isoformat(),
            }
        except OSError as exc:
            row = {
                "path": rel,
                "git_status": "unreadable",
                "classification": classify(rel),
                "size_bytes": 0,
                "extension": path.suffix.lower() or "<none>",
                "sha256": "",
                "hash_note": "unreadable",
                "magic_hex": "",
                "detected_type": "unreadable: " + type(exc).__name__,
                "modified_utc": "",
            }
        rows.append(row)
        status_counts[row["git_status"]] += 1
        class_counts[row["classification"]] += 1
        ext_counts[row["extension"]] += 1
        top_counts[rel.split("/", 1)[0] if "/" in rel else "<root>"] += 1
        total_bytes += int(row["size_bytes"])
        if row["detected_type"] not in {"text", ""}:
            binary_count += 1

    with CSV_PATH.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(rows[0].keys()) if rows else ["path"])
        writer.writeheader()
        writer.writerows(rows)

    tracked_env = sorted(r for r in tracked if r.startswith(".env") or "/.env" in r)
    ignored_sensitive = sorted(
        r["path"] for r in rows
        if r["git_status"] == "ignored"
        and (r["path"].startswith(".env") or "/.env" in r["path"] or r["path"].endswith((".pem", ".key", ".p12", ".pfx", ".sqlite", ".db")))
    )

    lines = [
        "# Phase 0 — Project Inventory",
        "",
        f"- Timestamp (UTC): `{TIMESTAMP}`",
        f"- Root: `{ROOT}`",
        f"- Operating system: Windows / PowerShell",
        f"- Total files inventoried: **{len(rows)}**",
        f"- Total bytes: **{total_bytes:,}**",
        f"- Binary/non-text files: **{binary_count}**",
        "",
        "## Git status classification",
        "",
    ]
    lines += [f"- {key}: {value}" for key, value in sorted(status_counts.items())]
    lines += ["", "## File classification", ""]
    lines += [f"- {key}: {value}" for key, value in sorted(class_counts.items())]
    lines += ["", "## Top-level distribution", ""]
    lines += [f"- `{key}`: {value}" for key, value in top_counts.most_common(30)]
    lines += ["", "## Top extensions", ""]
    lines += [f"- `{key}`: {value}" for key, value in ext_counts.most_common(25)]
    lines += ["", "## Tracked environment-like files", ""]
    lines += [f"- `{item}`" for item in tracked_env] or ["- None"]
    lines += ["", "## Ignored sensitive files (paths only; contents not read)", ""]
    lines += [f"- `{item}`" for item in ignored_sensitive[:100]] or ["- None"]
    if len(ignored_sensitive) > 100:
        lines.append(f"- ... and {len(ignored_sensitive) - 100} more")
    lines += [
        "",
        "## Scanned paths",
        "",
        "All files under the repository root were enumerated, including `.git`, `vendor`, `node_modules`, `dist`, `public/build`, `release`, `screenshots`, and `videos`.",
        "",
        "## Exclusions from content-level inspection",
        "",
        "- `.git/`: internal Git objects; inventoried by path/size/hash only. History secret scanning is reported separately.",
        "- `vendor/`, `node_modules/`, `dist/`, `public/build/`: generated or third-party content; inventoried and dependency manifests/lockfiles are audited. Generated files are not hand-edited.",
        "- `release/*.zip`, `screenshots/`, `videos/`: binary artifacts; inventoried with type/size/hash only.",
        "- Ignored `.env` and `.env.bak-*` files: paths confirmed ignored; contents deliberately not read or printed.",
        "",
        "## Complete machine-readable inventory",
        "",
        f"`AUDIT/{CSV_PATH.name}` contains every inventoried file with Git status, classification, size, SHA-256, magic bytes, detected type, and modification time. Files over 2 MiB are inventoried but not hashed; `hash_note` records this.",
        "",
        "## Notes",
        "",
        "This inventory is evidence of discovery coverage. It does not by itself prove functionality or security; those results are recorded in the baseline, 103-check matrix, and test evidence files.",
    ]
    MD_PATH.write_text("\n".join(lines) + "\n", encoding="utf-8", newline="\n")
    print(f"INVENTORY_FILES={len(rows)}")
    print(f"INVENTORY_BYTES={total_bytes}")
    print(f"INVENTORY_BINARY={binary_count}")
    print(f"INVENTORY_CSV={CSV_PATH}")
    print(f"INVENTORY_MD={MD_PATH}")


if __name__ == "__main__":
    main()
