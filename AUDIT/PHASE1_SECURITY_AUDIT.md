# Phase 1 — Forensic Security Audit (Laravel 13 / PHP 8.3+ / MySQL 8)

Date: 2026-12-04
Scope: `app/`, `routes/`, `config/`, `database/`, `resources/`, `public/`
Application: VentureX ERP & CRM (Laravel 13.40.0, PHP 8.4.24 runtime)
Evidence directory: `AUDIT/evidence/`

> No secret value, `.env` value, private key, Stripe secret, or AppSumo redemption
> code is printed in this report or committed to Git.

## 1. Executive result

| Area | Result | Notes |
|---|---|---|
| Authentication & session hardening | PASS | Argon2id default, Secure/HttpOnly/SameSite=Strict defaults, login + privilege-change regeneration, throttles on login/reset/MFA/API/webhooks |
| Multi-tenant isolation & IDOR | PASS | Fail-closed `BelongsToCompany` tenant scope + `CompanyContext`, company-scoped validation rules, cross-tenant regression tests |
| SQL injection | PASS | No user input interpolated into raw SQL; all `DB::raw`/`selectRaw` expressions are static aggregates |
| Blade XSS | PASS | 5 `{!! !!}` usages reviewed; all are static JSON, an allow-listed font, or `nl2br(e(...))` |
| Mass assignment | PASS | 91/91 models have explicit allowlists (77 `#[Fillable]` attributes + 14 `$fillable` arrays); no `$guarded = []` |
| Stripe/webhook integrity | PASS | Raw-body HMAC-SHA256 + timestamp freshness validation, replay window |
| Upload / path traversal | PASS | Magic bytes + `finfo` + `getimagesize`, size caps, randomized names, script/MIME/extension denial |
| HTTP security headers | PASS | CSP, HSTS (HTTPS), `X-Frame-Options: DENY`, `nosniff`, Referrer-Policy, Permissions-Policy |
| Secrets & dependency hygiene | PASS with local limits | No secrets in tracked files; `npm audit --omit=dev` = 0 vulnerabilities; `composer audit` blocked locally (no Composer CLI) |

## 2. Fixes applied

### 2.1 Argon2id password hashing
- Added `config/hashing.php` with `'driver' => env('HASH_DRIVER', 'argon2id')`.
- `.env.example` now ships `HASH_DRIVER=argon2id`.
- Laravel still verifies legacy bcrypt hashes and rehashes on successful login.
- Proof: `AUDIT/evidence/phase1_config_proof.txt` (`HASH_DRIVER=argon2id`).
- Runtime proof: `PASSWORD_ARGON2ID` is available and `password_hash(..., PASSWORD_ARGON2ID)` succeeds.

### 2.2 Strict session cookies
- `config/session.php`: `secure` default changed to `true`, `same_site` default changed to `strict`; `http_only` remains `true`, `encrypt` remains `true`.
- `.env.example`: `SESSION_SECURE_COOKIE=true`, `SESSION_SECURE=true`, `SESSION_SAME_SITE=strict`.
- Proof: `AUDIT/evidence/phase1_config_proof.txt` shows `SESSION_SECURE=true`, `SESSION_SAME_SITE=strict`, `SESSION_HTTP_ONLY=true` under hardened environment values.
- Local `.env` keeps the development override for plain-HTTP localhost; production defaults are hardened.

### 2.3 Session regeneration on privilege change
- `app/Http/Controllers/Admin/UserController.php`: regenerates the actor session when an admin changes their own roles.
- `app/Http/Controllers/Admin/RoleController.php`: regenerates the actor session after role permissions change.
- Existing login and logout regeneration remains in `app/Http/Controllers/Auth/LoginController.php` (`session()->regenerate()` / `regenerateToken()`).

### 2.4 Rate limiting coverage (existing, verified)
- Login: `throttle:login` (named limiter) in `routes/web.php`.
- Registration steps: `throttle:5,1`.
- Password reset: `throttle:3,1` on request and reset.
- MFA: `throttle:mfa`.
- API: throttled in `routes/api.php`; webhooks: `throttle:60,1` on the Stripe endpoint.
- Brute-force lockout logic already exists in the login throttling service and is covered by tests.

