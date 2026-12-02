# VentureX ERP & CRM — Security Plan

Status: Phase 1 control map, updated with both read-only audit streams on 2026-11-25. This is a defensive engineering document, not a compliance certification. No claim of absolute security, SOC 2/HIPAA/SOX compliance, zero critical vulnerabilities, or zero runtime crashes is made.

## 1. Governing security rules

- `AGENTS.md` forbids printing, logging, committing, or summarizing secrets, Price IDs, tokens, or customer data.
- Report only `configured`, `missing`, or mode.
- Never delete CRM, sales, finance, HR, or ERP records for billing failure/cancellation.
- Never disable authentication or authorization to make a feature work.
- Never run live payment operations, deploy to production, or change credentials without explicit authorization.

## 2. Verified controls currently present

| Control | Status | Evidence |
|---|---|---|
| Session authentication | IMPLEMENTED | Protected web routes use `auth` middleware; `routes/web.php:109` login throttling |
| Login throttling / lockout | IMPLEMENTED | `throttle:login` at `routes/web.php:109`; named per-email+IP and per-IP limiters at `app/Providers/SecurityServiceProvider.php:14-24`; progressive lockout/alert at `app/Services/LoginThrottle.php:15-79`; tests at `tests/Feature/LoginIpRateLimitTest.php:10`, `SecurityAuditTest.php:244-316` |
| MFA | IMPLEMENTED, enforcement configurable | Self-contained TOTP in `app/Services/TwoFactorAuthService.php:20-144` (encrypted secret, hashed recovery codes); `EnsureTwoFactor` at `app/Http/Middleware/EnsureTwoFactor.php:22-54`; routes `routes/web.php:131-139,163`; `config/security.php:41-50` has `mfa.enforce=false` by default; flow tests `tests/Feature/AuthMfaFlowTest.php:58-167` |
| Step-up authentication | IMPLEMENTED | `/step-up`, `StepUpAuth` middleware; used for MFA disable and billing checkout (`routes/web.php:172-177`) |
| Email verification | IMPLEMENTED, custom | Invitation-bound 3-step registration with real emailed OTP before user creation; `email_verified_at` set only after verification (`app/Http/Controllers/Auth/SecurityVerificationController.php:37-170`). No Laravel `MustVerifyEmail` or standard `email/verify` route found |
| Password policy | IMPLEMENTED with gaps | `config/security.php:25-34` (min 10, complexity, history 5, expiry 0, session revocation true); `PasswordPolicyService.php:11-69`; `StrongPassword.php:10-41`; admin change/reuse/session revoke `Admin/UserController.php:121-173`. Gap: reset flow at `Auth/ResetPasswordController.php:24-48` uses Laravel rules only and does not check history or revoke sessions |
| Password reset throttling | IMPLEMENTED | `ThrottleRequests:3,1` on `POST /reset-password` |
| Role/permission model | IMPLEMENTED | Spatie Permission; 42 policy files registered 1:1 at `AppServiceProvider.php:135-183`; tenant-safe super-admin gate at `:109-120` |
| Policies | BROADLY IMPLEMENTED | `HasModulePermissions.php:11-74` enforces permission + same-company checks; even super admins stay inside their tenant for record-level access. 84/104 controllers call `authorize(...)`; remaining are mostly auth/installer/system or behind `role:super_admin` route groups |
| Tenant scope helper | IMPLEMENTED / PARTIAL | `BelongsToCompany::ofCompany()` fails closed; no global scope found; call sites must invoke it |
| Tenant fail-closed tests | IMPLEMENTED | `tests/Feature/SecurityHardeningTest.php:53-79` |
| Cross-tenant billing tests | IMPLEMENTED | `tests/Feature/StripeBillingSecurityTest.php`, including super-admin cross-tenant IDOR and metadata-conflict tests |
| API auth and throttle | IMPLEMENTED | `routes/api.php:40-45` applies `SecurityHeaders`, `auth:sanctum`, `throttle:api`, `EnsureTokenAbility`; extra AI/token throttles at `:49,88` |
| API protection middleware | PARTIAL | `ApiProtection` provides IP block/heuristics (`app/Http/Middleware/ApiProtection.php:24-220`) and is aliased at `bootstrap/app.php:69`, but no route uses `api.protection` |
| CSRF | IMPLEMENTED for web | Laravel `web` middleware on state-changing web routes; webhook is the only CSRF exemption (`bootstrap/app.php:57-61`) |
| HTTPS / HSTS | PARTIAL | `ForceHttps` redirects only in production (`app/Http/Middleware/ForceHttps.php:13-20`); HSTS only when `isSecure()`, `max-age=31536000; includeSubDomains`, no `preload` (`SecurityHeaders.php:22-25`). Health page checks nonexistent `app.force_https` (`SystemHealthController.php:174-181`) |
| CSP / security headers | IMPLEMENTED with weakness | `SecurityHeaders.php:15-57`; scripts/styles always allow `unsafe-inline`; `unsafe-eval` defaults on for HTML (`config/security.php:148-150`) |
| Cookies | PARTIAL | HttpOnly true, SameSite `lax`, encryption true, JSON serialization (`config/session.php:50,185,202,231`); `SESSION_SECURE_COOKIE` default false (`config/session.php:172`). Live runtime value is UNCLEAR because `.env` was not inspected |
| Encryption / secret non-flash | IMPLEMENTED | `EncryptionService.php:18-76`; `SettingService.php:10-54`; sensitive fields never flashed (`bootstrap/app.php:77-111`) |
| Audit logging | PARTIAL | Redacting `AuditLogger` with correlation/company/IP/UA at `app/Services/AuditLogger.php:14-120`; used across web modules, billing, and auth. Separate `SecurityEventService.php:20-104` and login attempts. Gap: 0 of 20 `app/Http/Controllers/Api/*` controllers call `AuditLogger` |
| Stripe Checkout | IMPLEMENTED | Server-side only (`StripeCheckoutService.php:19-99`); env-sourced price/secret and fail-closed checks (`config/services.php:25-85`); daily idempotency key (`:68-78`); URL allowlist (`app/Support/StripeUrlGuard.php:14-98`); admin gate + step-up + throttle |
| Stripe webhooks / idempotency / no-delete | IMPLEMENTED in main app | Raw HMAC-SHA256, ±300s tolerance, `hash_equals` (`StripeSignatureVerifier.php:16-63`); event ledger and lease reclaim (`StripeWebhookController.php:29-147`); minimal payload logging (`:149-164`); paid-only activation (`:174-206`); bounded grace (`:208-218`); stale-event rejection and status-only revoke (`EntitlementActivationService.php:33-177`). Caveat: `license-server/app/Http/Controllers/StripeWebhookController.php:13-34` is an unimplemented TODO scaffold and is outside the main app |
| Centralized error tracking | NOT FOUND | No Sentry/Flare/Bugsnag/Rollbar dependency, config, or DSN key. Existing file/Slack/Papertrail/syslog channels (`config/logging.php:53-138`) and in-app Error Center/self-healing (`SelfHealingService.php:24-89`) are not a centralized exception tracker |
| Telescope | NOT FOUND | No `laravel/telescope` in manifest/lock, no config/provider, no `TELESCOPE_*` keys; no production exposure risk from an absent package |
| Horizon / queue heartbeat | PARTIAL / gaps | Queue workers via Docker `queue:work` and Supervisor (`docker/docker-compose.prod.yml:116-144`, `docker/supervisord.conf:15-30`); `failed_jobs` table exists; admin check counts worker processes (`SystemHealthController.php:331-339,466-483`). No Horizon, `queue:monitor`, heartbeat ping, or stale-job detector; `routes/console.php:20-38` has only two commands and the health check counts registered events, not recent execution |
| Backups / DR | DOCUMENTATION ONLY / gaps | No `spatie/laravel-backup`, backup command, or executable backup script found. Procedural mysqldump/restore docs exist at `documentation/BACKUP_AND_RESTORE.md:30-284`; `documentation/DEPLOYMENT.md:374-386` claims `backup:run`/`backup:clean` scheduled but `routes/console.php` does not register them. No PITR/binlog/WAL config, off-site job, or restore drill found |
| Load testing | PARTIAL | Deterministic local simulation for 30/100/300/500 staff (`EnterpriseLoadTestCommand.php:29-138`) and query-budget test (`QueryBudgetTest.php:66`); no k6/JMeter/Locust artifacts or CI load stage |
| Static analysis | NOT FOUND | Pint is format-only; no PHPStan/Psalm/Larastan dependency, config, or binary |
| Composer validate / audit | IMPLEMENTED in CI | `composer validate` in `.github/workflows/ci.yml:40-41`; weekly + push audit in `.github/workflows/security.yml:3-9,31-36`, but audit is non-blocking by design (`continue-on-error: true` at `:35`) |
| GitHub workflows | IMPLEMENTED for CI/security/docs | `ci.yml`, `security.yml`, `pages.yml` exist and latest runs on `d36fc7b` were successful. No workflow invokes the Laravel deploy action; `release/venturex-deploy-action/action.yml` exists but is not wired into `.github/workflows` |
| Secret handling / vault | IMPLEMENTED basics; vault NOT FOUND | `.env`, backups, keys, dumps, logs ignored (`.gitignore:1-50`); release packaging excludes `.env*` except example (`scripts/build-release-zip.ps1:62-154`); encrypted settings and masked values in services; prod deploy writes `.env` mode `660`, `APP_DEBUG=false`, runs `artisan optimize` (`release/venturex-deploy-action/action.yml:570-625`). No external vault/KMS integration found |
| Production debug posture | NOT VERIFIED locally | Deployment config sets `APP_DEBUG=false`, but live `.env` was not inspected |

