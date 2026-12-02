# VentureX ERP & CRM — Phase 0 and Stage 1/2/3 Test Report

Date: 2026-11-25  
Branch: `phase0-baseline-audit` (created from `layers-v1`)  
BASE HEAD: `b92e5b0 feat(billing): add Stripe webhook setup helpers and event coverage`

This report records actual command output only. Checks that were not run are marked as such. No UI, layout, design, workflow, AppSumo pricing, or customer-data change was made during Phase 0 or the subsequent surgical CI/lint/security/Stripe verification.

## Verification table

| Check | Result | Evidence |
|---|---|---|
| Git status at start | PASS | `git status --porcelain` empty on `layers-v1` |
| PHP runtime | RECORDED | `PHP 8.4.24 (cli)` |
| Node runtime | RECORDED | `v26.7.0` |
| npm runtime | RECORDED | `10.9.9` |
| PHP syntax | PASS | 472 PHP files in `app`, `config`, `database`, `routes`, `tests`; 0 syntax failures |
| Linter (`php vendor/bin/pint --test`) | PASS | Exit 0; `{"tool":"pint","result":"passed"}` after surgical formatting of the 16 flagged files |
| Static type checker | NOT CONFIGURED | No PHPStan/Psalm in `composer.json` |
| Production build (`npm run build`) | PASS | Exit 0; no tracked asset changes |
| `npm ci` dependency audit | PASS | 0 vulnerabilities |
| Full test suite — Phase 0 baseline | PASS | 597 passed / 2276 assertions / 0 failed / 0 errors; exit 0; 519.62s |
| Full test suite — after all fixes | PASS | 597 passed / 2276 assertions / 0 failed / 0 errors; exit 0; 1188.68s |
| Full test suite — after Phase 2 isolation tests | PASS | 603 passed / 2297 assertions / 0 failed / 0 errors; exit 0; 1249.68s |
| Full test suite — confirmation retry | PASS | 603 passed / 2297 assertions / 0 failed / 0 errors; exit 0; 634.76s |
| Full test suite — after confirmed gap fixes | PASS | 605 passed / 2305 assertions / 0 failed / 0 errors; exit 0; 401.08s |
| Full test suite — final security-hardening run | PASS | 610 passed / 2325 assertions / 0 failed / 0 errors; exit 0; 537.42s |
| Targeted billing/security tests | PASS | 118 passed / 356 assertions / 0 failed / 0 errors |
| Targeted cross-tenant isolation tests | PASS | 8 passed / 29 assertions / 0 failed / 0 errors; 2.52s |
| Composer CLI | UNAVAILABLE | `composer` not on PATH; `composer validate` not run locally |
| Workflow YAML validation | PASS | `WORKFLOWS_YAML_OK`, `PAGES_YAML_OK` |
| Secret scan (tracked Git) | PASS | 0 hits for Stripe live/test/restricted keys, webhook secrets, account IDs, real Price IDs |
| Load/performance test | NOT RUN | No load-test harness configured |

## Full test suite detail — final post-fix run

Command:

```cmd
cd C:\MY_ERP
php artisan test
```

Result:

```text
Tests:    597 passed (2276 assertions)
Duration: 1188.68s
TEST_EXIT=0
ELAPSED_SECONDS=1193.75
```

No failures or errors were present. This run was after the Pint fixes, workflow patches, `.gitmodules` addition, and documentation updates.

## Billing/webhook verification detail

Observed in source and tests:

```text
Webhook route=POST /billing/stripe/webhook
Signature verification=HMAC-SHA256 + raw payload + timestamp tolerance + hash_equals
Idempotency=database-backed event ID deduplication
Stale processing claim=retry, not drop
Handled events=6/6
Billing deletion calls=0
Entitlement status updates=present
Billing Portal return URL=configured and used
```

Targeted billing/security tests executed after the fixes:

```text
118 passed
356 assertions
0 failed
0 errors
```

## Config and route verification

