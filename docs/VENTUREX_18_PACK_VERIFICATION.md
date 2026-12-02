# VentureX 18-Pack Verification Matrix

Date: 2026-11-26  
Evidence boundary: code/config/test evidence only. No live Stripe purchase was made. No secret or Price ID value is printed.

## Classification rule

A pack is not `VERIFIED` merely because it has a price key, checkout button, settings card, entitlement row, or hidden UI element. Full verification requires a real purchase, verified webhook, correct tenant entitlement, and actual working feature access.

## Pricing facts

- The `$49 / $98 / $499` values are AppSumo license prices, not Stripe pack prices.
- No Stripe amount or currency is hardcoded in `config/layers.php`.
- Actual Stripe amount, currency, interval, product, and mode cannot be verified without Stripe Dashboard/test-mode access.
- No `STRIPE_PRODUCT_*` variables exist.
- All 18 `STRIPE_PRICE_*` keys are non-empty in the active environment; values were not inspected or printed.
- Billing plumbing now covers activation, duplicate events, stale events, cancellation, full/partial refund, disputes, and daily subscription reconciliation. This improves resilience only; it does not change the `VERIFIED` rule below.

## Verification matrix

| # | Upgrade Pack | Billing Type | Stripe Product / Price Key | Backend Unlock | Frontend Access | Purchase Verified | Status |
|---:|---|---|---|---|---|---|---|
| 1 | Updates & Support (Care) | Annual recurring | Product: none configured; Price key: `STRIPE_PRICE_UPDATES_SUPPORT` | Entitlement persistence exists; no support-window enforcement | Dashboard banner / settings copy | No live purchase; code/test only | PARTIALLY WORKING |
| 2 | Managed Install & Maintenance | Monthly recurring (service) | Product: none configured; Price key: `STRIPE_PRICE_MANAGED_HOSTING` | Service offering; no in-app provisioning | Settings copy | No live purchase; code/test only | CONFIGURED BUT NOT CONNECTED |
| 3 | AI Credits / Metered AI Add-On | Usage/metered intended; checkout implemented as one-time payment | Price key: `STRIPE_PRICE_AI_CREDITS` | Generic role-based AI quota exists; not tied to purchased credits | Settings copy | No purchase/credit proof | PARTIALLY WORKING |
| 4 | Advanced Reporting | Monthly recurring | Price key: `STRIPE_PRICE_REPORTING_PACK_ADV` | Export flow exists; scheduled exports/saved views absent; ungated | Upgrade prompt / settings copy | No live purchase; code/test only | PARTIALLY WORKING |
| 5 | Workflow Automation+ Pack | Monthly recurring | Price key: `STRIPE_PRICE_WORKFLOW_AUTOMATION_PLUS` | Adjacent agentic engine exists; dedicated workflow tables unused and ungated | Settings copy | No live purchase; code/test only | PARTIALLY WORKING |
| 6 | Priority Integrations Pack | Monthly recurring | Price key: `STRIPE_PRICE_INTEGRATIONS_PRIORITY` | No priority queue or connector implementation found | Settings copy | No | MISSING |
| 7 | Multi-Branch / Advanced Operations | Monthly recurring | Price key: `STRIPE_PRICE_MULTI_BRANCH_OPS` | Branch model and tenant validation exist; no branch CRUD or advanced reporting | Settings copy | No | PARTIALLY WORKING |
| 8 | Compliance & Hardening Add-On | Annual recurring | Price key: `STRIPE_PRICE_COMPLIANCE_HARDENING` | No compliance checklist pack or evidence export found | Settings copy | No | STUBBED |
| 9 | Granular Roles & Permissions | Monthly recurring | Price key: `STRIPE_PRICE_GRANULAR_RBAC` | Real role/permission CRUD exists; ungated and not tenant-owned | Upgrade prompt / settings copy | No live purchase; code/test only | PARTIALLY WORKING |
| 10 | Security Updates & Audit Tooling | Annual recurring | Price key: `STRIPE_PRICE_SECURITY_PATCHES` | Generic audit/security tooling exists; no patch workflow or audit export | Upgrade prompt / settings copy | No | PARTIALLY WORKING |
| 11 | Capacity & Module Expansion | Monthly recurring | Price key: `STRIPE_PRICE_CAPACITY_EXPANSION` | No seat cap or module-unlock enforcement found | Upgrade prompt / settings copy | No | MISSING |
| 12 | Industry Template: Manufacturing+ | Waitlist intended; checkout implemented as one-time payment | Price key: `STRIPE_PRICE_TPL_MANUFACTURING_PLUS` | Generic RFQ exists; no BOM/production/template provisioning | Settings copy | No | STUBBED |
| 13 | Industry Template: Trading & Distribution | Waitlist intended; checkout implemented as one-time payment | Price key: `STRIPE_PRICE_TPL_TRADING_DISTRIBUTION` | Generic landed-cost CRUD exists; no template pack | Settings copy | No | STUBBED |
| 14 | Industry Template: Services / Projects | Waitlist intended; checkout implemented as one-time payment | Price key: `STRIPE_PRICE_TPL_SERVICES_PROJECTS` | Projects marked not ready; no project routes or template engine | Settings copy | No | MISSING |
| 15 | Advanced Logistics Suite | Monthly recurring | Price key: `STRIPE_PRICE_LOGISTICS_SUITE_ADV` | Base logistics CRUD exists; advanced controls are RAG registry entries only and ungated | Settings copy | No live purchase; code/test only | PARTIALLY WORKING |
| 16 | Advanced Finance Suite | Monthly recurring | Price key: `STRIPE_PRICE_FINANCE_SUITE_ADV` | Base finance CRUD exists; advanced duplicate detection is a RAG registry entry only and ungated | Settings copy | No live purchase; code/test only | PARTIALLY WORKING |
| 17 | Partner / White-Label Enablement (Scoped) | Service; one-time key present | Price key: `STRIPE_PRICE_PARTNER_WHITE_LABEL` | `status => coming_soon`; checkout rejects it; generic branding only | Disabled/settings badge | No — blocked | BLOCKED |
| 18 | Custom Development Credits | Usage/credits intended; checkout implemented as one-time payment | Price key: `STRIPE_PRICE_CUSTOM_DEV_CREDITS` | No ledger, balance UI, redemption, or request workflow found | Settings copy | No | MISSING |

