# VentureX ERP & CRM — Current Architecture and Target Direction

Status: documented from the Phase 1 audit on 2026-11-25. This file describes the repository as it exists; it is not a proposal to rewrite it. The existing root `ARCHITECTURE.md` remains the original due-diligence overview.

## 1. Current system shape

```text
Browser / API client
        |
        v
routes/web.php | routes/api.php | routes/console.php
        |
        v
Middleware (auth, 2FA, company context, security headers, throttling, entitlement,
            step-up, API protection, self-healing capture)
        |
        v
Controllers (web CRM/sales/finance/HR/admin + Api/*)
        |
        v
Policies / Gates / module permission helpers
        |
        v
Services (billing, import/export, AI/RAG, audit, encryption, stock, payroll...)
        |
        v
Eloquent models (mostly company-scoped via BelongsToCompany::ofCompany())
        |
        v
Single relational database (SQLite in tests; MySQL/PostgreSQL/SQLServer/SQLite config)
        |
        v
Blade + Alpine.js + Tailwind views / JSON responses / queued jobs / logs
```

### Stack facts

- Laravel `13.40.0`, PHP `8.4.24`.
- Blade + Alpine.js CSP + Tailwind CSS 4 + Vite 8; no React/Vue/Livewire/Inertia layer.
- Sanctum installed for API auth; Spatie Permission for roles/permissions.
- DomPDF for quotation/invoice PDF generation.
- 507 registered routes; 92 under `/api`.
- Test suite: PHPUnit 12 via `php artisan test`; SQLite in-memory in tests.

## 2. Multi-tenancy decision

### Current implementation: shared database with `company_id`

Verified evidence:

- `Company` is the tenant model; `app/Models/Concerns/BelongsToCompany.php` supplies `scopeOfCompany()` and auto-assignment.
- `scopeOfCompany()` calls `CompanyContext::require()` and aborts when no company is available; this is fail-closed when used.
- `CompanyContext` resolves from `auth()->user()->company_id`; `SetCompanyContext` sets/clears context on web requests.
- Primary business tables have `foreignId('company_id')->constrained()` and explicit indexes from performance/enterprise migrations.
- Main entities use `SoftDeletes`; some scoped models do not.
- No global scope was found; scoping is explicit at query sites.

### Blueprint recommendation: database-per-tenant

The supplied enterprise blueprint recommends database-per-tenant using a package such as Stancl/Tenancy. That model is **not implemented** and is **not adopted yet** for this repository.

Reasons to defer:

1. It would require a data migration for live customer records, which is explicitly prohibited without approval.
2. It would change connection resolution, routing, jobs, caching, storage, and backup procedures—well beyond a minimal safe change.
3. The present codebase is a mature monolith with explicit company scoping and passing tests; replacing that blindly would increase risk.
4. The preservation rules require backward compatibility and no unnecessary architecture changes.

Decision: strengthen the existing shared-DB isolation first (tests, explicit scope coverage, context propagation, audit logging). Re-evaluate schema-per-tenant or database-per-tenant only after a written migration/ops plan and explicit owner approval.

## 3. Domain map

| Domain | Present entities | Notes |
|---|---|---|
| Identity / tenant | `Company`, `User`, roles/permissions, MFA, step-up, trusted devices | Direct `User.company_id`; no `tenant_users` pivot found |
| CRM | `Customer`, `Contact`, `Lead`, `Opportunity`, `Activity` | Company-scoped; pipeline stage controller present |
| Sales | `Quotation`, `QuotationItem`, `SalesOrder`, `SalesOrderItem`, `Invoice`, `InvoiceItem`, `Payment` | Quote-to-order conversion route present; PDF endpoints present |
| Catalog / inventory | `Product`, `StockMovement`, `Warehouse`, `Unit`, `TaxRate` | Company-scoped with indexes |
| Procurement / logistics | `Supplier`, `Rfq`, `PurchaseOrder`, `Shipment`, `LandedCost`, `Container` | Implemented |
| Finance | `Account`, `JournalEntry`, `JournalEntryLine`, payables/receivables controllers | Implemented |
| HR / support / admin | Employees, attendance, leave, payroll, reviews, tickets, audit logs, settings | Implemented |
| Platform billing | `LayerEntitlement`, `LicenseToken`, `BillingEvent`, Stripe services/controller | Separate from tenant business invoices/payments; no Cashier/Plans table found |
| AI / RAG | 84 registered pipelines, documents, conversations, usage logs | Company-scoped sources documented in root `ARCHITECTURE.md` |

## 4. Request and authorization flow

1. Web routes apply `web`, `auth`, and usually `EnsureTwoFactor`; many also apply module-entitlement middleware.
2. `SetCompanyContext` establishes the active company for web requests and clears it on termination.
3. Controllers call policies/gates or module-permission helpers, then query through `ofCompany()`.
4. Services perform business operations; critical flows partially use transactions (to be verified per flow).
5. Blade views render the existing UI; API controllers return manual JSON envelopes.

Known gap: there is no automatic Eloquent global tenant scope. Every tenant-owned query must currently remember to call `ofCompany()` or use a scoped relationship.

## 5. API architecture

- Prefix is `/api`, not `/api/v1` (`bootstrap/app.php`, `routes/api.php`).
- API controllers use inline validation and manual response envelopes in `app/Http/Controllers/Api/ApiController.php`.
- No `app/Http/Resources` directory and no `JsonResource` classes found.
- Sanctum config exists; `sanctum/csrf-cookie` route registered.
- Target direction: introduce versioned routes and Resources additively, keeping `/api` working until clients migrate. Do not break existing integrations.

## 6. Billing architecture

- Platform billing is layer/entitlement based rather than subscription-model based.
- Stripe Checkout uses server-side Price ID mappings from config; webhook endpoint is `POST /billing/stripe/webhook`.
- Webhook security uses raw payload HMAC verification, timestamp tolerance, `hash_equals`, idempotency, stale-event protection, and allowlisted hosts/API base.
- Cancellation/failed payment only changes paid entitlement status; business records are never deleted by billing paths.
- `Laravel Cashier` and a `plans` table are not present. Adding them now would be a new architecture, not a repair.

## 7. Asynchronous and operational architecture

- Queued jobs exist for PDF generation, exports, imports, and self-training/RAG sync.
- Scheduler entries exist in `routes/console.php`; supervisor and worker containers exist under `docker/`.
- No Horizon dependency/config and no heartbeat/stale-queue detector found.
- System health checks include coarse queue process detection only.
- No verified centralized error tracking, off-site backup automation, PITR, or restore drill was found in this audit.

## 8. Target architecture (staged)

The target remains a **modular monolith**, not microservices:

1. Preserve the current Blade UI and routes.
2. Make tenant isolation explicit and test-covered at every data access boundary.
3. Introduce domain service boundaries incrementally for quote → order → invoice → payment flows.
4. Add API versioning additively only when needed by external clients.
5. Add observability and backup/DR runbooks before scaling claims.
6. Reassess tenant database isolation after migration/ops feasibility is documented.

No item above authorizes a visual redesign or destructive migration.