## 3. Zero-trust trust boundaries

1. **Tenant boundary:** every organization may access only its own `company_id` rows.
2. **User/role boundary:** permissions and policies gate module and record access; super-admin status does not bypass tenant isolation.
3. **API boundary:** every request is authenticated and rate-limited; versioned contracts must not weaken web protections.
4. **Background job boundary:** queued work must carry the originating company context.
5. **Cache/storage boundary:** keys and file paths must include tenant identity.
6. **Webhook boundary:** Stripe events are trusted only after signature verification and idempotency checks; metadata alone never authorizes tenant access.
7. **Admin boundary:** destructive/demo/import/AI-key operations require elevated permissions and, where implemented, step-up verification.

## 4. Priority threats

| Threat | Current mitigation | Remaining work |
|---|---|---|
| Cross-tenant IDOR | `ofCompany()` on tenant queries; policies with `inCompany()`; 8-test cross-tenant suite | Completed this pass: route-level web/API customer and invoice tests; patched the two unscoped `Branch` dropdown lists and the cross-tenant RAG document count |
| Tenant context confusion | `CompanyContext` + web `SetCompanyContext`; explicit IDs accepted by `ofCompany()` | Verify API fallback and queued-job context propagation |
| Broken object authorization | Policies registered for most resources | Audit controller methods that bypass policies or accept raw IDs |
| Cache leakage | No expansion planned | Review cache-key namespace before adding new caching |
| Queue context leakage | Jobs exist with dispatches from scoped requests | Add company ID to job payloads/tests where missing |
| Mass assignment | Eloquent models with fillable fields | Verify each new/changed request uses explicit validation and safe fillable lists |
| SSRF / unsafe redirects | Stripe URL guard allowlists; open-redirect test in billing suite | Review other outbound HTTP call sites and redirect destinations |
| File upload abuse | UploadSecurityService and import validation present | Verify MIME/size/path rules on every upload endpoint |
| Secret disclosure | Git ignore, secret scan, redaction, no values in docs | Save missing webhook secret locally; rotate compromised key outside chat; consider vault/KMS |
| Billing abuse | Server-side checkout, webhook verification, entitlement-only changes | Resolve webhook secret, live/test mismatch, and production domain before E2E |
| Missing observability | In-app Error Center and basic health checks | Add centralized error tracking, queue heartbeats, and verified backup/restore procedures with owner approval |
| API abuse | `auth:sanctum`, `throttle:api`, token abilities | Wire the existing `ApiProtection` middleware into appropriate routes only after tests confirm no workflow regression |

