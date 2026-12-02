from __future__ import annotations

import re
from pathlib import Path

ROOT = Path(r"C:\MY_ERP")
FILES = [
    "license-server/README.md",
    "documentation/INSTALLATION.md",
    "license-server/.env.example",
    "docs/ARCHITECTURE_AUDIT.md",
    "release/ACQUIRE-COM-LISTING.md",
    "release/shopify-connector/README.md",
]
PATTERNS = {
    "secret_token": re.compile(
        rb"AKIA[0-9A-Z]{16}|ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}|"
        rb"sk_live_[A-Za-z0-9]{16,}|rk_live_[A-Za-z0-9]{16,}|sk_test_[A-Za-z0-9]{16,}|"
        rb"whsec_[A-Za-z0-9]{16,}|xox[baprs]-[A-Za-z0-9-]{10,}|"
        rb"GUMROAD_ACCESS_TOKEN[ \t]*=[ \t]*[A-Za-z0-9]{16,}",
        re.I,
    ),
    "private_key": re.compile(rb"-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----"),
    "debug_true": re.compile(rb"APP_DEBUG[ \t]*=[ \t]*(true|1)\b", re.I),
    "personal_path": re.compile(rb"C:\\\\MY_ERP|C:/MY_ERP|C:\\\\Users\\\\chatu|C:/Users/chatu|/home/chatu", re.I),
}
PLACEHOLDER_HINTS = ("example", "sample", "your", "change", "replace", "dummy", "test", "placeholder", "xxx", "none", "null")


def classify(value: bytes) -> str:
    low = value.decode("utf-8", "replace").lower()
    return "placeholder-like" if any(h in low for h in PLACEHOLDER_HINTS) else "non-placeholder-review"


for rel in FILES:
    path = ROOT / rel
    print(f"FILE={rel}")
    if not path.exists():
        print("  MISSING=1")
        continue
    data = path.read_bytes()
    found = False
    for label, pattern in PATTERNS.items():
        for match in pattern.finditer(data):
            line_start = data.rfind(b"\n", 0, match.start()) + 1
            line_end = data.find(b"\n", match.end())
            line = data[line_start: line_end if line_end != -1 else len(data)]
            line_no = data.count(b"\n", 0, match.start()) + 1
            print(f"  {label} line={line_no} class={classify(line)}")
            found = True
    if not found:
        print("  NO_MATCH=1")
