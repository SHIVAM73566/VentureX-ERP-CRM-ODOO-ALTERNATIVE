# Enterprise Scale Test Report — 500,000 Employees

**Project:** VentureX ERP & CRM v2.7
**Report date:** 2026-12-02
**Environment:** local Windows workstation, SQLite, 8 GB RAM (do not treat as production capacity)
**Evidence root:** `C:\MY_ERP\AUDIT\evidence\`

---

## 1. What this report proves — and what it does not

This report measures **dataset scale**: query latency and correctness against a real 500,000-row `employees` table, both in one tenant and across 25 tenants. It also measures **database-reader concurrency** with 8 local worker processes.

It does **not** prove:

- 500,000 **simultaneous users** (only 8 local SQLite reader processes were tested);
- production capacity on MySQL/PostgreSQL behind a web server;
- HTTP throughput, queue throughput, or browser performance under load.

Those claims are separate and are marked `NOT VERIFIED` / `BLOCKED` in §7.

---

## 2. Method

Command (guarded — refuses the production environment and any non-`scale_benchmark` database):

```powershell
php artisan enterprise:scale-benchmark `
  --mode=bench `
  --database=storage/app/scale_benchmark_single.sqlite `
  --queries=50 --json
```

The command:

- creates a dedicated SQLite file whose name must contain `scale_benchmark`;
- refuses to run when `APP_ENV=production`;
- seeds bulk rows in chunks of 500 and verifies tenant isolation;
- measures p50/p95/p99/max for named queries;
- captures `EXPLAIN QUERY PLAN` for the indexed queries;
- can spawn 1–32 local worker processes for concurrency.

A separate, guarded helper applies the candidate covering indexes to the benchmark file only:

```powershell
php AUDIT/apply_covering_indexes.php storage/app/scale_benchmark_single.sqlite
php AUDIT/apply_covering_indexes.php storage/app/scale_benchmark_single.sqlite --drop
```

---

## 3. Multi-tenant 500,000 rows across 25 companies

Same database, same query set, before vs after the employee scale indexes (migration `2026_12_02_000001_add_employee_scale_indexes`).

| Query | Before p95 (ms) | After p95 (ms) | Result |
|---|---:|---:|---|
| `email_lookup` | 129.355 | **0.312** | ~415× faster |
| `branch_count` | 158.474 | **23.708** | ~6.7× faster |
| `department_count` | 20.114 | 19.592 | flat (already indexed) |
| `active_count` | 43.115 | 35.734 | modest improvement |
| `page_by_name` | 0.433 | 0.455 | flat/noise |
| cross-tenant hits | 0 | **0** | isolation preserved |

Evidence: `scale_500k_before.json`, `scale_500k_after.json`.

**8-worker concurrency on the same multi-tenant 500k DB (after indexes):**

- workers: **8/8 completed**
- queries: **4,000**
- throughput: **261.07 queries/sec**
- max p95: **89.779 ms**, max p99: **129.422 ms**
- errors: **0**

This is the figure to quote for *multi-tenant reader concurrency*, not for user concurrency.

---

## 4. Single-tenant 500,000 rows — the hard case

One tenant holding all 500,000 rows is the worst case for tenant-scoped counts. The first single-tenant baseline (before the four covering indexes) was:

| Query | Baseline p95 (ms) |
|---|---:|
| `active_count` | 861.715 |
| `branch_count` | 214.781 |
| `department_count` | 156.324 |
| `email_lookup` | 0.269 |

Evidence: `scale_500k_single_tenant.json`.

### 4.1 Controlled A/B with the final query set

The same database, same queries, covering indexes dropped then re-applied:

| Query | Before p95 (ms) | After p95 (ms) | Change |
|---|---:|---:|---|
| `active_count` | 1602.049 | **77.964** | ~20.5× faster |
| `branch_count` | 558.699 | **19.918** | ~28× faster |
| `department_count` | 504.829 | **13.082** | ~38.6× faster |
| `new_hires_count` | 772.429 | **0.805** | ~960× faster |
| `email_lookup` | 1.724 | 0.353 | flat/noise (already indexed) |
| `page_by_name` | 1.058 | 0.715 | flat |

Evidence:
`scale_500k_single_before_final.json`, `scale_500k_single_after_final.json`,
`scale_index_drop.txt`, `scale_index_create.txt`.

### 4.2 Query plans confirm index-only access

After the covering indexes:

