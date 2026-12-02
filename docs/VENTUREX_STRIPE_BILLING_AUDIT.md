# VentureX Stripe Billing Audit

Date: 2026-11-26  
Evidence boundary: code/config/test evidence only. No live Stripe purchase or Dashboard change was made. No secret or Price ID value is printed.

## 1. Configuration status

| Item | Status |
|---|---|
| `STRIPE_SECRET` | Configured; live mode reported by status-only probe. Value not printed. |
| `STRIPE_WEBHOOK_SECRET` | Configured (presence only; mode not verified). Value not printed. |
| `STRIPE_API_BASE` | Empty in active environment; default `https://api.stripe.com` is allowlisted. |
| `STRIPE_WEBHOOK_TOLERANCE_SECONDS` | Empty; default 300 seconds. |
| `STRIPE_ENTITLEMENT_GRACE_DAYS` | Empty; default 7 days. |
| Checkout success/cancel/portal URLs | Configured; values not printed and not externally verified. |
| 18 `STRIPE_PRICE_*` keys | All non-empty; values not printed and not Stripe-validated. |
| `STRIPE_PRODUCT_*` keys | None exist. |
| `STRIPE_LOOKUP_*` keys | Six documented in `.env.example`; none active in `.env`. Used only as optional labels. |

## 2. Checkout

Flow:

```text
POST /admin/settings/billing/checkout
→ BillingController::checkout()
→ StripeCheckoutService::createSession()
→ Stripe checkout session
```

Verified controls:

- Route requires auth, two-factor, `super_admin`, step-up, and throttle.
- `layer_key` is validated against configured layers.
- `status => available` is required.
- Price key must be non-blank.
- No client-supplied Price ID is accepted.
- Tenant comes from `CompanyContext::id()`, not request input.
- `client_reference_id` and `metadata.company_id` bind the session to the tenant.
- Checkout mode is `subscription` for monthly/annual and `payment` for one-time/config-service packs.
- Idempotency key is deterministic per company/layer/day.
- Return URLs are validated by `StripeUrlGuard`.
- Errors are generic; secrets are not logged.

Status: code/test verified; live purchase not verified.

## 3. Billing Portal

- Customer ID is read only from a verified entitlement row.
- No request-supplied customer ID is accepted.
- Fails closed when no entitlement/customer exists.
- Return URL is allowlisted.

Status: code/test verified; live portal not verified.

## 4. Webhook

Route: `POST /billing/stripe/webhook`, throttled and CSRF-exempt because it is signature-authenticated.

Verified controls:

- Raw request body is used.
- HMAC-SHA256 over `timestamp.raw_body`.
- Multiple `v1` signatures accepted; timing-safe `hash_equals`.
- Timestamp tolerance default 300 seconds, minimum 30.
- JSON parsed only after signature verification.
- `billing_events.event_id` unique for deduplication.
- Stuck claims are reclaimed by lease.
- Only event and object IDs are stored, not full signed payloads.
- Conflicting tenant metadata is rejected.
- Subscription binding takes precedence over metadata.
- Stale events do not override newer entitlement state.

Handled events:

```text
checkout.session.completed
checkout.session.async_payment_succeeded
invoice.paid
invoice.payment_failed
customer.subscription.updated
customer.subscription.deleted
charge.refunded
charge.dispute.created
```

The local CLI helper forwards the original six core events. Refund/dispute handling is covered by deterministic tests; add those two event names to the listener when exercising those paths locally.

Not handled:

```text
checkout.session.async_payment_failed
customer.subscription.created
invoice.payment_action_required
invoice.payment_succeeded
```

Status: signature/idempotency/refund/dispute code verified by tests. The webhook secret is configured (presence only), but its Stripe mode and endpoint still require live verification.

## 5. Subscription lifecycle

| Scenario | Handling | Status |
|---|---|---|
| New monthly/annual subscription | Checkout mode subscription; activation on verified paid event | Code verified, live unverified |
| Renewal | `invoice.paid` and active subscription update set expiry | Code verified, live unverified |
| Failed payment | Grace status with bounded grace days | Code verified, live unverified |
| Cancellation | Canceled/incomplete-expired/deleted states revoke entitlement | Code verified, live unverified |
| Business data on cancellation | No CRM/sales/finance/HR deletion | Verified |
| Full refund | Revokes only the paid entitlement; business records are preserved | Code verified, live unverified |
| Partial refund | Keeps entitlement active; no data deletion | Code verified, live unverified |
| Dispute created | Revokes paid entitlement immediately; no data deletion | Code verified, live unverified |
| Missed webhook reconciliation | `billing:reconcile` runs daily at 03:00, fails closed without a Stripe secret, and only adjusts entitlement state | Code verified, live unverified |
| Duplicate webhook | Event ID deduplication | Verified |
| Out-of-order webhook | Event-time staleness guard | Verified |

