# Sentinel Brain — Error Inventory

Every error encountered during the Sentinel integration, its root cause, the fix
applied, and its current status. Status legend: **FIXED** (verified), **EXPECTED**
(by design), **BLOCKED** (needs owner/operator action), **CI-ONLY** (cannot be
reproduced locally).

---

## 1. Application / test errors

### E-01 — All Sentinel tests failed in `setUp`: "Could not verify the hashed value's configuration."
- **Cause:** test created the user with `bcrypt('password')` while
  `config/hashing.php` defaults to `argon2id`, so the `hashed` cast rejected the
  value.
- **Fix:** use `Hash::make('password')` (consistent with the rest of the suite).
- **Status:** FIXED.

### E-02 — Threat scorer assertion expected `allow` for combined content patterns.
- **Cause:** the test asserted `allow` for content that sums past the monitor
  threshold. By design, content-only patterns are capped at 50, which maps to
  `monitor`, never `block`.
- **Fix:** corrected the expectation to `monitor`; the cap and block threshold
  are unchanged.
- **Status:** FIXED (test corrected; behaviour intended).

### E-03 — Guard did not deny banned requests in `enforce` mode (returned 200).
- **Cause (real security bug):** `SentinelGuard::handle()` called `deny()` inside
  the `try` block whose broad `catch (Throwable $e)` swallowed the `HttpException`
  raised by `abort(403)`, then failed open with `$next($request)`. `deny()` also
  read the global `request()` instead of the request under inspection.
- **Fix:** compute the ban/decision inside the `try`, but return denial **outside**
  it; pass the inspected `$request` into `deny()`. Detection faults still fail
  open; explicit denials now fail closed.
- **Status:** FIXED. Guard test now asserts 403 in enforce mode and fail-open in
  monitor mode.

### E-04 — Approved RAG proposal reported applied but weight stayed unchanged.
- **Cause:** the proposal payload carried `company_id`, but the seeded pipeline
  row had a null `company_id`, so the tenant-scoped update matched zero rows.
- **Fix:** test now seeds a tenant-scoped pipeline, matching the intentional
  tenant-isolation filter in `ProposalQueue::applyRagWeights()`.
- **Status:** FIXED.

### E-05 — `tinker` unavailable; ad-hoc `php -r` with `config()` failed.
- **Cause:** Rogue/Composer tooling state; `config()` is unavailable outside a
  booted framework.
- **Workaround:** use `php artisan <command>` entry points and the test suite;
  Composer available as a phar at
  `C:\Users\chatu\AppData\Local\Temp\opencode\composer.phar`.
- **Status:** EXPECTED (environment limitation).

## 2. Rust errors

### E-06 — Windows GNU linker failure during `cargo test`.
- **Cause:** default linker resolution on the `x86_64-pc-windows-gnu` toolchain.
- **Fix:** pin the linker:
  `RUSTFLAGS="-C linker=.../rust-lld.exe -C link-self-contained=yes" cargo +stable-x86_64-pc-windows-gnu test --release`.
- **Status:** FIXED (documented workaround; release binary builds clean).
- **Result:** 39 lib + 2 CLI + 2 integration = 43 passed, 0 failed.

### E-07 — New CLI commands needed to reuse, not duplicate, policy logic.
- **Cause:** risk of divergent tenant-policy/redaction rules between Rust and PHP.
- **Fix:** `tenant-policy` and `sanitize-diagnostic` call the existing
  `zero_trust` policy and redaction functions.
- **Status:** FIXED. Smoke output verified `DENY_CROSS_TENANT_ACCESS` and
  `[REDACTED_SECRET]`.

## 3. Dataset errors

### E-08 — Dataset realism / integrity gate.
- **Cause:** risk of robotic placeholders, locale-inaccurate contacts, broken
  foreign keys or unbalanced ledger.
- **Fix:** `audit_human_datasets()` is a loud gate (`sys.exit(1)`); last run
  `AUDIT PASSED: 0 errors across 7 datasets`. GL balances exactly
  `9,015,023,545.77 == 9,015,023,545.77`; 800,000 contiguous unique customer IDs;
  all FKs resolve.
