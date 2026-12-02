from __future__ import annotations

import re
import subprocess
from pathlib import Path

ROOT = Path(r"C:\MY_ERP")
COMMIT = "e156ca7905a3"
PATH = "license-server/README.md"
PATTERNS = {
    "aws_key": re.compile(rb"AKIA[0-9A-Z]{16}"),
    "github_pat": re.compile(rb"ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}"),
    "stripe_live": re.compile(rb"sk_live_[A-Za-z0-9]{16,}|rk_live_[A-Za-z0-9]{16,}"),
    "stripe_test": re.compile(rb"sk_test_[A-Za-z0-9]{16,}"),
    "stripe_webhook": re.compile(rb"whsec_[A-Za-z0-9]{16,}"),
    "slack": re.compile(rb"xox[baprs]-[A-Za-z0-9-]{10,}"),
    "gumroad": re.compile(rb"GUMROAD_ACCESS_TOKEN[ \t]*=[ \t]*[A-Za-z0-9]{16,}", re.I),
    "private_key": re.compile(rb"-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----"),
}

result = subprocess.run(["git", "-C", str(ROOT), "show", f"{COMMIT}:{PATH}"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, check=False)
data = result.stdout
for label, pattern in PATTERNS.items():
    for match in pattern.finditer(data):
        line_no = data.count(b"\n", 0, match.start()) + 1
        line_start = data.rfind(b"\n", 0, match.start()) + 1
        line_end = data.find(b"\n", match.end())
        line = data[line_start: line_end if line_end != -1 else len(data)]
        redacted = pattern.sub(b"<REDACTED>", line)
        print(f"label={label} line={line_no} token_length={match.end()-match.start()}")
        print("context=" + redacted.decode("utf-8", "replace")[:300] + "..." + redacted.decode("utf-8", "replace")[-120:])
