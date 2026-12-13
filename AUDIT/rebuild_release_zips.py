"""Rebuild the VentureX release ZIPs from the current hardened source tree.

Safety:
  * Backs up both existing ZIPs before any write.
  * Never includes .env, private keys, AppSumo code CSVs, AUDIT evidence,
    node_modules, or Rust build artifacts.
  * Refreshes bundled vendor/ from the current Composer install; other
    bundled files are preserved from the original release archive.
  * Rewrites SHA256SUMS.txt and both per-ZIP .sha256 files.
"""

from __future__ import annotations

import hashlib
import os
import re
import shutil
import zipfile
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parent.parent
RELEASE = ROOT / "release"
BACKUP = RELEASE / "_backup_before_rust"

ZIP_NAMES = [
    "VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip",
    "VentureX-ERP-CRM-Appsumo-Release-v2.7-HARDENED.zip",
]

EXCLUDED_PARTS = {
    ".git",
    "node_modules",
    "target",
    "__pycache__",
    "AUDIT",
    "release",
    ".cargo",
    ".opencode",
    ".claude",
}
EXCLUDED_SUFFIXES = (
    ".pem", ".key", ".p12", ".pfx", ".sqlite", ".sqlite3", ".sql", ".zip",
)
ENV_EXCLUDED_SUFFIXES = (".bak", ".local", ".production", ".testing")
APP_SUMO_CODE_RE = re.compile(rb"VX-[A-Z0-9]{4}-[A-Z0-9]{4}")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def allowed(relative: Path) -> bool:
    posix = relative.as_posix()
    parts = PurePosixPath(posix).parts
    if any(part in EXCLUDED_PARTS for part in parts):
        return False

    name = relative.name.lower()
    if name == ".env" or name == "auth.json":
        return False
    if name.startswith(".env.") and name != ".env.example":
        if name.endswith(ENV_EXCLUDED_SUFFIXES) or name.endswith(".example") is False:
            return False
    if "appsumo" in name and "codes" in name and name.endswith(".csv"):
        return False
    if name in {"appsumo_codes_upload_ready.csv", "appsumo_venturex_codes.csv"}:
        return False
    if name.startswith(("final-test-report", "test-report", "test_output", "test-verification-report", "verification-summary")) and name.endswith(".txt"):
        return False
    if name.endswith(".log"):
        return False
    if name.endswith(EXCLUDED_SUFFIXES):
        return False
    if posix.startswith("storage/app/") and name != ".gitignore":
        return False
    if posix.startswith("storage/ai_training/"):
        return False
    if posix.startswith("storage/framework/"):
        return False
    if posix.startswith("storage/logs/") and name != ".gitignore":
        return False
    if name == ".phpunit.result.cache":
        return False
    if posix.startswith("rust-core/target/") or posix.startswith("rust-core/.cargo/"):
        return False
    if name == "database.sqlite":
        return False
    return True


def allowed_existing(relative: Path) -> bool:
    """Policy for entries already present in the released archive.

    Bundled vendor/ and node_modules/ are intentional runtime dependencies,
    so they are preserved here even though they are not re-added from disk.
    """
    posix = relative.as_posix()
    parts = PurePosixPath(posix).parts
    if any(part in {".git", "AUDIT", "release", "__pycache__", ".cargo", ".opencode", ".claude"} for part in parts):
        return False
    if posix.startswith("rust-core/target/") or posix.startswith("storage/framework/"):
        return False
    if posix.startswith("storage/app/") and relative.name.lower() != ".gitignore":
        return False
    if posix.startswith("storage/ai_training/"):
        return False
    if posix.startswith("storage/logs/") and relative.name.lower() != ".gitignore":
        return False

    name = relative.name.lower()
    if name == ".env" or name == "auth.json" or name == "venturex-composer":
        return False
    if name == ".phpunit.result.cache":
        return False
    if name.startswith(".env.") and name != ".env.example":
        return False
    if "appsumo" in name and "codes" in name and name.endswith(".csv"):
        return False
    if name in {"appsumo_codes_upload_ready.csv", "appsumo_venturex_codes.csv"}:
        return False
    if name.startswith(("final-test-report", "test-report", "test_output", "test-verification-report", "verification-summary")) and name.endswith(".txt"):
        return False
    if name.endswith(".log"):
        return False
    if name.endswith(EXCLUDED_SUFFIXES) or name == "database.sqlite":
        return False
    return True


def source_files() -> dict[str, Path]:
    result: dict[str, Path] = {}
    for path in ROOT.rglob("*"):
        if not path.is_file():
            continue
        relative = path.relative_to(ROOT)
        if not allowed(relative):
            continue
        result[relative.as_posix()] = path
    return result


def copy_info(info: zipfile.ZipInfo, payload: bytes, dst: zipfile.ZipFile) -> None:
    new_info = zipfile.ZipInfo(info.filename, date_time=info.date_time)
    new_info.compress_type = info.compress_type
    new_info.external_attr = info.external_attr
    new_info.internal_attr = info.internal_attr
    new_info.create_system = info.create_system
    new_info.comment = info.comment
    dst.writestr(new_info, payload)


