# START HERE — VentureX ERP & CRM in 3 steps

This is the buyer-facing quick start for the release ZIP. The ZIP already contains PHP dependencies (`vendor/`) and compiled frontend assets (`public/build`). You do **not** need Composer, npm, or a developer for the standard Docker install.

## Remember 3–2–1

- **3 things:** Docker Desktop, the release ZIP, 10 free minutes.
- **2 values you choose:** a long database password and your admin login.
- **1 rule:** use **Clean Production Mode**, never Demo Preview Mode, on a real server.

---

## Step 1 — Unzip and open the folder

Put the ZIP in a simple path such as `C:\VentureX` (Windows) or `~/venturex` (macOS/Linux). Extract it, then open a terminal **inside the extracted `VentureX-ERP-CRM` folder** — the folder that contains `artisan`.

**Windows PowerShell**

```powershell
cd C:\VentureX\VentureX-ERP-CRM
Copy-Item .env.example .env
notepad .env
```

**macOS / Linux**

```bash
cd ~/venturex/VentureX-ERP-CRM
cp .env.example .env
nano .env
```

In `.env`, set only these values for a first local run:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=http://localhost
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=venturex
DB_USERNAME=venturex
DB_PASSWORD="choose-a-long-unique-password"
```

Use the **same password** for `DB_PASSWORD`; Docker passes it to MySQL. Never share or commit `.env`.

## Step 2 — Start the app

Start Docker Desktop first, wait until it says **Running**, then run:

```powershell
docker compose -f docker/docker-compose.yml --project-directory . up -d --build
docker compose -f docker/docker-compose.yml --project-directory . exec app php artisan key:generate
```

The first build takes a few minutes. When it finishes, open:

**<http://localhost/install>**

If port 80 is already used, stop the other web server or change the nginx port in `docker/docker-compose.yml` to `8080:80` and open `http://localhost:8080/install`.

## Step 3 — Finish the wizard

1. Choose **Clean Production Mode**.
2. Enter your company name, currency, industry, and your own admin name, email, and password.
3. Finish. The installer locks itself and sends you to the login page.
4. Sign in with the admin email and password you just created.

That is the whole install. No demo users are created in Clean Production Mode.

---

## The first five clicks after login

1. **Admin → Settings → Company** — confirm legal name, currency, tax ID, and logo.
2. **Admin → Users** — add your team and give each person the least role they need.
3. **Admin → Settings → Plan & Layers** — redeem an AppSumo code if you have one. No card is needed for AppSumo redemption.
4. **CRM → Customers** — add one real customer.
5. **Sales → Quotations** — create one quotation, convert it to a sales order, then raise an invoice.

Then read [documentation/GETTING-STARTED.md](documentation/GETTING-STARTED.md) for the full first-week tour.

---

## Choose your deployment

| Situation | Guide |
|---|---|
| Windows or Mac laptop / small office | This page (Docker Desktop) |
| Linux VPS with Nginx and HTTPS | [INSTALLATION.md](INSTALLATION.md) and [documentation/VPS.md](documentation/VPS.md) |
| cPanel shared hosting | [documentation/CPANEL.md](documentation/CPANEL.md) |
| WordPress subdomain / API integration | [README.md](README.md) and [documentation/WIX.md](documentation/WIX.md) |
| Developer rebuild from source | [AGENTS.md](AGENTS.md) and [documentation/DEPLOYMENT.md](documentation/DEPLOYMENT.md) |

## Setup safety card

- **Document root must be `public/`**, never the project root.
- **`APP_DEBUG=false`** on every server other than a throwaway local test.
- **Demo Preview Mode is local-only.** It creates known demo accounts.
- **Back up** the database and `storage/` before entering real customer data.
- **Never commit or upload** `.env`, AppSumo code CSVs, private keys, or Stripe secrets.
- **HTTPS is required** before real customer data leaves your machine.

## If something is wrong

| Symptom | Fix |
|---|---|
| `docker: command not found` | Install/start Docker Desktop, then reopen the terminal. |
| Page cannot connect | Wait for `docker compose ps` to show the app and nginx running. |
| Blank page or no styling | Confirm `public/build/manifest.json` exists in the ZIP and the document root is `public/`. |
| Database connection error | Recheck `DB_HOST=mysql`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`; run `php artisan config:clear` inside the app container. |
| Installer says already installed | Do not delete `storage/.installed` on a live database. Use a fresh database or restore a backup. |
| Forgot admin password | Use the login page password reset, or reset it from the server console. |

## What to read next

- [INSTALLATION.md](INSTALLATION.md) — production, VPS, cPanel, permissions.
- [documentation/GETTING-STARTED.md](documentation/GETTING-STARTED.md) — first-week product tour.
- [PRICING.md](PRICING.md) — AppSumo **$49 = 1 code**, **$98 = 2 stacked codes**, **$499 direct comparison**, maximum 2 codes, card-free redemption.
- [SECURITY-AUDIT-REPORT.md](SECURITY-AUDIT-REPORT.md) — verification evidence and limitations.
- [TROUBLESHOOTING.md](TROUBLESHOOTING.md) — common fixes.

---

**Support:** chaturvedishivam179@gmail.com  
**Product:** VentureX ERP & CRM v2.7 hardened release
