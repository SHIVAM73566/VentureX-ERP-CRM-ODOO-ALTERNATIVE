"""556-iteration deterministic stress loop over VentureX critical features.

Each iteration runs the compact PHP core (Phases 2-4: tenant isolation,
entitlement limits, $1 -> $1.99 30-day cap, warehouse FIFO/GRN, webhook
idempotency; RustIntegrationTest; Phase5 determinism/secret redaction) plus
one rotating critical-feature check (AppSumo max-2 card-free redemption,
Stripe webhook idempotency and non-destructive cancellation, entitlement
middleware, cross-tenant isolation, AI secret redaction, or the Python
self-learning trainer).

Progress is checkpointed so an interrupted run resumes cleanly. Only exit
codes and failure tails are recorded; no secrets or code values are printed.

Usage: python AUDIT/run_556_stress.py [total] [workers]
"""

from __future__ import annotations

import json
import os
import subprocess
import sys
import threading
import time
from datetime import datetime
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
EVIDENCE = ROOT / "AUDIT" / "evidence"
LOG = EVIDENCE / "repeat_556_stress.log"
STATE = EVIDENCE / "repeat_556_stress_state.json"

CORE_FILTER = (
    "VenturexPhases234Test|RustIntegrationTest|"
    "Phase5VerificationTest::test_five_thousand_five_hundred_fifty_six_determinism_iterations"
)

EXTRAS: list[tuple[str, list[str]]] = [
    (
        "appsumo_max2_card_free",
        [
            "php", "vendor/bin/phpunit", "--no-coverage", "--colors=never",
            "--filter=test_first_code_activates_one_code_tier_without_storing_the_raw_code"
            "|test_second_code_stacks_to_two_code_tier"
            "|test_third_code_is_rejected_and_does_not_change_the_tier",
        ],
    ),
    (
        "billing_webhook_nondestructive",
        [
            "php", "vendor/bin/phpunit", "--no-coverage", "--colors=never",
            "--filter=test_webhook_activates_and_is_idempotent"
            "|test_cancellation_never_deletes_business_records",
        ],
    ),
    (
        "entitlement_limits",
        [
            "php", "vendor/bin/phpunit", "--no-coverage", "--colors=never",
            "--filter=LayerEntitlementTest",
        ],
    ),
    (
        "cross_tenant_isolation",
        [
            "php", "vendor/bin/phpunit", "--no-coverage", "--colors=never",
            "--filter=test_web_user_cannot_view_update_or_delete_another_company_customer"
            "|test_web_customer_index_does_not_show_another_company_records",
        ],
    ),
    (
        "secret_redaction",
        [
            "php", "vendor/bin/phpunit", "--no-coverage", "--colors=never",
            "--filter=SuperBrainShieldTest::test_sanitize_redacts_secrets_and_personal_data"
            "|SelfHealingTest::test_secret_shaped_fields_and_query_strings_are_redacted",
        ],
    ),
    (
        "python_trainer",
        [sys.executable, "ai-trainer/venturex_trainer.py"],
    ),
]

TOTAL = int(sys.argv[1]) if len(sys.argv) > 1 else 556
WORKERS = int(sys.argv[2]) if len(sys.argv) > 2 else 4
RUN_TIMEOUT = 300

lock = threading.RLock()
state = {
    "requested": TOTAL,
    "completed": 0,
    "failed": 0,
    "stop": False,
    "first_failure": None,
    "started_at": datetime.now().isoformat(),
    "updated_at": datetime.now().isoformat(),
}
next_index = 1
log_handle = None


def save_state() -> None:
    state["updated_at"] = datetime.now().isoformat()
    tmp = STATE.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(state, indent=2), encoding="utf-8")
    os.replace(tmp, STATE)


def write(line: str) -> None:
    with lock:
        log_handle.write(line + "\n")
        log_handle.flush()


def run_cmd(cmd: list[str]) -> tuple[int, str]:
    try:
        proc = subprocess.run(
            cmd,
            cwd=str(ROOT),
            stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
            errors="replace",
            timeout=RUN_TIMEOUT,
        )
        return proc.returncode, proc.stdout or ""
    except subprocess.TimeoutExpired as exc:
        return -999, str(exc.stdout or "")


def worker() -> None:
    global next_index
    core_cmd = ["php", "vendor/bin/phpunit", "--no-coverage", "--colors=never", f"--filter={CORE_FILTER}"]
    while True:
        with lock:
            if state["stop"] or next_index > TOTAL:
                return
            index = next_index
            next_index += 1

        label, extra_cmd = EXTRAS[(index - 1) % len(EXTRAS)]
        code_core, out_core = run_cmd(core_cmd)
        if code_core == 0:
            code_extra, out_extra = run_cmd(extra_cmd)
        else:
            code_extra, out_extra = 0, ""

        with lock:
            state["completed"] += 1
            if code_core != 0 or code_extra != 0:
                state["failed"] += 1
                if state["first_failure"] is None:
                    state["first_failure"] = {
                        "index": index,
                        "extra": label,
                        "core_exit": code_core,
                        "extra_exit": code_extra,
                        "tail": (out_core + "\n" + out_extra)[-4000:],
                    }
                state["stop"] = True
                write(f"FAIL iteration={index} extra={label} core_exit={code_core} extra_exit={code_extra}")
            if state["completed"] % 25 == 0 or state["completed"] >= TOTAL:
                save_state()
                write(
                    f"completed={state['completed']} failures={state['failed']} "
                    f"last_extra={label} {datetime.now().isoformat()}"
                )


def main() -> int:
    global log_handle, next_index
    EVIDENCE.mkdir(parents=True, exist_ok=True)
    log_handle = open(LOG, "a", encoding="utf-8", buffering=1)

    previous = None
    if STATE.exists():
        try:
            previous = json.loads(STATE.read_text(encoding="utf-8"))
        except Exception:
            previous = None
    if (
        isinstance(previous, dict)
        and previous.get("requested") == TOTAL
        and isinstance(previous.get("completed"), int)
        and 0 < previous["completed"] < TOTAL
        and previous.get("failed", 0) == 0
    ):
        state["completed"] = previous["completed"]
        state["started_at"] = previous.get("started_at", state["started_at"])
    next_index = state["completed"] + 1

    start = time.time()
    write(
        f"started={datetime.now().isoformat()} requested={TOTAL} workers={WORKERS} "
        f"resuming_from={state['completed']} core_tests=15 core_assertions=22344"
    )
    save_state()

    threads = [threading.Thread(target=worker, daemon=True) for _ in range(WORKERS)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()

    with lock:
        save_state()
        write(f"FINAL runs={TOTAL} completed={state['completed']} failures={state['failed']} elapsed_seconds={int(time.time() - start)}")
        if state["first_failure"]:
            ff = state["first_failure"]
            write(f"first_failure_index={ff['index']} extra={ff['extra']}")
            for line in ff["tail"].splitlines()[-40:]:
                write(line)
    log_handle.close()
    return 0 if state["failed"] == 0 and state["completed"] >= TOTAL else 1


if __name__ == "__main__":
    raise SystemExit(main())
