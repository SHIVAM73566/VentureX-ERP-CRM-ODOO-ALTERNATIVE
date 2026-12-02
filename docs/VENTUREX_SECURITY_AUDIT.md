# VentureX ERP & CRM — Security Audit

Date: 2026-11-26  
Mode: Authorized defensive code review. No external systems were attacked. No secret value or customer data was read or printed.

## Priority summary

| ID | Severity | Status | Finding |
|---|---:|---|---|
| H-1 | HIGH | Fixed | Cross-tenant audit/user metadata disclosure in admin surfaces |
| H-2 | HIGH | Fixed | Admin-configurable AI endpoint enabled SSRF / API-key redirection |
| M-1 | MEDIUM | Fixed | Password-reset response enabled email enumeration |
| M-2 | MEDIUM | Fixed | Upload malware scanning failed open when no scanner was configured |
| M-3 | MEDIUM | Fixed | No global per-account login lockout across source IPs |
| C-1 | MEDIUM | Fixed | API CSRF helper could dispatch a state-changing request twice |
| S-1 | MEDIUM | Open hardening | MFA enforcement defaults off |
| S-2 | MEDIUM | Open hardening | Session cookie `Secure` flag defaults off |
| S-3 | MEDIUM | Open hardening | CSP allows inline script and defaults to `unsafe-eval` |
| S-4 | LOW | Open hardening | Tenant fallback reads `session('company_id')` with no writer found |
| U-1 | LOW | Unverified | CORS / trusted-proxy behavior depends on deployment |

No CRITICAL vulnerability was identified in this code review.

## H-1 — Cross-tenant audit/user metadata disclosure

Evidence before fix:

- `AiProviderController::security()` queried `AuditLog` without a company filter.
- `AuditLogController::index()` passed an unscoped `User::orderBy('name')->get()` to the filter dropdown.
- `AuditLogController::show()` allowed a `super_admin` to view a log from another company.

Impact: a tenant-level super admin could enumerate users, audit events, and metadata from other tenants.

Fix applied:

- Scoped AI security audit query with `company_id`.
- Scoped audit-log user dropdown with `company_id`.
- Removed the `super_admin` cross-company bypass from audit-log `show()`.

Verification: `tests/Feature/MasterSecurityHardeningTest.php` asserts foreign audit events and users are not visible and a foreign audit log returns 404.

## H-2 — AI endpoint SSRF / credential redirection

Evidence before fix:

- `AiProviderController::validateProvider()` accepted arbitrary `base_url` and `path`.
- `AiProviderManager` copied those values into runtime AI config.
- `OpenAiCompatibleAdapter` appended the path and sent the provider credential with `Http::post()`.
- No scheme, host, private-IP, or metadata-endpoint protection existed.

Impact: a privileged operator could point an AI provider at internal infrastructure or an attacker-controlled host and send the provider key there.

Fix applied:

- Added `app/Support/AiEndpointGuard.php`.
- Requires HTTPS, valid host, no embedded credentials, safe path, and public IP after DNS resolution in production.
- Controller validation rejects unsafe endpoints before persistence.
- Adapter independently revalidates before sending any outbound request.

Verification: new tests reject `https://169.254.169.254/latest` through the admin route and reject HTTP private endpoints at the guard.

## M-1 — Password-reset email enumeration

Evidence before fix: `ForgotPasswordController` returned `back()->with('status', __($status))`; Laravel's broker status differs for known and unknown emails.

Fix applied: always flashes one fixed message.

Verification: new test posts a known and unknown email and asserts identical session status.

## M-2 — Upload scanner fail-open

Evidence before fix: `security.upload.scan_required` is true, but `UploadSecurityService::scan()` returned `error` when no scanner was configured. `DocumentController` quarantined only `infected`, so unscanned files were stored as `new` and downloadable.

Fix applied: documents are quarantined unless the scan result is exactly `clean`.