```text
STRIPE_SECRET=configured - live mode
STRIPE_WEBHOOK_SECRET=configured
STRIPE_PRICE_*=18/18 configured
CONFIG_SECRET_SET=yes
CONFIG_WEBHOOK_SECRET_SET=yes
CONFIG_PRICE_COUNT=18/18
CONFIG_PORTAL_RETURN_SET=yes
POST /billing/stripe/webhook=present
POST /admin/settings/billing/checkout=present
POST /admin/settings/billing/portal=present
```

The webhook secret is now configured (presence only). Its Stripe mode/endpoint still needs verification before go-live. No secret value was printed.

Plan page and AppSumo preservation check:

```text
PLAN_STATUS=200
CHECKOUT_READY=True
SETUP_REQUIRED=False
PRICE_18_18=True
UPGRADE_BUTTON=True
APPSUMO_49=True
APPSUMO_98=True
APPSUMO_499=True
MAX_2=True
CARD_FREE=True
```

## UI preservation verification

```text
UI files changed=0
resources/views changed=0
public/build changed after production build=0
vite.config.js changed=0
```

No visual or behavioral frontend change was made.

## GitHub Actions and Marketplace

See `docs/GITHUB_ACTIONS_MARKETPLACE.md` for public evidence and repair record.

```text
Pint failure root cause=fixed locally
Submodule checkout failure root cause=fixed with .gitmodules
Pages artifact/concurrency issue=patched by splitting build and deploy jobs
Marketplace metadata=valid
Marketplace latest release=v1.0.2; v1.3.0 tag pushed; release publish blocked on maintainer auth/2FA
```

Remote verification observed on GitHub for latest `main` commit `d36fc7b`:

```text
CI #65=completed successfully
Deploy GitHub Pages #46=completed successfully
Security Audit #32=completed successfully
pages build and deployment #48=completed successfully
```

The older superseded commit `0a9d304` still had its prior in-progress CI run; the latest `main` commit is the effective state.

## Zero-error confirmation status

| Category | Status |
|---|---|
| Zero build errors | VERIFIED locally |
| Zero PHP syntax errors | VERIFIED locally |
| Zero failing tests | VERIFIED locally |
| Zero lint errors | VERIFIED locally |
| Zero type errors | NOT VERIFIED — no static type checker configured |
| Zero known critical vulnerabilities | NOT CLAIMED — requires dedicated audit |
| Zero runtime crashes | NOT CLAIMED — build/test success is not runtime proof |
| Zero GitHub workflow failures | VERIFIED remotely for latest `main` commit `d36fc7b` |

No local test failures, lint errors, syntax errors, build failures, UI changes, or secret exposure were introduced.

## Phase 2 — cross-tenant isolation regression coverage

Added `tests/Feature/CrossTenantIsolationTest.php` with six test-only cases covering representative web and API access to customers and invoices. No production code was changed to add this suite.

Commands and exact results:

```cmd
cd C:\MY_ERP
php artisan test tests/Feature/CrossTenantIsolationTest.php
```

```text
Tests:    6 passed (21 assertions)
Duration: 1.69s
0 failed / 0 errors
```

The first attempt failed two cases because the fixture requested permission names that do not exist for the sales module. The fixture was corrected from `invoices.view/edit/delete` to `sales.view/edit/delete`; this was a test-fixture correction, not an application leak. The subsequent run above passed.

Additional verification:

```text
php vendor/bin/pint --test tests/Feature/CrossTenantIsolationTest.php -> {"tool":"pint","result":"passed"}
php -l tests/Feature/CrossTenantIsolationTest.php -> No syntax errors detected
git diff --stat -> (no output; all Phase 2 files are new/untracked)
UI files changed -> 0
```

Full suite after adding the isolation tests:

```cmd
cd C:\MY_ERP
php artisan test
```

```text
Tests:    603 passed (2297 assertions)
Duration: 1249.68s
TEST_EXIT=0
0 failed / 0 errors
```

