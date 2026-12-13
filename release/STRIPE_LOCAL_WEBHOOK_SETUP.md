# VentureX — Stripe CLI local webhook setup (safe, no secrets in chat)

This is the clean local setup for Windows / PowerShell. It does **not** change the UI, AppSumo rules, or customer data.

## Why the errors happened

1. **`stripe listen` complained about `--events` / `--all-snapshot` / `--all-thin`**
   - Newer Stripe CLI versions no longer forward every event by default.
   - You must choose an event filter. VentureX uses the six explicit events below.

2. **The session was in live mode**
   - A previous `--live` flag or a live `stripe switch` selection stayed active.
   - Local practice should use a sandbox/test account and **no** `--live` flag.
   - Important: the Laravel app must also use a matching **test-mode** `STRIPE_SECRET` and test-mode Price IDs for a true local checkout test. If the app is in live mode, use the listener only for signature/plumbing practice, not real purchases.

3. **`stripe login` returned `401 invalid_token` / `wsarecv` timeout**
   - `invalid_token` means a stale/revoked CLI login token.
   - `wsarecv` means the CLI could not reach Stripe's OAuth token endpoint (network, VPN, proxy, firewall, or old CLI).

## One-command helper (recommended)

From PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File {PROJECT_ROOT}\release\START-STRIPE-LOCAL-WEBHOOK.ps1
```

If login fails with `401 invalid_token`, clear stale CLI credentials first:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File {PROJECT_ROOT}\release\START-STRIPE-LOCAL-WEBHOOK.ps1 -ResetCli
```

The helper never prints secret values. It only reports `APP_MODE=LIVE`, `APP_MODE=TEST`, or `APP_MODE=UNKNOWN`.

## Exact manual commands

Run these in PowerShell:

```powershell
cd {PROJECT_ROOT}

# 1. Clear stale CLI auth only if login is failing with 401 invalid_token.
stripe logout --all

# 2. Log in again (browser opens).
stripe login

# 3. Choose a SANDBOX / TEST account. Do not add --live.
stripe switch

# 4. If the OAuth endpoint times out, upgrade the CLI, then retry login.
winget upgrade Stripe.StripeCLI

# 5. Start the local listener with the six VentureX events.
stripe listen `
  --events checkout.session.completed,checkout.session.async_payment_succeeded,invoice.paid,invoice.payment_failed,customer.subscription.updated,customer.subscription.deleted `
  --forward-to http://127.0.0.1:8000/billing/stripe/webhook
```

Keep a second terminal ready with the Laravel server:

```powershell
cd {PROJECT_ROOT}
php artisan serve --host=127.0.0.1 --port=8000
```

## Webhook secret handling (owner only)

When `stripe listen` starts, it prints a signing secret beginning with `whsec_...`.

1. Copy that value **from your terminal**.
2. Paste it directly into `{PROJECT_ROOT}\.env` as the value of `STRIPE_WEBHOOK_SECRET=`.
3. Do **not** paste it into chat, Git, docs, screenshots, or support tickets.
4. Clear the Laravel config cache:

```powershell
cd {PROJECT_ROOT}
php artisan config:clear
```

`.env` must remain untracked. Never commit it.

## Trigger a test event

With the listener running, use a second terminal:

```powershell
stripe trigger checkout.session.completed
```

If Stripe returns an Indian-regulations restriction for international payments on an individual account, use this only as a signature/delivery check instead:

```powershell
stripe trigger customer.created
```

A successful 2XX delivery proves the signing secret and endpoint plumbing. It does not prove a purchase.

Every new `stripe listen` session generates a new `whsec_...` value. Paste each new value into `STRIPE_WEBHOOK_SECRET=` in `.env`, then run `php artisan config:clear` again.

For a real local purchase test, use Stripe test-mode keys and test-mode Price IDs, then complete Checkout with Stripe's test card in the browser. No real card and no live mode should be used for practice.

## Safe status checks (no values printed)

```powershell
# Which Stripe CLI account/mode is active? Run locally; do not paste the output in chat.
stripe whoami

# App mode is checked by the helper script as LIVE / TEST / UNKNOWN only.
```

## Deployment note

On the live HTTPS domain, register:

```text
https://<your-domain>/billing/stripe/webhook
```

Enable the same six events. VentureX derives Checkout success/cancel and Billing Portal return URLs from `APP_URL`, so set:

```powershell
APP_ENV=production
APP_URL=https://<your-domain>
TRUSTED_PROXIES=<load-balancer-ip-or-cidr>
```

Do not use `TRUSTED_PROXIES=*` unless you understand the header-spoofing risk.
