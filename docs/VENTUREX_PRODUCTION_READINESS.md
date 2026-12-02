# VentureX ERP & CRM — Production Readiness

Date: 2026-11-26  
Verdict: **BLOCKED — EXTERNAL CONFIGURATION REQUIRED** for production. Local engineering checks are healthy, but production go-live is not approved.

## 1. Healthy local evidence

| Check | Result |
|---|---|
| PHP / Laravel | PHP 8.4.24 / Laravel 13.40.0 |
| PHP syntax | 482 files checked, 0 syntax failures in read-only audit; changed files rechecked with 0 failures |
| Pint | Passed, exit 0 |
| Frontend build | Vite production build passed, exit 0 |
| npm audit | 0 vulnerabilities |
| Composer lock vs vendor | 116/116 packages match; 0 missing, 0 extra, 0 mismatches |
| Routes | 507 routes boot successfully |
| Migrations | 52/52 applied on local SQLite |
| Tracked secret scan | No obvious secret-shaped matches |
| Baseline tests | 605 passed / 2305 assertions / 0 failed / 0 errors |
| Prior full suite | 610 passed / 2325 assertions / 0 failed / 0 errors; exit 0; 537.42s |
| Final full suite (Stripe/HTTPS/reconciliation pass) | 620 passed / 2347 assertions / 0 failed / 0 errors; exit 0; 397.89s |
| Targeted billing/webhook/entitlement/security/isolation | 50 passed / 166 assertions / 0 failed / 0 errors |
| Targeted suites after control-plane fixes | 214 passed / 576 assertions / 0 failed / 0 errors |
| Full suite after control-plane fixes | 636 passed / 2395 assertions / 0 failed / 0 errors; exit 0; 1616.75s |

## 1A. Newest Stripe/HTTPS hardening in this pass

- Added `release/START-STRIPE-LOCAL-WEBHOOK.ps1` and `release/STRIPE_LOCAL_WEBHOOK_SETUP.md`. The helper documents the stale-token fix (`stripe logout --all`), browser login, sandbox selection, local server check, mode-only app probe, and the exact six-event listener. It never prints secret values.
- Hardened `ForceHttps`: production-only, requires an HTTPS `APP_URL`, leaves local HTTP untouched, and exempts `/up` plus `/billing/stripe/webhook` from redirects.
- Added explicit trusted-proxy configuration from `TRUSTED_PROXIES` with forwarded `FOR/PROTO/PORT/AWS_ELB` headers. Default is localhost only; production must set the real proxy IP/CIDR.
- Hardened `StripeUrlGuard::returnUrl()`: production Checkout/Portal return URLs follow HTTPS `APP_URL`, stale localhost values are ignored, and non-HTTPS or foreign hosts fail closed.
- Added full-refund and dispute-created handling that revokes only the paid add-on; partial refunds keep the layer active; no CRM/sales/finance/HR record is deleted.
- Added `billing:reconcile` plus a daily 03:00 scheduler entry. It fails closed without a Stripe secret and only adjusts entitlement state.

## 2. Production blockers

| ID | Severity | Blocker |
|---|---|---|
| B1 | P0 | `STRIPE_WEBHOOK_SECRET` is configured (presence only), but its Stripe mode/endpoint must be confirmed; a mismatch fails closed |
| B2 | P0 | App holds a live-mode Stripe secret while setup guidance recommends test/sandbox; modes must be aligned intentionally |
| B3 | P0 | Local runtime is not production-like: `local`, HTTP, SQLite, log mail, no worker/scheduler |
| B4 | P1 | Composer CLI unavailable locally; `composer validate` and `composer audit` not run locally |
| B5 | P1 | No static analyzer configured; no type-check claim |
| B6 | P0 | No verified backup restore drill |
| B7 | P1 | No live HTTP load test with agreed thresholds |
| B8 | P1 | Production HTTPS domain and TLS not finalized |
| B9 | P1 | CI/test drivers differ from production database/cache/session/queue |
| B10 | P1 | Documentation drift exists in deployment docs |
| B11 | P1 | Working tree is not clean; release should be cut from a clean tagged commit |
| B12 | P1 | Health checks can produce false positives; static nginx `/health` returns 200 regardless of app/DB state |
| B13 | P2 | Admin system-health page has unreliable checks on SQLite and database queue |
| B14 | P2 | No verified centralized error tracking, queue heartbeat, automated backup, or incident runbook |
| B15 | P0 | No upgrade pack is end-to-end VERIFIED; production feature gates are not wired to entitlements |
| B16 | P0 | `PLATFORM_ADMIN_EMAILS` is empty by default, so global role/company management intentionally fails closed; owner must configure approved emails if that control plane is needed |