## Final customer-facing matrix

| # | Pack | Monthly/Annual Setup | Stripe Checkout | Webhook | Entitlement | Real Feature Access | Security | Final Status |
|---:|---|---|---|---|---|---|---|---|
| 1 | Updates & Support | Annual key only | Code ready | Code ready; live blocked | Persisted | Base support exists; tier window absent | Tenant-checked base feature | PARTIALLY VERIFIED |
| 2 | Managed Install & Maintenance | Monthly key only | Code ready | Code ready; live blocked | Persisted | Service handled outside app | No in-app attack surface | CONFIGURED |
| 3 | AI Credits | One-time checkout despite usage label | Code ready | Code ready; live blocked | Persisted | Generic quota, not purchased credits | Quota enforced | PARTIALLY VERIFIED |
| 4 | Advanced Reporting | Monthly key only | Code ready | Code ready; live blocked | Persisted | Base exports only | Tenant-checked base feature | PARTIALLY VERIFIED |
| 5 | Workflow Automation+ | Monthly key only | Code ready | Code ready; live blocked | Persisted | Adjacent engine only | Base authorization | PARTIALLY VERIFIED |
| 6 | Priority Integrations | Monthly key only | Code ready | Code ready; live blocked | Persisted | Missing | N/A | MISSING |
| 7 | Multi-Branch Operations | Monthly key only | Code ready | Code ready; live blocked | Persisted | Foundation only | Isolation tested | PARTIALLY VERIFIED |
| 8 | Compliance & Hardening | Annual key only | Code ready | Code ready; live blocked | Persisted | Stub only | N/A | STUBBED |
| 9 | Granular Roles | Monthly key only | Code ready | Code ready; live blocked | Persisted | Real RBAC, ungated | Authorization exists | PARTIALLY VERIFIED |
| 10 | Security Updates & Audit Tooling | Annual key only | Code ready | Code ready; live blocked | Persisted | Generic tooling only | Base authorization | PARTIALLY VERIFIED |
| 11 | Capacity & Module Expansion | Monthly key only | Code ready | Code ready; live blocked | Persisted | Missing | N/A | MISSING |
| 12 | Manufacturing+ | One-time checkout | Code ready | Code ready; live blocked | Persisted | Stub only | N/A | STUBBED |
| 13 | Trading & Distribution | One-time checkout | Code ready | Code ready; live blocked | Persisted | Stub only | N/A | STUBBED |
| 14 | Services / Projects | One-time checkout | Code ready | Code ready; live blocked | Persisted | Missing | N/A | MISSING |
| 15 | Advanced Logistics | Monthly key only | Code ready | Code ready; live blocked | Persisted | Base CRUD only | Tenant-checked base feature | PARTIALLY VERIFIED |
| 16 | Advanced Finance | Monthly key only | Code ready | Code ready; live blocked | Persisted | Base CRUD only | Tenant-checked base feature | PARTIALLY VERIFIED |
| 17 | Partner / White-Label | Blocked by config | Rejected | Not reached | Not activated | Generic branding only | Checkout correctly blocked | BLOCKED |
| 18 | Custom Development Credits | One-time checkout | Code ready | Code ready; live blocked | Persisted | Missing | N/A | MISSING |

## Explicit answer to the ultimate requirement

No pack can currently be marked `VERIFIED`. Payment/entitlement plumbing exists, but real post-purchase feature access is not proven for all 18 packs and several packs are missing, stubbed, or blocked.

## 2026-11-26 retry note

The local Stripe CLI authorization wait was cleared, the CLI was switched to TEST mode, a fresh webhook signing secret was configured without being printed, `php artisan config:clear` exited 0, and `stripe trigger customer.created` returned `WEBHOOK_DELIVERY=SUCCESS_2XX`. The full suite after that change was `620 passed / 2347 assertions / 582.85s / 0 failed / 0 errors`.

This proves local webhook plumbing only. It does not supply a real purchase, a validated Price ID, a tenant entitlement created by that purchase, or working premium feature access. Therefore the pack status remains **0 of 18 VERIFIED**.