Verification: new test uploads with no scanner and asserts `scan_status=error`, `is_quarantined=true`, and download returns 403.

## M-3 — Distributed login guessing

Evidence before fix: `LoginThrottle::attemptKey()` included source IP, letting distributed attackers reset the account lockout.

Fix applied: attempt key now hashes only the normalized email.

Verification: new test changes `REMOTE_ADDR` and confirms the key stays identical for the same account.

## C-1 — Duplicate API dispatch

Evidence before fix: `EnsureTokenAbility` called `VerifyCsrfToken::handle()` but discarded its response and then called `$next()` again.

Fix applied: returns the `VerifyCsrfToken::handle()` response directly.

Verification: code path corrected; dynamic reachability remains deployment-dependent because bearer-token API calls normally have no session.

## Positive controls

- Fail-closed `CompanyContext` and `BelongsToCompany`.
- Raw-body HMAC webhook verification with `hash_equals`.
- Webhook event deduplication and stale-event guard.
- Server-side Stripe price allowlist and URL guard.
- CSRF on web routes; only signature-verified webhook exempt.
- No confirmed SQL injection, reflected/stored XSS sink, command injection, open redirect, or committed secret-shaped value in tracked files.

## Remaining risk

- Production config must set secure cookies, MFA enforcement, production HTTPS, and an appropriate CSP.
- Stripe runtime is blocked by empty webhook secret and unresolved live/test alignment.
- Entitlement gating is not wired into production routes; see `VENTUREX_ENTITLEMENT_VERIFICATION.md`.
- No independent penetration test or certification is claimed.

## 2026-11-26 follow-up: tenant control-plane audit

A second authorized review focused on tenant-admin control planes confirmed seven actionable authorization defects. All are fixed and covered by `tests/Feature/AdminTenantIsolationFixTest.php` (16 tests / 48 assertions).

| ID | Severity | Status | Finding and fix |
|---|---:|---|---|
| T-1 | HIGH | Fixed | Tenant admin could create/edit users in another company by supplying `company_id`; tenant is now derived server-side |
| T-2 | HIGH | Fixed | Tenant admin could rewrite the global `super_admin` role; role is protected and non-platform role mutations are tenant-local |
| T-3 | HIGH | Fixed | Tenant admin could view/edit another company; own-company-only policy with platform allowlist for global actions |
| T-4 | HIGH | Fixed | Support tickets, error reports, approvals, and ticket assignment bypassed tenant boundaries; all paths now verify company ownership |
| T-5 | HIGH | Fixed | Emergency lockdown state was global; it is now tenant-scoped with middleware running after company context |
| T-6 | MEDIUM | Fixed | AI quota overrides wrote a raw array into a text column (500) and were global; now tenant-scoped JSON through `SettingService` |
| T-7 | HIGH | Fixed | Any session ID could be revoked; users may revoke only their own sessions |

Additional integrity findings fixed in the same pass: non-idempotent quote conversion, silent loss of journal reference fields, missing payment journal reversal, and transfer movements with no balance effect.

Platform administrators are now an explicit email allowlist (`PLATFORM_ADMIN_EMAILS`) and fail closed when empty. A tenant `super_admin` is not a platform administrator. The `Gate::before` shortcut was narrowed rather than deleted: global control-plane subjects (`Company`, `Role`) always fall through to policies that enforce that allowlist, and record-level subjects require an exact `company_id` match. This preserved ordinary tenant module access while closing the cross-tenant control-plane bypass. `TRUSTED_PROXIES` remains explicit with no wildcard default.

Verification: targeted aggregate 214 passed / 576 assertions / 0 failed / 0 errors; Pint and config cache checks exit 0. Final full suite: 636 passed / 2395 assertions / 1616.75s / exit 0 / 0 failures / 0 errors. No independent penetration test is claimed, and the launch decision remains **BLOCKED — EXTERNAL CONFIGURATION REQUIRED**.
