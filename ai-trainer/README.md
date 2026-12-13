# VentureX Continuous Domain Learning & Evaluation Engine

Bounded, offline-safe learning support for VentureX ERP & CRM. This package
never mutates live PHP controllers, migrations or production data. It scores
deterministic SME trading, procurement, landed-cost, inventory, finance, CRM
and security cases, captures corrections, records structured reflections, and
promotes a checksummed knowledge pack only when every case passes.

## Safety properties

- Promotion is refused unless `failed_cases == 0`, the score is at least
  `99.999`, and results are present.
- Self-healing only rewrites an in-memory candidate response: it re-adds the
  domain assertions a case is missing, then re-evaluates. It never edits live
  PHP controllers, migrations, production data or customer records.
- Self-improvement reads captured SME corrections and reuses a correction only
  when the resulting response still passes every domain assertion.
- The self-model is deterministic self-description (capabilities, limits,
  coverage, confidence), **not** consciousness or subjective awareness.
- Every write is atomic, confined to `storage/ai_training/`, and ignored by Git.
- Secret-like values (webhook secrets, API keys, `VX-****-****` vouchers) are
  replaced with `[REDACTED]` before anything is stored.
- No network access, API keys or real AppSumo codes are required.

## Commands

```bash
# Full offline self-test in a temporary directory
python ai-trainer/venturex_trainer.py --self-test

# Train: evaluate, self-heal, record reflections, promote (gated)
python ai-trainer/venturex_trainer.py --train 3

# Evaluate and promote one cycle into storage/ai_training (gated)
python ai-trainer/venturex_trainer.py

# Verify an existing promoted pack
python ai-trainer/venturex_trainer.py --verify-only

# Deterministic reasoning trace for one case
python ai-trainer/venturex_trainer.py --explain TRADE-001

# Bounded self-model: capabilities, limits, coverage, confidence
python ai-trainer/venturex_trainer.py --self-assess

# Unit tests (31)
python -m unittest discover -s ai-trainer -p "test_*.py" -v
```

Each `--train` cycle: evaluate -> self-heal missing assertions -> record
reflections -> promote only if clean -> verify checksum. The number of cycles
is capped at 5.

## Outputs (git-ignored)

- `storage/ai_training/verified_knowledge.json` — promoted pack checksum.
- `storage/ai_training/latest_eval_report.json` — per-case evaluation.
- `storage/ai_training/corrections.json` — redacted SME corrections.
- `storage/ai_training/reflections.json` — structured reflection memory.
- `storage/ai_training/verified_incidents.json` — resolved issues with root
  cause, verified fix, regression test and approver (only written when every
  proof gate passes).
- `storage/ai_training/self_model.json` — bounded self-assessment snapshot.

These are runtime learning records, not source code, and are excluded from the
release ZIPs.
