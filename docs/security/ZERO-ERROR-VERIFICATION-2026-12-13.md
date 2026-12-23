# VentureX ERP & CRM — Zero-Error Verification Record (2026-12-13)

Scope: Sentinel Brain security integration, enterprise training dataset, full
application test suite, AI trainer, Rust security engine, release packaging and
GitHub CI/Marketplace state.

Environment: PHP 8.4.24 / Laravel 13.x, SQLite local, Windows 11; GitHub Actions
`ubuntu-24.04` (PHP 8.4 + MySQL 8 service). Product version `2.7.1`; release
filenames remain `v2.7` by design.

## 1. Local gates (all executed on this commit series)

| # | Gate | Command | Result |
|---|------|---------|--------|
| 1 | Full PHP suite | `php artisan test --no-coverage` | **OK (717 tests, 24,997 assertions)** — 0 failures, 0 errors. Local Windows run with `MFA_ENFORCE=true` (CI-equivalent `.env`): 32:53.61. Ubuntu CI run 49138430713: success |
| 2 | Sentinel regression suite | `php artisan test --filter=SentinelBrainTest` | **12 passed, 63 assertions**, 0 failed |
| 3 | Rust suite | `cargo test --release` | **43 passed, 0 failed** (39 lib + 2 CLI + 2 integration), exit 0 |
| 4 | Rust format | `cargo fmt -- --check` | clean, exit 0 |
| 5 | Rust lints | `cargo clippy --all-targets -- -D warnings` | clean, exit 0 |
| 6 | Python trainer unit tests | `python -m unittest discover -s ai-trainer` | **31 tests OK**, 0 failed |
| 7 | Trainer self-test | `venturex_trainer.py --self-test` | score **100.0**, failed 0, verified true |
| 8 | Trainer training | `venturex_trainer.py --train 3` | 3 cycles, score **100.0**, failed 0, verified true |
| 9 | Promoted pack check | `venturex_trainer.py --verify-only` | OK, verified true |
| 10 | Trainer self-assessment | `venturex_trainer.py --self-assess` | 6/6 domain coverage, knowledge verified |
| 11 | Python repetition gate | `python_repetitions_state.json` | requested **5,556**, completed **5,556**, failed **0**, skipped **0** |
| 12 | Dataset audit gate | `generate_venturex_enterprise_data.py` | **AUDIT PASSED: 0 errors across 7 datasets**; GL balanced to the cent |
| 13 | Enterprise streaming import | `venturex:import-enterprise-data` | **1,390,004 rows / 9 datasets**, 0 errors, peak 52 MB |
| 14 | Index benchmark | `venturex:benchmark-enterprise-data` | **16/16 probes index-backed, <100 ms**, PASSED |
| 15 | Sentinel chain verify | `php artisan sentinel:verify` | OK, `key_source=key_file`, exit 0 |
| 16 | Sentinel self-audit | `php artisan sentinel:self-audit` | training_freshness pass, pending_proposals pass (0), chain_integrity pass |
| 17 | RAG indexing + self-training | `php artisan rag:sync --train` | 84 pipelines registered, 4,012 docs indexed, self-training pass, exit 0 |
| 18 | Approval-gated promotion | `sentinel:governance approve/apply` | 1 applied, **0 errors** (bounded `rag_weight_batch`) |
| 19 | Code style | `vendor/bin/pint --test` | **passed** (repo-wide) |
| 20 | PHP syntax | `php -l` on 555 first-party files | 0 syntax errors |
| 21 | Composer validity | `composer validate` | valid |
| 22 | Composer advisories | `composer audit --locked` | **No security vulnerability advisories** |
| 23 | npm advisories | `npm audit --audit-level=high` | **0 vulnerabilities** |
| 24 | npm build | `npm run build` | built successfully |
| 25 | Front-end vault | `vault_test.mjs` | **ALL PASSED** |
| 26 | Workflow/Marketplace config | `AUDIT/validate_workflows.py` | ALL WORKFLOW AND MARKETPLACE VALIDATIONS PASSED |
| 27 | Release ZIP safety | `AUDIT/test_release_safety.ps1` | **PASS** |
| 28 | Repository scanner | `audit_scan.py` | 39 leads, all reviewed and benign |

## 2. GitHub state