## 3. Safe production commands to run on owner-approved staging

```powershell
php artisan test
php vendor/bin/pint --test
php artisan route:list
php artisan schedule:list
php artisan migrate:status
npm ci
npm run build
npm audit --omit=dev
```

On a host with Composer:

```powershell
composer validate --no-check-all --no-check-publish
composer audit --locked --format=summary
```

Do not run `config:cache`, `route:cache`, migrations, or deployment actions against production without an approved change window and verified backup.

## 4. Owner-controlled external checklist

1. Confirm the configured webhook signing secret belongs to the production endpoint and mode; keep it in the production secret store and never paste it into chat.
2. Align Stripe Dashboard mode, API key mode, Price ID mode, and webhook endpoint mode.
   - Local CLI practice must use sandbox keys, test-mode Price IDs, and the sandbox signing secret. A live app secret plus a sandbox listener only proves plumbing, not purchases.
3. Register `https://<domain>/billing/stripe/webhook` and enable the six supported events.
4. Verify each of the 18 Price IDs in Stripe for product, amount, currency, interval, and mode.
5. Finalize HTTPS domain, TLS, HSTS, secure cookies, and trusted-proxy configuration.
6. Set `APP_ENV=production`, `APP_DEBUG=false`, real mail, MySQL, secure session/cookie settings.
7. Run queue worker and scheduler services; add heartbeat/alerting.
8. Perform a verified backup restore drill into a throwaway database.
9. Perform a live HTTP load test with agreed thresholds.
10. Wire entitlement gates to real premium features before claiming customer purchase functionality.
11. Revoke any Stripe key previously exposed in chat.
12. Produce the release from a clean tagged commit with recorded checksums.

## 5. Final launch decision

**BLOCKED — EXTERNAL CONFIGURATION REQUIRED.**

Local automated tests and build checks pass, but passing tests are not a production security assessment and do not prove live Stripe purchases, correct pricing, signed webhook delivery, cross-tenant-safe feature access, verified backups, or production readiness.

## 6. 2026-11-26 retry evidence: CLI fixed, webhook delivered, suite clean

- Stale Stripe CLI processes were stopped; the local "waiting for confirmation" state was cleared.
- Active CLI mode was changed from LIVE to SANDBOX/TEST and rechecked as `CLI_MODE=TEST` using a mode-only probe.
- The owner pasted a fresh listener `whsec_...` value directly into `.env`; no value was printed or stored in tracked files. Presence check: one webhook secret line, one Stripe secret line, 18 Price ID lines.
- `php artisan config:clear` exited 0.
- `stripe trigger customer.created` achieved `WEBHOOK_DELIVERY=SUCCESS_2XX`, proving signature/delivery plumbing for the configured local endpoint.
- The `checkout.session.completed` fixture was blocked by Stripe with an Indian-regulations error for international payments on an individual account; it was not treated as an application failure.
- Final full suite after the secret update: `620 passed / 2347 assertions / 582.85s / FULL_TEST_EXIT=0 / FAILURE_OR_ERROR_LINES=0`.

Evidence log: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-webhook-fixed-20261126.log`.

This evidence closes only the local plumbing question. Blockers B1, B2, B6, B7, B8, B11, and B15 remain open. In particular, the app's Stripe key is LIVE mode while the CLI is TEST mode, no production endpoint secret has been verified, no backup restore drill has passed, and no pack is end-to-end `VERIFIED`. The launch decision remains **BLOCKED — EXTERNAL CONFIGURATION REQUIRED**.