- **Status:** FIXED (verified).
- **Import:** 1,390,004 rows, 0 errors, 359.4 s, peak 52 MB.
- **Benchmark:** 16 probes, all index-backed, median 0.11–13.25 ms.

## 4. Dependency / security scanner

### E-09 — Repository scanner leads (39).
- **Cause:** pattern matches for potential secrets/keys.
- **Fix:** all 39 manually reviewed and confirmed benign.
- **Status:** FIXED (documented).

### E-10 — Composer advisories `PKSA-4hy6-m98j-dz9f`, `PKSA-8qx3-n5y5-vvnd`.
- **Cause:** advisory version ranges that do not affect the resolved versions.
- **Fix:** documented ignore with justification (version ranges only).
- **Status:** EXPECTED (justified ignore). No other advisories ignored.

## 5. Release / external blockers

### E-11 — Marketplace release publishing requires owner auth + 2FA.
- **Cause:** no owner `gh` token / interactive 2FA available to the agent.
- **Status:** BLOCKED (owner action required). Repository push and CI remain
  automated; Marketplace publish needs the owner.

### E-12 — Payhip / SellAnyCode URLs return HTTP 403 to automated requests.
- **Cause:** bot protection on the storefronts.
- **Status:** BLOCKED (manual verification only).

### E-13 — MySQL parity is CI-only.
- **Cause:** local database is SQLite (`C:\MY_ERP\database\database.sqlite`).
- **Status:** CI-ONLY. MySQL behaviour must be confirmed by the pipeline run.

### E-14 — Upgrade packs 0/18 end-to-end verified.
- **Cause:** each pack requires a live upgrade path run not yet executed.
- **Status:** BLOCKED. Must not be claimed as verified until exercised.

### E-15 — Live AI / AERO X provider connectivity untested.
- **Cause:** no operator provider keys in the environment.
- **Status:** BLOCKED. Scoring/gating is tested with fakes; live calls need keys.

### E-16 — Installed skill not hot-loaded into the running session.
- **Cause:** skill discovery happens on a fresh model step/session.
- **Status:** EXPECTED. Available on a new session; upload verified identical
  (23,514 bytes, SHA-256 `a4ffc7b5237e0486123ffbc090faef6ee8aed3b6c6584af862a55791e1fd2630`).

## 6. GitHub / CI errors fixed during final verification (2026-12-13)

### E-17 — Zero workflow runs for the integration branch.
- **Cause:** `ci.yml` and `security.yml` restricted `push` to
  `[main, layers-v1, phase0-baseline-audit]`, so pushing
  `feature/sentinel-brain-integration` started no CI, no Security Audit and no
  Pages build. The branch was effectively unverified by GitHub.
