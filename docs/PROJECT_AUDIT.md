# VentureX ERP & CRM — Project Audit

Status: **Phase 1 repository audit**. Prepared 2026-11-25 from read-only inspection of `{PROJECT_ROOT}`. No application code, UI, database, or production configuration was changed to produce this document.

## Scope and governing constraints

- Project rules in `AGENTS.md` remain authoritative: preserve 100% of existing UI/UX and customer data; no full rewrites; no destructive database operations; no secret disclosure; no automatic production deployment.
- The master prompt's future UI direction is recorded, but no visual work is authorized until the preservation rule is explicitly relaxed for a specific file and change.
- No `.env` values, secret values, customer data, or Price IDs are reproduced here. Status labels only.

## Evidence captured

| Item | Verified result | Evidence |
|---|---|---|
| Git root / branch | `{PROJECT_ROOT}` / `main`, clean | `git status --short --branch` → `## main...origin/main` |
| HEAD | `e156ca7` `docs(ci): record final workflow results [skip ci]` | `git log -1 --format=%H%n%h%n%s%n%ad` |
| PHP | `8.4.24 (cli)` | `php -v` |
| Laravel | `13.40.0` | `php artisan --version` |
| Node / npm | `v26.7.0` / `10.9.9` | `node -v`, `npm -v` |
| Composer dependencies | Laravel 13, Sanctum 4.3, Spatie Permission 8.3, DomPDF 3.1; dev: Pint, PHPUnit 12, Collision, Pail, Mockery, Faker | `composer.json:15-29` |
| Frontend dependencies | Blade + Alpine.js CSP + Tailwind CSS 4 + Vite 8 | `package.json:17-23` |
| Routes | `507` registered routes; `92` under `api`, `105` under `admin`, `31` sales, `47` HR, `31` AI | `php artisan route:list --json` exit 0; parsed count 507 |
| Full test baseline | `597 passed / 2276 assertions / 0 failed / 0 errors` | `docs/TEST_REPORT.md`; previously executed and recorded |
| Targeted billing/security suite | `118 passed / 356 assertions / 0 failed / 0 errors` | previously executed and recorded |
| PHP syntax | `472 files`, `0 failures` | previously executed and recorded |
| Build | `npm run build` exit 0 | previously executed and recorded |
| Lint | Pint `0` findings after surgical formatting | previously executed and recorded |
| Secret scan | `0` matches in tracked content | previously executed and recorded |

## Reference image finding

The master prompt names `{PROJECT_ROOT}\VentureX ERP & CRM Growth Dashboard.png`. That exact file is **not present** in the workspace. The repository contains product screenshots under `screenshots/Product demo/` (including `Dashboard of desktop.png`, `Dashboard 2.png`, `Dashbord1.png`, `Sales Orders.png`, `Invoices.png`, `Opportunity Pipeline.png`). This session's model cannot consume image pixels, so no visual claims are made from those files. Design direction is therefore derived from existing Blade/Tailwind code and documentation, with no UI edits.

## Existing verified implementation

### Product modules

The repository already contains substantial, working modules rather than empty stubs:

- CRM: customers, contacts, leads, opportunities, activities, pipeline stages.
- Sales: quotations, sales orders, invoices, payments, PDF endpoints.
- Procurement: suppliers, RFQs/offers, purchase requisitions and orders.
- Inventory/logistics: products, stock movements, warehouses, containers, landed costs, shipments.
- Finance: accounts, journals, payables, receivables, dashboard.
- HR/support/admin: employees, attendance, leave, payroll, performance reviews, support tickets, roles, audit logs, imports/exports.
- AI/RAG: 84 registered company-scoped pipelines and related controllers/services.
- Billing: Stripe Checkout, webhook endpoint, entitlement activation, Billing Portal.
- Security: login throttling, MFA routes, step-up auth, CSP/security headers, device fingerprinting, audit logging, secret redaction.

Representative route families confirmed by `route:list`: `customers`, `contacts`, `leads`, `opportunities`, `pipeline`, `sales/quotations`, `sales/orders`, `sales/invoices`, `sales/payments`, `procurement/*`, `inventory/*`, `logistics/*`, `finance/*`, `hr/*`, `admin/*`, `ai/*`, `api/*`, `billing/*`.

### Tenancy

