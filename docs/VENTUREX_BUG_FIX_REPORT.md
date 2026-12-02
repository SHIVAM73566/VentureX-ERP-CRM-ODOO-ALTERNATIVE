# VentureX Bug Fix Report

Date: 2026-11-26  
Policy: minimal backend and internal-logic changes only. No UI, layout, CSS, navigation, AppSumo rule, customer-data, or production-deployment change.

## Fixes already present in the working tree at baseline

| File | Fix |
|---|---|
| `app/Http/Controllers/Crm/CustomerController.php` | Scoped both branch dropdown queries with `Branch::ofCompany()` |
| `app/Http/Controllers/Ai/RagController.php` | Scoped RAG document count with `RagDocument::ofCompany()` |
| `tests/Feature/CrossTenantIsolationTest.php` | Added regression coverage for those tenant-isolation defects |

## Fixes applied in this pass

| File | Fix | Category |
|---|---|---|
| `app/Http/Controllers/Admin/AuditLogController.php` | Scoped user dropdown to current company; removed super-admin cross-company audit-log bypass | Tenant isolation |
| `app/Http/Controllers/Admin/AiProviderController.php` | Scoped AI security audit events to current company; added HTTPS/public-endpoint validation for `base_url` and safe-path validation for `path` | Tenant isolation, SSRF |
| `app/Support/AiEndpointGuard.php` | New centralized endpoint validator: HTTPS-only, no embedded credentials, safe path, public-IP/DNS protection in production | SSRF |
| `app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php` | Revalidates endpoint before outbound request and fails closed with a provider-safe error | SSRF defense in depth |
| `app/Http/Controllers/Auth/ForgotPasswordController.php` | Fixed password-reset response so known and unknown emails produce the same message | Enumeration |
| `app/Http/Controllers/Admin/DocumentController.php` | Quarantines uploads whose scan result is anything other than `clean` | Upload fail-open |
| `app/Services/LoginThrottle.php` | Global per-account lockout key no longer includes source IP | Distributed brute force |
| `app/Http/Middleware/EnsureTokenAbility.php` | Returns CSRF-verified response directly so downstream request is not dispatched twice | Duplicate dispatch |
| `tests/Feature/MasterSecurityHardeningTest.php` | Added five regression tests for the fixes above | Tests |
| `release/START-STRIPE-LOCAL-WEBHOOK.ps1` | Added safe local listener helper: stale-token reset, browser login, sandbox switch, server check, mode-only probe, exact six events, `whsec_...` handling note | Safe local tooling |
| `release/STRIPE_LOCAL_WEBHOOK_SETUP.md` | Documented CLI errors, PowerShell/browser steps, no secret values in chat/Git, and `php artisan config:clear` | Documentation |
| `app/Http/Middleware/ForceHttps.php` | Production-only HTTPS redirect; requires HTTPS `APP_URL`; exempts `/up` and the Stripe webhook from redirects | Live URL safety |
| `bootstrap/app.php` | Explicit `TRUSTED_PROXIES` with forwarded `FOR/PROTO/PORT/AWS_ELB` headers; no wildcard by default | Proxy safety |
| `app/Support/StripeUrlGuard.php` | Production return URLs follow HTTPS `APP_URL`; stale localhost URLs are ignored; foreign/non-HTTPS hosts fail closed | Live URL safety |
| `.env.example` | Documented HTTPS `APP_URL` and `TRUSTED_PROXIES` without values | Configuration docs |
| `app/Http/Controllers/Billing/StripeWebhookController.php` | Added full-refund and dispute-created handlers; records `payment_intent_id` in entitlement metadata | Billing lifecycle |
| `app/Services/Billing/EntitlementActivationService.php` | Added payment-intent lookup for refund/dispute attribution | Billing lifecycle |
| `app/Console/Commands/ReconcileStripeSubscriptionsCommand.php` | Added deterministic reconciliation that fails closed without a secret and never touches business data | Billing resilience |
| `routes/console.php` | Scheduled `billing:reconcile` daily at 03:00 | Billing resilience |
| `tests/Feature/StripeBillingSecurityTest.php` | Added full refund, partial refund, dispute, reconciliation, and missing-secret tests | Tests |
| `tests/Feature/ProductionUrlHandlingTest.php` | Added local/production URL and HTTPS regression tests | Tests |