This supersedes the earlier `597 passed / 2276 assertions` baseline by six new tests and 21 new assertions. No database, deployment, live payment, credential, or UI change was made.

Confirmation retry of the same full suite:

```cmd
cd C:\MY_ERP
php artisan test
```

```text
Tests:    603 passed (2297 assertions)
Duration: 634.76s
TEST_EXIT=0
0 failed / 0 errors
```

The retry matched the first post-change run exactly on counts and assertions, with exit code `0`. Output was captured to `C:\Users\chatu\AppData\Local\Temp\opencode\full-suite-retry.log` without exposing secrets or customer data.

## Phase 2 — confirmed tenant-isolation fixes

A read-only unscoped-query review found three confirmed locations where tenant-owned records could be exposed through ordinary tenant UI requests. Only those locations were patched; all other reviewed paths were classified as safe or intentional.

Fixes applied:

| File | Change | Reason |
|---|---|---|
| `app/Http/Controllers/Crm/CustomerController.php` | `Branch::orderBy('name')->get()` → `Branch::ofCompany()->orderBy('name')->get()` in `create()` and `edit()` | The branch dropdown is tenant-owned data; the surrounding `authorize()` call protects only `Customer`, not the branch collection |
| `app/Http/Controllers/Ai/RagController.php` | `RagDocument::query()->where('pipeline_id', ...)->count()` → `RagDocument::ofCompany()->where('pipeline_id', ...)->count()` | The per-pipeline dashboard count included documents from other companies; sibling RAG services already apply the company filter |

Two regression tests were added to `tests/Feature/CrossTenantIsolationTest.php`:

- customer create/edit forms only offer branches from the current company;
- the RAG pipeline document count excludes another company's documents.

Targeted suite after the fixes:

```cmd
cd C:\MY_ERP
php artisan test tests/Feature/CrossTenantIsolationTest.php
```

```text
Tests:    8 passed (29 assertions)
Duration: 2.52s
0 failed / 0 errors
```

Lint and syntax verification:

```text
php vendor/bin/pint --test app/Http/Controllers/Crm/CustomerController.php app/Http/Controllers/Ai/RagController.php tests/Feature/CrossTenantIsolationTest.php
-> {"tool":"pint","result":"passed"}, PINT_EXIT=0

php -l app/Http/Controllers/Crm/CustomerController.php -> No syntax errors detected
php -l app/Http/Controllers/Ai/RagController.php       -> No syntax errors detected
php -l tests/Feature/CrossTenantIsolationTest.php      -> No syntax errors detected
```

Final full suite after the earlier tenant-isolation fixes:

```cmd
cd C:\MY_ERP
php artisan test
```

```text
Tests:    605 passed (2305 assertions)
Duration: 401.08s
0 failed / 0 errors
```

Final full suite after Phase 3 security hardening:

```cmd
cd C:\MY_ERP
php artisan test
```

```text
Tests:    610 passed (2325 assertions)
Duration: 537.42s
TEST_EXIT=0
0 failed / 0 errors
Log: C:\Users\chatu\AppData\Local\Temp\opencode\venturex-master-final.log
```

Final tracked-file verification confirms backend controllers, backend services/support, regression tests, and documentation only. No Blade, CSS, JavaScript source, image, layout, navigation, AppSumo rule, customer-data, database, or deployment file was modified. `npm run build` regenerated build artifacts only. No `.env` or secret value was staged or printed.

## Final 2026-11-26 Stripe CLI, HTTPS, entitlement and reconciliation pass

Commands executed:

```powershell
cd C:\MY_ERP
php artisan config:clear
php vendor/bin/pint --test
php artisan test tests/Feature/StripeBillingSecurityTest.php
php artisan test tests/Feature/ProductionUrlHandlingTest.php
php artisan test tests/Feature/LayerEntitlementTest.php
php artisan test tests/Feature/MasterSecurityHardeningTest.php
php artisan test tests/Feature/CrossTenantIsolationTest.php
php artisan test
```

Results:

```text
CONFIG_CLEAR_EXIT=0
PINT_EXIT=0
PHP_SYNTAX=PASS files=21
POWERSHELL_PARSER=PASS

Targeted aggregate: 50 passed / 166 assertions / 0 failed / 0 errors
  StripeBillingSecurityTest     29 passed / 97 assertions  / 113.55s
  ProductionUrlHandlingTest      5 passed /  8 assertions  /   2.54s
  LayerEntitlementTest           3 passed / 12 assertions  /   1.80s
  MasterSecurityHardeningTest    5 passed / 20 assertions  /   6.12s
  CrossTenantIsolationTest       8 passed / 29 assertions  /   6.93s

Full suite: 620 passed / 2347 assertions
Duration: 397.89s
FULL_TEST_EXIT=0
0 failed / 0 errors
```

Evidence log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-final-20261126.log`.

Safe presence-only status probe:

```text
STRIPE_SECRET=configured (mode=LIVE)
STRIPE_WEBHOOK_SECRET=configured
STRIPE_PRICE_*=18/18 configured
ENV_TRACKED=NO (gitignored)
```

No secret, webhook signing secret, or Price ID value was printed. A strict tracked/untracked text scan found `REAL_SECRET_PATTERN_HITS=0` across 827 files after excluding identifier-like false positives. The app remains in live Stripe mode, while local CLI practice must use sandbox/test mode; the modes must be aligned by the owner before a real local checkout test.

## 2026-11-26 retry verification after webhook secret update

The local CLI authorization problem was cleared before this retry:

- Stale `stripe` processes were stopped, removing the "waiting for confirmation" state.
- The active CLI account was switched from LIVE to SANDBOX/TEST. Latest mode-only probe: `CLI_MODE=TEST`.
- A fresh local listener signing secret was generated and placed by the owner directly into `C:\MY_ERP\.env` as `STRIPE_WEBHOOK_SECRET`. Its value was never printed in chat, docs, logs, Git, screenshots, or support tickets.
- Presence-only probe: `WEBHOOK_SECRET_LINES=1`, `STRIPE_SECRET_LINES=1`, `PRICE_KEY_LINES=18`, `.env` still gitignored.
- `php artisan config:clear` completed with exit 0.
- Signed webhook delivery probe: `stripe trigger customer.created` produced `WEBHOOK_DELIVERY=SUCCESS_2XX`.
- `stripe trigger checkout.session.completed` could not be used as a fixture because Stripe returned an Indian-regulations restriction for international payments on an individual account. This is a fixture/account limitation, not an application signature failure.
- Temporary listener/server logs containing the generated secret were removed, and helper processes were stopped.

Full suite after the secret update:

```text
Tests:    620 passed (2347 assertions)
Duration: 582.85s
FULL_TEST_EXIT=0
FAILURE_OR_ERROR_LINES=0
```

Evidence log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-webhook-fixed-20261126.log`.

This confirms signed local webhook plumbing and a zero-failure/zero-error test suite. It does not prove a real purchase: the app still holds a LIVE-mode Stripe key while the CLI listener is TEST mode, and all 18 Price IDs remain unvalidated for product, amount, currency, interval, and mode.

## 2026-11-26 control-plane security and feature-integrity pass

Scoped backend, service, migration, test, and two additive Blade changes only. No business data was reset, deleted, or migrated destructively. AppSumo prices, stacking rules, navigation, and existing layouts were preserved.

### Fixes verified by new regression tests