## 5. Stripe and AppSumo integrity

- AppSumo rules remain unchanged: `1 Code = $49`, `2 Codes Stacked = $98`, `Original/Direct = $499`, max `2` codes, card-free redemption.
- Stripe add-ons are separate paid entitlements and are never unlocked by browser success callbacks.
- Cancellation and failed payment may only revoke paid layer entitlement within a bounded grace window; no CRM/sales/finance/HR/ERP deletion.
- Current status: Stripe secret `configured - live mode`; webhook secret `missing`; Price IDs `18/18 configured`.
- Blocker: resolve the live-key vs sandbox-listener mismatch and provide the production HTTPS domain before real checkout/webhook E2E. Never paste secrets into chat.

## 6. Planned security implementation order

1. Add tenant-isolation regression tests only (no application behavior change).
2. Review and patch proven unscoped queries with minimal diffs.
3. Verify role/policy enforcement on representative object routes.
4. Verify API throttling/token abilities, secure-cookie/HTTPS runtime settings, and consider wiring `ApiProtection` after regression coverage.
5. Strengthen password-reset history/session revocation and tighten CSP `unsafe-eval` only with UI-regression evidence.
6. Document secret rotation, incident response, and backup/restore procedures.
7. Add centralized error reporting, queue heartbeats, and backup automation only after owner approval/configuration.

## 7. Evidence rule

Every later security claim must cite an executed command and output. A control is reported as:

- `IMPLEMENTED` — code/config/test evidence exists and was inspected.
- `PARTIAL` — some evidence exists but coverage is incomplete.
- `NOT FOUND` — repository search found no implementation.
- `NOT VERIFIED` — requires production configuration or credentials not inspected here.
- `BLOCKED` — missing credentials/access/approval prevents verification.
- `FAILED` — executed check produced a failure.

No check is reported as passed unless it was actually run successfully.