### 2.5 Dependency advisory
- `npm audit --omit=dev` initially reported 1 high transitive advisory (`ws < 8.23.0`).
- `npm audit fix --omit=dev` resolved it.
- After: 0 info / 0 low / 0 moderate / 0 high / 0 critical.
- Evidence: `AUDIT/evidence/phase1_npm_audit_after.json`.

## 3. Detailed findings

### 3.1 Multi-tenant isolation
`app/Models/Concerns/BelongsToCompany.php` fails closed: `scopeOfCompany()` aborts with 403 when no company context exists instead of returning all rows. `creating` assigns `company_id` from `CompanyContext` and aborts when no tenant is available. `CompanyContext::existsInCompany()` scopes foreign-key validation to the active tenant. Regression coverage lives in `tests/Feature/CrossTenantIsolationTest.php`, `AdminTenantIsolationFixTest.php`, and `TenantFkAndPlatformContentTest.php`.

### 3.2 SQL injection
All raw expressions found are static aggregate or constant SQL (e.g. `COALESCE(SUM(total - paid_amount), 0)`, `whereRaw('1 = 0')`). No request value is concatenated into raw SQL. Tenant filters are applied through `ofCompany()` / `where('company_id', ...)` bindings.

### 3.3 Blade XSS
Reviewed `{!! !!}` occurrences:
- `resources/views/dashboard/index.blade.php`: `json_encode()` of a static widget array.
- `resources/views/sales/invoices/pdf.blade.php` and `sales/quotations/pdf.blade.php`: `font_family` passes through `BrandingService::safeFont()` and is constrained by `Rule::in($allowedFonts)` in `Admin\SettingController`.
- `resources/views/support/tickets/show.blade.php`: `nl2br(e(...))` — escaped before newline conversion.

No unescaped user-controlled output remains.

### 3.4 Mass assignment
`app/Models` contains 91 models. 77 use Laravel 13's `#[Fillable([...])]` attribute; the remaining 14 use explicit `protected $fillable = [...]` arrays (AppLock, ApprovalAction, ApprovalRequest, BillingEvent, Import, ImportRow, ImportTemplate, LayerEntitlement, LicenseToken, LoginVerification, Notification, PhoneVerification, SelfieVerification, TrustedDevice). No `$guarded = []` exists.

### 3.5 Webhooks
`app/Services/Billing/StripeSignatureVerifier.php` parses `Stripe-Signature`, enforces a 300-second timestamp freshness window, and uses `hash_equals` on HMAC-SHA256 over `<timestamp>.<raw body>`. `StripeWebhookController` reads the raw body and rejects invalid signatures before entitlement changes.

### 3.6 Uploads
`app/Services/UploadSecurityService.php` enforces size caps, magic-byte/`finfo` MIME inspection, `getimagesize()` for raster images, extension-to-MIME allowlisting, script-extension denial, and randomized filenames. Uploads are not placed in executable paths.

### 3.7 Headers
`app/Http/Middleware/SecurityHeaders.php` emits `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, `X-Permitted-Cross-Domain-Policies: none`, CSP on every response, and HSTS on HTTPS.

## 4. Verification commands and evidence

```text
php artisan config:clear                                  -> Configuration cache cleared successfully
php AUDIT/_config_proof.php                               -> HASH_DRIVER=argon2id
                                                             SESSION_SECURE=true
                                                             SESSION_SAME_SITE=strict
                                                             SESSION_HTTP_ONLY=true
php vendor/bin/pint --test --no-interaction               -> passed
git diff --check                                          -> clean (only a benign CRLF notice)
npm audit --omit=dev                                      -> 0 vulnerabilities
```

Evidence files:
- `AUDIT/evidence/phase1_config_proof.txt`
- `AUDIT/evidence/phase1_npm_audit.json` (before)
- `AUDIT/evidence/phase1_npm_audit_after.json` (after)
- `AUDIT/evidence/phase1_toolchain.txt`

## 5. Local tool limitations (transparent)

- `composer` is not installed on this machine and no `composer.phar` exists, so `composer audit` could not be executed locally. It is included in the CI workflows in Phase 4.
- `gh` is not authenticated, so remote GitHub Actions/Marketplace inspection cannot be performed through the CLI locally.
- `npm run build` requires `node_modules`; dependencies are intentionally not committed. CI/production builds run `npm ci` first.
