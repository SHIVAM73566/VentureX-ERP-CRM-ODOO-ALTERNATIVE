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
- Start **$1 Activation Pass** (5 days).
- Extend with **$1.99** pass (up to 30 total trial days).
- After trial cap, choose plan ($39 / $89 / $179).
- **No data is deleted** when trial ends or plan changes.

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