| Item | Evidence | Status |
|---|---|---|
| Branch CI (`ci.yml`) | run **49138430713** @ `c9b5a90` | **success** — all steps, including step 29 test suite (**717 passed / 24,997 assertions**) and step 30 MySQL 8 smoke test |
| Branch CI (first attempt) | run 49133099425 @ `c73d1fd` | failed on E-22 (47 tests); root cause and fix documented below |
| Security Audit (`security.yml`) | run **49138430923** @ `c9b5a90` | **success** (composer audit + secret scan + composer validate) |
| Marketplace Action repo CI | run **49141430186** @ `bb28ae4` | **success** (actionlint + Marketplace metadata + forbidden-pattern scan) |
| Marketplace Action repo `main` | `bb28ae4` = pinned submodule commit | in sync |
| Pages workflow | triggers on `main` only (+ manual dispatch) | unchanged, no branch deploy needed |

### CI run 49133099425 failure and fix (E-22)

The first branch CI run reached the test step and failed 47 of 717 tests. Every
failure shared one shape: an authenticated privileged user was redirected (302)
instead of reaching the route, so settings writes and uploads never happened.
`ai.support-assistant.ask` also returned 302 instead of 200 and
`UploadSecurityTest` could not find the stored logo path.

Root cause: the workflow copies `.env.example` to `.env`, and that file ships
`MFA_ENFORCE=true` for production safety. The local `.env` has
`MFA_ENFORCE=false`, which is why the suite was green locally. The tests were
reading a deployment policy from the environment instead of pinning it.

Fix: `tests/TestCase::setUp()` now sets
`config(['security.mfa.enforce' => false])` for every test. MFA-specific tests
still opt in per test via `config(['security.mfa.enforce' => true])`, so MFA
behaviour remains covered. This was reproduced exactly before the fix
(`MFA_ENFORCE=true` → same 47 failures) and the previously failing classes then
passed: **OK (140 tests, 521 assertions)**. The next full branch run,
**49138430713 @ `c9b5a90`**, completed **success** at
2026-12-13T17:32:07Z: step 29 `Run test suite` → 717 passed / 24,997
assertions, step 30 `MySQL 8 migration and tenant-isolation smoke test` →
**OK (9 tests, 40 assertions)**.

### Why the branch previously had zero runs

`ci.yml` and `security.yml` restricted `push` runs to
`[main, layers-v1, phase0-baseline-audit]`. Pushing the integration branch
therefore started no workflow at all. Fixed by adding the branch to both push
lists and adding `workflow_dispatch` to CI. This is an error fix, not a test
result adjustment.

### Historical failures (not current errors)

The GitHub API reports 101 historical failed runs. All are from 2026-12-02 to
2026-12-05 on `main` before the hardening merges, or on unmerged Dependabot
pull-request branches. No Dependabot major was merged. Recent `main` CI, Pages
and Scheduled Full Test Suite runs are green (e.g. scheduled run 49129302974,
2026-12-13).

## 3. Marketplace state

- Listing: `https://github.com/marketplace/actions/venturex-erp-crm-deploy`
  (HTTP 200).
- Latest published release: `v1.3.5`.
- Listing text (rendered from the action repository default branch) refreshed on
  2026-12-13 to **717 tests / 24,997 assertions / 555 first-party PHP files /
  43 Rust tests / 31 Python tests**, commit `bb28ae4`, CI green (run 49141430186).
- Publishing a *new* release tag (v1.3.6) requires the repository owner to
  authenticate with 2FA. `gh auth status` reports no login and no token is
  present. This is an authentication blocker for the owner, not a failing build.

## 4. Remaining honest limitations

1. Marketplace release v1.3.6 not published — owner auth/2FA required.
2. Live AI / AERO X provider calls not executed — no operator API keys; gating
   and scoring are tested with fakes.
3. MySQL parity is exercised in CI and in the 2026-12-22 local MySQL 8 company/
   workforce pilot (section 5); the default local database is SQLite.
4. The 18 upgrade packs remain 0/18 end-to-end verified and are not claimed.
5. Sentinel runtime mode remains `monitor` by design until false-positive
   tuning; enforcement was not switched on.
6. The "556 / 5,556" counts are Python-suite repetitions only; no PHP full-suite
   repetition is claimed. On 2026-12-22, an additional **556 targeted PHP
   regression iterations** and **556 Python verification-suite runs (31 tests per
   run)** were executed; these are targeted/Python repetitions, **not** 556 full
   717-test PHP suite runs.

## 5. 2026-12-22 verification addendum (MySQL 8 workforce pilot + repetitions)

- Fresh full PHP suite locally with `MFA_ENFORCE=true` (CI-equivalent env):
  **717 passed / 24,997 assertions / 0 failures**.
