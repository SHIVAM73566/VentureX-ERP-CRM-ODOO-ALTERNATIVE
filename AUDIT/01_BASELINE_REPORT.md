# Phase 1 — Baseline Report

> **Historical baseline.** Route count and pending-migration numbers below are pre-remediation values (current: 511 routes, 4 pending migrations).

- Timestamp: `2026-12-01 17:25 UTC`
- Workspace: `C:\MY_ERP`
- Git branch: `main`
- Remote: `https://github.com/SHIVAM73566/VentureX-ERP-CRM.git`
- Baseline was captured **before** the small documentation/configuration remediations recorded in `02_REMEDIATION_LOG.md`.

## Stack detected

- Laravel `13.40.0`, PHP `8.4.24`.
- Node `v26.7.0`, npm `10.9.9`.
- Frontend: Vite `8.3.5`, Tailwind CSS 4, Blade + Alpine.js.
- Cache/queue/session: `database` in the local environment.
- Database: SQLite locally (`php artisan about`); MySQL documented for production.
- Composer CLI: **not installed locally**; composer commands are delegated to GitHub Actions.
- GitHub CLI: installed but **not authenticated**.

## Commands and observed results

| Command | Exit | Result |
|---|---:|---|
| `php -v` | 0 | PHP 8.4.24 |
| `php artisan about` | 0 | Laravel 13.40.0, env `local`, Debug Mode `OFF`, timezone UTC |
| `php artisan route:list --json` | 0 | 508 routes |
| `php artisan migrate:status` | 0 | 2 pending local migrations (listed below) |
| `npm run build` | 0 | Vite build succeeded; JS 49.59 kB / gzip 17.61 kB; CSS 114.53 kB / gzip 16.26 kB |
| `npm audit --omit=dev --audit-level=high` | 0 | 0 vulnerabilities |
| `vendor/bin/pint --test` | 0 | passed |
| Workflow YAML parse (Python `yaml.safe_load`) | 0 | 3 workflows parsed; later 5 GitHub YAML files parsed after remediation |
| `git diff --check` | 0 | no whitespace errors |
| `git status --short` | 0 | substantial pre-existing uncommitted work preserved |
| `composer validate` / `composer audit` | BLOCKED | Composer CLI unavailable locally |
| `gh auth status` | 1 | not logged in to any GitHub host |
| `php artisan test` | see `08_TEST_RESULTS.md` | full suite evidence written to `AUDIT/evidence/full_test_baseline.txt` |

## Pending local migrations

- `2026_11_26_000001_add_transfer_warehouse_to_stock_movements_table`
- `2026_11_28_000001_create_appsumo_codes_table`

These are pending in the local database only. No production migration was executed.

## GitHub Actions references

Verified via the public GitHub API that workflow references resolve to real tags:
`actions/checkout@v5`, `actions/setup-node@v5`, `actions/cache@v5`, `actions/configure-pages@v6`, `actions/upload-pages-artifact@v5`, `actions/deploy-pages@v5`, `shivammathur/setup-php@v2`.

Public workflow runs for the last pushed commit on `main` completed successfully (CI, Security Audit, Deploy GitHub Pages, Pages build).

## Baseline secret scan

- Current tracked files: 0 Gumroad, GitHub PAT, AWS, Stripe, Slack, or private-key pattern hits.
- Git history: 23 hits, all occurrences of the same already-removed placeholder private-key example in `license-server/README.md`.
- Baseline also found 2 `APP_DEBUG=true` examples and 3 personal-path references in scanned docs; these were remediated where safe.

## Evidence

`AUDIT/00_PROJECT_INVENTORY.md`, `AUDIT/evidence/secret_scan_current.txt`, `AUDIT/evidence/secret_scan_history.txt`, `AUDIT/evidence/full_test_baseline.txt`.
