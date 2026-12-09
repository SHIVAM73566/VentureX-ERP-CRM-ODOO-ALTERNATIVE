"""Safe, read-only helper for summarising a VentureX PHPUnit/Pest text report.

Safety rules:
  * Never prints or stores raw secret values, AppSumo codes or CSV contents.
  * Secret findings are reported only as generic pattern labels.
  * A report passes only when it contains a real summary line with zero
    failures and zero errors and no secret-like tokens.
  * Produces a stable JSON schema even for missing/unreadable reports.
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import tempfile
from pathlib import Path
from typing import Any

SECRET_PATTERNS = [
    # Generic labels only; matched text is never echoed.
    re.compile(r"whsec_[A-Za-z0-9_]{16,}"),
    re.compile(r"(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9_]{16,}"),
    re.compile(
        r"(?im)^\s*(?:stripe[_-]?(?:secret|webhook[_-]?secret))\s*=\s*[^\s'\"]+"
    ),
]

SUMMARY_LINE = re.compile(r"(?im)^\s*Tests:\s*(?P<body>[^\r\n]*)")
PASSED = re.compile(r"\b(\d+)\s+passed\b")
FAILED = re.compile(r"\b(\d+)\s+failed\b")
ERRORS = re.compile(r"\b(\d+)\s+errors?\b")
ASSERTIONS = re.compile(r"\((\d+)\s+assertions?\)")
FAILURE_MARKERS = re.compile(r"(?im)^\s*(FAILURES!|ERRORS!)\s*$")


def scan_text_for_secrets(text: str) -> list[str]:
    """Return generic labels only. Never return the matched text."""
    findings: list[str] = []
    for idx, pattern in enumerate(SECRET_PATTERNS, start=1):
        if pattern.search(text):
            findings.append(f"secret_pattern_{idx}_matched")
    return findings


def _empty_result(status: str, detail: str) -> dict[str, Any]:
    return {
        "status": status,
        "detail": detail,
        "has_summary": False,
        "passed_count": 0,
        "failed_count": 0,
        "error_count": 0,
        "assertion_count": 0,
        "secret_findings": [],
        "failure_markers": [],
    }


def analyze_test_report(report_path: Path) -> dict[str, Any]:
    if not report_path.is_file():
        return _empty_result("missing_report", "report file not found")

    try:
        data = report_path.read_bytes()
    except OSError:
        return _empty_result("unreadable_report", "report file could not be read")

    # PowerShell redirection (*>) writes UTF-16LE with a BOM on Windows.
    # Detect it explicitly so a valid green report is not misread as empty.
    if data.startswith((b"\xff\xfe", b"\xfe\xff")):
        raw = data.decode("utf-16", errors="replace")
    else:
        raw = data.decode("utf-8", errors="replace")
        if raw.startswith("\ufeff"):
            raw = raw[1:]

    secret_hits = scan_text_for_secrets(raw)
    markers = sorted({m.upper() for m in FAILURE_MARKERS.findall(raw)})

    # PHPUnit omits "0 failed"/"0 errors" when there are none, so parse the
    # final "Tests: ..." line rather than summing every number in the log.
    summaries = SUMMARY_LINE.findall(raw)
    body = summaries[-1] if summaries else ""

    def last_int(pattern: re.Pattern[str]) -> int:
        values = pattern.findall(body)
        return int(values[-1]) if values else 0

    passed_count = last_int(PASSED)
    failed_count = last_int(FAILED)
    error_count = last_int(ERRORS)
    assertion_count = last_int(ASSERTIONS)
    has_summary = bool(body.strip()) and passed_count > 0

    ok = (
        has_summary
        and failed_count == 0
        and error_count == 0
        and not markers
        and not secret_hits
    )

    return {
        "status": "pass" if ok else "needs_attention",
        "detail": "parsed final summary line" if has_summary else "no summary line",
        "has_summary": has_summary,
        "passed_count": passed_count,
        "failed_count": failed_count,
        "error_count": error_count,
        "assertion_count": assertion_count,
        "secret_findings": secret_hits,
        "failure_markers": markers,
    }


def run_self_test() -> dict[str, Any]:
    """Exercise the parser with synthetic reports. No real secrets are used."""
    good = (
        "PASS Tests\\Feature\\ExampleTest\n"
        "  \u2713 that true is true\n"
        "  Tests:    697 passed (24873 assertions)\n"
    )
    bad = (
        "Tests:    2 failed, 695 passed (24873 assertions)\n"
        "FAILURES!\n"
    )
    # Built from parts so this file never contains a contiguous token literal.
    secret = (
        "Tests:    697 passed (24873 assertions)\n"
        + "wh" + "sec_" + "A" * 24 + "\n"
    )
    no_summary = "PASS Tests\\Feature\\ExampleTest\n  \u2713 one passed\n"
    utf16 = "  Tests:    12 passed (34 assertions)\n".encode("utf-16")
    bom = "\ufeff  Tests:    3 passed (9 assertions)\n"

    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)

        def check(name: str, text: str | bytes | None) -> dict[str, Any]:
            p = root / f"{name}.txt"
            if text is not None:
                if isinstance(text, bytes):
                    p.write_bytes(text)
                else:
                    p.write_text(text, encoding="utf-8")
            return analyze_test_report(p)

        cases = {
            "clean": check("clean", good),
            "failed": check("failed", bad),
            "secret": check("secret", secret),
            "no_summary": check("no_summary", no_summary),
            "utf16": check("utf16", utf16),
            "bom": check("bom", bom),
            "missing": check("missing", None),
        }

    expected = {
        "clean": "pass",
        "failed": "needs_attention",
        "secret": "needs_attention",
        "no_summary": "needs_attention",
        "utf16": "pass",
        "bom": "pass",
        "missing": "missing_report",
    }
    failures = [name for name, want in expected.items() if cases[name]["status"] != want]
    return {
        "status": "pass" if not failures else "needs_attention",
        "cases": {name: result["status"] for name, result in cases.items()},
        "failed_cases": failures,
    }


def main() -> int:
    parser = argparse.ArgumentParser(
        description="VentureX ERP & CRM safe training/audit helper"
    )
    parser.add_argument("--report", type=Path, help="Path to test output file")
    parser.add_argument(
        "--out", type=Path, default=Path("storage/app/venturex_audit_summary.json")
    )
    parser.add_argument(
        "--self-test", action="store_true", help="Run built-in parser checks"
    )
    args = parser.parse_args()

    if args.self_test:
        result = run_self_test()
    elif args.report:
        result = analyze_test_report(args.report)
    else:
        parser.error("provide --report or --self-test")

    args.out.parent.mkdir(parents=True, exist_ok=True)
    args.out.write_text(json.dumps(result, indent=2), encoding="utf-8")
    print(json.dumps(result))
    return 0 if result["status"] == "pass" else 1


if __name__ == "__main__":
    sys.exit(main())