- Python verification suite repeated **556 times**: `requested=556 completed=556
  failed=0 elapsed_seconds=457` (31 tests per run, exit 0).
- Targeted PHP regression suite (`Phase5(Hardening|Verification)Test`) repeated
  **556 times**: see `AUDIT/evidence/repeat_556_manual.log`
  (`FINAL runs=556 failures=0`).
- GitHub state re-verified: latest `Scheduled Full Test Suite` **50908840410**
  @ `c19f180` success; `Security Audit` **50824991575** success; branch CI
  **49141846262** @ `679333a` success (717/24,997 + MySQL 8 smoke OK 9/40);
  `Security Audit` **49141846255** success; check-runs on `679333a`
  (151168369240 `test`, 151168369243 `Dependency & secret audit`) both success;
  Marketplace Action `main` `bb28ae4`, CI **49141430186** success.
- Release ZIPs rebuilt from the final source tree
  (`ZIP_REBUILD_AND_SAFETY_CHECKS_PASSED`, `REAL_ENV=0`, `FORBIDDEN=0`,
  `DEBUG_TRUE=0`). Updated hashes in `release/SHA256SUMS.txt`:
  `8c25471fe0b0f759454075562bfbc5c7ebb95681d5cddaac7fefe010220a4dc6`
  (UNIVERSAL) and
  `fb8fd7fa7704d3ea793c02f69d1fe259c92deb50f4b1989866a441e601ef110a`
  (APPSUMO).

### Real MySQL 8 company/workforce pilot (local isolated databases)

Two genuine MySQL-only defects were found and fixed (E-23, E-24 in
`docs/security/ERROR-INVENTORY.md`), plus one pilot role-seeding issue (E-25):

| Gate | Evidence | Result |
|---|---|---|
| MySQL 8 migrations | `venturex_pilot` | **60/60 OK** |
| 9-dataset enterprise import | `venturex:import-enterprise-data --truncate --verify` | **1,390,004 rows, 0 errors, 60 MB peak**, manifest match |
| 100k-employee / 25-company scale benchmark | `enterprise:scale-benchmark --mode=bench --queries=100 --workers=4` | **4/4 workers, 2,400 queries, 0 errors, 0 cross-tenant hits**, index-backed plans, max p95 52.89 ms |
| Real HTTP workforce workload | 40 employees (2 companies), 160 concurrent requests across 5 API modules | **160/160 HTTP 200, 0 5xx, 0 isolation breaches**; 4/4 direct cross-tenant probes blocked (403) |
| Staff query load simulation | `enterprise:load-test --users=500` | **1,359 queries, 0 errors** |
| Enterprise index benchmark | `venturex:benchmark-enterprise-data` | **16/16 index-backed <100 ms PASS** |
| Sentinel chain / self-audit | `sentinel:verify`, `sentinel:self-audit` | chain OK, exit 0; 0 incidents, 0 pending proposals (monitor-mode WARNs by design) |

Full pilot record: `AUDIT/evidence/WORKFORCE-MYSQL-PILOT-2026-12-22.md`.
This is a realistic local pilot, not a live production deployment with external
employees; live AI/AERO-X provider calls and the 18 upgrade packs remain untested
as stated in section 4.

## 6. 2026-12-23 advisory remediation addendum (commit `ef2557b`)

New advisories published Dec 16-22 caused real GitHub CI / Security Audit
failures on `decb72b`. Both were fixed by targeted patch/minor dependency
updates (E-26, E-27 in `docs/security/ERROR-INVENTORY.md`):

| Gate | Before | After |
|---|---|---|
| `composer audit --locked --format=summary` | 29 advisories / 8 packages (CI failed) | **No security vulnerability advisories found (0)** |
| `npm audit --audit-level=high` | 2 vulnerabilities (1 high, 1 critical; CI failed) | **found 0 vulnerabilities** |
| `composer validate --no-check-publish` | valid | **valid** |
| `npm ci && npm run build` | n/a | **OK, Vite 8.4.5 built assets** |
| Tracked-file secret scan | clean | **clean (0 matches)** |
| GitHub `Dependency & secret audit` | 158467284464 failure | **158481811736 success** |

Updated lock files: `guzzlehttp/guzzle` 8.8.1, `guzzlehttp/psr7` 3.7.0,
`league/commonmark` 2.11.1, `symfony/*` 8.2.2, `vite` 8.4.5, `es-toolkit`
1.54.0. No Dependabot major PRs were merged.