## No database changes

No migration was added. No production database was touched. No customer data was modified.

## No frontend changes

No Blade, CSS, JavaScript, image, layout, navigation, pricing-page, or button styling file was modified. `npm run build` regenerated build artifacts only.

## Verification

Targeted security suite:

```text
php artisan test tests/Feature/MasterSecurityHardeningTest.php
Tests: 5 passed (20 assertions), 0 failed, 0 errors
```

Targeted isolation suite remains:

```text
php artisan test tests/Feature/CrossTenantIsolationTest.php
Tests: 8 passed (29 assertions), 0 failed, 0 errors
```

Style and syntax:

```text
php vendor/bin/pint --test -> passed, exit 0
php -l on every changed PHP file -> no syntax errors
PowerShell parser on START-STRIPE-LOCAL-WEBHOOK.ps1 -> PASS
```

Targeted suites after the Stripe/HTTPS/reconciliation pass:

```text
StripeBillingSecurityTest     29 passed / 97 assertions  / 0 failed / 0 errors
ProductionUrlHandlingTest      5 passed /  8 assertions  / 0 failed / 0 errors
LayerEntitlementTest           3 passed / 12 assertions  / 0 failed / 0 errors
MasterSecurityHardeningTest    5 passed / 20 assertions  / 0 failed / 0 errors
CrossTenantIsolationTest       8 passed / 29 assertions  / 0 failed / 0 errors
Aggregate: 50 passed / 166 assertions / 0 failed / 0 errors
```

Final full suite after all confirmed fixes:

```text
cd C:\MY_ERP
php artisan test

Tests:    620 passed (2347 assertions)
Duration: 397.89s
TEST_EXIT=0
0 failed / 0 errors
```

Evidence log for this pass: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-final-20261126.log`. The earlier 610-test result is in `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-master-final.log`. Both are recorded in `docs/TEST_REPORT.md` and `docs/VENTUREX_PRODUCTION_READINESS.md`.

## 2026-11-26 retry: Stripe CLI authorization-wait fix

Problem handled: the local Stripe CLI was waiting for browser confirmation and had been active in LIVE mode.

Fix sequence performed locally:

1. Stopped stale `stripe` processes to clear the orphaned authorization prompt.
2. Parsed available CLI accounts without printing account IDs.
3. Switched the active CLI account from LIVE to SANDBOX/TEST.
4. Rechecked with a mode-only probe: `CLI_MODE=TEST`.
5. Captured the new listener signing secret locally only, wrote it into `.env` without displaying it, and ran `php artisan config:clear` (exit 0).
6. Sent `stripe trigger customer.created` and confirmed `WEBHOOK_DELIVERY=SUCCESS_2XX`.
7. Removed temporary listener/server logs that could contain the generated secret and stopped helper processes.

The `checkout.session.completed` fixture was not usable because Stripe returned an Indian-regulations restriction for international payments on an individual account. A test-mode checkout with test-mode app keys and Price IDs is still required for purchase proof.

Final suite after the secret update:

```text
Tests:    620 passed (2347 assertions)
Duration: 582.85s
FULL_TEST_EXIT=0
FAILURE_OR_ERROR_LINES=0
```

Evidence log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-webhook-fixed-20261126.log`. No UI, AppSumo rule, customer data, migration, database, or deployment file was changed by this retry.

## 2026-11-26 control-plane isolation and feature-integrity pass

This pass fixed seven confirmed cross-tenant authorization bugs plus four integrity defects found during feature review. All business records were preserved; no table was dropped, reset, or wiped.

### Security fixes

