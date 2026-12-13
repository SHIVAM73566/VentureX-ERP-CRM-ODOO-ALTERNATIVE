"""Run the VentureX Python suite N times with real, independent subprocesses.

Durable and resumable: progress is checkpointed to a JSON state file under
AUDIT/evidence/run_2026-12-11 so a machine restart does not silently lose or
inflate the count. Each repetition is a fresh `python -m unittest discover`
process; a non-zero exit is a failure.

Usage: python AUDIT/run_python_repetitions.py <total> <workers>
"""

from __future__ import annotations

import json
import os
import re
import subprocess
import sys
import threading
import time
from datetime import datetime
from pathlib import Path

REPO = Path(__file__).resolve().parents[1]
EVIDENCE = Path.home() / "vx-evidence-2026-12-11"
LOG = EVIDENCE / "python_repetitions.log"
STATE = EVIDENCE / "python_repetitions_state.json"
CMD = [sys.executable, "-m", "unittest", "discover", "-s", "ai-trainer", "-p", "test_*.py"]
RUN_TIMEOUT = 300

TOTAL = int(sys.argv[1]) if len(sys.argv) > 1 else 5556
WORKERS = int(sys.argv[2]) if len(sys.argv) > 2 else 6

lock = threading.RLock()
state = {
    "requested": TOTAL,
    "completed": 0,
    "failed": 0,
    "skipped": 0,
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


def worker() -> None:
    global next_index
    while True:
        with lock:
            if state["stop"] or next_index > TOTAL:
                return
            index = next_index
            next_index += 1

        try:
            proc = subprocess.run(
                CMD,
                cwd=str(REPO),
                stdin=subprocess.DEVNULL,
                stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT,
                text=True,
                errors="replace",
                timeout=RUN_TIMEOUT,
            )
            returncode, output = proc.returncode, proc.stdout or ""
        except subprocess.TimeoutExpired as exc:
            returncode, output = -999, (exc.stdout or "")

        with lock:
            state["completed"] += 1
            if returncode != 0:
                state["failed"] += 1
                if state["first_failure"] is None:
                    state["first_failure"] = {
                        "index": index,
                        "exit": returncode,
                        "tail": output[-4000:],
                    }
                state["stop"] = True
                write(f"FAILED at repetition {index} exit={returncode}")
            else:
                match = re.search(r"OK \(skipped=(\d+)\)", output)
                if match:
                    state["skipped"] += int(match.group(1))
            if state["completed"] % 50 == 0 or state["completed"] >= TOTAL:
                save_state()
                write(
                    f"completed={state['completed']} failures={state['failed']} "
                    f"skipped_tests={state['skipped']}"
                )


def main() -> int:
    global log_handle, next_index
    EVIDENCE.mkdir(parents=True, exist_ok=True)
    log_handle = open(LOG, "a", encoding="utf-8", buffering=1)

    # Resume a previously interrupted run from its last checkpoint. Only
    # completed, failure-free runs are resumed; anything else starts clean.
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
        state["skipped"] = previous.get("skipped", 0)
        state["started_at"] = previous.get("started_at", state["started_at"])
    next_index = state["completed"] + 1

    start = time.time()
    write(
        f"started={datetime.now().isoformat()} requested={TOTAL} workers={WORKERS} "
        f"resuming_from={state['completed']}"
    )
    save_state()

    threads = [threading.Thread(target=worker, daemon=True) for _ in range(WORKERS)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()

    elapsed = int(time.time() - start)
    with lock:
        save_state()
        write(f"repetitions_requested={TOTAL}")
        write(f"repetitions_completed={state['completed']}")
        write(f"failures={state['failed']}")
        write(f"skipped_tests={state['skipped']}")
        if state["first_failure"]:
            ff = state["first_failure"]
            write(f"first_failure_index={ff['index']} exit={ff['exit']}")
            for line in ff["tail"].splitlines()[-40:]:
                write(line)
        write(f"elapsed_seconds={elapsed}")
        write(f"finished={datetime.now().isoformat()}")
    log_handle.close()
    return 0 if state["failed"] == 0 and state["completed"] >= TOTAL else 1


if __name__ == "__main__":
    raise SystemExit(main())
