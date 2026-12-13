# Changelog — VentureX ERP & CRM

All notable changes to VentureX ERP & CRM are documented here.

Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [2.7.1] - 2026-12-10

### Security
- Error-report telemetry now redacts secrets recursively (nested tokens, passwords, API keys) before storage and the ingestion route is rate limited (`throttle:10,1`).
- Mandatory MFA for privileged roles is enabled by default when `APP_ENV=production`; `MFA_ENFORCE` remains available as an explicit override.
- Sanctum API tokens now expire by default (`SANCTUM_EXPIRATION=10080` minutes) instead of never expiring.
- API customer, lead and opportunity writes now reject `branch_id` values from another company.
- Tenant user updates now validate branch/department ownership against the correct company before saving.
- Destructive demo-data routes now require the `two_factor` middleware in addition to step-up.
- Release packaging centralised on shared, fail-closed safety rules so `.env` files and live AppSumo code CSVs cannot enter a buyer ZIP.
- GitHub Actions are pinned to full commit SHAs; Composer and npm dependency audits are blocking in CI.
- Added the Sentinel Brain security layer: request threat scoring, fail-open detection with fail-closed explicit denials, an independent HMAC-SHA-256 telemetry chain, AES-256-GCM context-bound vault, and admin incident response.
- AI prompts are inspected before egress (metadata only) and AI quality/cost/latency is evaluated; self-training and agentic runs are approval-gated by default.
- Rust engine gained `tenant-policy` (cross-tenant and destructive-wipe denial) and `sanitize-diagnostic` (secret redaction) commands.

### Added
- Verified incident knowledge base in `ai-trainer/` (error -> root cause -> verified fix -> regression test), with proof and human-approval gates, redaction, deduplication and bounded memory.
- Regression tests for error-report redaction/rate limiting, cross-tenant branch references, tenant-safe branch assignment and finite token expiry.
- Sentinel Brain components: `app/Sentinel/*`, `config/sentinel.php`, Sentinel CLI commands, admin dashboard, `resources/js/cryptoVault.js`, and `tests/Feature/SentinelBrainTest.php`.
- Human-realistic enterprise dataset generator and streaming importer (`venturex:import-enterprise-data`) with composite indexes and a `<100ms` indexed-read benchmark.
- Security audit documentation under `docs/security/` (inventory, integration plan, error inventory, threat model).

---


### Security
- Changed the license-server example default to `APP_DEBUG=false`, made the installation guide default to `APP_DEBUG=false`, and marked temporary debug instructions as local/isolated-staging only.
- Neutralized personal project paths in public marketplace/listing documentation.
- Verified no Gumroad, GitHub, AWS, Stripe, Slack, or private-key values are present in current tracked files using location-only scans.
- Classified 23 Git-history pattern hits as the same already-removed placeholder private-key example; no rotation or history rewrite was required.

### Fixed
- Added a visible "Apply an AppSumo code" field and redemption action to the signed-in Dashboard. Previously the only field was in Admin → Settings behind super-admin, configure and step-up checks, so AppSumo reviewers could not find it.
- Kept redemption card-free and capped at two codes per workspace; codes stay one-use, bound to one workspace, and stored only as HMAC hashes.
- Code import now accepts AppSumo's headerless CSV as well as the legacy header format, and the generator no longer prints sample codes.
- Updated AppSumo listing instructions to the new Dashboard redemption flow.

### GitHub readiness
- Added `SECURITY.md`, `CONTRIBUTING.md`, a pull request template, issue templates, `CODEOWNERS`, and Dependabot configuration.
- Verified workflow action references resolve to real GitHub tags and that local workflow YAML parses successfully.

### Evidence
- Production-readiness findings, the 103-control matrix, known limitations, and validation evidence are recorded under `AUDIT/`.
- No Git history was rewritten and no release was published as part of this audit.

## [1.3.1] — Unreleased / pending central integration

Target release for the buyer-facing documentation and deployment metadata refresh. Test totals are intentionally not restated here; final counts, assertions and checksum values will be published in [`SECURITY-AUDIT-REPORT.md`](SECURITY-AUDIT-REPORT.md) after central integration.

### Phase 4 — Billing, settings reliability and overlay controls

