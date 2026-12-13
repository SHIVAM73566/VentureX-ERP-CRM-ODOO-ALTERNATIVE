# VentureX ERP & CRM

**The AI-native business operating system for Laravel.**

![Version](https://img.shields.io/badge/Version-1.3.1-blue)
![Laravel](https://img.shields.io/badge/Laravel-13-red)
![PHP](https://img.shields.io/badge/PHP-8.4-purple)
![RAG](https://img.shields.io/badge/RAG-84%20pipelines-orange)

VentureX ERP & CRM is a self-hosted Laravel 13 application that brings CRM, sales, inventory, procurement, finance, logistics, HR, support, and 84 source-cited enterprise RAG pipelines into one auditable workspace. A lead becomes a customer, a quotation becomes an order, stock moves, an invoice is raised, payment is recorded, and finance sees the result without re-typing anything.

- **Version:** v1.3.1
- Maintainer: **Shivam Chaturvedi** — chaturvedishivam179@gmail.com
- **Sales enquiries:** chaturvedishivam179@gmail.com (see [PRICING.md](PRICING.md))
- **Verification:** [SECURITY-AUDIT-REPORT.md](SECURITY-AUDIT-REPORT.md) and release checksums where published by the maintainer.

---

## Feature matrix

| Area | What is included |
|---|---|
| CRM | Customers, contacts, leads, opportunities, activities, pipeline, scoring and 360° history |
| Sales | Quotations, sales orders, invoices, payments, approvals and receivables |
| Inventory | Products, warehouses, stock movements, reorder alerts, transfers and valuation |
| Procurement | Suppliers, supplier offers, requisitions, RFQs, purchase orders and landed costs |
| Finance | Chart of accounts, journals, AR/AP, multi-currency, GST/VAT, P&L, balance sheet and cash flow |
| Logistics | Shipments, containers, dispatch, delivery notes and landed-cost audit |
| HR | Employees, attendance, leave, payroll, performance reviews and onboarding |
| Support | Tickets, help centre, FAQ and AI support assistant |
| AI / RAG | Local-first assistant, Copilot, document reader, 84 enterprise pipelines with sources/confidence/latency |
| Automation | AERO X Agentic Engine with auditable, transactional rules and rollback on failure |
| Security | TOTP MFA, RBAC, rate limiting, app lock, emergency lockdown, audit logs and encrypted AI keys |
| Administration | Users, roles, branding, import/export, audit logs, backups and one-time web installer |
| Deployment | Local PHP, Docker Compose, VPS/Ubuntu, cPanel shared hosting, WordPress subdomain and GitHub Action |

---

## One-minute setup

This AppSumo release already contains `vendor/` and `public/build`. Do **not** run `composer install`, `npm install` or `npm run build` for a normal install. Those commands are only for developers rebuilding the app from source.

The shortest instructions are in **[START-HERE.md](START-HERE.md)** at the root of this ZIP — remember **3–2–1**: Docker Desktop, the ZIP, 10 minutes; choose a database password and admin login; use Clean Production Mode.

### Windows with Docker Desktop

```powershell
cd C:\VentureX
Expand-Archive -LiteralPath .\VentureX-ERP-CRM-Appsumo-Release-v2.7-HARDENED.zip -DestinationPath . -Force
cd .\VentureX-ERP-CRM
Copy-Item -LiteralPath .env.example -Destination .env -Force
notepad .env
```

Set `APP_URL=http://localhost`, `DB_HOST=mysql`, `DB_DATABASE=venturex`, `DB_USERNAME=venturex`, and your own `DB_PASSWORD`. Save `.env`, then run:

```powershell
docker compose -f docker/docker-compose.yml --project-directory . up -d --build
docker compose -f docker/docker-compose.yml --project-directory . exec app php artisan key:generate
```

Open <http://localhost/install>, choose **Clean Production Mode**, enter your company and admin details, and finish the wizard.

### VPS with Nginx

Upload the ZIP to `/var/www/venturex`, copy `.env.example` to `.env`, generate the app key, point Nginx at `public/`, enable HTTPS, then open `https://your-domain/install`. Full commands are in `START-HERE.md`.
### cPanel shared hosting

1. In **cPanel → Select PHP Version**, choose PHP 8.4 and enable `pdo_mysql`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`, `gd`, `intl`, `fileinfo` and `opcache`.
2. In **cPanel → MySQL Databases**, create a database and a user with **All Privileges**; note the prefixed names for `.env`.
3. Upload the extracted v2.7 files beside `public_html`, not inside it.
4. Set the addon domain/subdomain **document root to `/public`** (for example `/home/user/venturex/public`). If the host will not allow this, use a subdomain with a custom document root or choose a VPS.
5. Set directory permissions to `775` and files to `664`, then open `https://your-domain/install`.

Friendly details and fallbacks are in [INSTALLATION.md](INSTALLATION.md) and [documentation/CPANEL.md](documentation/CPANEL.md).

### WordPress subdomain

1. Keep WordPress on the main domain and create a subdomain such as `erp.example.com`.
2. Point that subdomain's document root to the ERP project's `public/` directory (not WordPress and not the project root).
3. Install VentureX through `/install` over HTTPS, then create a Sanctum API token in the ERP.
4. Copy `integrations/wordpress/venturex-erp-connector` into WordPress `wp-content/plugins`, activate it, and set the API URL to `https://erp.example.com/api` plus the token. Do not put the token in public JavaScript.

The connector README documents the supported endpoints and HTTPS requirements. Integration guides: [documentation/WIX.md](documentation/WIX.md) and [documentation/CUSTOM-INTEGRATION.md](documentation/CUSTOM-INTEGRATION.md).

---

## Installer modes and local demo credentials

`/install` is a one-time setup wizard. It checks requirements, configures the database and `.env`, creates the first administrator, runs migrations with `--force`, and writes `storage/.installed`. After setup, the installer is disabled.

| Mode | Use it for | Data created |
|---|---|---|
| **Clean Production Mode** (recommended) | Real deployments, client installs, VPS, cPanel, Docker production | Schema, required roles/permissions, settings and the administrator you specify. **No demo users and no sample business records.** |
| **Demo Preview Mode** | Throwaway local evaluation only | Optional sample records and the LOCAL DEMO sign-ins below. Never use on a public or shared server. |

### LOCAL DEMO ONLY — do not use in production

| Role | Email | Password |
|---|---|---|
| Super Admin | `demo_admin@example.com` | `Demo_Admin_2026!` |
| CEO | `demo_manager@example.com` | `Demo_Manager_2026!` |
| Sales Manager | `demo_sales@example.com` | `Demo_Sales_2026!` |

These accounts exist only when Demo Preview Mode or local demo seeders are deliberately enabled. Change or remove them before exposing the application. Preview URLs are local only: <http://localhost:8000/login> and <http://127.0.0.1:8000/login>.

For a manual clean install, use `php artisan migrate --force` and optional non-demo seeders. Do **not** run `migrate --seed` in production: the legacy seed command includes demo data. See [INSTALLATION.md](INSTALLATION.md).

---

## Screenshots

| Dashboard | Customers | Login |
|---|---|---|
| ![Dashboard](screenshots/Product%20demo/Dashboard%20of%20desktop.png) | ![Customers](screenshots/Product%20demo/customer%20dashboard.png) | ![Login](screenshots/Product%20demo/LOGIN%20DAHBOARD.png) |

| Purchase Orders | Sales Orders | Invoices |
|---|---|---|
| ![Purchase Orders](screenshots/Product%20demo/Purchase%20Orders.png) | ![Sales Orders](screenshots/Product%20demo/Sales%20Orders.png) | ![Invoices](screenshots/Product%20demo/Invoices.png) |

| Leads | Opportunities | Pipeline |
|---|---|---|
| ![Leads](screenshots/Product%20demo/LEADS.png) | ![Opportunities](screenshots/Product%20demo/Opportunities.png) | ![Pipeline](screenshots/Product%20demo/Opportunity%20Pipeline.png) |

| Import Data | Export Center | Finance Dashboard |
|---|---|---|
| ![Import Data](screenshots/Product%20demo/Import%20Data.png) | ![Export Center](screenshots/Product%20demo/Export%20Center.png) | ![Finance Dashboard](screenshots/Product%20demo/Finance%20Dashboard.png) |

### More product screenshots

| AERO X Agentic Engine | Dashboard (alt) | Dashboard (overview) |
|---|---|---|
| ![AERO X Agentic Engine](screenshots/Product%20demo/AERO%20X%20AGENTIC%20ENGINE%20IMAGE%201.png) | ![Dashboard 2](screenshots/Product%20demo/Dashboard%202.png) | ![Dashboard](screenshots/Product%20demo/Dashbord1.png) |

| Enterprise RAG | HR Dashboard | Product Guide |
|---|---|---|
| ![Enterprise RAG](screenshots/Product%20demo/Enterprise%20RAG.png) | ![HR Dashboard](screenshots/Product%20demo/HR%20Dashboard%201.png) | ![Product Guide](screenshots/Product%20demo/Product%20guide%20Image%201.png) |

| Quick Start |
|---|
| ![Quick Start](screenshots/Product%20demo/Quick%20Start%201.png) |

---

## Documentation

- [Installation Guide](INSTALLATION.md)
- [Getting Started](documentation/GETTING-STARTED.md)
- [Product Guide](documentation/PRODUCT-GUIDE.md)
- [84-Pipeline RAG Guide](documentation/RAG-GUIDE.md)
- [AI API Keys — Secure Setup](documentation/AI-API-KEYS.md)
- [User Guide](documentation/USER_GUIDE.md)
- [Administrator Guide](documentation/ADMIN_GUIDE.md)
- [Security Guide](documentation/SECURITY.md)
- [Rust Security Engine — What Improved](docs/RUST-INTEGRATION-SUMMARY.md)
- [Deployment Guide](documentation/DEPLOYMENT.md)
- [cPanel Guide](documentation/CPANEL.md)
- [VPS Guide](documentation/VPS.md)
- [API Setup](documentation/API-SETUP.md)
- [API Documentation](documentation/API_DOCUMENTATION.md)
- [Troubleshooting](documentation/TROUBLESHOOTING.md)
- [Changelog](CHANGELOG.md)
- [Security & Enterprise Verification Report](SECURITY-AUDIT-REPORT.md)
- Release checksums: supplied beside the ZIP by the maintainer.

## AppSumo pricing (submission #236667)

| Offer | Price | Entitlement |
|---|---|---|
| **1 Code** | **$49** | 1 company, standard support, single license rights |
| **2 Codes Stacked** | **$98** | Full ERP/CRM multi-company, advanced reporting, role permissions, priority support, multiple license rights |
| **Original / Direct comparison price** | **$499** | Reference comparison price for direct/full commercial licensing — not the AppSumo checkout price |

- **Max 2 stackable codes.** $49 per code, $98 stacked.
- **Card-free redemption:** payment is handled by AppSumo; no credit card is entered in the app. Redeem in **Admin → Settings → Plan & Layers** by pasting the code. Apply a **second code** in the same screen to stack to $98.
- **Optional Stripe add-ons:** the Plan & Layers screen can offer publisher-provided add-ons through Stripe-hosted Checkout and Billing Portal. They are separate from AppSumo codes; exact price, tax and renewal terms are shown by Stripe before payment. No payment secrets are bundled. Billing notes are supplied by the publisher when Stripe add-ons are enabled.
- Full steps: [PRICING.md](PRICING.md).
- **Reviewer login (local preview only):** <http://127.0.0.1:8000/login> — `demo_admin@example.com` / `Demo_Admin_2026!` (also `demo_manager@example.com` / `Demo_Manager_2026!`, `demo_sales@example.com` / `Demo_Sales_2026!`). Production credentials are created during installation and are never bundled in the ZIP.
- **Package contents:** the release ZIP bundles the complete source tree including `vendor/` and `public/build`, so `composer install` / `npm run build` are not required for a standard install. No live `.env`, `.git`, or secrets are included.

## Licensing & Purchase

- **Future releases (after tag `v1.3.1`):** commercial licence - see [LICENSE](LICENSE) (DRAFT pending legal review). See exact pricing and tiers (**1 Code = $49**, **2 Codes Stacked = $98**, **Original/Direct comparison = $499**, max 2 codes) and redemption/stacking steps in [PRICING.md](PRICING.md).
- **Legacy (open source):** versions **up to and including `v1.3.1`** are MIT — see [LICENSE-MIT-LEGACY.md](LICENSE-MIT-LEGACY.md).
- Third-party dependencies keep their own licences — see [documentation/THIRD_PARTY_LICENSES.md](documentation/THIRD_PARTY_LICENSES.md).

## Releases and verification

- Current release target: **v2.7 hardened AppSumo package** (legacy MIT applies to tag v1.3.1 and earlier as noted above)
- Prior verified artifacts: checksum file supplied beside the ZIP by the maintainer.
- [GitHub deploy action](https://github.com/SHIVAM73566/venturex-deploy-action) — published on [GitHub Marketplace](https://github.com/marketplace/actions/venturex-erp-crm-deploy) (latest release `v1.3.5`).

## Support and attribution

- Maintainer: **Shivam Chaturvedi** — chaturvedishivam179@gmail.com
- Sales / licensing enquiries: see [PRICING.md](PRICING.md) or email the maintainer
- Documentation: /documentation/
- Issues: <https://github.com/SHIVAM73566/VentureX-ERP-CRM/issues>


---

**VentureX ERP & CRM v2.7 hardened AppSumo package** — built for modern businesses. Copyright (c) 2026 Shivam Chaturvedi (VentureAI Pro).
