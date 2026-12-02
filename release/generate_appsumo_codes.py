#!/usr/bin/env python3
"""Resumable Gumroad/AppSumo code generator and strict CSV compliance auditor."""

from __future__ import annotations

import os
import re
import secrets
import subprocess
import sys
import time
from pathlib import Path

try:
    import requests
except ImportError:
    subprocess.check_call([sys.executable, "-m", "pip", "install", "requests"])
    import requests

# Safe default only. The real token is read from the environment and is never
# printed, logged, or written to disk by this script.
GUMROAD_ACCESS_TOKEN = os.environ.get("GUMROAD_ACCESS_TOKEN") or "PASTE_YOUR_GUMROAD_TOKEN_HERE"
TARGET_PERMALINK = "arrgpcw"
TARGET_COUNT = 1000
OUTPUT_FILE = Path(__file__).resolve().parent.parent / "appsumo_venturex_codes.csv"

BASE_URL = "https://api.gumroad.com/v2"
ALPHABET = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789"
CODE_RE = re.compile(r"^VX-[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$")
BACKOFFS = (2, 4, 8, 16)


def token_configured() -> bool:
    return GUMROAD_ACCESS_TOKEN != "PASTE_YOUR_GUMROAD_TOKEN_HERE"


def load_existing() -> set[str]:
    if not OUTPUT_FILE.exists():
        return set()
    text = OUTPUT_FILE.read_bytes().decode("utf-8")
    return {line.strip() for line in text.splitlines() if line.strip()}


def find_product() -> str:
    response = requests.get(
        f"{BASE_URL}/products",
        params={"access_token": GUMROAD_ACCESS_TOKEN},
        timeout=30,
    )
    response.raise_for_status()
    payload = response.json()
    if not payload.get("success"):
        raise RuntimeError("Gumroad product lookup failed: " + str(payload.get("message", "unknown error")))

    for product in payload.get("products") or []:
        haystack = " ".join(
            str(product.get(key) or "")
            for key in ("short_url", "custom_permalink", "url", "name")
        ).lower()
        if TARGET_PERMALINK.lower() in haystack:
            print("PRODUCT_NAME=" + str(product.get("name")))
            print("PRODUCT_ID=" + str(product.get("id")))
            return str(product.get("id"))

    raise RuntimeError("Product with permalink 'arrgpcw' was not found")


def new_code(existing: set[str]) -> str:
    while True:
        code = "VX-" + "".join(secrets.choice(ALPHABET) for _ in range(4)) + "-" + "".join(
            secrets.choice(ALPHABET) for _ in range(4)
        )
        if code not in existing:
            return code


def create_offer_code(product_id: str, code: str) -> bool:
    url = f"{BASE_URL}/products/{product_id}/offer_codes"
    payload = {
        "access_token": GUMROAD_ACCESS_TOKEN,
        "name": code,
        "offer_type": "percent",
        "amount_off": 100,
        "max_purchase_count": 1,
    }

    for attempt, delay in enumerate(BACKOFFS + (16,)):
        try:
            response = requests.post(url, data=payload, timeout=30)
            if response.status_code == 429 or response.status_code >= 500:
                time.sleep(delay)
                continue
            response.raise_for_status()
            data = response.json()
            if data.get("success"):
                return True
            message = str(data.get("message", "")).lower()
            if any(word in message for word in ("already", "exist", "taken", "unique", "duplicate")):
                return False
            raise RuntimeError("Gumroad offer code creation failed: " + str(data.get("message", "unknown error")))
        except (requests.RequestException, ValueError):
            if attempt == len(BACKOFFS):
                raise
            time.sleep(BACKOFFS[min(attempt, len(BACKOFFS) - 1)])

    raise RuntimeError("Gumroad offer code retry limit reached")


def audit() -> bool:
    raw = OUTPUT_FILE.read_bytes()

    try:
        text = raw.decode("utf-8")
        utf8_ok = not raw.startswith(b"\xef\xbb\xbf")
    except UnicodeDecodeError:
        text = ""
        utf8_ok = False

    lines = text.splitlines()
    checks = [
        ("Exact line count == 1000", len(lines) == TARGET_COUNT),
        ("Zero duplicates", len(lines) == len(set(lines))),
        (
            "Single column, no header, no commas, no quotes, no blank lines",
            all(
                line.strip() == line
                and line
                and "," not in line
                and '"' not in line
                and "'" not in line
                and "\t" not in line
                and CODE_RE.fullmatch(line) is not None
                for line in lines
            ),
        ),
        ("Every code length is between 3 and 200 characters", all(3 <= len(line) <= 200 for line in lines)),
        (
            "Clean UTF-8 plain text with LF line endings",
            utf8_ok and b"\r" not in raw and raw.endswith(b"\n"),
        ),
    ]

    for label, passed in checks:
        print("AUDIT_" + ("PASS" if passed else "FAIL") + ": " + label)

    if not all(passed for _, passed in checks):
        return False

    print("CSV_AUDIT_ALL_PASS=1")
    # Never echo raw codes, even in an audit summary.
    print("FIRST_3_CODES=REDACTED")
    return True


def main() -> int:
    existing = load_existing()
    if len(existing) > TARGET_COUNT:
        print(f"ERROR: output file already has {len(existing)} codes, expected at most {TARGET_COUNT}")
        return 1

    if len(existing) < TARGET_COUNT:
        if not token_configured():
            print("ERROR: GUMROAD_ACCESS_TOKEN is not configured in the environment")
            return 1

        product_id = find_product()
        print("RESUMING_EXISTING_CODES=" + str(len(existing)))

        with OUTPUT_FILE.open("a", encoding="utf-8", newline="\n") as handle:
            count = len(existing)
            while count < TARGET_COUNT:
                code = new_code(existing)
                if not create_offer_code(product_id, code):
                    continue

                handle.write(code + "\n")
                handle.flush()
                os.fsync(handle.fileno())

                existing.add(code)
                count += 1
                if count % 25 == 0:
                    print(f"PROGRESS {count}/{TARGET_COUNT}")
                time.sleep(0.25)
    else:
        print("RESUME_SKIPPED_TARGET_ALREADY_MET=" + str(len(existing)))

    return 0 if audit() else 1


if __name__ == "__main__":
    raise SystemExit(main())
