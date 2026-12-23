# Final live application run - 2026-12-23

Executed on commit `ef2557b` (final code tree also includes `ca3aa3a` docs and
`796b3a6` release checksums; no application code changed after `ef2557b`),
against the real MySQL 8.0.46 pilot database `venturex_pilot` in Docker
container `venturex-ci-mysql` (1,390,004 imported rows / 9 datasets).

Server: `php -d memory_limit=1G artisan serve --host=127.0.0.1 --port=8124 --no-reload`
with process-level `DB_*` env (`DB_CONNECTION=mysql`, `DB_DATABASE=venturex_pilot`),
no `.env` edits. Stopped after the run.

## Public routes

| Route | HTTP |
|---|---|
| `/healthz` | 200 |
| `/health` | 200 |
| `/` | 200 |
| `/about` | 200 |
| `/login` | 200 |
| `/sitemap.xml` | 200 |

## Authenticated API smoke (16 employees, 8 per tenant, 4 workers)

- Requests: **64**, status codes: **{"200": 64}**
- Errors (5xx / transport / JSON parse): **0**
- Cross-tenant data rows returned: **0**
- Direct cross-tenant probes (`/api/crm/customers/{id}`, `/api/sales/invoices/{id}`):
  **4/4 blocked with HTTP 403**
- Raw result: `final_app_run_report.json` (session temp folder)

## Lock-file security gates on the same tree

- `composer audit --locked --format=summary` → **No security vulnerability advisories found (0)**
- `npm audit --audit-level=high` → **found 0 vulnerabilities**
- Tracked-file secret scan → **0 matches**

## GitHub CI on commit `ef2557b`

- `test` check `158481803315`: **success** (all 30 executed steps, including full
  PHP test suite, Python tests, Rust fmt/clippy/tests/release build, Pint, PHP
  syntax check, Rust crypto bridge, Composer/npm audits, app boot/routes, and
  MySQL 8 migration + tenant-isolation smoke).
- `Dependency & secret audit` check `158481811736`: **success**.

This is a realistic local pilot, not a live production deployment with external
employees. Live AI/AERO-X provider calls and the 18 upgrade packs remain untested
as documented in `docs/security/ZERO-ERROR-VERIFICATION-2026-12-13.md` section 4.