- Tenant entity is `Company` (`app/Models/Company.php`), soft-deletable, with `users()` relationship.
- `company_id` is present on primary tenant-owned models: customers, contacts, leads, opportunities, quotations, sales orders, invoices, payments, products, finance accounts.
- Shared trait `App\Models\Concerns\BelongsToCompany` provides `ofCompany()` and auto-assignment from `CompanyContext`; it fails closed when no context exists.
- `CompanyContext` resolves from the authenticated user's `company_id`; `SetCompanyContext` middleware is registered for web routes and cleared after the request.
- Migrations use `foreignId('company_id')->constrained()` plus explicit performance/enterprise indexes in `2026_08_17_000001_add_performance_indexes.php` and `2026_11_18_002001_add_enterprise_indexes.php`.
- Cross-tenant regression coverage already exists in `tests/Feature/WorkflowIntegrationTest.php` (company scope tests) and `tests/Feature/StripeBillingSecurityTest.php` (billing cross-tenant tests).
- No `stancl/tenancy`, no tenant-specific connection/schema switching, and no database-per-tenant implementation found.

### API

- Routes are under the default `/api` prefix (`bootstrap/app.php:37`, `routes/api.php`), not `/api/v1`.
- API controllers use inline `$request->validate(...)` and manual JSON envelopes from `ApiController`; no `app/Http/Resources` directory or `JsonResource` classes found.
- Sanctum is installed/configured and a CSRF-cookie route exists.
- 92 API routes are registered, covering CRM, sales, finance, HR, inventory, AI, and RAG.

### Billing

- Platform subscriptions are represented through layer entitlements and license tokens, not a `plans` table or Laravel Cashier models.
- Stripe webhook handling verifies signatures using raw payload, HMAC-SHA256, timestamp tolerance, and `hash_equals`; idempotency and stale-event protection are implemented.
- `STRIPE_WEBHOOK_SECRET` is currently `missing`, so live webhook processing remains disabled until configured locally.
- No billing event path deletes CRM, sales, finance, HR, or ERP records.

## Existing implementation needing improvement

1. **Tenant scoping is explicit, not global.** `ofCompany()` is fail-closed when called, but there is no Eloquent global scope. Any future query that forgets the scope can leak data. Highest-priority safe work is to add regression tests for unscoped access paths before changing model behavior.
2. **No direct `tenant_users` pivot.** Users carry a nullable `company_id`; multi-tenant membership and tenant switching are not modeled in the database.
3. **Soft deletes are inconsistent.** Main business models use them; several scoped models such as Activity, StockMovement, RAG documents, and Settings do not.
4. **API is unversioned and non-resource-based.** Introducing `/api/v1` or API Resources now would be a compatibility change; it must be additive and staged.
5. **Financial workflow logic still lives substantially in controllers.** Service extraction should be incremental and test-covered, not a rewrite.
6. **Horizon/queue heartbeat not found.** Queues exist, but there is no Horizon dependency, no heartbeat, and no stale-job detector; only basic process-count checks exist.
7. **No static type checker configured.** PHP syntax checking and PHPUnit are the current verification baseline.
8. **Composer CLI unavailable locally.** `composer validate` and `composer audit` could not be executed in this environment.

## Missing functionality relative to the enterprise blueprint

- Database-per-tenant or schema-per-tenant isolation.
- `tenants`, `tenant_users`, and `plans` domain tables as described in the blueprint.
- Centralized error tracking integration (for example Sentry/Flare/Bugsnag) verified in production configuration.
- Automated off-site encrypted backups, PITR, and documented restore drills.
- Load-test results and defined latency/throughput acceptance thresholds.
- Formal `/api/v1` contract with Laravel API Resources and API FormRequests.
- Queue heartbeat/alerting and Horizon-style queue observability.

## Architectural risks

- **Cross-tenant IDOR:** object-level authorization depends on each controller/service calling `ofCompany()` and policies; a missed call is a data-leak risk.
- **Tenant context confusion:** API requests rely on the authenticated user fallback because `SetCompanyContext` is web-only.
- **Background job context leakage:** queued jobs must explicitly carry company context; no generalized mechanism was found.
- **Cache leakage:** cache keys must be tenant-qualified; this needs targeted review before any cache expansion.
- **Financial integrity:** totals, quote-to-order conversion, and payment allocation need transaction/idempotency review under concurrency.
- **Operational blind spots:** no verified centralized error tracking, backup restore drill, or queue heartbeat.

## Safe next tasks

1. Security/operations audit is complete; evidence is merged into `docs/SECURITY_PLAN.md`.
2. Add targeted cross-tenant regression tests for representative CRM/sales/finance resources without changing application behavior.
3. Review unscoped model queries and fix only proven gaps with minimal diffs.
4. Document backup/restore and incident response procedures before adding new infrastructure.
5. Re-run the full suite after every code-changing task and report exact numbers.

## Verification status

This audit itself changed only documentation files. No database was touched, no deployment was triggered, no live payment operation was performed, and no secret value was read or printed.
