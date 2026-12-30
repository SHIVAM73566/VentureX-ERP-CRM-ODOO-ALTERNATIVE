# VentureX ERP & CRM — Start Here (Very Easy Guide)

This guide is for first-time setup. Simple steps only.

## What VentureX is
VentureX is one app for:
- **CRM** (customers, leads, deals, quotations, invoices)
- **ERP** (products, warehouses, stock, purchases, finance)
- **Workspace** (tasks, projects, chat/calendar/drive, HR time & expense)
- **Billing/Trials** (safe plans, trial limits, no data loss on downgrade)

---

## 1) Quick Setup (Local / Windows)

### Before you start
You need:
- PHP 8.3+ (you already have PHP in this project setup)
- Composer
- MySQL 8 (or use Docker/MySQL already running)
- Node.js (for frontend build, if needed)

### Easy install steps
1. Open PowerShell in the project folder:
   ```powershell
   cd C:\MY_ERP
   ```
2. Install PHP packages:
   ```powershell
   composer install
   ```
3. Create your local env file (only once):
   ```powershell
   Copy-Item .env.example .env
   ```
4. Set your database in `.env` (DB name/user/password).
5. Create app key:
   ```powershell
   php artisan key:generate
   ```
6. Create tables:
   ```powershell
   php artisan migrate
   ```
7. (Optional) Add demo data:
   ```powershell
   php artisan db:seed
   ```
8. Start the app:
   ```powershell
   php artisan serve
   ```
9. Open in browser:
   - `http://127.0.0.1:8000`

---

## 2) First Login / First Use (Example)

### Example: Set up your company in 5 minutes
1. Log in as admin.
2. Go to **Settings** and set company name/logo.
3. Create a user/employee.
4. Add one customer.
5. Add one product.
6. Create a quotation and convert it to invoice.

**Example flow (simple):**
- Customer: *Acme Trading*
- Product: *Steel Bolt (100 pcs)*
- Quotation: *Q-0001 for Acme Trading*
- Result: Quotation → Invoice → Payment record

---

## 3) Easy Examples by Module

### CRM example
- Add Lead: “Ravi from Acme wants 100 bolts”
- Move lead to deal/opportunity
- Send quotation
- When approved, make invoice

### Warehouse example (FIFO)
1. Create warehouse/bin (Zone A > Rack 1 > Bin 01).
2. Receive goods (GRN).
3. QC pass/fail items.
4. Put away stock (FIFO layers).
5. Pick stock for order (oldest stock first).

### Trial/Billing example
- Open **Billing & Growth**, choose a payment method (**PayPal**, **Stripe**, Razorpay/manual), then click **Pay $...**.
- Start **$1 Activation Pass** (5 days).
- Extend with **$1.99** pass (up to 30 total trial days).
- After trial cap, choose plan ($39 / $89 / $179).
- **No data is deleted** when trial ends or plan changes.

### Connect PayPal and Stripe
- **PayPal (ready by default):** PayPal Standard uses the merchant email in `PAYPAL_BUSINESS_EMAIL` (default `chaturvedishivam179@gmail.com`) with no API password. In PayPal, set **IPN URL** to `https://<your-domain>/billing/paypal/ipn`. For sandbox testing set `PAYPAL_SANDBOX=true`.
- **Stripe:** set `STRIPE_SECRET` and `STRIPE_WEBHOOK_SECRET` in the server `.env` (never in Git or the release ZIP), then in Stripe add webhook endpoint `POST https://<your-domain>/billing/stripe/webhook` subscribing to `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `invoice.paid`, `invoice.payment_failed` and `customer.subscription.updated`.
- Stripe endpoints included in the app:
  - `GET /billing/stripe/checkout/{planKey}` — hosted Checkout redirect (all 5 tiers)
  - `GET /billing/stripe/success?session_id={CHECKOUT_SESSION_ID}` — server-verified activation (works even before the webhook is registered)
  - `GET /billing/stripe/cancel` — safe cancel return
  - `POST /billing/stripe/portal` — self-service Stripe Billing Portal
  - `POST /billing/stripe/webhook` — signature-verified, idempotent webhook
  - `GET /api/billing/status` and `POST /api/billing/checkout` — unified Stripe + PayPal API (`provider`, `plan_key`, `annual`)
  - `GET /api/billing/stripe/status`, `POST /api/billing/stripe/checkout`, `POST /api/billing/stripe/portal` — Stripe Sanctum API (`billing.read` / `billing.write` token abilities)
  - `GET /api/billing/paypal/status`, `POST /api/billing/paypal/checkout` (or `GET /api/billing/paypal/checkout/{planKey}`) — PayPal Sanctum API returning the signed hosted-checkout fields
  - `POST /api/billing/stripe/webhook`, `POST /api/billing/paypal/ipn` — public, signature/postback-verified provider callbacks (same as `/billing/stripe/webhook` and `/billing/paypal/ipn`)
  - See `API-SETUP.md` → “Billing & Payments API” for `curl` examples
- Run `php artisan config:clear` after changing `.env`. **Billing & Growth** shows live connection status (booleans only, never secret values).
- PLG checkout uses inline Stripe `price_data` for all 5 tiers, so no `STRIPE_PRICE_*` mapping is required for Billing & Growth plans.
- **Self-service billing without a legacy upgrade:** the first verified Stripe checkout/webhook binds `companies.stripe_customer_id` automatically, and **Manage billing & invoices in Stripe** (Admin → Settings → Plan) or `/billing/stripe/portal` creates a Stripe customer on the server on demand if none exists yet — no prior Stripe add-on upgrade is required.
- **Stripe configuration checks:**
  - Leave `STRIPE_API_BASE` unset (or set `https://api.stripe.com`). Blank values now fall back safely to `https://api.stripe.com`.
  - If your Stripe account is restricted from cross-border charges, Stripe rejects USD Checkout sessions with an invalid-request error ("cross border transactions"); enable cross-border transactions in your Stripe Dashboard account settings (or collect USD via PayPal, INR via Razorpay).
  - On Windows PHP with cURL SSL error 60 (`unable to get local issuer certificate`), point `curl.cainfo` and `openssl.cafile` in `php.ini` (or `php -d` flags for `php -S`) at a current `cacert.pem` bundle.
- AppSumo rules remain unchanged: $49 / $98 / $499, max 2 codes, card-free redemption.

### Workspace example
- Create a project and tasks.
- Use List/Kanban view.
- Log time/expense.
- Post team message.

---

## 4) If Something Doesn’t Work (Easy Checks)

Run these checks:
```powershell
php artisan config:clear
php artisan route:list
php artisan test --filter=VenturexPhases234Test
```

For a full health check (project script):
```powershell
python AUDIT\verify_all_checks.py
```

---

## 5) Important Safety Rules
- Do **not** share or commit `.env`.
- Do **not** share Stripe/Razorpay secret keys.
- Do **not** upload real AppSumo code CSV files.
- Trial/plan changes do **not** delete your business data.

## Need More Detail?
- Full product/spec: `C:\MY_ERP\VENTUREX_MASTER_OPENCODE_PROMPT.txt` (if present) or the project spec TXT.
- Warehouse skill guide: `SKILL.md`
- Release ZIPs: `release/` folder (with checksums).