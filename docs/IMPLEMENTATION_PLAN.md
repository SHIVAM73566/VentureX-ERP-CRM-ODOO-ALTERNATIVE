# VentureX ERP & CRM — Implementation Plan

Status: **Phase 1 complete for repository audit; Phase 2 prepared but not yet executed.** This plan is derived from `docs/PROJECT_AUDIT.md`, `docs/ARCHITECTURE.md`, `docs/SECURITY_PLAN.md`, and `docs/DECISIONS.md`.

Governing rule: inspect, patch minimally, verify, document. Preserve UI, customer data, existing workflows, and backward compatibility. No destructive migration, live billing operation, credential change, or deployment without explicit authorization.

## Phase 1 — Repository audit

Status: **COMPLETE**

Delivered:

- `docs/PROJECT_AUDIT.md` — verified repository facts and gap list.
- `docs/ARCHITECTURE.md` — current architecture and staged target direction.
- `docs/IMPLEMENTATION_PLAN.md` — this task checklist.
- `docs/SECURITY_PLAN.md` — zero-trust control map and open gaps.
- `docs/DECISIONS.md` — recorded architectural decisions and deferred items.
- Evidence used: clean Git status at `e156ca7`; PHP 8.4.24; Laravel 13.40.0; Node 26.7.0; npm 10.9.9; 507 routes; 92 API routes; baseline 597 passing tests; targeted billing/security 118 passing tests.

Not completed in Phase 1:

- The exact product-vision image named in the master prompt is absent from the workspace.
- Image pixel inspection is unavailable in this session; no visual conclusions were inferred.
- Composer CLI is unavailable, so `composer validate` and `composer audit` were not run.
- No static analyzer is configured.

## Phase 2 — Architecture and foundation

Status: **COMPLETE for this pass — isolation tests added, confirmed gaps patched, full suite green**

Priority order:

1. **Tenant-isolation regression tests (safe, test-only).** Add tests that attempt cross-company access through representative web routes/models and assert failure. No production behavior changes initially.
2. **Unscoped query review (read-only then surgical).** Search tenant-owned models and controllers for queries missing `ofCompany()`. Fix only proven gaps with the smallest diff.
3. **Tenant context in jobs/cache (design first).** Document how queued jobs and cache keys carry company identity; implement only after tests define expected behavior.
4. **Backup/DR runbook (documentation).** Record how backups are made/restored and what is currently missing; no production backup operation without approval.

Acceptance:

- New cross-tenant tests fail against a deliberately unscoped query and pass against current scoped paths.
- Full suite remains at `0 failed / 0 errors`.
- No UI file changes.

## Phase 3 — CRM core

Status: **EXISTING IMPLEMENTATION — improvement not started**

Observed: customers, contacts, leads, opportunities, activities, and pipeline routes/models already exist with FormRequests on web CRM controllers.

Safe next checks:

- Verify lead conversion cannot duplicate customer/opportunity records under concurrent requests.
- Verify opportunity stage transitions are authorized and recorded in activity history.
- Add missing cross-tenant access tests for CRM resources.

No new screens or visual changes authorized.

## Phase 4 — ERP sales workflow

Status: **EXISTING IMPLEMENTATION — integrity review not started**

Observed: quotations, sales orders, invoices, payments, line items, PDF routes, and quote-to-order conversion route exist.

Safe next checks:

- Verify quote → order conversion is transactional and idempotent.
- Verify payment confirmation updates invoice balances without negative balances under concurrent writes.
- Verify finalized invoices are not silently edited.
- Add cross-tenant tests for sales documents and payments.

## Phase 5 — SaaS billing

Status: **PARTIALLY VERIFIED**

Observed and previously verified:

- 6/6 Stripe events handled.
- HMAC signature verification, timestamp tolerance, raw payload, `hash_equals`.
- Idempotency and stale-event protection.
- Billing Portal return URL validation.
- Cancellation/failed payment changes only paid layer entitlement; no business-record deletion.
- Targeted suite: 118 passed / 356 assertions / 0 failed / 0 errors.

Blocked:

- `STRIPE_WEBHOOK_SECRET=missing`.
- Stripe app key mode mismatch with local sandbox guidance unresolved.
- No production HTTPS domain supplied for final webhook/portal URL verification.
- No live checkout or live payment test is authorized.

## Phase 6 — Security hardening

Status: **PARTIALLY IMPLEMENTED — Phase 1 evidence complete; hardening not yet executed**

Known present: auth, MFA routes, throttle middleware, step-up, policies/gates, encryption service, audit logging, security headers, secret redaction, CI secret scan.

Known gaps to address in order:

1. Verify cross-tenant authorization on all representative object routes.
2. Verify API rate limiting and token abilities.
3. Verify secure cookie and HTTPS settings in deployment configuration.
4. Document secret rotation and incident response.
5. Add centralized error reporting and backup/restore verification only with owner approval/configuration.

## Phase 7 — User experience

Status: **BLOCKED BY PRESERVATION RULE**

The master prompt describes a premium dashboard direction, but `AGENTS.md` requires 100% preservation of current UI/UX and forbids visual changes without explicit approval for the specific file and impact. No UI files are to be edited under this plan.

If explicitly authorized later: inspect the current Blade/Tailwind patterns first, then make small reversible changes with before/after screenshots and visual regression checks.

## Phase 8 — Production readiness

Status: **IN PROGRESS — documentation evidence only**

Previously verified:

- Pint: 0 findings.
- PHP syntax: 472 files, 0 failures.
- `npm run build`: exit 0.
- Full suite: 597 passed / 2276 assertions / 0 failed / 0 errors.
- Targeted billing/security: 118 passed / 356 assertions / 0 failed / 0 errors.
- GitHub Actions latest runs on `d36fc7b`: CI #65, Pages #46, Security Audit #32, pages build and deployment #48 all completed successfully.

Not verified:

- Composer validate/audit (CLI unavailable).
- Static type analysis (not configured).
- Load/performance test (no harness configured).
- Backup restore drill.
- Live Stripe end-to-end checkout/webhook (missing secret and mode/domain decisions).
- GitHub Marketplace release publication (owner auth/2FA required).

## Continuous task checklist

- [x] Inspect repository before modifying.
- [x] Record runtime, framework, routes, dependencies, and baseline verification.
- [x] Create the five required Phase 1 documents.
- [x] Record tenancy and API findings.
- [x] Finish security/operations evidence integration into `docs/SECURITY_PLAN.md`.
- [x] Add tenant-isolation regression tests only (`tests/Feature/CrossTenantIsolationTest.php`, 6 passed / 21 assertions).
- [x] Review unscoped tenant queries; patch only the three proven gaps (`CustomerController` branch lists, `RagController` document count).
- [x] Re-run targeted tests, then full suite (`8 passed / 29 assertions`; `605 passed / 2305 assertions / 0 failed / 0 errors`).
- [x] Inspect Git status/diff and confirm zero UI file changes (all Phase 2 files are untracked; `git diff --stat` empty).
- [ ] Document results and outstanding blockers.

## Verification rule for every later task

Report exact commands and outputs. Use `VERIFIED`, `IMPLEMENTED`, `PARTIALLY IMPLEMENTED`, `BLOCKED`, `NOT IMPLEMENTED`, or `FAILED`. Never invent a passing result or claim compliance without evidence.