```text
active_count       SEARCH employees USING COVERING INDEX idx_cover_employees_company_status_deleted (company_id=? AND status=? AND deleted_at=?)
branch_count       SEARCH employees USING COVERING INDEX idx_cover_employees_company_branch_deleted (company_id=? AND branch_id=? AND deleted_at=?)
department_count   SEARCH employees USING COVERING INDEX idx_cover_employees_company_department_deleted (company_id=? AND department_id=? AND deleted_at=?)
new_hires_count    SEARCH employees USING INDEX idx_cover_employees_company_hire_date (company_id=? AND hire_date>? AND hire_date<?)
email_lookup       SEARCH employees USING INDEX idx_scale_employees_company_email (company_id=? AND email=?)
```

No plan shows `SCAN employees`.

### 4.3 8-worker concurrency on the single-tenant 500k DB

| Metric | Before covering indexes | After covering indexes |
|---|---:|---:|
| workers | 8/8 | 8/8 |
| total queries | 1,440 | 1,440 |
| throughput | 8.46 qps | **169.78 qps** |
| max p95 | 2929.813 ms | **206.699 ms** |
| max p99 | 3047.225 ms | **234.400 ms** |
| errors | 0 | 0 |

Evidence: `scale_500k_single_before_concurrent.json`, `scale_500k_single_after_concurrent.json`.

The single-tenant concurrency test ran with **1.36–1.41 GB free RAM** on an 8 GB machine. The earlier "FAIL on iteration 556" was caused by memory starvation while an 8-worker benchmark saturated the machine — not by a functional defect. See `AUDIT/evidence/repeat_556_targeted.txt` and `AUDIT/run_556.cmd`.

---

## 5. What changed in the application

| Change | File | Effect |
|---|---|---|
| Scale indexes (email, branch, user, manager, name) | `database/migrations/2026_12_02_000001_add_employee_scale_indexes.php` | Tenant lookups stop scanning |
| Covering indexes (status/branch/department/hire_date + deleted_at) | `database/migrations/2026_12_02_000002_add_employee_covering_indexes.php` | Exact counts become index-only |
| Tenant metrics cache (60 s, model-event invalidation) | `app/Services/Hr/EmployeeMetrics.php` | Four dashboard counts cached per tenant |
| Dashboard/controller wiring | `HrDashboardController`, `EmployeeController` | Use `EmployeeMetrics` |
| Index regression guard | `tests/Feature/EmployeeScaleIndexTest.php` | Fails if an index is dropped/renamed |
| Cache correctness | `tests/Feature/EmployeeMetricsTest.php` | 3 tests: hit, invalidation, tenant isolation |

Verified tests:

```text
Tests\Feature\EmployeeMetricsTest ....... 3 passed (18 assertions)
Tests\Feature\EmployeeScaleIndexTest .... 2 passed
```

---

## 6. How to reproduce

```powershell
cd C:\MY_ERP

# Multi-tenant 500k (seed + measure)
php artisan enterprise:scale-benchmark --mode=all `
  --database=storage/app/scale_benchmark.sqlite `
  --employees=500000 --companies=25 --queries=50 --workers=8 --json

# Single-tenant 500k controlled A/B
php AUDIT/apply_covering_indexes.php storage/app/scale_benchmark_single.sqlite --drop
php artisan enterprise:scale-benchmark --mode=bench `
  --database=storage/app/scale_benchmark_single.sqlite --queries=50 --json
php AUDIT/apply_covering_indexes.php storage/app/scale_benchmark_single.sqlite
php artisan enterprise:scale-benchmark --mode=bench `
  --database=storage/app/scale_benchmark_single.sqlite --queries=50 --workers=8 --json
```

Note: `--mode=bench` reports the **measured** row/company counts (`measured.employees`, `measured.companies`) plus the requested options separately, so an evidence file cannot claim a scale it did not test.

---

## 7. Limits and blocked claims

| Claim | Status |
|---|---|
| 500,000-row dataset queries answered correctly | **PASS** — measured above |
| 500,000 rows in one tenant remain index-only for dashboard counts | **PASS** — measured above |
| 8 concurrent local database readers | **PASS** — 0 errors |
| 500,000 **simultaneous users** | **NOT VERIFIED** — not tested |
| MySQL/PostgreSQL at 500k rows | **BLOCKED** — no staging DB |
| HTTP/API throughput under load (k6/artillery) | **BLOCKED** — no staging |
| Production capacity / SLA | **BLOCKED** — no production access |

Local SQLite timings are a code-level optimisation proof. They are **not** a production capacity guarantee. A staging run on the real database engine, behind the real web server, is required before any capacity claim is published.
