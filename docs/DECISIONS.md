# VentureX ERP & CRM — Engineering Decisions

Status: recorded during Phase 1. These decisions preserve the working repository while the enterprise blueprint is evaluated.

## ADR-001 — Preserve the existing UI and workflows

**Decision:** No visual redesign, layout change, navigation change, or frontend asset change without explicit approval naming the file, reason, and visual impact.

**Reason:** The repository already has a mature Blade/Tailwind UI and `AGENTS.md` requires 100% preservation. The master prompt's premium dashboard direction is future work, not authorization for immediate visual changes.

**Consequence:** Phase 7 is blocked until explicitly authorized. Backend-only work must not alter rendered output.

## ADR-002 — Retain shared-database tenancy for now

**Decision:** Keep the current single-database `company_id` tenancy model. Do not introduce Stancl/Tenancy, schema-per-tenant, or database-per-tenant in this phase.

**Reason:** Existing data, migrations, services, and 597 passing tests rely on the current model. A tenant-database migration would require destructive/major data movement and broad operational changes.

**Consequence:** Strengthen explicit scoping, tests, context propagation, and audit logging first. Revisit isolation architecture only with a written migration/DR plan and owner approval.

## ADR-003 — No global Eloquent scope added yet

**Decision:** Do not silently add a global `company_id` scope to all models.

**Reason:** A global scope could break administrative queries, installer flows, reporting, and existing tests that intentionally cross companies. The fail-closed `BelongsToCompany` helper already exists where used.

**Consequence:** First add tests that expose unscoped access paths; then patch only proven gaps.

## ADR-004 — Add API versioning additively later

**Decision:** Do not rename `/api` to `/api/v1` or replace manual JSON envelopes with API Resources in this phase.

**Reason:** There are 92 registered API routes and existing clients may depend on current paths and response shapes. Versioning is a compatibility change.

**Consequence:** If introduced later, keep `/api` working and add `/api/v1` alongside it with Resources and FormRequests.

## ADR-005 — No Laravel Cashier or plans-table migration yet

**Decision:** Keep the current layer-entitlement/license-token billing model; do not add Cashier or replace billing tables.

**Reason:** The current Stripe flow is already hardened and test-covered. AppSumo and Stripe entitlements must remain separate, and cancellation must not delete business records.

**Consequence:** Billing work is limited to configuration, verification, and safe regression tests until webhook secret and mode/domain decisions are resolved.

## ADR-006 — No live Stripe operations or secret handling in chat

**Decision:** Never paste or print Stripe keys, webhook secrets, Price IDs, tokens, or customer data. Do not run live checkout/payment tests.

**Reason:** A Stripe key was previously exposed in chat and must be treated as compromised. The webhook secret is currently `missing`; live/test mode mismatch remains unresolved.

**Consequence:** Report only `configured` / `missing` / mode. Use local helper scripts without printing values. Owner must revoke the exposed key outside chat.

## ADR-007 — No destructive database operations

**Decision:** No `DROP`, `TRUNCATE`, reset, wipe, or irreversible migration without explicit authorization.

**Reason:** Customer, CRM, sales, finance, HR, and ERP data must be preserved. Billing failures/cancellations affect only paid entitlement status.

**Consequence:** Schema changes must be backward-compatible, tested, and accompanied by rollback notes.

## ADR-008 — Test-first tenant isolation

**Decision:** The first code-changing task after Phase 1 will be test-only cross-tenant regression coverage, not production refactors.

**Reason:** It is reversible, does not change UI or customer data, and provides evidence before touching authorization/scoping code.

**Consequence:** If tests reveal gaps, fix only the proven gap with the smallest diff and re-run targeted plus full suites.

## ADR-009 — Documentation before infrastructure claims

**Decision:** Do not claim centralized logging, backups, PITR, load resilience, or compliance until verified with executed evidence.

**Reason:** The blueprint lists these as targets; current repository evidence does not establish them.

**Consequence:** `docs/SECURITY_PLAN.md` and `docs/IMPLEMENTATION_PLAN.md` use explicit status labels and blocker notes.

## ADR-010 — Reference image path unavailable

**Decision:** Treat the named product-vision image as unavailable and make no visual conclusions from unreadable image files.

**Reason:** `{PROJECT_ROOT}\VentureX ERP & CRM Growth Dashboard.png` was not found; this session cannot consume image pixels from the available screenshots.

**Consequence:** Design direction is recorded from existing code/docs only; no UI work is performed under this decision.
