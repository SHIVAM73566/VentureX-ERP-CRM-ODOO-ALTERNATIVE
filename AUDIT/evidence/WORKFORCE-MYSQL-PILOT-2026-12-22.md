# Real MySQL 8 Company / Workforce Pilot (2026-12-22)

Scope: local, isolated MySQL 8.0.46 pilot databases (`venturex_pilot`,
`scale_benchmark_pilot`) running the actual VentureX ERP & CRM Laravel 13
application on PHP 8.4.29. This is a realistic multi-tenant company/workforce
pilot using the bundled enterprise datasets and real HTTP requests; it is **not**
a live production deployment with real external employees, and no live AI/AERO-X
provider keys were used. Process `DB_*` environment variables were used; `.env`
was never modified.

## 1. Migration and 9-dataset enterprise import

`php artisan migrate:fresh --force` on MySQL 8: **60/60 migrations OK**.
`php artisan venturex:import-enterprise-data --truncate --verify --chunk=5000`:

- Initial run exposed a real MySQL bug: `SQLSTATE[HY000]: General error: 1390
  Prepared statement contains too many placeholders`. Combined `INSERT` +
  `ON DUPLICATE KEY UPDATE` bindings exceeded MySQL's 65,535 placeholder limit.
- Fix in `app/Console/Commands/ImportEnterpriseDataCommand.php`: bound combined
  insert/update parameters to 30,000 for MySQL/MariaDB (25,000 pgsql, 900 sqlite)
  and deduplicated the `updated_at` update column.
- Final result: **1,390,004 rows across 9 datasets in 675.1 s; peak memory 60 MB;
  row counts match generator manifest: 0 errors.**

## 2. 100k-employee / 25-company concurrent scale benchmark

`php artisan enterprise:scale-benchmark --migrate --employees=100000
--companies=25 --queries=100 --workers=4` on MySQL 8 (`scale_benchmark_pilot`):

- Initial run exposed two real MySQL bugs in
  `app/Console/Commands/EnterpriseScaleBenchmarkCommand.php`:
  1. `EXPLAIN QUERY PLAN` (SQLite syntax) failed on MySQL with `SQLSTATE[42000]`.
  2. Passing the MySQL schema name as `--database=` made concurrent workers
     switch to a stray SQLite file in the repo root, so 4/4 workers exited 1.
- Fix: driver-aware `EXPLAIN` (SQLite `EXPLAIN QUERY PLAN`; MySQL/MariaDB
  `EXPLAIN` with key/type/rows/Extra summary); `--database` is treated as a
  SQLite path override only (never creates a stray file); concurrent workers
  omit `--database` on MySQL and inherit `DB_*`; worker failures now include
  stdout diagnostics.
- Final result (`--mode=bench --queries=100 --workers=4`): **100,000 employees,
  25 companies, 0 cross-tenant hits, 4/4 workers completed, 2,400 queries,
  0 worker errors**, index-backed query plans on every probed type
  (`idx_cover_employees_company_status_deleted`, `idx_scale_employees_company_email`,
  `idx_cover_employees_company_branch_deleted`,
  `idx_cover_employees_company_department_deleted`,
  `idx_cover_employees_company_hire_date`), max p95 52.89 ms, max p99 60.357 ms.

## 3. Real HTTP multi-tenant workforce pilot

- Seeded 2 real company records (`Acme Manufacturing Pvt Ltd`, `Globex Logistics
  Ltd`), 40 employee user accounts (20 per company), `company_admin` role from
  `PermissionSeeder`/`RoleSeeder` (223 permissions), 6 customers + 6 invoices +
  6 products per company, and Sanctum bearer tokens.
- Served the real application over HTTP (`php artisan serve --no-reload` on
  `127.0.0.1:8123`) backed by MySQL 8.
- `pilot_http_workload.py`: 40 employees × 4 module requests = **160 real HTTP
  GET requests across `/api/crm/customers`, `/api/sales/invoices`,
  `/api/inventory/products`, `/api/crm/leads`, `/api/procurement/suppliers`** with
  12 concurrent clients.
- An earlier run produced 32 HTTP 500s on `/api/inventory/products` because the
  pilot seed had assigned a partial custom role lacking `inventory.view`
  (`PermissionDoesNotExist`). After seeding the application's real
  `PermissionSeeder`/`RoleSeeder` and assigning `company_admin`, the final run:
  **160/160 HTTP 200, 0 5xx, 0 isolation breaches**, plus `/health` 200 and
  `/healthz` 200.
- 4 direct cross-tenant object-access probes (company A token → company B
  customer/invoice IDs and vice versa): **4/4 blocked with HTTP 403**.

## 4. Additional MySQL pilot gates

`php artisan enterprise:load-test --users=500`: **500 simulated staff, 20 batches,
1,359 queries across 7 modules, 0 errors**.
`php artisan venturex:benchmark-enterprise-data`: **16/16 probes index-backed and
<100 ms, Benchmark PASSED** (1,390,004 rows across 9 enterprise tables, mysql).
`php artisan sentinel:verify`: **OK**, `seq=0`, `key_source=key_file`.
`php artisan sentinel:self-audit`: **exit 0**; `chain_integrity` pass,
`keyring_source` pass, `approval_gate` pass, `pending_proposals` 0,
`open_incidents` 0, `enterprise_dataset` pass (800,000 enterprise customer rows).
Permitted informational WARNs (by design while Sentinel stays in monitor mode):
`sentinel_mode`, `training_freshness`, `ai_quality` (0 samples on this fresh pilot DB).

Evidence files: `C:\Users\chatu\AppData\Local\Temp\opencode\mysql_pilot_import_fixed.log`,
`mysql_scale_benchmark_dec22.log` (initial), `mysql_scale_benchmark_fixed_dec22.log`
(final), `pilot_http_report.json`, `mysql_pilot_gates_dec22.log`.