#### Added
- Server-side Stripe Checkout and Billing Portal for optional add-ons. All secrets and Price IDs are read from the billing server environment; none are exposed to Blade, JavaScript, git or release archives.
- Signed and idempotent Stripe webhook with a `billing_events` ledger, raw-payload HMAC verification, tenant-scoped activation/revocation and bounded validity for one-time add-ons.
- Full 18-layer add-on catalog: Advanced Reporting, Granular Roles, Security Patches, Capacity, Industry Templates, Logistics/Finance Suites and Custom Development Credits.
- Native DOM fallback hooks for the product guide, AI action modal, dashboard layout drawer and upgrade prompts so a stale Alpine bundle cannot trap users behind an overlay.

#### Fixed
- `/admin/settings` and `/admin/settings?tab=plan` 500s caused by a missing `layer_entitlements` table during schema drift; the app now fails closed, and migrations create the table. The plan tab renders correctly after replacing a miscompiled inline Blade `@php(...)` directive with a block directive.
- Product guide X button was buried behind the backdrop in some layouts; it now has `relative z-50`, plus Alpine and native delegated close handlers for the button, backdrop and Escape key.
- Cross-tenant record access by super admins now returns 403 instead of leaking another company's record through the global role bypass.
- Step-up redirects carry only a local path+query, preventing protocol-relative open redirects.
- API requests without a session no longer fatal in the first-party CSRF guard; session-authenticated state changes remain CSRF-protected.

#### Security
- HTML responses may include `'unsafe-eval'` only because the UI uses Alpine's standard build for inline expressions; API/JSON responses never include it.
- Stripe webhook route is CSRF-exempt only because it verifies the raw signed payload; all other POST routes retain CSRF protection.

### Phase 1 — Installer and data lifecycle

#### Added
- **Clean Production Mode** in the one-time `/install` wizard: creates schema, required roles/permissions, settings and the administrator chosen during setup without demo users or sample business records.
- Explicit **Demo Preview Mode** for throwaway local evaluations only, with clear LOCAL DEMO credential labelling in buyer documentation.
- A guarded **wipe/reset tool** for NonProduction environments so a local or staging instance can be returned to a clean state safely; production data is protected by environment and confirmation checks.
- Documentation for safe manual installation with `php artisan migrate --force` and no demo seeders.

#### Changed
- Installer values are written to `.env` with proper escaping; documentation now explains manual quoting for special characters.
- Installation guides standardise on PHP 8.4, MySQL 8, permissions `775` for directories and `664` for files (`755`/`644` where required), and an absolute rule that the document root must be `public/`.
- The root `.htaccess` fallback no longer uses invalid `<Directory>`/`<DirectoryMatch>` blocks or an unguarded rewrite loop; `public/.htaccess` remains the standard front controller.

### Phase 2 — Enterprise data, concurrency and performance

#### Added
- Guided **data importer** improvements with validation, row-level error reporting, templates, duplicate/update handling and audit-visible import results.
- **Enterprise indexes** on high-traffic lookup and reporting columns to reduce full-table scans in customers, inventory, sales, procurement and finance views.
- **Pessimistic locking / row-level locking** around concurrent stock and financial operations to prevent lost updates under simultaneous users.
- A repeatable **enterprise load-test plan** for verifying index and locking behaviour under sustained multi-user traffic. Results will be recorded in the audit report rather than claimed in release copy.

#### Changed
- Deployment and database guides now describe index maintenance, lock monitoring and queue-worker operation alongside backups and scheduler setup.
- Docker instructions use the bundled `docker/docker-compose.yml` with `--project-directory .` instead of an invented Compose file.

### Phase 3 — Security, integrations and release metadata

#### Security
- Hardened RBAC permission synchronisation and login throttling, including per-account and per-source IP limits.
- Continued audit coverage for CSRF, session tampering, privilege escalation, MFA/app-lock bypass, XSS, injection and AI key exposure.
- WordPress connector: API endpoint paths corrected to the implemented `/api/crm/customers`, `/api/crm/leads`, `/api/support/tickets` and `/api/sales/orders` routes; the REST proxy is no longer publicly callable; token storage uses authenticated AES-256-GCM encryption derived from WordPress `AUTH_KEY` and `LOGGED_IN_KEY`, with HTTPS required.

#### Licensing
- **DRAFT (not final legal text):** Future releases after tag `v1.3.1` are intended under a commercial licence (`LICENSE`); `v1.3.1` and earlier remain MIT (`LICENSE-MIT-LEGACY.md`). See `PRICING.md` and `docs/BUYER-DELIVERY.md`.


