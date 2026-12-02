from __future__ import annotations

import re
import subprocess
from pathlib import Path

ROOT = Path(r"C:\MY_ERP")
EVIDENCE = ROOT / "AUDIT" / "evidence" / "secret_scan_history.txt"
PATTERN = re.compile(
    rb"AKIA[0-9A-Z]{16}|ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}|"
    rb"sk_live_[A-Za-z0-9]{16,}|rk_live_[A-Za-z0-9]{16,}|sk_test_[A-Za-z0-9]{16,}|"
    rb"whsec_[A-Za-z0-9]{16,}|xox[baprs]-[A-Za-z0-9-]{10,}|"
    rb"-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----|"
    rb"GUMROAD_ACCESS_TOKEN[ \t]*=[ \t]*[A-Za-z0-9]{16,}",
    re.I,
)
PLACEHOLDER_HINTS = ("example", "sample", "your", "change", "replace", "dummy", "test", "placeholder", "xxx", "none", "null")
seen = set()

for raw in EVIDENCE.read_text(encoding="utf-8").splitlines():
    if not raw or raw.startswith("GIT HISTORY") or raw.startswith("Locations") or raw.startswith("No hits") or raw.startswith("... and"):
        continue
    parts = raw.split(":", 2)
    if len(parts) != 3:
        continue
    commit, _full_commit, path = parts
    key = (commit, path)
    if key in seen:
        continue
    seen.add(key)
    result = subprocess.run(["git", "-C", str(ROOT), "show", f"{commit}:{path}"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, check=False)
    data = result.stdout
    matches = list(PATTERN.finditer(data))
    classifications = []
    for match in matches:
        line_start = data.rfind(b"\n", 0, match.start()) + 1
        line_end = data.find(b"\n", match.end())
        line = data[line_start: line_end if line_end != -1 else len(data)]
        low = line.decode("utf-8", "replace").lower()
        classifications.append("placeholder-like" if any(h in low for h in PLACEHOLDER_HINTS) else "non-placeholder-review")
    print(f"commit={commit} path={path} matches={len(matches)} classes={sorted(set(classifications))}")
