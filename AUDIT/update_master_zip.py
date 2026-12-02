from __future__ import annotations

import hashlib
import os
import zipfile
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parent.parent
ZIP_PATH = ROOT / "release" / "VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip"
TMP_PATH = ZIP_PATH.with_suffix(".zip.tmp")
SHA_PATH = ZIP_PATH.with_suffix(".zip.sha256")
PREFIX = "VentureX-ERP-CRM/"
BUILD_PREFIX = f"{PREFIX}public/build/"

# Existing files whose on-disk content changed during Phases 4-8.
UPDATES = {
    f"{PREFIX}.env.example": ROOT / ".env.example",
    f"{PREFIX}.github/workflows/ci.yml": ROOT / ".github/workflows/ci.yml",
    f"{PREFIX}bootstrap/app.php": ROOT / "bootstrap/app.php",
    f"{PREFIX}routes/web.php": ROOT / "routes/web.php",
    f"{PREFIX}routes/console.php": ROOT / "routes/console.php",
    f"{PREFIX}config/ai.php": ROOT / "config/ai.php",
    f"{PREFIX}app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php": ROOT / "app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php",
    f"{PREFIX}app/Services/Ai/SuperBrainShield.php": ROOT / "app/Services/Ai/SuperBrainShield.php",
    f"{PREFIX}app/Services/Ai/AiQuotaService.php": ROOT / "app/Services/Ai/AiQuotaService.php",
    f"{PREFIX}app/Services/Ai/AiGateway.php": ROOT / "app/Services/Ai/AiGateway.php",
    f"{PREFIX}resources/js/app.js": ROOT / "resources/js/app.js",
    f"{PREFIX}documentation/INSTALLATION.md": ROOT / "documentation/INSTALLATION.md",
    f"{PREFIX}documentation/TROUBLESHOOTING.md": ROOT / "documentation/TROUBLESHOOTING.md",
    f"{PREFIX}TROUBLESHOOTING.md": ROOT / "TROUBLESHOOTING.md",
    f"{PREFIX}license-server/.env.example": ROOT / "license-server/.env.example",
    f"{PREFIX}CHANGELOG.md": ROOT / "CHANGELOG.md",
    f"{PREFIX}release/ACQUIRE-COM-LISTING.md": ROOT / "release/ACQUIRE-COM-LISTING.md",
    f"{PREFIX}release/shopify-connector/README.md": ROOT / "release/shopify-connector/README.md",
    f"{PREFIX}AUDIT/scan_secrets.py": ROOT / "AUDIT/scan_secrets.py",
    # Enterprise-scale changes (2026-12-02)
    f"{PREFIX}app/Models/Employee.php": ROOT / "app/Models/Employee.php",
    f"{PREFIX}app/Http/Controllers/Hr/HrDashboardController.php": ROOT / "app/Http/Controllers/Hr/HrDashboardController.php",
    f"{PREFIX}app/Http/Controllers/Hr/EmployeeController.php": ROOT / "app/Http/Controllers/Hr/EmployeeController.php",
}