| Area | Fix |
|---|---|
| User management | Tenant-derived `company_id`; request-controlled tenant ignored; cross-tenant users not listed or moved |
| Roles | Global `super_admin` role protected; tenant admins manage only tenant-local roles |
| Companies | Tenant admins see/edit only their own company; create/delete require explicit platform allowlist |
| Support/error/approvals | Foreign-tenant tickets, error reports, and approvals return 403/404; assignment rejects foreign users |
| Emergency lockdown | Tenant-scoped state and middleware; foreign tenants unaffected |
| AI quotas | Tenant-scoped overrides stored as JSON through `SettingService`; no array-to-string crash |
| Sessions | Users can revoke only their own sessions |
| Quote conversion | Locked, idempotent conversion; no duplicate sales order |
| Payment accounting | Compensating journal reversal on update/delete; `JournalEntry` reference fields now fillable |
| Stock transfer | Atomic paired `out`/`in` movements with destination warehouse column and selector |
| Help center | Company-targeted announcements rendered; foreign announcements hidden |

### Targeted verification (all exit 0)

```text
AdminTenantIsolationFixTest      16 passed / 48 assertions
CrossTenantIsolationTest          8 passed / 29 assertions
BugRegressionTest                15 passed / 38 assertions
StripeBillingSecurityTest        29 passed / 97 assertions
LayerEntitlementTest              3 passed / 12 assertions
ProductionUrlHandlingTest         5 passed /  8 assertions
AiSecurityTest                   56 passed / 119 assertions
SecurityHardeningTest            10 passed / 47 assertions
MasterSecurityHardeningTest       5 passed / 20 assertions
SecurityAuditTest                61 passed / 141 assertions
UploadSecurityTest                6 passed / 17 assertions
Targeted aggregate              214 passed / 576 assertions / 0 failed / 0 errors
```

`SecurityHardeningTest` and `UploadSecurityTest` previously depended on another suite to seed permissions. Both now seed `PermissionSeeder` and `RoleSeeder` in `setUp()` and pass independently.

Other checks: `php artisan config:clear` exit 0; `php vendor/bin/pint --test` exit 0 with `{"tool":"pint","result":"passed"}`; all changed/new PHP files passed `php -l`. `.env` remains gitignored and untracked; no secret value was written to tracked files, docs, tests, or logs.

### Full suite after this pass

The first full run after the control-plane changes exposed a real regression: removing the blanket super-admin `Gate::before` shortcut broke 107 tests that relied on class-level abilities for ordinary tenant modules.

```text
Tests:    107 failed, 529 passed (2106 assertions)
Duration: 3346.56s
FULL_TEST_EXIT=2
```

Evidence log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-full-verify-postpatch.log`.

The shortcut was restored in narrowed form: ordinary class-level tenant abilities work as before; `Company` and `Role` subjects always fall through to platform-admin-enforcing policies; record-level subjects require an exact `company_id` match. All 12 affected suites were re-verified individually with exit 0, including `AdminTenantIsolationFixTest`, `CrossTenantIsolationTest`, `BugRegressionTest`, `WorkflowIntegrationTest`, `CodesterResubmissionTest`, `HrModuleTest`, `BrandingSettingsTest`, `AiProviderOnboardingTest`, `RagPipelineTest`, `RagAclTest`, `TokenAbilityTest`, and `RagTourTest`.

Final full run after the corrected Gate logic:

```text
Tests:    636 passed (2395 assertions)
Duration: 1616.75s
FULL_TEST_EXIT=0
REAL_FAILED_LINES=0
REAL_ERROR_LINES=0
```

Evidence log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-full-verify-gatefix.log`. A broad text search reported three lines containing the word "failed"; all three were passing test names (`failed transaction is rolled back`, `failed ai run records dont expose keys`, `invoice payment failed sets bounded grace`), not failures. Exact matching confirmed zero `FAIL Tests` lines and zero `failed/errors` in the summary.

Evidence log for this pass: the targeted logs under `C:\Users\chatu\AppData\Local\Temp\opencode\` and the full-suite log recorded above.

### Honest limits

- Literal 1,000 full-suite repetitions were not run. One full run previously took 750.95s, so 1,000 runs would take roughly 208 hours. No result was fabricated.
- Automated tests do not prove a real purchase, correct live Stripe configuration, production HTTPS/TLS, backup restore, or load behavior.
- The launch decision remains **BLOCKED — EXTERNAL CONFIGURATION REQUIRED**.
