# Database Review

- Timestamp: `2026-12-01 17:25 UTC`
- Local database: SQLite via Laravel migration status. Production database was not connected.

## Schema and migration state

- Schema changes are versioned in `database/migrations/`; `php artisan migrate:status` completes successfully.
- Four local migrations are pending and were **not** applied to production:
  - `2026_11_26_000001_add_transfer_warehouse_to_stock_movements_table`
  - `2026_11_28_000001_create_appsumo_codes_table`
  - `2026_12_02_000001_add_employee_scale_indexes`
  - `2026_12_02_000002_add_employee_covering_indexes`

## Integrity controls

| Control | Evidence | Status |
|---|---|---|
| Transactions | `DB::transaction` across sales, procurement, inventory, finance, HR, import, and AI services; `AgenticEngineTest` rollback test | PASS |
| Row locking | `lockForUpdate()` in `StockService`, `NumberGenerator`, `PaymentController`, `InvoiceController`, `AppSumoRedemptionService` | PARTIAL (code evidenced, concurrency load test absent) |
| Unique constraints | `EnterpriseConcurrencyTest::test_parallel_number_attempts_yield_unique_numbers` | PASS |
| Foreign keys / tenant references | `TenantFkAndPlatformContentTest` and cross-tenant form tests | PASS |
| Soft deletes | Provider/key soft-delete tests | PARTIAL (no retention/purge schedule) |
| Pagination | `QueryBudgetTest::test_api_pagination_is_clamped_centrally` | PASS |
| Indexes | `2026_08_17_000001_add_performance_indexes` ran; employee scale/covering indexes measured with `EXPLAIN QUERY PLAN` | PARTIAL (employee indexes verified; other indexes unmeasured) |

## Backup and restore

No automated backup configuration or isolated restore evidence was available. This remains BLOCKED (checks 6, 7) and is a release blocker for production readiness.

## Required before production

1. Apply pending migrations in staging with a verified backup first.
2. Capture `EXPLAIN` plans for the highest-volume list/aggregate queries.
3. Test a concurrent purchase/stock movement against the production-class database engine.
4. Execute and time an isolated backup restore; record RPO/RTO evidence.