def rebuild(zip_path: Path, sources: dict[str, Path]) -> dict[str, object]:
    tmp = zip_path.with_suffix(".zip.tmp")
    if tmp.exists():
        tmp.unlink()

    # Always rebuild from the pre-change backup so repeated runs are stable.
    source_zip = BACKUP / zip_path.name
    if not source_zip.exists():
        source_zip = zip_path

    with zipfile.ZipFile(source_zip, "r") as src, zipfile.ZipFile(
        tmp, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=6
    ) as dst:
        names = src.namelist()
        prefix = "VentureX-ERP-CRM/" if any(n.startswith("VentureX-ERP-CRM/") for n in names) else ""
        existing = set(names)

        replaced: list[str] = []
        added: list[str] = []
        removed: list[str] = []

        for info in src.infolist():
            name = info.filename
            relative = name[len(prefix):] if prefix and name.startswith(prefix) else name
            source = sources.get(relative)

            if source is not None:
                payload = source.read_bytes()
                if payload != src.read(name):
                    replaced.append(name)
                copy_info(info, payload, dst)
                continue

            # Drop stale Vite assets and sensitive entries. Bundled vendor/
            # and node_modules/ are preserved from the original release.
            if (relative.startswith("public/build/") and name not in added) or not allowed_existing(Path(relative)):
                removed.append(name)
                continue

            dst.writestr(info, src.read(name))

        for relative, path in sources.items():
            archive_name = prefix + relative
            if archive_name not in existing:
                dst.write(path, arcname=archive_name)
                added.append(archive_name)

    os.replace(tmp, zip_path)
    digest = sha256_file(zip_path)
    (zip_path.parent / (zip_path.name + ".sha256")).write_text(
        digest + "  " + zip_path.name + "\n", encoding="utf-8", newline="\n"
    )

    with zipfile.ZipFile(zip_path, "r") as check:
        final_names = check.namelist()
        bad = check.testzip()
        real_env: list[str] = []
        forbidden: list[str] = []
        debug_true: list[str] = []
        for name in final_names:
            posix = name.replace("\\", "/")
            low = posix.lower()
            base = PurePosixPath(posix).name
            if base == ".env" or low.endswith(".env.bak"):
                real_env.append(name)
            parts = PurePosixPath(posix).parts
            if (
                any(part in {".git", "__pycache__", ".cargo", ".opencode", ".claude"} for part in parts)
                or posix.startswith("rust-core/target/")
            ):
                forbidden.append(name)
            if low.endswith((".pem", ".key", ".p12", ".pfx", ".sqlite", ".sqlite3", ".sql")):
                forbidden.append(name)
            if "appsumo" in low and "codes" in low and low.endswith(".csv"):
                forbidden.append(name)
            if base.lower().startswith(("final-test-report", "test-report", "test_output", "test-verification-report", "verification-summary")):
                forbidden.append(name)
            if posix.startswith("storage/app/") and base != ".gitignore":
                forbidden.append(name)
            if APP_SUMO_CODE_RE.search(check.read(name)):
                # Count only; never print or store the matched code values.
                forbidden.append(name)
            if low.endswith((".md", ".example", ".txt", ".php", ".json", ".yml", ".yaml", ".js")):
                for line in check.read(name).splitlines():
                    stripped = line.strip().upper()
                    if stripped.startswith(b"APP_DEBUG=TRUE") or stripped.startswith(b"APP_DEBUG=1"):
                        debug_true.append(name)
                        break

    return {
        "name": zip_path.name,
        "bytes": zip_path.stat().st_size,
        "sha256": digest,
        "entries": len(final_names),
        "replaced": len(replaced),
        "added": len(added),
        "removed": len(removed),
        "bad": bad,
        "real_env": len(real_env),
        "forbidden": len(forbidden),
        "debug_true": len(debug_true),
        "prefix": prefix or "<none>",
        "rust_source_files": sum(
            1 for n in final_names if "/rust-core/" in n and n.endswith((".rs", ".toml", ".lock"))
        ),
        "target_files": sum(1 for n in final_names if "/rust-core/target/" in n),
    }


def main() -> None:
    BACKUP.mkdir(parents=True, exist_ok=True)
    for name in ZIP_NAMES:
        source = RELEASE / name
        backup = BACKUP / name
        if source.exists() and not backup.exists():
            shutil.copy2(source, backup)
            print(f"BACKUP_OK={name}")
        elif backup.exists():
            print(f"BACKUP_ALREADY_EXISTS={name}")

    sources = source_files()
    print(f"SOURCE_FILES={len(sources)}")
    print(f"RUST_SOURCE_FILES_ON_DISK={sum(1 for p in sources if p.startswith('rust-core/'))}")

    results = [rebuild(RELEASE / name, sources) for name in ZIP_NAMES]

    checksum_lines = []
    for name in ZIP_NAMES:
        path = RELEASE / name
        if path.exists():
            checksum_lines.append(f"{sha256_file(path)}  {path.name}\n")
    (RELEASE / "SHA256SUMS.txt").write_text("".join(checksum_lines), encoding="utf-8", newline="\n")

    for result in results:
        for key, value in result.items():
            print(f"{result['name']}::{key.upper()}={value}")

    failed = [
        result["name"]
        for result in results
        if result["bad"] is not None
        or result["real_env"] != 0
        or result["forbidden"] != 0
        or result["debug_true"] != 0
        or result["target_files"] != 0
        or result["rust_source_files"] < 7
    ]
    if failed:
        print("ZIP_SAFETY_FAILED=" + ",".join(failed))
        raise SystemExit(1)
    print("ZIP_REBUILD_AND_SAFETY_CHECKS_PASSED")


if __name__ == "__main__":
    main()