## 5A. Automatic live HTTPS and return URL handling

- `ForceHttps` redirects HTTP to HTTPS only when `APP_ENV=production` and `APP_URL` is HTTPS. Local `http://127.0.0.1:8000` is unchanged.
- `/up` and `/billing/stripe/webhook` are exempt from redirects, so health checks and signed webhook deliveries are never turned into 301/302 responses.
- `bootstrap/app.php` trusts only IPs/CIDRs listed in `TRUSTED_PROXIES` and accepts forwarded `FOR/PROTO/PORT/AWS_ELB` headers. Default is localhost only; production must set the real proxy address. Wildcard `*` is not the default.
- `StripeUrlGuard` derives production Checkout success/cancel and Billing Portal return URLs from HTTPS `APP_URL`. A stale localhost value is ignored in production; non-HTTPS or foreign hosts fail closed. Local HTTP return URLs remain valid.
- The live webhook endpoint must be registered as `https://<domain>/billing/stripe/webhook`; the Portal returns to `/admin/settings?tab=plan`.

## 5B. Safe local CLI helper

`release/START-STRIPE-LOCAL-WEBHOOK.ps1` and `release/STRIPE_LOCAL_WEBHOOK_SETUP.md` provide:

```powershell
stripe logout --all          # only with -ResetCli / when stale token errors occur
stripe login
stripe switch                # choose SANDBOX / TEST; no --live
stripe listen --events checkout.session.completed,checkout.session.async_payment_succeeded,invoice.paid,invoice.payment_failed,customer.subscription.updated,customer.subscription.deleted --forward-to http://127.0.0.1:8000/billing/stripe/webhook
```

The helper reports only `APP_MODE=LIVE|TEST|UNKNOWN`, never secret values. The owner pastes the generated `whsec_...` directly into `.env` and runs `php artisan config:clear`. `.env` remains gitignored.

## 6. Transaction boundary

Webhook claim, entitlement write, and claim completion are separate writes. This is mitigated by unique event IDs, unique tenant/layer entitlements, lease reclaim, and staleness checks, but it is not a single `DB::transaction`.

Status: PARTIALLY WORKING.

## 6A. Newest test evidence

```text
php artisan config:clear                 -> exit 0
php vendor/bin/pint --test               -> passed, exit 0
Targeted billing/webhook/URL/entitlement/isolation suites -> 50 passed / 166 assertions / 0 failed / 0 errors
php artisan test                         -> 620 passed / 2347 assertions / 397.89s / exit 0 / 0 failed / 0 errors
```

Evidence: `C:\Users\chatu\AppData\Local\Temp\opencode\venturex-final-20261126.log`.

## 7. Live verification blockers

1. Confirm the configured `STRIPE_WEBHOOK_SECRET` belongs to the production endpoint/mode; keep it outside chat.
2. Align Dashboard mode, API key mode, Price ID mode, and webhook endpoint mode.
3. Finalize the production HTTPS domain and register the webhook endpoint.
4. Confirm each Price ID's product, amount, currency, and interval in Stripe.
5. Run a test-mode checkout, signed webhook delivery, replay, cancellation, and portal flow.

No pack is marked `VERIFIED` from this audit alone.

## 7. 2026-11-26 local signed-delivery retry proof

- Stale Stripe CLI authorization processes were stopped; the waiting-for-confirmation state was cleared.
- Active CLI mode was switched from LIVE to SANDBOX/TEST and confirmed as `CLI_MODE=TEST` without printing account IDs.
- A fresh listener `whsec_...` was written directly into `.env` by the owner, never shown in chat, docs, logs, or Git. The file still contains exactly one webhook secret line, one Stripe secret line, and 18 Price ID lines.
- `php artisan config:clear` exited 0.
- `stripe trigger customer.created` returned `WEBHOOK_DELIVERY=SUCCESS_2XX`, proving that the local endpoint accepts a correctly signed Stripe event.
- `stripe trigger checkout.session.completed` was blocked by Stripe with an Indian-regulations restriction for international payments on an individual account. It is a fixture/account limitation and is not evidence of a webhook signature failure.
- Temporary logs containing the generated secret were deleted and helper processes stopped.

Full suite after the secret update: `620 passed / 2347 assertions / 582.85s / FULL_TEST_EXIT=0 / FAILURE_OR_ERROR_LINES=0`.

Important boundary: this proves signed local delivery only. It does not prove a real purchase. The app key is still LIVE mode while the CLI listener is TEST mode, the 18 Price IDs remain unvalidated, and no production webhook endpoint secret has been verified. The signed-delivery proof does not change the `0 of 18 VERIFIED` conclusion.