- **Fix:** added `feature/sentinel-brain-integration` to the `push` branch list
  in `ci.yml` and `security.yml`, and added `workflow_dispatch` to `ci.yml` for
  owner-triggered re-runs. Runs started immediately on push `c73d1fd`
  (CI #119, Security Audit #51).
- **Status:** FIXED (runs green — see `ZERO-ERROR-VERIFICATION-2026-12-13.md`).

### E-18 — Repo-wide `pint --test` failed on `routes/sentinel.php`.
- **Cause:** the new route file was not Pint-formatted (fully qualified strict
  types, import ordering, `!` spacing, unary spacing). CI runs Pint over the
  whole repository, so this would have failed the pipeline.
- **Fix:** ran `php vendor/bin/pint routes/sentinel.php`; repo-wide
  `pint --test` now passes.
- **Status:** FIXED.

### E-19 — `cargo fmt --check` failed on `rust-core/src/main.rs`.
- **Cause:** two test blocks were not rustfmt-normalised.
- **Fix:** ran `cargo fmt`; `cargo fmt -- --check` and
  `cargo clippy --all-targets -- -D warnings` both pass.
- **Status:** FIXED.

### E-20 — Marketplace listing rendered stale product test counts.
- **Cause:** the action repository README still advertised 703 tests / 24,920
  assertions / 41 Rust tests, while the product now verifies 717 tests /
  24,997 assertions / 43 Rust tests.
- **Fix:** updated the README in `SHIVAM73566/venturex-deploy-action` and pushed
  to `main` (`bb28ae4`, after the 717/24,997 count refresh); that repository's
  CI passed (run 49141430186). Marketplace listing text renders from the default branch,
  so no new release tag was required for the text fix. A new *release*
  (v1.3.6) still requires owner auth/2FA.
- **Status:** FIXED for listing text; new release tag BLOCKED (owner auth).

### E-21 — Committed Vite build output drifted from a fresh build.
- **Cause:** the committed `public/build` assets were produced before the last
  CSS source change, so a local `npm run build` emitted a different CSS hash.
- **Fix:** rebuilt assets with `npm run build` and committed the fresh manifest
  and CSS so the tracked build matches sources.
- **Status:** FIXED.

### E-22 — 47 privileged-route tests failed only on Ubuntu CI (302 instead of 200).
- **Symptom:** CI run 49133099425 failed 47 tests across `AiProviderAdminFeatureTest`,
  `AiProviderOnboardingTest`, `StripeBillingSecurityTest`, `Phase1AeroXWipeTest`,
  `CodesterResubmissionTest`, `PlanLayersSettingsTest`, `ProductGuideCloseTest`,
  `SecurityHardeningTest` and `UploadSecurityTest`. Privileged users were
  redirected (302) before reaching the route, so settings were never persisted.
- **Cause:** the CI workflow copies `.env.example` to `.env`, and that file ships
  `MFA_ENFORCE=true`. The local `.env` has `MFA_ENFORCE=false`, so the suite was
  green locally but every privileged test user was redirected to the MFA
  enrolment screen on CI. The suite was reading a deployment policy from the
  environment instead of defining it.
- **Fix:** `tests/TestCase::setUp()` now sets
  `config(['security.mfa.enforce' => false])` for every test. Tests that verify
  MFA behaviour (`AuthMfaFlowTest`) still opt in per test with
  `config(['security.mfa.enforce' => true])`.
- **Verification:** reproduced locally with `MFA_ENFORCE=true` (same 47
  failures), then re-ran the previously failing classes with the same env:
  `OK (140 tests, 521 assertions)`. The full suite then passed locally with
  `MFA_ENFORCE=true`: **717 tests / 24,997 assertions / 0 failures / 0 errors**
  (32:53.61), and Ubuntu CI run 49138430713 passed every step including the
  MySQL 8 smoke test.
- **Status:** FIXED.

## 6b. MySQL 8 company/workforce pilot errors fixed (2026-12-22)

### E-23 - Enterprise data import failed on MySQL with prepared-statement placeholder overflow.
- **Symptom:** `venturex:import-enterprise-data --verify` on MySQL 8.0.46
  failed with `SQLSTATE[HY000]: General error: 1390 Prepared statement contains
  too many placeholders` on `enterprise_employees`.
- **Cause:** `upsert` binds both `INSERT` values and `ON DUPLICATE KEY UPDATE`
  values. The 60,000-parameter ceiling accounted only for insert columns, so
  combined bindings exceeded MySQL's 65,535 placeholder limit; `updated_at`
  was also duplicated in the update column list.
- **Fix:** `ImportEnterpriseDataCommand::importFile()` now caps *combined*
  insert/update bindings at 30,000 for MySQL/MariaDB (25,000 pgsql, 900 sqlite)
  and deduplicates update columns.
- **Verification:** MySQL 8 import completed **1,390,004 rows / 9 datasets,
  0 errors, peak memory 60 MB**, row counts matching the generator manifest.
- **Status:** FIXED.

### E-24 - Scale benchmark failed on MySQL (SQLite EXPLAIN and stray SQLite file).
- **Symptom:** `enterprise:scale-benchmark` on MySQL reported
  `plan: unavailable: SQLSTATE[42000] ... near 'SELECT count(*) ...'` and
  `concurrent.workers_completed=0` with 4/4 workers exiting 1.
- **Cause:** `plan()` hard-coded SQLite's `EXPLAIN QUERY PLAN`, and `concurrent()`
  passed the MySQL schema name via `--database=`, which `applyDatabaseOverride()`
  interpreted as a SQLite path (creating a stray `scale_benchmark_pilot` file in
  the project root and switching children to an empty SQLite database).
- **Fix:** `EnterpriseScaleBenchmarkCommand` now uses driver-aware `EXPLAIN`
  (SQLite `EXPLAIN QUERY PLAN`; MySQL/MariaDB `EXPLAIN` with key/type/rows/Extra),
  treats `--database` as a SQLite path override only (bare names never create
  files or switch drivers), omits `--database` for concurrent MySQL workers so
  they inherit `DB_*`, and includes stdout in worker failure diagnostics.
- **Verification:** MySQL 8 benchmark with **100,000 employees / 25 companies /
  4 concurrent workers / 100 queries per type** completed **4/4 workers,
  2,400 queries, 0 errors, 0 cross-tenant hits**, index-backed plans, max p95
  52.89 ms / max p99 60.357 ms.
- **Status:** FIXED.

### E-25 - HTTP workforce pilot returned 32 x HTTP 500 on /api/inventory/products.
- **Symptom:** `PermissionDoesNotExist: There is no permission named
  inventory.view for guard web` (self-healing fingerprint `1549dcebb77d`).
- **Cause:** The pilot seed assigned a partial custom role with `products.view`
  instead of the application's real `PermissionSeeder`/`RoleSeeder` permission
  `inventory.view` used by `ProductPolicy`. This was a pilot setup error, not an
  application regression.
- **Fix:** Ran `PermissionSeeder` + `RoleSeeder` on the pilot MySQL database and
  assigned the seeded `company_admin` role to the 40 pilot employees, then
  flushed the permission cache.
- **Verification:** Final real HTTP workload: **160/160 HTTP 200, 0 5xx,
  0 isolation breaches**, 4/4 direct cross-tenant probes blocked with 403.
- **Status:** FIXED (pilot configuration).

## 6c. Newly disclosed dependency advisories fixed (2026-12-23)

### E-26 - `Security Audit` failed: 29 Composer advisories disclosed Dec 16-22.
- **Symptom:** GitHub Security Audit run 51298508493 on `decb72b`, step
  `Audit Composer dependencies` (`composer audit --locked --format=summary`)
  exited 1 with 29 advisories across 8 packages (`guzzlehttp/guzzle`,
  `league/commonmark`, `symfony/error-handler`, `symfony/http-foundation`,
  `symfony/http-kernel`, `symfony/mailer`, `symfony/mime`, `symfony/routing`).
- **Fix:** targeted minor/patch lock-file update (no major upgrades):
  `guzzlehttp/guzzle` 8.8.1, `guzzlehttp/psr7` 3.7.0, `league/commonmark`
  2.11.1, `symfony/*` 8.2.2. Verified locally:
  `composer audit --locked --format=summary` → **No security vulnerability
  advisories found (0)**, `composer validate --no-check-publish` → valid.
- **Status:** FIXED (commit `ef2557b`; GitHub check `158481811736` success).

### E-27 - CI `test` failed: `npm audit --audit-level=high` reported 2 advisories.
- **Symptom:** GitHub CI run 51298508540 on `decb72b`, step
  `Audit npm dependencies` exited 1: `es-toolkit` high
  (GHSA-mc5p-3gj7-h877, `>=1.26.0 <1.53.1`) and `vite` critical
  (GHSA-p4f5-76q4-ffq7, `8.3.0 - 8.3.6`).
- **Fix:** `npm audit fix` upgraded `vite` to 8.4.5 and `es-toolkit` to 1.54.0
  within the existing `^8.0.0` constraint; rebuilt production Vite assets.
  Verified locally: `npm ci`, `npm run build`, and
  `npm audit --audit-level=high` → **found 0 vulnerabilities**.
- **Status:** FIXED (commit `ef2557b`).

## 7. Definition of "556" / "5,556"

The 556 / 5,556 counts refer **only** to repetitions of the Python verification
suite or targeted PHP regression suites, never to full 717-test PHP suite runs
(one full local run takes ~44 minutes). Evidence:
`python_repetitions_state.json` → `requested=5556, completed=5556, failed=0,
skipped=0` (6,554 s); `python_556_dec22_state.json` →
`requested=556, completed=556, failed=0` (457 s, 31 tests/run);
`AUDIT/evidence/repeat_556_manual.log` → 556 targeted PHP
`Phase5(Hardening|Verification)Test` iterations, 0 failures.
Release filenames stay `v2.7`; content version is `2.7.1`.
