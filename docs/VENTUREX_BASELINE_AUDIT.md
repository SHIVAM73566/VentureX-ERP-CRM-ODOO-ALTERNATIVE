# VentureX ERP & CRM — Baseline Audit

Date: 2026-11-26  
Workspace: `C:\MY_ERP`  
Branch: `main`  
HEAD: `e156ca7`  
Mode: Read-only baseline first, followed by minimal backend-only remediation.

## 1. Repository condition

Command:

```powershell
git status
git branch --show-current
git log -5 --oneline
```

Result:

```text
On branch main
Your branch is up to date with 'origin/main'.

Changes not staged for commit:
  modified:   app/Http/Controllers/Ai/RagController.php
  modified:   app/Http/Controllers/Crm/CustomerController.php
  modified:   docs/TEST_REPORT.md

Untracked files:
  docs/ARCHITECTURE.md
  docs/DECISIONS.md
  docs/IMPLEMENTATION_PLAN.md
  docs/PROJECT_AUDIT.md
  docs/SECURITY_PLAN.md
  tests/Feature/CrossTenantIsolationTest.php

Branch: main

e156ca7 docs(ci): record final workflow results [skip ci]
d36fc7b fix(ci): split Pages build and deploy jobs
0a9d304 merge: repair GitHub Actions and phase0 baseline
3c28cb6 fix(ci): repair GitHub Actions and document Marketplace release blocker
d9389e0 docs: establish Phase 0 preservation and baseline audit
```

No uncommitted work was overwritten.

## 2. Runtime versions

```text
PHP:      PHP 8.4.24 (cli)
Laravel:  Laravel Framework 13.40.0
Node:     v26.7.0
npm:      10.9.9
Composer: not available on PATH (composer --version failed with CommandNotFoundException)
```

## 3. Baseline verification commands and results

### Laravel test suite

First attempt failed before execution because the temp log directory was missing. No test ran in that attempt.

Successful rerun:

```powershell
php artisan test
```

```text
Tests:    605 passed (2305 assertions)
Duration: 711.54s
TEST_EXIT=0
0 failed / 0 errors
```

Log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-master-baseline.log`

Final full suite after the minimal backend security fixes:

```text
Tests:    610 passed (2325 assertions)
Duration: 537.42s
TEST_EXIT=0
0 failed / 0 errors
```

Log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-master-final.log`

### Style and syntax

```powershell
php vendor/bin/pint --test
```

```text
{"tool":"pint","result":"passed"}
PINT_EXIT=0
```

### Frontend checks

```powershell
npm ci
npm run build
npm audit --omit=dev
```

```text
npm ci:       added 41 packages; found 0 vulnerabilities; exit 0
npm run build: Vite v8.3.5 production build passed; exit 0
npm audit --omit=dev: found 0 vulnerabilities; exit 0
```

No frontend lint script is configured in `package.json`; only `build` and `dev` exist.

### Static analysis

No PHPStan or Psalm configuration is present in `composer.json` or `vendor/bin`. Static type checking was not run and is not claimed.

### Composer audit

Composer CLI is unavailable locally. `composer validate` and `composer audit` could not be run locally. CI is responsible for those checks; no local result is claimed.

## 4. Existing architecture

- Laravel 13 monolith with web and API routes.
- Shared-database tenancy using `company_id` plus `CompanyContext`.
- Tenant-owned models use `BelongsToCompany::ofCompany()`; no global Eloquent tenant scope.
- Policies and gates provide module and record-level authorization.
- CRM, sales, procurement, inventory, logistics, finance, HR, support, settings, AI/RAG, and admin modules are present.
- 84 RAG pipeline registry entries are configured.
- Queue and scheduler configuration exist; local runtime does not run a worker or scheduler.

## 5. Existing billing architecture

- Stripe Checkout and Billing Portal are implemented server-side.
- Price IDs for 18 upgrade packs are mapped in `config/services.php` and `.env.example`.
- No `STRIPE_PRODUCT_*` variables exist.
- Checkout accepts only configured layer keys; arbitrary client price IDs are not accepted.
- Webhook authenticity is checked with raw-body HMAC-SHA256 and timing-safe comparison.
- Webhook events are deduplicated in `billing_events`.
- Entitlements are persisted in `layer_entitlements`.
- `STRIPE_WEBHOOK_SECRET` is empty in the active environment, so live webhook verification is blocked.
- All 18 price keys are non-empty but cannot be validated as correct without Stripe Dashboard/test-mode access.

No secret or Price ID value was printed.

## 6. Existing security architecture

Positive controls found:

- Fail-closed tenant context and `ofCompany()` scopes.
- CSRF protection on web routes; Stripe webhook exempt only because it is signature-verified.
- Password hashing, login throttling, MFA support, step-up routes, audit logging.
- Secure upload extension/MIME/magic-byte checks.
- Stripe URL guard for API base and redirect hosts.
- Secret redaction in self-healing logs.

Pre-existing failures or warnings:

- No failing automated tests in baseline.
- No PHP syntax or Pint failures.
- No npm audit vulnerabilities.
- No local Composer CLI and no static analyzer.
- Tenant-isolation defects had already been identified and patched in the working tree before this baseline (`CustomerController` branch lists and `RagController` document count).
- Additional security and entitlement gaps are recorded in the phase-specific reports.

## 7. Missing integrations and unverified items

- Live Stripe purchase and signed webhook delivery not performed.
- Stripe Dashboard product/price mode, currency, interval, and amount not verified.
- Refund/dispute handling and subscription reconciliation missing.
- Production HTTPS domain not finalized.
- Verified backup restore drill not evidenced.
- Live HTTP load test not evidenced.
- Production-like runtime not demonstrated locally.