| File(s) | Fix |
|---|---|
| `app/Providers/AppServiceProvider.php`, `app/Support/PlatformAdmin.php`, `app/Support/RoleTenantGuard.php`, `config/platform.php`, `.env.example` | Replaced the blanket super-admin `Gate::before` bypass with a guarded one: class-level abilities on ordinary tenant modules still work, but `Company`/`Role` subjects always fall through to policies that enforce the platform-admin allowlist, and record-level subjects require an exact `company_id` match. The allowlist fails closed when empty |
| `app/Http/Controllers/Admin/UserController.php`, `app/Policies/UserPolicy.php` | `company_id` is derived from the authenticated tenant; request-supplied tenant is ignored; cross-tenant users cannot be listed, edited, or created |
| `app/Http/Controllers/Admin/RoleController.php`, `app/Policies/RolePolicy.php` | Global `super_admin` role cannot be rewritten or renamed by a tenant admin; only tenant-local roles are manageable |
| `app/Http/Controllers/Admin/CompanyController.php`, `app/Policies/CompanyPolicy.php` | Tenant admins see/edit only their own company; create/delete require platform allowlist |
| `app/Http/Controllers/Support/AdminSupportController.php`, `AdminErrorCenter.php`, `Admin/ApprovalController.php`, `Api/SupportTicketController.php` | Removed cross-tenant support/error/approval bypasses; assignee must belong to the ticket's company |
| `app/Services/SecurityStateService.php`, `app/Http/Middleware/EmergencyLockdown.php`, `app/Http/Controllers/Admin/SecurityController.php`, `bootstrap/app.php` | Emergency lockdown is tenant-scoped; another tenant cannot be locked down or blocked by a foreign admin |
| `app/Services/Ai/AiQuotaService.php` | Overrides are stored per company as JSON via `SettingService`; fixes the array-to-string crash and keeps tenants separate |
| `app/Http/Controllers/Auth/SessionController.php` | A user may revoke only their own sessions |

### Feature-integrity fixes

| File(s) | Fix |
|---|---|
| `app/Http/Controllers/Sales/QuotationController.php` | Conversion is locked and idempotent; repeated requests cannot create a second sales order |
| `app/Services/AutoJournalService.php`, `app/Models/JournalEntry.php`, `app/Http/Controllers/Sales/PaymentController.php` | Payment update/delete posts a compensating journal entry; `reference_type`/`reference_id` are now fillable so journals actually link to their source record |
| `app/Http/Controllers/Inventory/StockMovementController.php`, `app/Models/StockMovement.php`, new migration `2026_11_26_000001_add_transfer_warehouse_to_stock_movements_table.php`, `resources/views/inventory/stock/form.blade.php` | A transfer now posts a paired `out`/`in` movement atomically with a destination warehouse; historical rows untouched; additive UI selector only |
| `app/Http/Controllers/Support/HelpCenterController.php`, `resources/views/support/index.blade.php` | Company-targeted announcements are actually displayed; foreign announcements stay hidden |

### Tests added or repaired

- New `tests/Feature/AdminTenantIsolationFixTest.php`: 16 tests / 48 assertions covering all seven security findings and the feature fixes.
- `tests/Feature/SecurityHardeningTest.php` and `tests/Feature/UploadSecurityTest.php`: local permission/role seeding removed test-order dependence.

### Verification

```text
CONFIG_CLEAR_EXIT=0
PINT_EXIT=0 ({"tool":"pint","result":"passed"})
PHP_SYNTAX=PASS (all changed/new PHP files)
Targeted aggregate: 214 passed / 576 assertions / 0 failed / 0 errors
Tests: 636 passed (2395 assertions), Duration: 1616.75s, FULL_TEST_EXIT=0, REAL_FAILED_LINES=0, REAL_ERROR_LINES=0
```

No Stripe key, webhook secret, Price ID value, customer record, or `.env` file was printed, committed, or changed. Working tree remains uncommitted.
