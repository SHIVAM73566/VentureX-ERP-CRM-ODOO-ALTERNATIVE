# VentureX Entitlement Verification

Date: 2026-11-26  
Evidence boundary: code/config/test evidence only. No live purchase was made.

## 1. Shared entitlement layer

Verified components:

- `layer_entitlements` table and Stripe columns exist.
- Unique tenant/layer integrity migration exists.
- `EntitlementService` returns active company-scoped layer keys and fails closed on status/expiry/license-token checks.
- `EntitlementActivationService` activates and revokes entitlements with tenant/layer validation and stale-event protection, including payment-intent lookup for refund/dispute attribution.
- Checkout validates layer key and availability.
- Webhook tenant attribution is protected.
- Gate implementation exists at `EnsureLayerEntitled`.
- Middleware alias `layer` is registered.

Critical gap:

- No production route uses `layer:<key>`. The only usage is a synthetic test route.
- `@layer` Blade directive exists but has no source Blade usage.
- `layer_enabled()` helper is used only for a dashboard banner.

Therefore a hidden button or settings card is not a security boundary, and no pack can be marked end-to-end `VERIFIED`.

## 2. Per-pack classification

| # | Pack | Entitlement Key | Backend Feature | Gate Status | Classification |
|---:|---|---|---|---|---|
| 1 | Updates & Support | `updates_support` | Support tickets and product updates exist | Ungated; no support-window enforcement | PARTIALLY VERIFIED |
| 2 | Managed Install & Maintenance | `managed_hosting` | Service outside app | No in-app provisioning expected | CONFIGURED |
| 3 | AI Credits | `ai_credits` | Role-based AI quota, not purchased credits | Ungated from entitlement | PARTIALLY VERIFIED |
| 4 | Advanced Reporting | `reporting_pack_adv` | Base exports exist | Ungated; scheduled views absent | PARTIALLY VERIFIED |
| 5 | Workflow Automation+ | `workflow_automation_plus` | Adjacent agentic engine exists; dedicated tables unused | Ungated | PARTIALLY VERIFIED |
| 6 | Priority Integrations | `integrations_priority` | No connector/priority logic found | N/A | MISSING |
| 7 | Multi-Branch Operations | `multi_branch_ops` | Branch model and tenant validation | No branch CRUD/reporting; ungated | PARTIALLY VERIFIED |
| 8 | Compliance & Hardening | `compliance_hardening` | Generic checklist/RAG references only | N/A | STUBBED |
| 9 | Granular Roles | `granular_rbac` | Real role/permission CRUD | Ungated; Spatie records global | PARTIALLY VERIFIED |
| 10 | Security Updates & Audit Tooling | `security_patches` | Generic audit/security tooling | Ungated; no patch workflow/export | PARTIALLY VERIFIED |
| 11 | Capacity & Module Expansion | `capacity_expansion` | No seat/module enforcement | N/A | MISSING |
| 12 | Manufacturing+ | `tpl_manufacturing_plus` | Generic RFQ only | N/A | STUBBED |
| 13 | Trading & Distribution | `tpl_trading_distribution` | Generic landed cost only | N/A | STUBBED |
| 14 | Services / Projects | `tpl_services_projects` | Projects marked not ready | N/A | MISSING |
| 15 | Advanced Logistics | `logistics_suite_adv` | Base logistics CRUD exists | Ungated; advanced controls only RAG entries | PARTIALLY VERIFIED |
| 16 | Advanced Finance | `finance_suite_adv` | Base finance CRUD exists | Ungated; advanced control only RAG entry | PARTIALLY VERIFIED |
| 17 | Partner / White-Label | `partner_white_label` | Generic branding only | Checkout blocked by `coming_soon` | BLOCKED |
| 18 | Custom Development Credits | `custom_dev_credits` | No ledger, balance, or request workflow | N/A | MISSING |

## 3. Required work before any pack can be VERIFIED

For each pack:

1. Apply `layer:<key>` or equivalent server-side entitlement check to every premium route/controller action.
2. Implement the pack-specific capability that is actually promised.
3. Verify tenant ownership on every request.
4. Add tests for purchase activation, duplicate webhook, refresh, re-login, cancellation/expiry, and unauthorized direct API access.
5. Ensure multiple independent entitlements do not revoke one another.
6. For usage packs, implement real credit allocation/consumption with atomic deduction and usage history.

Until then, the accurate final status for end-to-end customer purchase functionality is: **0 of 18 VERIFIED**.

## 2026-11-26 retry note

Local Stripe plumbing was rechecked after the CLI authorization fix: active CLI mode is TEST, the webhook secret is configured without its value being printed, `php artisan config:clear` exited 0, and `stripe trigger customer.created` produced `WEBHOOK_DELIVERY=SUCCESS_2XX`. The full suite finished with `620 passed / 2347 assertions / 582.85s / 0 failed / 0 errors`.

This confirms that a signed Stripe event can reach the local webhook. It does not prove that a purchase creates the correct tenant entitlement, because the app key is still LIVE mode, the Price IDs are unvalidated, no production route uses `layer:<key>`, and no real post-purchase feature access was demonstrated. The conclusion remains **0 of 18 VERIFIED**.
