from __future__ import annotations

import re
import subprocess
from collections import defaultdict
from pathlib import Path

ROOT = Path(r"C:\MY_ERP")
EVIDENCE = ROOT / "AUDIT" / "evidence"
EVIDENCE.mkdir(parents=True, exist_ok=True)

PATTERNS = {
    "gumroad_token": re.compile(rb"GUMROAD[_-]?ACCESS[_-]?TOKEN[ \t]*=[ \t]*[\"']?[A-Za-z0-9]{16,}", re.I),
    "github_pat": re.compile(rb"ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}"),
    "aws_key": re.compile(rb"AKIA[0-9A-Z]{16}"),
    "stripe_live": re.compile(rb"sk_live_[A-Za-z0-9]{16,}|rk_live_[A-Za-z0-9]{16,}"),
    "stripe_test": re.compile(rb"sk_test_[A-Za-z0-9]{16,}"),
    "stripe_webhook": re.compile(rb"whsec_[A-Za-z0-9]{16,}"),
    "slack_token": re.compile(rb"xox[baprs]-[A-Za-z0-9-]{10,}"),
    "private_key": re.compile(rb"-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----"),
    "app_debug_true": re.compile(rb"^APP_DEBUG[ \t]*=[ \t]*(true|1)\b", re.I | re.M),
    "personal_path": re.compile(rb"C:\\MY_ERP|C:/MY_ERP|C:\\Users\\chatu|C:/Users/chatu|/home/chatu", re.I),
}

GREP_PATTERN = (
    r"(AKIA[0-9A-Z]{16}|ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}|"
    r"sk_live_[A-Za-z0-9]{16,}|rk_live_[A-Za-z0-9]{16,}|sk_test_[A-Za-z0-9]{16,}|"
    r"whsec_[A-Za-z0-9]{16,}|xox[baprs]-[A-Za-z0-9-]{10,}|"
    r"-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----|"
    r"GUMROAD_ACCESS_TOKEN[ \t]*=[ \t]*[A-Za-z0-9]{16,})"
)

PLACEHOLDER_HINTS = ("example", "sample", "your", "change", "replace", "dummy", "test", "placeholder", "xxx", "none", "null", "localhost", "root", "secret", "password", "changeme")
ENV_KEY_RULE = re.compile(rb"^([A-Z0-9_]+)[ \t]*=[ \t]*(.*)$", re.M)


def git(args: list[str]) -> str:
    result = subprocess.run(["git", "-C", str(ROOT), *args], stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    return result.stdout.decode("utf-8", "replace")


def line_of(data: bytes, pos: int) -> int:
    return data.count(b"\n", 0, pos) + 1


def main() -> None:
    tracked = [p for p in git(["ls-files", "-z"]).split("\0") if p]
    current_hits: dict[str, list[str]] = defaultdict(list)
    env_review: list[str] = []

    for rel in tracked:
        path = ROOT / rel
        if not path.is_file() or path.stat().st_size > 5 * 1024 * 1024:
            continue
        data = path.read_bytes()
        for label, pattern in PATTERNS.items():
            lines = sorted({str(line_of(data, m.start())) for m in pattern.finditer(data)})
            if lines:
                current_hits[label].append(f"{rel}:{','.join(lines[:20])}")
        if rel.endswith(".env.example") or rel.endswith(".env.docker"):
            for m in ENV_KEY_RULE.finditer(data):
                value = m.group(2).strip().strip(b"\"'").strip()
                if not value:
                    continue
                lowered = value.decode("utf-8", "replace").lower()
                if not any(hint in lowered for hint in PLACEHOLDER_HINTS):
                    env_review.append(f"{rel}:{line_of(data, m.start())} key={m.group(1).decode('ascii', 'replace')} value_length={len(value)}")

    history_hits: list[str] = []
    commits = [c for c in git(["rev-list", "--all"]).splitlines() if c]
    for commit in commits:
        result = subprocess.run(
            ["git", "-C", str(ROOT), "grep", "-l", "-I", "-E", GREP_PATTERN, commit, "--"],
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            check=False,
        )
        for line in result.stdout.decode("utf-8", "replace").splitlines():
            if line:
                history_hits.append(f"{commit[:12]}:{line}")

    current_lines = ["CURRENT TRACKED FILE SECRET/PATTERN SCAN (locations only; values not printed)", ""]
    for label in PATTERNS:
        items = current_hits.get(label, [])
        current_lines.append(f"{label}={len(items)}")
        for item in items[:50]:
            current_lines.append(f"  {item}")
        if len(items) > 50:
            current_lines.append(f"  ... and {len(items) - 50} more")
    current_lines += ["", "NON-PLACEHOLDER ENV EXAMPLE VALUES (key, line, length only)", ""]
    current_lines += env_review[:200] or ["None"]
    (EVIDENCE / "secret_scan_current.txt").write_text("\n".join(current_lines) + "\n", encoding="utf-8", newline="\n")

    history_lines = [
        f"GIT HISTORY SECRET PATTERN SCAN — commits scanned: {len(commits)}",
        "Locations only; values not printed. A hit may be a false positive and must be reviewed.",
        "",
    ]
    history_lines += history_hits[:1000] or ["No hits"]
    if len(history_hits) > 1000:
        history_lines.append(f"... and {len(history_hits) - 1000} more")
    (EVIDENCE / "secret_scan_history.txt").write_text("\n".join(history_lines) + "\n", encoding="utf-8", newline="\n")

    for label in PATTERNS:
        print(f"CURRENT_{label.upper()}={len(current_hits.get(label, []))}")
    print(f"ENV_NON_PLACEHOLDER_REVIEW={len(env_review)}")
    print(f"HISTORY_PATTERN_HITS={len(history_hits)}")


if __name__ == "__main__":
    main()