# New files introduced during Phases 4-8.
ADDITIONS = {
    f"{PREFIX}SECURITY.md": ROOT / "SECURITY.md",
    f"{PREFIX}CONTRIBUTING.md": ROOT / "CONTRIBUTING.md",
    f"{PREFIX}PULL_REQUEST_TEMPLATE.md": ROOT / ".github/PULL_REQUEST_TEMPLATE.md",
    f"{PREFIX}CODEOWNERS": ROOT / ".github/CODEOWNERS",
    f"{PREFIX}dependabot.yml": ROOT / ".github/dependabot.yml",
    f"{PREFIX}docs/POSTMORTEM_TEMPLATE.md": ROOT / "docs/POSTMORTEM_TEMPLATE.md",
    f"{PREFIX}PRIVACY.md": ROOT / "PRIVACY.md",
    f"{PREFIX}TERMS.md": ROOT / "TERMS.md",
    f"{PREFIX}CODE_OF_CONDUCT.md": ROOT / "CODE_OF_CONDUCT.md",
    f"{PREFIX}.github/ISSUE_TEMPLATE/bug_report.yml": ROOT / ".github/ISSUE_TEMPLATE/bug_report.yml",
    f"{PREFIX}.github/ISSUE_TEMPLATE/feature_request.yml": ROOT / ".github/ISSUE_TEMPLATE/feature_request.yml",
    f"{PREFIX}.github/ISSUE_TEMPLATE/config.yml": ROOT / ".github/ISSUE_TEMPLATE/config.yml",
    f"{PREFIX}app/Http/Controllers/HealthController.php": ROOT / "app/Http/Controllers/HealthController.php",
    f"{PREFIX}app/Http/Middleware/AssignRequestId.php": ROOT / "app/Http/Middleware/AssignRequestId.php",
    f"{PREFIX}app/Http/Middleware/CookieConsent.php": ROOT / "app/Http/Middleware/CookieConsent.php",
    f"{PREFIX}app/Http/Middleware/SeoMetadata.php": ROOT / "app/Http/Middleware/SeoMetadata.php",
    f"{PREFIX}app/Support/Ai/RetryPolicy.php": ROOT / "app/Support/Ai/RetryPolicy.php",
    f"{PREFIX}app/Support/Ai/GroundingGuard.php": ROOT / "app/Support/Ai/GroundingGuard.php",
    f"{PREFIX}app/Services/Billing/TaxService.php": ROOT / "app/Services/Billing/TaxService.php",
    f"{PREFIX}app/Console/Commands/FailedJobReportCommand.php": ROOT / "app/Console/Commands/FailedJobReportCommand.php",
    f"{PREFIX}config/cors.php": ROOT / "config/cors.php",
    f"{PREFIX}config/tax.php": ROOT / "config/tax.php",
    f"{PREFIX}config/privacy.php": ROOT / "config/privacy.php",
    f"{PREFIX}config/seo.php": ROOT / "config/seo.php",
    f"{PREFIX}resources/views/legal/privacy.blade.php": ROOT / "resources/views/legal/privacy.blade.php",
    f"{PREFIX}resources/views/legal/terms.blade.php": ROOT / "resources/views/legal/terms.blade.php",
    f"{PREFIX}resources/js/errorBoundary.js": ROOT / "resources/js/errorBoundary.js",
    f"{PREFIX}tests/Feature/Phase5HardeningTest.php": ROOT / "tests/Feature/Phase5HardeningTest.php",
    f"{PREFIX}tests/Feature/Phase5VerificationTest.php": ROOT / "tests/Feature/Phase5VerificationTest.php",
    f"{PREFIX}tests/Fixtures/ai_eval_dataset_v1.json": ROOT / "tests/Fixtures/ai_eval_dataset_v1.json",
    f"{PREFIX}tests/load/k6-smoke.js": ROOT / "tests/load/k6-smoke.js",
    f"{PREFIX}docs/FAILED_JOB_RECOVERY.md": ROOT / "docs/FAILED_JOB_RECOVERY.md",
    # Enterprise-scale changes (2026-12-02)
    f"{PREFIX}app/Services/Hr/EmployeeMetrics.php": ROOT / "app/Services/Hr/EmployeeMetrics.php",
    f"{PREFIX}app/Console/Commands/EnterpriseScaleBenchmarkCommand.php": ROOT / "app/Console/Commands/EnterpriseScaleBenchmarkCommand.php",
    f"{PREFIX}database/migrations/2026_12_02_000001_add_employee_scale_indexes.php": ROOT / "database/migrations/2026_12_02_000001_add_employee_scale_indexes.php",
    f"{PREFIX}database/migrations/2026_12_02_000002_add_employee_covering_indexes.php": ROOT / "database/migrations/2026_12_02_000002_add_employee_covering_indexes.php",
    f"{PREFIX}tests/Feature/EmployeeMetricsTest.php": ROOT / "tests/Feature/EmployeeMetricsTest.php",
    f"{PREFIX}tests/Feature/EmployeeScaleIndexTest.php": ROOT / "tests/Feature/EmployeeScaleIndexTest.php",
}


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def build_files() -> dict[str, Path]:
    root = ROOT / "public" / "build"
    return {
        BUILD_PREFIX + path.relative_to(root).as_posix(): path
        for path in root.rglob("*")
        if path.is_file()
    }