#### Changed
- README, installation, deployment, cPanel, VPS, API and support documentation refreshed for **v1.3.1**, PHP 8.4 and Laravel 13.
- Deploy action metadata refreshed for Ubuntu 22.04/24.04, PHP 8.4, MySQL 8, queue worker, scheduler and one-time installer behaviour. GitHub Marketplace approval is pending; no published badge is claimed.
- Release listing documents updated from v1.0.0 to v1.3.1 where the content describes the current offer; historical archive notes remain labelled as historical. MIT license wording aligned with the root `LICENSE`.
- Mojibake in the historical changelog text corrected.

#### Removed / deprecated
- Private LAN preview addresses removed from public documentation; only `localhost` and `127.0.0.1` previews are documented.
- False "Marketplace published" wording removed.
- Obsolete `VentureX-ERP-UPLOAD.zip` artifact name removed from guides.

---

## [1.3.0] — 2026-11-18

- HR suite: employee directory, attendance, leave, payroll runs, performance reviews and automated onboarding.
- AERO X Agentic Engine for autonomous, auditable business rules with transactional rollback.
- 84 enterprise RAG pipelines across CRM, procurement, inventory, finance, logistics, executive and HR domains.
- Key-only AI provider onboarding for NVIDIA NIM, Google Gemini, OpenAI and Anthropic Claude.
- Invoice branding controls for logo, accent colour, PDF typography, legal IDs, footer, terms and watermark.
- Global Product guide and Getting Started tour inside the application.
- RBAC role-sync and login rate-limit hardening; verified release artifacts and security report published.

---

## [1.0.0] — 2026-08-16

### Initial release

#### CRM & Sales
- 360° customer profiles with full interaction history
- Lead capture, scoring, and lifecycle tracking
- Sales pipeline with drag-and-drop deal stages
- Quotation builder with multi-level approval workflows
- Sales order management and fulfillment tracking
- Email integration for automatic activity logging

#### Procurement
- Purchase order creation with configurable approval chains
- Vendor directory with supplier scorecards
- Goods receipt and purchase invoice matching
- Purchase return workflows

#### Inventory
- Multi-warehouse stock management
- Real-time inventory levels with low-stock alerts
- Batch and serial number tracking
- Reorder point configuration and automatic purchase suggestions
- Barcode scanning support
- Stock transfer between warehouses
- Inventory valuation (FIFO, weighted average)

#### Logistics & Warehousing
- Shipment tracking with carrier integration
- Warehouse zone and bin management
- Goods receipt and dispatch workflows
- Returns and reverse logistics handling
- Delivery note and packing slip generation

#### Finance & Accounting
- Configurable chart of accounts
- Accounts payable and accounts receivable
- Multi-currency support with exchange rate management
- Bank reconciliation and payment processing
- GST/VAT tax calculation and compliance
- Profit & loss statement, balance sheet, and cash flow reports
- Budget tracking and variance analysis
- Journal entries with multi-line support

#### Artificial Intelligence
- AI-powered demand forecasting
- Smart customer segmentation and churn prediction
- Anomaly detection in financial transactions
- Natural language search across all modules
- AI-generated business insights dashboard
- Document parsing and data extraction from invoices and receipts

#### Approvals & Workflows
- Multi-level approval chains with conditional routing
- Role-based and amount-based workflow triggers
- Email and in-app notification engine
- Full audit trail for all approval actions
- Configurable escalation rules

#### Administration
- Role-based access control (RBAC) with granular permissions
- Multi-company support with consolidated reporting
- Custom fields on all core entities
- Activity logs and compliance reporting
- Data import and export (CSV, Excel)
- RESTful API with authentication and rate limiting
- LDAP and SSO integration

#### Reporting & Analytics
- Real-time dashboards with configurable KPI widgets
- Drag-and-drop report builder
- Scheduled email report delivery
- Export reports to PDF, Excel, and CSV
- Cross-module analytics and drill-down views

#### General
- Modern responsive UI (desktop and tablet)
- Dark mode and light mode themes
- Multi-language support (English, Hindi)
- Comprehensive documentation (user, admin, API, developer, deployment)
- Docker Compose production deployment
- Database migration and seed scripts
- Demo dataset with sample company ("Jain Metal") and transactions

---

> Historical release notes are preserved for provenance. Security verification and final v1.3.1 counts are published in `SECURITY-AUDIT-REPORT.md`.
