"""Independent verification of the built VentureX release archives.

Read-only. Prints an ASCII-only report. Never prints secret values.
"""

from __future__ import annotations

import hashlib
import re
import zipfile
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parent.parent
RELEASE = ROOT / "release"
ZIPS = [
    "VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip",
    "VentureX-ERP-CRM-Appsumo-Release-v2.7-HARDENED.zip",
]
REQUIRED = [
    "START-HERE.md",
    "docs/RUST-INTEGRATION-SUMMARY.md",
    "docs/marketing/FACEBOOK-8-ENTERPRISE-CAMPAIGNS.md",
    "public/build/manifest.json",
    "vendor/autoload.php",
    "rust-core/Cargo.toml",
    "rust-core/src/zero_trust.rs",
    "ai-trainer/venturex_trainer.py",
    ".env.example",
    "artisan",
]
SECRET_PATTERNS = {
    "app_key_len": re.compile(rb"APP_KEY=base64:[A-Za-z0-9+/=]{20,}"),
    "stripe_live": re.compile(rb"(?:sk|rk)_live_[A-Za-z0-9]{16,}"),
    "github_pat": re.compile(rb"ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}"),
    "aws_key": re.compile(rb"AKIA[0-9A-Z]{16}"),
    "stripe_webhook": re.compile(rb"whsec_[A-Za-z0-9]{16,}"),
    "private_key": re.compile(rb"-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----"),
    "slack": re.compile(rb"xox[baprs]-[A-Za-z0-9-]{10,}"),
    "appsumo_code": re.compile(rb"VX-[A-Z0-9]{4}-[A-Z0-9]{4}"),
    "local_path_myerp": re.compile(rb"C:\\MY_ERP|C:/MY_ERP"),
    "local_path_user": re.compile(rb"C:\\Users\\chatu|C:/Users/chatu"),
}


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def load_sums() -> dict[str, str]:
    sums = {}
    path = RELEASE / "SHA256SUMS.txt"
    if path.exists():
        for line in path.read_text(encoding="utf-8").splitlines():
            parts = line.split()
            if len(parts) == 2:
                sums[parts[1]] = parts[0]
    return sums


def main() -> int:
    sums = load_sums()
    ok = True
    for name in ZIPS:
        zp = RELEASE / name
        print(f"=== {name} ===")
        if not zp.exists():
            print("  MISSING")
            ok = False
            continue
        digest = sha256_file(zp)
        print(f"  SHA256={digest}")
        expected = sums.get(name)
        print(f"  SHA256SUMS_MATCH={expected == digest} ({expected})")
        sidecar = zp.parent / (name + ".sha256")
        sidecar_val = sidecar.read_text(encoding="utf-8").split()[0] if sidecar.exists() else None
        print(f"  SIDECAR_MATCH={sidecar_val == digest}")
        if expected != digest or sidecar_val != digest:
            ok = False

        with zipfile.ZipFile(zp) as z:
            if z.testzip() is not None:
                print("  CORRUPT_ENTRY_PRESENT")
                ok = False
            names = z.namelist()
            prefix = "VentureX-ERP-CRM/"
            rel = [n[len(prefix):] if n.startswith(prefix) else n for n in names]
            relset = set(rel)

            logs = [n for n in rel if n.startswith("storage/logs/") and PurePosixPath(n).name != ".gitignore"]
            cache = [n for n in rel if PurePosixPath(n).name == ".phpunit.result.cache"]
            targets = [n for n in rel if n.startswith("rust-core/target/")]
            real_env = [n for n in rel if PurePosixPath(n).name == ".env"]
            node_modules = [n for n in rel if "node_modules/" in n]
            test_reports = [
                n for n in rel
                if PurePosixPath(n).name.lower().startswith(("final-test-report", "test-report", "test_output", "test-verification-report", "verification-summary"))
            ]
            storage_app = [
                n for n in rel
                if n.startswith("storage/app/") and PurePosixPath(n).name != ".gitignore"
            ]
            storage_training = [
                n for n in rel if n.startswith("storage/ai_training/")
            ]
            print(f"  ENTRIES={len(names)}")
            print(f"  LOGS={len(logs)} PHPUNIT_CACHE={len(cache)} RUST_TARGET={len(targets)} REAL_ENV={len(real_env)} NODE_MODULES={len(node_modules)}")
            print(f"  TEST_REPORTS={len(test_reports)} STORAGE_APP={len(storage_app)} STORAGE_AI_TRAINING={len(storage_training)}")
            if logs or cache or targets or real_env or node_modules or test_reports or storage_app or storage_training:
                ok = False

            missing = [r for r in REQUIRED if r not in relset]
            print(f"  MISSING_REQUIRED={missing}")
            if missing:
                ok = False

            rust_src = [n for n in rel if n.startswith("rust-core/") and n.endswith((".rs", ".toml", ".lock"))]
            print(f"  RUST_SOURCE_FILES={len(rust_src)}")
            if len(rust_src) < 10:
                ok = False

            vendor_count = sum(1 for n in rel if n.startswith("vendor/") and n.endswith(".php"))
            print(f"  VENDOR_PHP_FILES={vendor_count}")
            if vendor_count < 1000:
                ok = False

            hits = {k: 0 for k in SECRET_PATTERNS}
            hit_files = {k: [] for k in SECRET_PATTERNS}
            for n, r in zip(names, rel):
                if n.endswith("/"):
                    continue
                try:
                    info = z.getinfo(n)
                    if info.file_size > 6 * 1024 * 1024:
                        continue
                    data = z.read(n)
                except Exception:
                    continue
                for label, rx in SECRET_PATTERNS.items():
                    if rx.search(data):
                        hits[label] += 1
                        if len(hit_files[label]) < 6:
                            hit_files[label].append(r)
            for label, count in hits.items():
                print(f"  SECRET_{label}={count}")
                if count and label not in {"app_key_len", "local_path_myerp", "local_path_user"}:
                    ok = False
                for f in hit_files[label]:
                    print(f"    -> {f}")

    print()
    print("RELEASE_ZIP_VERIFICATION=" + ("PASS" if ok else "FAIL"))
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