def copy_info(info: zipfile.ZipInfo, payload: bytes, dst: zipfile.ZipFile) -> None:
    new_info = zipfile.ZipInfo(info.filename, date_time=info.date_time)
    new_info.compress_type = info.compress_type
    new_info.external_attr = info.external_attr
    new_info.internal_attr = info.internal_attr
    new_info.create_system = info.create_system
    dst.writestr(new_info, payload)


def main() -> None:
    if TMP_PATH.exists():
        TMP_PATH.unlink()

    build = build_files()
    replaced: list[str] = []
    added: list[str] = []
    removed_stale: list[str] = []

    with zipfile.ZipFile(ZIP_PATH, "r", compression=zipfile.ZIP_DEFLATED) as src, zipfile.ZipFile(
        TMP_PATH, "w", compression=zipfile.ZIP_DEFLATED
    ) as dst:
        existing = set(src.namelist())

        for info in src.infolist():
            name = info.filename
            if name in UPDATES:
                payload = UPDATES[name].read_bytes()
                replaced.append(name)
                copy_info(info, payload, dst)
                continue

            if name.startswith(BUILD_PREFIX):
                if name in build:
                    payload = build[name].read_bytes()
                    if payload != src.read(name):
                        replaced.append(name)
                    copy_info(info, payload, dst)
                else:
                    removed_stale.append(name)
                continue

            dst.writestr(info, src.read(name))

        for name, path in {**ADDITIONS, **build}.items():
            if name not in existing:
                dst.write(path, arcname=name)
                added.append(name)

    os.replace(TMP_PATH, ZIP_PATH)
    digest = sha256_file(ZIP_PATH)
    SHA_PATH.write_text(digest + "  " + ZIP_PATH.name + "\n", encoding="utf-8", newline="\n")

    debug_true: list[str] = []
    real_env: list[str] = []
    forbidden: list[str] = []

    with zipfile.ZipFile(ZIP_PATH, "r") as check:
        names = check.namelist()
        bad = check.testzip()
        for name in names:
            posix = name.replace("\\", "/")
            low = posix.lower()
            base = PurePosixPath(posix).name
            if base == ".env" or low.endswith(".env.bak"):
                real_env.append(name)
            if any(part in {".git", "node_modules", "AUDIT"} for part in PurePosixPath(posix).parts):
                forbidden.append(name)
            if low.endswith((".md", ".example", ".txt", ".php", ".json", ".yml", ".yaml", ".js")):
                data = check.read(name)
                for line in data.splitlines():
                    stripped = line.strip().upper()
                    if stripped.startswith(b"APP_DEBUG=TRUE") or stripped.startswith(b"APP_DEBUG=1"):
                        debug_true.append(name)
                        break

    print(f"ZIP_ENTRIES={len(names)}")
    print(f"ZIP_BYTES={ZIP_PATH.stat().st_size}")
    print(f"ZIP_SHA256={digest}")
    print(f"ZIP_REPLACED={len(replaced)}")
    print(f"ZIP_ADDED={len(added)}")
    print(f"ZIP_STALE_BUILD_REMOVED={len(removed_stale)}")
    print(f"ZIP_TEST_BAD_ENTRY={bad}")
    print(f"ZIP_REAL_ENV_COUNT={len(real_env)}")
    print(f"ZIP_FORBIDDEN_DIR_COUNT={len(forbidden)}")
    print(f"ZIP_APP_DEBUG_TRUE_LINES={len(debug_true)}")
    for name in debug_true[:20]:
        print(f"  D {name}")
    for name in added[:20]:
        print(f"  A {name}")


if __name__ == "__main__":
    main()
