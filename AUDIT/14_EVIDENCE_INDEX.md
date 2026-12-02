# Evidence Index

- Timestamp: `2026-12-01 17:25 UTC`

| File | What it proves |
|---|---|
| `AUDIT/00_PROJECT_INVENTORY.md` | Phase 0 discovery, file counts, included/excluded paths |
| `AUDIT/00_INVENTORY_ALL_FILES.csv` | Per-file path, Git status, classification, size, hash note, type, timestamp |
| `AUDIT/01_BASELINE_REPORT.md` | Baseline commands, exit codes, environment, detected stack |
| `AUDIT/02_REMEDIATION_LOG.md` | Every applied change with before/after rationale |
| `AUDIT/03_SECURITY_FINDINGS.md` | Security findings, severity, disposition, scope limits |
| `AUDIT/04_DATABASE_REVIEW.md` | Migrations, transactions, locks, constraints, backup gap |
| `AUDIT/05_PERFORMANCE_REVIEW.md` | Build size, caching, measured vs unmeasured performance controls |
| `AUDIT/06_GITHUB_COMPLIANCE.md` | Repository metadata, workflows, refs, blocked remote checks |
| `AUDIT/07_MARKETPLACE_VALIDATION.md` | SaaS vs Action applicability and Action metadata validation |
| `AUDIT/08_TEST_RESULTS.md` | Final test/build/audit results and local limitations |
| `AUDIT/09_103_CHECK_MATRIX.md` | All 103 IDs with files, tests, evidence, status, residual risk |
| `AUDIT/10_PRODUCTION_READINESS_REPORT.md` | Release gates and final GO/NO-GO recommendation |
| `AUDIT/11_DISASTER_RECOVERY_RUNBOOK.md` | Documented recovery procedure and RTO/RPO targets |
| `AUDIT/12_RELEASE_CHECKLIST.md` | Locally evidenced vs blocked release tasks |
| `AUDIT/13_KNOWN_LIMITATIONS.md` | Honest limitations and unverified controls |
| `AUDIT/evidence/secret_scan_current.txt` | Location-only current tracked-file pattern scan |
| `AUDIT/evidence/secret_scan_history.txt` | Location-only 116-commit history pattern scan |
| `AUDIT/evidence/full_test_baseline.txt` | Baseline full `php artisan test` output |
| `AUDIT/evidence/full_test_final.txt` | Final full `php artisan test` output and exit code |
| `AUDIT/evidence/phase5_targeted_final.txt` | Final Phase 5/7 targeted regression result |
| `AUDIT/evidence/repeat_556_targeted.txt` | 556 repeated targeted regression iterations |
| `AUDIT/evidence/github_validation.txt` | Local GitHub/Marketplace validator result |
| `AUDIT/evidence/final_gauntlet.txt` | Consolidated final command outputs and explicit BLOCKED items |
| `AUDIT/evidence/github_public_api.txt` | Unauthenticated public repo, tag, release, CI and Marketplace page evidence |
| `AUDIT/validate_github.py` | Reproducible GitHub/Marketplace readiness validator |
| `release/venturex-deploy-action/RELEASE_NOTES_v1.3.0_CORRECTED.md` | Corrected release title/body prepared for authenticated remote edit |
| `AUDIT/backups/` | Original copies of files modified during remediation |
| `release/VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip` | Refreshed buyer artifact; SHA-256 `8deaa03178a734d908e1eb1409f11437d46d3b141d44a57b6ec0e2ae3d304eae` |
| `AUDIT/scan_secrets.py` | Reproducible secret/pattern scanner used for current and history scans |
| `AUDIT/generate_inventory.py` | Reproducible inventory generator |
| `AUDIT/generate_reports.py` | Reproducible generator for all audit deliverables |
| `AUDIT/15_PHASE8_FINAL_REPORT.md` | Phase 8 GO/NO-GO, change summary and authorized publication commands |

## Reproduction order

1. `python AUDIT/generate_inventory.py`
2. `python AUDIT/scan_secrets.py`
3. `php artisan test --colors=never` (capture to `AUDIT/evidence/full_test_final.txt` and append `FULL_TEST_EXIT=<code>`)
4. `php artisan test --filter='Phase5(Hardening|Verification)Test' --colors=never` (capture to `AUDIT/evidence/phase5_targeted_final.txt`)
5. `python AUDIT/validate_github.py`
6. Rebuild the buyer ZIP, then `python AUDIT/generate_reports.py`
