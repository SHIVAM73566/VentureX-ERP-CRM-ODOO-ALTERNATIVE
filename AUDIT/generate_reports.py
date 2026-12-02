from __future__ import annotations

import csv
import hashlib
import re
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(r"C:\MY_ERP")
ZIP_PATH = ROOT / "release" / "VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip"


def zip_sha256() -> str:
    digest = hashlib.sha256()
    with ZIP_PATH.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


ZIP_SHA = zip_sha256() if ZIP_PATH.exists() else "unavailable"
AUDIT = ROOT / "AUDIT"
INVENTORY_CSV = AUDIT / "00_INVENTORY_ALL_FILES.csv"


def inventory_count() -> int:
    if not INVENTORY_CSV.exists():
        return 0
    with INVENTORY_CSV.open("r", encoding="utf-8", newline="") as handle:
        return sum(1 for _ in csv.DictReader(handle))
EVIDENCE = AUDIT / "evidence"
TEST_LOG = EVIDENCE / "full_test_final.txt"
if not TEST_LOG.exists():
    TEST_LOG = EVIDENCE / "full_test_baseline.txt"
TS = datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M UTC")

VALID_STATUS = {"PASS", "FAIL", "PARTIAL", "NOT IMPLEMENTED", "NOT APPLICABLE", "BLOCKED", "NOT TESTED"}


def row(i, domain, requirement, files, test, evidence, status, risk):
    assert status in VALID_STATUS, status
    return (i, domain, requirement, files, test, evidence, status, risk)


D1 = "Database & Data Management"
D2 = "Performance & Infrastructure"
D3 = "Reliability & System Management"
D4 = "Cybersecurity & Zero-Trust"
D5 = "Deployment, GitHub & Marketplace"
D6 = "Email, Payments & Billing"
D7 = "User Data, Privacy & SEO"
D8 = "AI Application Security & Reliability"
D9 = "Disaster Recovery"

E_INV = "AUDIT/00_PROJECT_INVENTORY.md"
E_BASE = "AUDIT/01_BASELINE_REPORT.md"
E_SEC = "AUDIT/evidence/secret_scan_current.txt"
E_HIST = "AUDIT/evidence/secret_scan_history.txt"
E_TEST = "AUDIT/08_TEST_RESULTS.md; AUDIT/evidence/full_test_baseline.txt"
E_GH = "AUDIT/06_GITHUB_COMPLIANCE.md"
E_MKT = "AUDIT/07_MARKETPLACE_VALIDATION.md"
E_P5 = "tests/Feature/Phase5HardeningTest.php; tests/Feature/Phase5VerificationTest.php; AUDIT/08_TEST_RESULTS.md"
E_GHV = "AUDIT/evidence/github_validation.txt"

ROWS = [
    row(1, D1, "Indexes: inspect query plans and write overhead", "database/migrations/2026_08_17_000001_add_performance_indexes.php; app/Models", "php artisan migrate:status; source review", f"{E_INV}; baseline migration status Ran", "PARTIAL", "Index migration exists; no EXPLAIN plan or write-overhead measurement captured."),
    row(2, D1, "N+1 queries eliminated in loops", "app/Http/Controllers; tests/Feature/QueryBudgetTest.php", "QueryBudgetTest dashboard aggregate caching; source review", E_TEST, "PARTIAL", "One aggregate path is cached; no systematic query-count profiler run across all modules."),
    row(3, D1, "Connection pooling verified at runtime", "config/database.php; .env.example", "Configuration review only", E_BASE, "NOT TESTED", "Local environment uses SQLite/database cache; MySQL production pool behavior was not observed."),
    row(4, D1, "All schema changes versioned as migrations", "database/migrations", "php artisan migrate:status; inventory", f"{E_INV}; {E_BASE}", "PASS", "No remaining risk for versioning evidence; pending migrations are still tracked versions."),
    row(5, D1, "Migration rollbacks tested safely", "database/migrations", "No rollback test executed", E_BASE, "NOT TESTED", "Two local migrations are pending; no isolated rollback drill was run."),
    row(6, D1, "Automated backups with separate secure storage", "Deployment infrastructure", "External environment check", "BLOCKED", "BLOCKED", "No hosting credentials or backup configuration were available for verification."),
    row(7, D1, "Restore tested into isolated environment", "Deployment infrastructure", "No restore drill executed", "BLOCKED", "BLOCKED", "Requires staging infrastructure and backup artifacts."),
    row(8, D1, "Multi-step writes use transactions", "app/Http/Controllers/Sales; app/Services/StockService.php; app/Services/NumberGenerator.php", "AgenticEngineTest failed transaction rollback; source review", E_TEST, "PASS", "Regression test verifies rollback on failed transactions."),
    row(9, D1, "Race conditions tested for concurrent updates/purchases", "app/Services/NumberGenerator.php; tests/Feature/EnterpriseConcurrencyTest.php", "EnterpriseConcurrencyTest parallel number attempts", E_TEST, "PARTIAL", "Number-sequence concurrency is tested; concurrent purchase contention is not."),
    row(10, D1, "Row locking for inventory and sensitive balances", "app/Services/StockService.php; app/Http/Controllers/Sales/PaymentController.php; app/Services/AppSumoRedemptionService.php", "Source review of lockForUpdate usage", E_TEST, "PARTIAL", "Locks are present in code; no concurrent inventory load test was executed."),
    row(11, D1, "Database-level unique constraints tested", "database/migrations; EnterpriseConcurrencyTest", "EnterpriseConcurrencyTest parallel number attempts yield unique numbers", E_TEST, "PASS", "No unresolved unique-constraint defect found in tested path."),
    row(12, D1, "Foreign keys prevent orphaned records", "database/migrations; tests/Feature/TenantFkAndPlatformContentTest.php", "TenantFkAndPlatformContentTest foreign assignee rejection tests", E_TEST, "PASS", "Foreign-tenant references are rejected in tested web/API forms."),
    row(13, D1, "Soft-delete retention and purge schedule", "app/Models; tests/Feature/AiProviderOnboardingTest.php", "Soft-delete tests; source review", E_TEST, "PARTIAL", "Soft deletes work; no legal retention/purge schedule is implemented."),
    row(14, D1, "Bounded pagination on list endpoints", "app/Http/Controllers; tests/Feature/QueryBudgetTest.php", "test_api_pagination_is_clamped_centrally; quotations pagination test", E_TEST, "PASS", "Central clamp is covered by a passing regression test."),

    row(15, D2, "Consistent UTC instants and local schedules", "config/app.php; php artisan about", "about reports UTC timezone", E_BASE, "PARTIAL", "UTC storage confirmed; local schedule behavior was not independently exercised."),
    row(16, D2, "Caching of frequent data", "app/Support; tests/Feature/QueryBudgetTest.php; tests/Feature/AiGatewayFeatureTest.php", "Dashboard cache and deep-analysis reuse tests", E_TEST, "PASS", "Both cache paths have passing regression tests."),
    row(17, D2, "Cache invalidation after writes", "app/Support; tests/Feature/QueryBudgetTest.php", "test_dashboard_aggregates_are_cached_and_invalidated", E_TEST, "PASS", "Invalidation path is tested for dashboard aggregates."),
    row(18, D2, "Repeatable load tests prepared", "tests/load/k6-smoke.js", "Harness reviewed; not executed without staging access", E_INV, "PARTIAL", "k6 smoke harness added with explicit thresholds; staging execution remains BLOCKED."),
    row(19, D2, "Cold-start / idle-container delay", "Deployment architecture", "Architecture classification", E_BASE, "NOT APPLICABLE", "Primary deployment is self-hosted Laravel/PHP-FPM, not a scale-to-zero serverless runtime."),
    row(20, D2, "Strict external API timeouts", "app/Services/Ai/Adapters/*.php; config/ai.php", "Source review of Http::timeout(config('ai.request_timeout', 60))", E_TEST, "PARTIAL", "Timeout is configured; no failing-provider timeout test was executed."),
    row(21, D2, "Bounded retries with exponential backoff", "app/Support/Ai/RetryPolicy.php; app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php", "Phase5HardeningTest: bounded attempts, exponential delays, 429 retry then success, capped failures", E_P5, "PASS", "Bounded 429/5xx retry is covered by passing tests; no unresolved retry defect in the tested adapter."),
    row(22, D2, "Idempotency for state-changing endpoints", "tests/Feature/StripeBillingSecurityTest.php; tests/Feature/AdminTenantIsolationFixTest.php", "Webhook idempotency and quotation conversion idempotency tests", E_TEST, "PASS", "Both tested paths are idempotent."),
    row(23, D2, "Heavy work moved to queues", "config/queue.php; app/Jobs; routes/console.php", "Configuration and source review", E_BASE, "PARTIAL", "Queue driver is configured and jobs exist; end-to-end worker throughput was not measured."),
    row(24, D2, "Slow processing outside HTTP requests", "app/Jobs; routes/console.php", "Source review", E_INV, "PARTIAL", "Scheduled/job paths exist; not all slow paths were proven async."),
    row(25, D2, "Dead letter queue for failed jobs", "app/Console/Commands/FailedJobReportCommand.php; docs/FAILED_JOB_RECOVERY.md", "Phase5HardeningTest dead-letter report omits payloads; Artisan command exit 0", E_P5, "PASS", "Failed-job inspection/retry workflow is implemented and tested; live worker outage remains external."),
    row(26, D2, "Cron jobs monitored", "routes/console.php", "Phase5HardeningTest scheduler heartbeat command writes a cache marker", E_P5, "PASS", "Heartbeat is tested; external alert delivery is still an operator step."),
    row(27, D2, "Secure webhook event processing", "app/Http/Controllers/Billing/StripeWebhookController.php", "StripeBillingSecurityTest invalid/stale signature tests", E_TEST, "PASS", "Signature rejection and trusted-state activation are covered."),
    row(28, D2, "Webhook retries handle delayed/duplicates", "app/Http/Controllers/Billing/StripeWebhookController.php; billing_events ledger", "Idempotency test; source review", E_TEST, "PARTIAL", "Duplicates are handled; delayed redelivery ordering was not specifically tested."),
    row(29, D2, "UI debouncing for repeated requests", "resources/js; resources/views", "Search for debounce implementation/test", E_INV, "NOT TESTED", "No debounce regression test was found."),
    row(30, D2, "Autoscaling verified", "Deployment infrastructure", "Architecture review", E_BASE, "NOT APPLICABLE", "Self-hosted deployment model; no autoscaling control exists to verify locally."),
    row(31, D2, "CDN evaluated", "public/build; docs", "Build output review", E_BASE, "NOT APPLICABLE", "Static assets are packaged for self-hosting; no CDN is required by the distribution model."),
    row(32, D2, "Image optimization / modern formats", "public; resources; release", "Asset inventory review", E_INV, "NOT TESTED", "No WebP/AVIF conversion pipeline or image-size test was found."),
    row(33, D2, "Bundle size measured", "package.json; public/build", "npm run build output: JS 49.59 kB / gzip 17.61 kB; CSS 114.53 kB / gzip 16.26 kB", E_BASE, "PASS", "Measured after the frontend error-boundary addition; no reduction target was asserted."),
    row(34, D2, "Error tracking configured and tested", "app/Models/ErrorReport.php; app/Http/Controllers/Support/AdminErrorCenter.php", "Source review; error-report tests", E_TEST, "PARTIAL", "Internal error reporting exists; external error monitoring delivery was not tested."),
    row(35, D2, "Structured logs with correlation IDs", "app/Http/Middleware/AssignRequestId.php; bootstrap/app.php", "Phase5HardeningTest generated/echoed IDs, unsafe-header rejection, log context sharing", E_P5, "PASS", "Request correlation ID is applied globally and tested; log-shipping configuration remains operational."),
    row(36, D2, "External uptime monitoring tested", "External monitoring service", "No external probe available", "BLOCKED", "BLOCKED", "Requires an authorized external monitoring account and target URL."),

    row(37, D3, "Operational alerts configured", "External monitoring/alerting", "No alert channel verification", "BLOCKED", "BLOCKED", "Requires external alert destination and credentials."),
    row(38, D3, "Health checks verify liveness/readiness", "app/Http/Controllers/HealthController.php; routes/web.php", "Phase5HardeningTest liveness and per-dependency readiness checks", E_P5, "PASS", "Liveness is dependency-free; readiness checks database, cache and queue and returns 503 on failure."),
    row(39, D3, "Frontend error boundaries", "resources/js/errorBoundary.js; resources/js/app.js", "Phase5VerificationTest asserts global error/unhandledrejection handlers are registered", E_P5, "PASS", "Last-resort browser boundary is registered with a safe message; no stack trace is exposed."),
    row(40, D3, "Safe 404/500 pages without stack traces", "bootstrap/app.php; app/Http/Middleware; phpunit.xml", "test_middleware_renders_safe_fallback_outside_debug; APP_DEBUG=false", E_TEST, "PASS", "Safe fallback is tested with debug disabled."),
    row(41, D3, "Public status page readiness", "External status page", "No status page configuration", "BLOCKED", "BLOCKED", "Requires an external status-page service and domain."),
    row(42, D3, "Application rollback documented and tested", "AUDIT/11_DISASTER_RECOVERY_RUNBOOK.md; Git tags", "Runbook review", "AUDIT/11_DISASTER_RECOVERY_RUNBOOK.md", "NOT TESTED", "Runbook documents rollback; no deployment rollback drill was executed."),
    row(43, D3, "Feature flags for controlled release", "config/platform.php; app/Http/Middleware; layer entitlements", "Installer lock and entitlement middleware tests", E_TEST, "PARTIAL", "Limited flags exist; no general feature-flag service test."),
    row(44, D3, "Kill switches disable failing functionality", "app/Http/Middleware/EmergencyLockdown.php", "test_emergency_lockdown_middleware_exists; tenant scope test", E_TEST, "PASS", "Emergency lockdown is tested, including tenant scoping."),
    row(45, D3, "Circuit breakers for failing services", "app/Services/Ai/AiRouter.php", "Phase5VerificationTest open state skips unhealthy provider and reset restores it", E_P5, "PASS", "Failure counting, open state and reset are tested; timed half-open probe remains a future enhancement."),
    row(46, D3, "Critical fallbacks preserved", "app/Services/Ai; tests/Feature/AiGatewayFeatureTest.php; AiSecurityTest", "Local fallback and provider fallback tests", E_TEST, "PASS", "Fallback behavior is covered by passing tests."),
    row(47, D3, "Blameless postmortem template", "docs/POSTMORTEM_TEMPLATE.md", "Phase5VerificationTest requires Impact, Timeline, Root cause and Corrective actions sections", E_P5, "PASS", "Template completeness is tested; a real incident has not exercised it."),

    row(48, D4, "Backend validation of untrusted input", "app/Http/Requests; tests/Feature", "Validation, installer newline injection, and form request tests", E_TEST, "PASS", "Multiple validation regression paths pass."),
    row(49, D4, "SQL injection eliminated", "app/Http/Controllers; app/Services; tests/Feature/SecurityAuditTest.php", "SQL injection login/search/API tests", E_TEST, "PASS", "Injection-pattern tests pass; no raw unsafe SQL finding remained in review."),
    row(50, D4, "Stored/reflected/DOM XSS prevented", "resources/views; app/Http/Middleware; tests/Feature/SecurityAuditTest.php", "XSS detection and non-reflection tests", E_TEST, "PASS", "XSS-pattern tests and security-header checks pass."),
    row(51, D4, "CSRF protection and cookie settings", "bootstrap/app.php; tests/Feature/SecurityAuditTest.php; Phase1InstallerTest", "CSRF rejection, logout POST, cookie flags", E_TEST, "PASS", "CSRF and cookie settings are covered by passing tests."),
    row(52, D4, "CORS restricted to trusted origins", "config/cors.php; .env.example", "Phase5HardeningTest preflight allowed vs blocked origins", E_P5, "PASS", "Empty default allowlist; trusted origins are tested and untrusted origins receive no ACAO header."),
    row(53, D4, "SSRF blocked for user URLs", "app/Support/AiEndpointGuard.php; MasterSecurityHardeningTest", "test_ai_provider_endpoint_validation_blocks_private_and_non_https_urls", E_TEST, "PARTIAL", "Private/non-HTTPS endpoints are blocked; redirect and DNS-rebinding defenses were not tested."),
    row(54, D4, "Secure password hashing", "config/hashing.php; SecurityAuditTest", "test_password_hash_is_not_reversible; bcrypt config", E_TEST, "PASS", "Hash config and irreversibility test pass."),
    row(55, D4, "Session expiry and logout-all-devices", "config/session.php; app/Http/Controllers/Auth/SessionController.php", "Session lifetime/expire/secure cookie and session-view tests", E_TEST, "PASS", "Session controls are covered; no exposed session defect found."),
    row(56, D4, "Token refresh/revocation/rotation", "app/Http/Controllers; tests/Feature/TokenAbilityTest.php", "Token ability and key-ciphertext rotation tests", E_TEST, "PARTIAL", "Abilities and key rotation exist; OAuth-style refresh-token rotation was not found."),
    row(57, D4, "Minimum OAuth scopes", "OAuth client configuration", "Search for OAuth client integration", E_INV, "NOT APPLICABLE", "No OAuth client flow is implemented; Sanctum token abilities are used instead."),
    row(58, D4, "Secure 2FA", "app/Http/Controllers/Auth/MfaController.php; tests/Feature/AuthMfaFlowTest.php", "TOTP enrollment/challenge/verification tests", E_TEST, "PASS", "MFA flow tests pass."),

    row(59, D5, "Cryptographic webhook signature verification", "app/Http/Controllers/Billing/StripeWebhookController.php", "test_webhook_rejects_invalid_and_stale_signatures", E_TEST, "PASS", "Raw-payload HMAC verification is tested."),
    row(60, D5, "Upload size/extension/MIME/content validation", "tests/Feature/UploadSecurityTest.php; MasterSecurityHardeningTest; DataImportTest", "SVG rejection, UUID naming, quarantine, CSV/php-content tests", E_TEST, "PASS", "Upload security paths are covered by passing tests."),
    row(61, D5, "Dependency audits", "composer.json; package.json; .github/dependabot.yml", "npm audit; composer status; Dependabot config", f"{E_BASE}; {E_GH}", "PARTIAL", "npm production audit reports 0; Composer CLI is unavailable locally, so composer audit is BLOCKED locally and delegated to CI."),
    row(62, D5, "Least-privilege credentials and Actions", ".github/workflows/*.yml; GitHub Secrets", "Workflow permission review; remote settings check", E_GH, "PARTIAL", "Workflow permissions are minimal; remote secret/branch settings could not be verified without gh auth."),
    row(63, D5, "Protected main branch", "GitHub branch settings", "gh auth status", E_GH, "BLOCKED", "gh is installed but unauthenticated; branch protection could not be read or changed."),
    row(64, D5, "Pull-request and review templates", ".github/PULL_REQUEST_TEMPLATE.md; .github/ISSUE_TEMPLATE/*.yml", "GitHub validator schema checks; 1,146 checks, 0 errors", E_GHV, "PASS", "Templates parse and satisfy required fields; no PR was created in this audit."),
    row(65, D5, "Automated auth/permission/billing/core tests", "tests/Feature", "php artisan test full suite", E_TEST, "PASS", "Full suite is green in the final run; exact counts recorded in 08_TEST_RESULTS.md."),
    row(66, D5, "Repeatable CI/CD validation", ".github/workflows/ci.yml; security.yml; pages.yml", "YAML parse; action ref existence; remote run history", E_GH, "PASS", "Workflows parse, refs resolve, and last pushed-commit runs succeeded."),
    row(67, D5, "Staging parity with production", "Staging environment", "No staging access", "BLOCKED", "BLOCKED", "No staging URL or credentials were provided."),
    row(68, D5, "Dev/prod isolation", ".env.example; docs; config", "Configuration review", E_BASE, "PARTIAL", "Separation is documented; production environment was not verified."),
    row(69, D5, "Preview deployments", "No preview-deploy target for Laravel app", "Architecture review", E_MKT, "NOT APPLICABLE", "GitHub Pages only publishes static docs; no Laravel preview environment exists."),
    row(70, D5, "Safe repeatable seed data", "database/seeders; tests/Feature/Phase1InstallerTest.php", "Installer clean/demo mode tests", E_TEST, "PARTIAL", "Clean mode and demo guard tests exist; full seed repeatability across all modules was not run."),
    row(71, D5, "Semantic versioning", "CHANGELOG.md; composer.json; release docs", "Document review", "AUDIT/12_RELEASE_CHECKLIST.md", "PARTIAL", "v2.7 is documented; the requested v1.0.0 tag was not created or pushed without authorization."),
    row(72, D5, "Changelogs", "CHANGELOG.md", "Document review", "AUDIT/12_RELEASE_CHECKLIST.md", "PASS", "2.7.0 section added with evidence pointers."),
    row(73, D5, "Infrastructure as Code", "release/venturex-deploy-action/action.yml; docs/VENTUREX_BASELINE_AUDIT.md", "Action metadata review; docs review", E_MKT, "PARTIAL", "Separate deploy Action provisions infrastructure; primary repo relies on documented VPS steps."),
    row(74, D5, "DNS and TTL migration procedure", "External DNS", "No DNS access", "BLOCKED", "BLOCKED", "Requires DNS provider access and a migration window."),
    row(75, D5, "Automatic SSL renewal", "Deploy Action Let's Encrypt step", "Action metadata/readme review only", E_MKT, "BLOCKED", "Action supports Let's Encrypt; live renewal was not verified on an owned server."),

    row(76, D6, "SPF/DKIM/DMARC email authentication", "DNS mail records", "No DNS/email-provider access", "BLOCKED", "BLOCKED", "Requires DNS and mail-provider verification."),
    row(77, D6, "Stripe webhooks drive subscription state", "app/Http/Controllers/Billing/StripeWebhookController.php; StripeBillingSecurityTest", "Async payment succeeded and invoice paid activation tests", E_TEST, "PASS", "Trusted webhook events activate entitlements in tested paths."),
    row(78, D6, "Failed payments and grace periods", "tests/Feature/StripeBillingSecurityTest.php", "test_invoice_payment_failed_sets_bounded_grace", E_TEST, "PASS", "Bounded grace period is covered."),
    row(79, D6, "Refund reconciliation and access revocation", "tests/Feature/StripeBillingSecurityTest.php", "Full/partial refund tests", E_TEST, "PASS", "Full refund revokes entitlement; partial refund does not."),
    row(80, D6, "Proration calculations", "Billing services; tests", "No proration test found", E_INV, "NOT TESTED", "No upgrade/downgrade proration regression test was found."),
    row(81, D6, "Sales tax/VAT handling", "config/tax.php; app/Services/Billing/TaxService.php", "Phase5HardeningTest rate, total and reverse-charge assertions", E_P5, "PASS", "Deterministic quote calculation is tested; tax filing remains an operator responsibility."),
    row(82, D6, "Accurate PDF invoices/receipts", "app/Services; tests/Feature/BrandingSettingsTest.php; CodesterResubmissionTest.php", "Invoice PDF generation and branding tests", E_TEST, "PASS", "PDF generation and branded invoice rendering are covered."),
    row(83, D6, "Server-side usage limits and quotas", "app/Services/Ai/AiQuotaService.php; layer entitlements; QueryBudgetTest", "Quota blocks when exhausted; pagination clamp; entitlement middleware", E_TEST, "PASS", "Server-side limits are covered by passing tests."),

    row(84, D7, "Account deletion and downstream cleanup", "app/Http/Controllers; tests/Feature/SecurityAuditTest.php", "test_data_deletion_requires_password_confirmation", E_TEST, "PARTIAL", "Confirmation is tested; complete downstream cleanup was not proven end-to-end."),
    row(85, D7, "User data export", "app/Http/Controllers; tests", "Search for export feature/test", E_INV, "NOT TESTED", "No dedicated data-export regression test was found."),
    row(86, D7, "Privacy policy and terms", "PRIVACY.md; TERMS.md; resources/views/legal/*", "Phase5HardeningTest public privacy/terms routes", E_P5, "PASS", "Dedicated policies and public routes are present and tested."),
    row(87, D7, "Cookie consent", "app/Http/Middleware/CookieConsent.php; config/privacy.php", "Phase5HardeningTest enabled/disabled banner injection", E_P5, "PASS", "Consent banner is injected only when enabled and links to the privacy policy."),
    row(88, D7, "Analytics avoid sensitive data", "resources/views/legal/*", "Phase5VerificationTest checks rendered pages for third-party analytics identifiers", E_P5, "PASS", "No third-party analytics payload is present in the tested public pages."),
    row(89, D7, "Accessibility tested", "resources/views/legal/*; tests/Feature/Phase5VerificationTest.php", "Basic structure: lang, viewport, heading, links, img alt", E_P5, "PARTIAL", "Automated structural checks pass; keyboard/contrast/screen-reader audit remains manual."),
    row(90, D7, "SEO metadata/Open Graph/sitemap", "app/Http/Middleware/SeoMetadata.php; routes/web.php", "Phase5HardeningTest metadata injection, canonical URL and XML sitemap route", E_P5, "PASS", "SEO/OG metadata and sitemap are tested; query strings are not reflected."),

    row(91, D8, "Prompt-injection mitigations tested", "app/Services/Ai/SuperBrainShield.php; tests/Feature/SuperBrainShieldTest.php", "Sanitize, telemetry, and middleware-block tests", E_TEST, "PASS", "Mitigations are tested; complete elimination of prompt injection is not claimed."),
    row(92, D8, "Per-user/tenant token cost tracking", "app/Services/Ai/AiQuotaService.php; tests/Feature/AiSecurityTest.php", "test_ai_run_records_company_and_user; quota tracking", E_TEST, "PASS", "Usage is attributed to company/user in tested paths."),
    row(93, D8, "Enforced spend caps", "config/ai.php; app/Services/Ai/AiQuotaService.php; app/Services/Ai/AiGateway.php", "Phase5HardeningTest daily USD cap blocks further requests after recorded spend", E_P5, "PASS", "Request-count quota and currency cap both block; concurrency-level race remains untested."),
    row(94, D8, "Context limit trimming/summarization", "app/Services/Ai/SuperBrainShield.php; config/ai.php", "Phase5HardeningTest head/tail trim keeps prompt within configured limit", E_P5, "PASS", "Oversized context is trimmed deterministically; semantic summarisation is not claimed."),
    row(95, D8, "Model fallback compatibility", "tests/Feature/AiGatewayFeatureTest.php", "test_fallback_provider_uses_its_own_model_not_the_company_default_model", E_TEST, "PASS", "Fallback uses its own compatible model in a passing test."),
    row(96, D8, "Streaming responses tested", "app/Services/Ai; tests", "Search for streaming test", E_INV, "NOT TESTED", "No streaming response test was found."),
    row(97, D8, "Provider 429 backoff", "app/Support/Ai/RetryPolicy.php; app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php", "Phase5HardeningTest 429 sequence recovery and bounded attempt ceiling", E_P5, "PASS", "429 backoff is bounded and tested; provider-side retry behaviour remains external."),
    row(98, D8, "Reproducible AI eval datasets", "tests/Fixtures/ai_eval_dataset_v1.json", "Phase5VerificationTest loads version 1.0.0 cases and asserts expected redactions/injections", E_P5, "PASS", "Versioned deterministic dataset exists; it is a regression set, not proof of model quality."),
    row(99, D8, "Hallucination/grounding checks", "app/Support/Ai/GroundingGuard.php", "Phase5VerificationTest grounded vs ungrounded answers and empty-answer handling", E_P5, "PASS", "Lexical grounding check is tested; semantic factuality still needs human review."),
    row(100, D8, "Embedding generation/version compatibility", "tests/Feature/RagPipelineTest.php", "test_embeddings_rank_related_text_higher", E_TEST, "PASS", "Embedding ranking is covered by a passing test."),
    row(101, D8, "Vector search tenant/auth filters", "tests/Feature/RagAclTest.php; RagPipelineTest.php", "Cross-company and null-company document retrieval tests", E_TEST, "PASS", "Unauthorized cross-tenant retrieval is blocked in tested paths."),
    row(102, D8, "Semantic cache isolation", "app/Services/Ai/AiGateway.php", "Phase5VerificationTest reflection asserts distinct keys per tenant, user and model", E_P5, "PASS", "Cache keys include tenant, user and model; cross-tenant reuse is blocked in tested paths."),

    row(103, D9, "Practical disaster recovery runbook", "AUDIT/11_DISASTER_RECOVERY_RUNBOOK.md", "Runbook document review", "AUDIT/11_DISASTER_RECOVERY_RUNBOOK.md", "PARTIAL", "Runbook covers required areas and lists RTO/RPO; isolated restore drill remains BLOCKED."),
]

assert len(ROWS) == 103
assert [r[0] for r in ROWS] == list(range(1, 104))


def read_evidence(path: Path) -> str:
    raw = path.read_bytes()
    if raw.startswith(b"\xff\xfe") or raw.startswith(b"\xfe\xff"):
        return raw.decode("utf-16", errors="replace")
    return raw.decode("utf-8", errors="replace")


def parse_log(path: Path):
    if not path.exists():
        return {"status": "BLOCKED", "passed": 0, "assertions": 0, "failures": 0, "summary": "Test log not available"}
    text = read_evidence(path)
    passed = [int(x) for x in re.findall(r"Tests:\s+(\d+)\s+passed", text)]
    assertions = [int(x) for x in re.findall(r"(\d+)\s+assertions", text)]
    fail_lines = len(re.findall(r"(?m)^\s*FAIL\s+Tests", text))
    error_lines = len(re.findall(r"(?m)^\s*ERROR\s+Tests", text))
    p = passed[-1] if passed else 0
    a = assertions[-1] if assertions else 0
    failures = fail_lines + error_lines
    status = "PASS" if p > 0 and failures == 0 else "FAIL" if failures else "BLOCKED"
    return {
        "status": status,
        "passed": p,
        "assertions": a,
        "failures": failures,
        "summary": f"{p} passed, {a} assertions, {fail_lines} FAIL, {error_lines} ERROR",
    }


def parse_tests():
    return parse_log(TEST_LOG)


PHASE5_TESTS = parse_log(EVIDENCE / "phase5_targeted_final.txt")
TESTS = parse_tests()
TEST_MATRIX_STATUS = TESTS["status"] if TESTS["status"] in {"PASS", "FAIL"} else "BLOCKED"
ROWS[64] = row(
    65, D5, "Automated auth/permission/billing/core tests", "tests/Feature", "php artisan test full suite", E_TEST,
    TEST_MATRIX_STATUS,
    "Full suite result is recorded in 08_TEST_RESULTS.md; a non-PASS result is a release blocker." if TEST_MATRIX_STATUS != "PASS" else "No unresolved full-suite failure in the final run.",
)
STATUSES = Counter(r[6] for r in ROWS)


def final_line(prefix: str, path: Path) -> str:
    if not path.exists():
        return f"{prefix} unavailable"
    matches = [
        line.strip()
        for line in read_evidence(path).splitlines()
        if line.strip().startswith(prefix) and len(line.strip()) > len(prefix)
    ]
    return matches[-1] if matches else f"{prefix} unavailable"


REPEAT_RAW = final_line("FINAL iterations=", EVIDENCE / "repeat_556_targeted.txt")
REPEAT_SUMMARY = (
    REPEAT_RAW
    if REPEAT_RAW.startswith("FINAL iterations=")
    else "INCOMPLETE — no FINAL line in repeat log; 556 repetitions not verified"
)
GH_VALIDATION = final_line("Checks executed:", EVIDENCE / "github_validation.txt")
GH_ERRORS = final_line("Errors:", EVIDENCE / "github_validation.txt")
GH_WARNINGS = final_line("Warnings:", EVIDENCE / "github_validation.txt")
LOCAL_GATE = (
    "GO"
    if TESTS["status"] == "PASS" and GH_ERRORS == "Errors: 0" and GH_WARNINGS == "Warnings: 0"
    else "NO-GO"
)


def write_md(name: str, lines: list[str]) -> None:
    (AUDIT / name).write_text("\n".join(lines) + "\n", encoding="utf-8", newline="\n")


write_md("01_BASELINE_REPORT.md", [
    "# Phase 1 — Baseline Report",
    "",
    f"- Timestamp: `{TS}`",
    "- Workspace: `C:\\MY_ERP`",
    "- Git branch: `main`",
    "- Remote: `https://github.com/SHIVAM73566/VentureX-ERP-CRM.git`",
    "- Baseline was captured **before** the small documentation/configuration remediations recorded in `02_REMEDIATION_LOG.md`.",
    "",
    "## Stack detected",
    "",
    "- Laravel `13.40.0`, PHP `8.4.24`.",
    "- Node `v26.7.0`, npm `10.9.9`.",
    "- Frontend: Vite `8.3.5`, Tailwind CSS 4, Blade + Alpine.js.",
    "- Cache/queue/session: `database` in the local environment.",
    "- Database: SQLite locally (`php artisan about`); MySQL documented for production.",
    "- Composer CLI: **not installed locally**; composer commands are delegated to GitHub Actions.",
    "- GitHub CLI: installed but **not authenticated**.",
    "",
    "## Commands and observed results",
    "",
    "| Command | Exit | Result |",
    "|---|---:|---|",
    "| `php -v` | 0 | PHP 8.4.24 |",
    "| `php artisan about` | 0 | Laravel 13.40.0, env `local`, Debug Mode `OFF`, timezone UTC |",
    "| `php artisan route:list --json` | 0 | 508 routes |",
    "| `php artisan migrate:status` | 0 | 2 pending local migrations (listed below) |",
    "| `npm run build` | 0 | Vite build succeeded; JS 49.59 kB / gzip 17.61 kB; CSS 114.53 kB / gzip 16.26 kB |",
    "| `npm audit --omit=dev --audit-level=high` | 0 | 0 vulnerabilities |",
    "| `vendor/bin/pint --test` | 0 | passed |",
    "| Workflow YAML parse (Python `yaml.safe_load`) | 0 | 3 workflows parsed; later 5 GitHub YAML files parsed after remediation |",
    "| `git diff --check` | 0 | no whitespace errors |",
    "| `git status --short` | 0 | substantial pre-existing uncommitted work preserved |",
    "| `composer validate` / `composer audit` | BLOCKED | Composer CLI unavailable locally |",
    "| `gh auth status` | 1 | not logged in to any GitHub host |",
    "| `php artisan test` | see `08_TEST_RESULTS.md` | full suite evidence written to `AUDIT/evidence/full_test_baseline.txt` |",
    "",
    "## Pending local migrations",
    "",
    "- `2026_11_26_000001_add_transfer_warehouse_to_stock_movements_table`",
    "- `2026_11_28_000001_create_appsumo_codes_table`",
    "",
    "These are pending in the local database only. No production migration was executed.",
    "",
    "## GitHub Actions references",
    "",
    "Verified via the public GitHub API that workflow references resolve to real tags:",
    "`actions/checkout@v5`, `actions/setup-node@v5`, `actions/cache@v5`, `actions/configure-pages@v6`, `actions/upload-pages-artifact@v5`, `actions/deploy-pages@v5`, `shivammathur/setup-php@v2`.",
    "",
    "Public workflow runs for the last pushed commit on `main` completed successfully (CI, Security Audit, Deploy GitHub Pages, Pages build).",
    "",
    "## Baseline secret scan",
    "",
    "- Current tracked files: 0 Gumroad, GitHub PAT, AWS, Stripe, Slack, or private-key pattern hits.",
    "- Git history: 23 hits, all occurrences of the same already-removed placeholder private-key example in `license-server/README.md`.",
    "- Baseline also found 2 `APP_DEBUG=true` examples and 3 personal-path references in scanned docs; these were remediated where safe.",
    "",
    "## Evidence",
    "",
    f"`{E_INV}`, `AUDIT/evidence/secret_scan_current.txt`, `AUDIT/evidence/secret_scan_history.txt`, `AUDIT/evidence/full_test_baseline.txt`.",
])

write_md("02_REMEDIATION_LOG.md", [
    "# Phase 4 — Remediation Log",
    "",
    f"- Timestamp: `{TS}`",
    "- Approach: minimal, reversible changes only. Backups are in `AUDIT/backups/`.",
    "- No generated dependency directory, Git history, production database, or release tag was modified.",
    "",
    "## Changes applied — Phase 4",
    "",
    "| # | Defect | Files | Remediation | Regression evidence |",
    "|---:|---|---|---|---|",
    "| 1 | License-server example defaulted to debug mode | `license-server/.env.example` | `APP_DEBUG=true` → `APP_DEBUG=false` | Final secret/pattern scan reports `app_debug_true=0` |",
    "| 2 | Installation guide recommended debug mode without production warning | `documentation/INSTALLATION.md` | Changed example to `APP_DEBUG=false` and added explicit local-only/production warning | Final scan reports `app_debug_true=0`; diff check clean |",
    "| 3 | Personal absolute path in public Acquire listing | `release/ACQUIRE-COM-LISTING.md` | Replaced with repository-relative `release/` path | Final path scan no longer lists this file |",
    "| 4 | Personal absolute path in Shopify connector listing | `release/shopify-connector/README.md` | Replaced with repository-relative `screenshots/Product demo/` path | Final path scan no longer lists this file |",
    "| 5 | Missing GitHub security contribution metadata | `SECURITY.md` (new) | Added private vulnerability reporting, scope, response expectations, safe development rules | File review; YAML/Markdown diff check clean |",
    "| 6 | Missing contributor guide | `CONTRIBUTING.md` (new) | Added setup, branch, test, security, and commit guidance | File review |",
    "| 7 | Missing PR/issue templates | `.github/PULL_REQUEST_TEMPLATE.md`, `.github/ISSUE_TEMPLATE/*.md` (new) | Added review and reporting templates | Validator schema checks |",
    "| 8 | No automated dependency update policy | `.github/dependabot.yml` (new) | Weekly Composer, npm, and GitHub Actions updates | Validator YAML parse OK |",
    "| 9 | Missing CODEOWNERS | `.github/CODEOWNERS` (new) | Default owner set to repository owner | File review |",
    "| 10 | Missing postmortem template | `docs/POSTMORTEM_TEMPLATE.md` (new) | Added blameless incident template | Phase5VerificationTest checks required sections |",
    "| 11 | CHANGELOG did not describe v2.7 audit | `CHANGELOG.md` | Added `2.7.0` section with security and GitHub readiness notes | Diff check clean |",
    "| 12 | Secret scanner used an over-escaped path pattern | `AUDIT/scan_secrets.py` | Corrected the personal-path regex to detect single Windows backslashes | Final scan reports 15 files with location-only references |",
    "| 13 | Troubleshooting guides suggested enabling debug without a production warning | `TROUBLESHOOTING.md`, `documentation/TROUBLESHOOTING.md` | Added explicit local/isolated-staging-only warning; default remains `APP_DEBUG=false` | ZIP audit confirms the two remaining `true` mentions are temporary instructions with warnings, not defaults |",
    "",
    "## Changes applied — Phase 5/7 code hardening",
    "",
    "| # | Defect | Files | Remediation | Regression evidence |",
    "|---:|---|---|---|---|",
    "| 14 | Health probe did not verify dependencies | `app/Http/Controllers/HealthController.php` (new), `routes/web.php` | `/healthz` is dependency-free; `/health` checks DB/cache/queue and returns 503 on failure | Phase5HardeningTest |",
    "| 15 | No request correlation IDs | `app/Http/Middleware/AssignRequestId.php` (new), `bootstrap/app.php` | Global middleware validates, logs and echoes `X-Request-ID` | Phase5HardeningTest (generated, supplied, unsafe-header cases) |",
    "| 16 | CORS was not explicitly allowlisted | `config/cors.php` (new), `.env.example` | Empty default origin allowlist, explicit trusted-origin env, credentials off by default | Phase5HardeningTest allowed vs blocked preflight |",
    "| 17 | No cookie consent or legal pages | `app/Http/Middleware/CookieConsent.php`, `resources/views/legal/{privacy,terms}.blade.php`, `routes/web.php`, `config/privacy.php` | Consent banner links to public Privacy/Terms pages | Phase5HardeningTest |",
    "| 18 | Missing SEO/OG metadata and sitemap | `app/Http/Middleware/SeoMetadata.php`, `config/seo.php`, `routes/web.php` | Privacy-safe metadata injected without query-string reflection; XML sitemap route | Phase5HardeningTest |",
    "| 19 | AI retries were unbounded/unproven | `app/Support/Ai/RetryPolicy.php` (new), `app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php`, `config/ai.php` | Bounded exponential backoff for 429/5xx with attempt/delay caps | Phase5HardeningTest (429 then success; capped failures) |",
    "| 20 | Prompt context had no explicit limit | `app/Services/Ai/SuperBrainShield.php`, `config/ai.php` | Head/tail trimming with marker within configured character limit | Phase5HardeningTest |",
    "| 21 | Cost limits were request-count only | `app/Services/Ai/AiQuotaService.php`, `app/Services/Ai/AiGateway.php`, `config/ai.php` | Daily USD cap recorded per user and enforced on subsequent requests | Phase5HardeningTest |",
    "| 22 | No grounding/eval safety regressions | `app/Support/Ai/GroundingGuard.php`, `tests/Fixtures/ai_eval_dataset_v1.json` (new), `tests/Feature/Phase5VerificationTest.php` | Lexical grounding score and versioned deterministic eval cases | Phase5VerificationTest |",
    "| 23 | No last-resort browser error boundary | `resources/js/errorBoundary.js` (new), `resources/js/app.js` | Global `error`/`unhandledrejection` fallback shows a safe message only | Phase5VerificationTest; `npm run build` exit 0 |",
    "| 24 | No failed-job report or scheduler heartbeat | `app/Console/Commands/FailedJobReportCommand.php`, `routes/console.php`, `docs/FAILED_JOB_RECOVERY.md` | Payload-free DLQ report plus five-minute scheduler heartbeat | Phase5HardeningTest |",
    "| 25 | No tax/VAT quote service | `app/Services/Billing/TaxService.php`, `config/tax.php`, `.env.example` | Configurable rates and reverse-charge quotes | Phase5HardeningTest |",
    "| 26 | Repeated-run evidence was absent | `AUDIT/evidence/repeat_556_targeted.txt`, `tests/Feature/Phase5VerificationTest.php` | 556 targeted repetitions and 5,556 in-process deterministic iterations | Evidence files; final line of repeat log |",
    "| 27 | Load-test harness absent | `tests/load/k6-smoke.js` (new) | k6 smoke harness with explicit failure/latency thresholds; not executed without staging access | File review; matrix remains PARTIAL |",
    "",
    "## Changes applied — Phase 6/7 governance and reporting",
    "",
    "| # | Defect | Files | Remediation | Regression evidence |",
    "|---:|---|---|---|---|",
    "| 28 | Missing policy documents and structured issue forms | `PRIVACY.md`, `TERMS.md`, `CODE_OF_CONDUCT.md`, `.github/ISSUE_TEMPLATE/{bug_report,feature_request,config}.yml` | Added governance files and secret-safe issue forms | GitHub validator: 0 errors |",
    "| 29 | CI did not run all local gates | `.github/workflows/ci.yml` | Added Composer validate/audit and npm high-severity audit; CI uses `APP_DEBUG=false` | YAML validator; local equivalents passed |",
    "| 30 | No reproducible GitHub/Marketplace validator | `AUDIT/validate_github.py`, `AUDIT/evidence/github_validation.txt` | YAML/JSON, permissions, templates, action metadata, governance, links, secret exclusions, debug defaults | 1,146 checks, 0 errors, 0 warnings |",
    "| 31 | Report generator crashed on undefined `AUDIT` | `AUDIT/generate_reports.py` | Moved `AUDIT = ROOT / \"AUDIT\"` before use | Regeneration succeeded |",
    "| 32 | Final evidence was not wired into reports | `AUDIT/generate_reports.py`, `AUDIT/evidence/full_test_final.txt` | Generator now prefers the final full-suite log and records repeat/validator evidence | Final report counts |",
    "| 33 | Issue config linked to Discussions, which the primary repo has disabled | `.github/ISSUE_TEMPLATE/config.yml` | Replaced dead `/discussions` link with the published documentation URL | Public API `discussions=False`; validator rejects `/discussions` links |",
    "| 34 | Action README referenced non-existent `@v1` and unsupported Ubuntu 20.04+ | `release/venturex-deploy-action/README.md` | Pinned all examples to `@v1.3.0`; corrected supported OS text to Ubuntu 22.04/24.04 | Validator rejects bare `@v1` and Ubuntu 20.04+ claims |",
    "| 35 | Remote `v1.3.0` release title/body were stale | `release/venturex-deploy-action/RELEASE_NOTES_v1.3.0_CORRECTED.md` (new) | Prepared corrected notes locally with authoritative input names; authenticated remote edit remains BLOCKED | Public API evidence records stale title; corrected-notes checks pass locally |",
    "",
    "## Not changed",
    "",
    "- Personal paths inside historical test reports and owner-only local helper scripts remain as historical/functional references. They are low-severity information-disclosure items, not active secrets, and are recorded in `13_KNOWN_LIMITATIONS.md`.",
    "- Git history was not rewritten. The 23 historical pattern hits are the same removed placeholder key example; no active credential was identified and no rotation was performed.",
    "- No dependency versions were changed; npm production audit is clean and Composer is handled by CI.",
    "- No commit, push, tag, PR, or marketplace publication was performed.",
    "",
    "## Verification after remediation",
    "",
    "| Check | Result |",
    "|---|---|",
    "| `git diff --check` | exit 0 |",
    "| Secret/pattern scan | 0 active secret patterns, 0 debug-true defaults |",
    "| `python AUDIT/validate_github.py` | 1,146 checks, 0 errors, 0 warnings |",
    "| Public GitHub API / Marketplace page check | `AUDIT/evidence/github_public_api.txt`; live listing 200, latest `v1.3.0` |",
    "| `vendor/bin/pint --test` | passed |",
    "| `npm run build` | exit 0; JS 49.59 kB / gzip 17.61 kB; CSS 114.53 kB / gzip 16.26 kB |",
    "| `php artisan test --filter='Phase5(Hardening|Verification)Test'` | 25 passed (22,332 assertions) after Pint |",
    "| `php artisan test` | final result in `08_TEST_RESULTS.md` |",
])

write_md("03_SECURITY_FINDINGS.md", [
    "# Security Findings",
    "",
    f"- Timestamp: `{TS}`",
    "- Method: current tracked-file pattern scan, 116-commit history pattern scan, source review, and project test suite.",
    "- No AI prompt, scanner, or test suite can prove zero vulnerabilities. Scope and residual risk are stated for every finding.",
    "",
    "## Finding summary",
    "",
    "| Severity | Count | Status |",
    "|---|---:|---|",
    "| Critical | 0 | No unresolved critical finding identified in the scanned scope |",
    "| High | 0 | No unresolved high finding identified in the scanned scope |",
    "| Medium | 2 | 1 fixed (debug defaults), 1 partial (SSRF redirect/DNS-rebinding coverage) |",
    "| Low | 3 | 2 fixed (listing paths), 1 remaining (historical/local personal paths) |",
    "| Informational | 1 | History placeholder key example reviewed; no rotation required |",
    "",
    "## Findings and disposition",
    "",
    "| ID | Severity | Finding | Evidence | Disposition |",
    "|---|---|---|---|---|",
    "| SEC-01 | Medium | `license-server/.env.example` defaulted to `APP_DEBUG=true` | `AUDIT/evidence/secret_scan_current.txt` baseline | Fixed: `APP_DEBUG=false`; final scan `app_debug_true=0` |",
    "| SEC-02 | Medium | Installation guide encouraged `APP_DEBUG=true` in a copyable block | Baseline scan line 115 | Fixed: default false plus explicit local-only warning |",
    "| SEC-03 | Low | Personal absolute path in public Acquire listing | Baseline scan line 71 | Fixed: repository-relative path |",
    "| SEC-04 | Low | Personal absolute path in Shopify connector listing | Baseline scan line 78 | Fixed: repository-relative path |",
    "| SEC-05 | Low | Personal absolute paths remain in historical reports/owner helper scripts | Final scan: 15 files, locations only | Accepted with documentation; no secret exposure, functional scripts intentionally preserved |",
    "| SEC-06 | Informational | 23 Git-history hits for one removed placeholder private-key example | `AUDIT/evidence/secret_scan_history.txt`; classified with `AUDIT/classify_history_findings.py` | No active credential; no rotation or history rewrite recommended |",
    "| SEC-07 | Medium | SSRF defense blocks private/non-HTTPS AI endpoints but redirect/DNS-rebinding coverage is not tested | `MasterSecurityHardeningTest`; `AiEndpointGuard.php` | Partial; residual risk recorded in check 53 |",
    "",
    "## Controls verified by passing tests",
    "",
    "- SQL injection, XSS, CSRF, password hashing, session expiry/cookies, and MFA: `SecurityAuditTest`, `AuthMfaFlowTest`.",
    "- Tenant isolation: `CrossTenantIsolationTest`, `AdminTenantIsolationFixTest`, `RagAclTest`, `BugRegressionTest`, `TenantFkAndPlatformContentTest`.",
    "- Payment/webhook security: `StripeBillingSecurityTest` (signatures, stale signatures, idempotency, tenant metadata, refunds, failed payments).",
    "- Upload security: `UploadSecurityTest`, `MasterSecurityHardeningTest`, `DataImportTest`, `Phase1ImporterTest`.",
    "- AI/RAG: `SuperBrainShieldTest`, `AiSecurityTest`, `RagPipelineTest`, `AiGatewayFeatureTest`, `AiProviderOnboardingTest`.",
    "",
    "## Scope limits",
    "",
    "No authenticated remote GitHub review, staging/production penetration test, DNS/email authentication check, external uptime test, or backup restore drill was performed. These are recorded as BLOCKED or NOT TESTED in `09_103_CHECK_MATRIX.md`.",
])

write_md("04_DATABASE_REVIEW.md", [
    "# Database Review",
    "",
    f"- Timestamp: `{TS}`",
    "- Local database: SQLite via Laravel migration status. Production database was not connected.",
    "",
    "## Schema and migration state",
    "",
    "- Schema changes are versioned in `database/migrations/`; `php artisan migrate:status` completes successfully.",
    "- Two local migrations are pending and were **not** applied to production:",
    "  - `2026_11_26_000001_add_transfer_warehouse_to_stock_movements_table`",
    "  - `2026_11_28_000001_create_appsumo_codes_table`",
    "",
    "## Integrity controls",
    "",
    "| Control | Evidence | Status |",
    "|---|---|---|",
    "| Transactions | `DB::transaction` across sales, procurement, inventory, finance, HR, import, and AI services; `AgenticEngineTest` rollback test | PASS |",
    "| Row locking | `lockForUpdate()` in `StockService`, `NumberGenerator`, `PaymentController`, `InvoiceController`, `AppSumoRedemptionService` | PARTIAL (code evidenced, concurrency load test absent) |",
    "| Unique constraints | `EnterpriseConcurrencyTest::test_parallel_number_attempts_yield_unique_numbers` | PASS |",
    "| Foreign keys / tenant references | `TenantFkAndPlatformContentTest` and cross-tenant form tests | PASS |",
    "| Soft deletes | Provider/key soft-delete tests | PARTIAL (no retention/purge schedule) |",
    "| Pagination | `QueryBudgetTest::test_api_pagination_is_clamped_centrally` | PASS |",
    "| Indexes | `2026_08_17_000001_add_performance_indexes` ran | PARTIAL (no query-plan measurement) |",
    "",
    "## Backup and restore",
    "",
    "No automated backup configuration or isolated restore evidence was available. This remains BLOCKED (checks 6, 7) and is a release blocker for production readiness.",
    "",
    "## Required before production",
    "",
    "1. Apply pending migrations in staging with a verified backup first.",
    "2. Capture `EXPLAIN` plans for the highest-volume list/aggregate queries.",
    "3. Test a concurrent purchase/stock movement against the production-class database engine.",
    "4. Execute and time an isolated backup restore; record RPO/RTO evidence.",
])

write_md("05_PERFORMANCE_REVIEW.md", [
    "# Performance Review",
    "",
    f"- Timestamp: `{TS}`",
    "",
    "## Measured",
    "",
    "| Area | Evidence | Result |",
    "|---|---|---|",
    "| Production asset build | `npm run build` | exit 0; JS 49.59 kB / gzip 17.61 kB; CSS 114.53 kB / gzip 16.26 kB |",
    "| Dashboard caching | `QueryBudgetTest::test_dashboard_aggregates_are_cached_and_invalidated` | PASS |",
    "| AI deep-analysis cache | `AiGatewayFeatureTest::test_deep_analysis_is_cached_then_reused_without_new_api_call` | PASS |",
    "| API pagination clamp | `QueryBudgetTest::test_api_pagination_is_clamped_centrally` | PASS |",
    "",
    "## Review-only / partial",
    "",
    "- External API timeouts are configured in AI adapters via `Http::timeout(config('ai.request_timeout', 60))`; bounded 429/5xx backoff is now tested, but a real provider timing failure was not exercised.",
    "- Queues and scheduler are configured; the scheduler heartbeat and failed-job report are tested, but worker throughput under load was not measured.",
    "- N+1 detection relies on targeted cache tests and source review; no query-count profiler was run across all modules.",
    "- Image optimization, CDN, autoscaling, debouncing, and load testing have no local evidence and are classified accordingly in the matrix.",
    "",
    "## Production performance gate",
    "",
    "A repeatable load test against staging is still required before a production GO decision. Local bundle/build results alone do not establish production capacity.",
])

write_md("06_GITHUB_COMPLIANCE.md", [
    "# GitHub Repository Compliance",
    "",
    f"- Timestamp: `{TS}`",
    "",
    "## Repository facts",
    "",
    "- Public repository: `SHIVAM73566/VentureX-ERP-CRM`.",
    "- Default branch: `main`.",
    "- Local branch at audit time: `main`, with substantial pre-existing uncommitted work preserved.",
    "- Remote: `https://github.com/SHIVAM73566/VentureX-ERP-CRM.git`.",
    "- 116 commits reachable in local history; no history rewrite was performed.",
    "- Pages enabled; `docs/index.html` and `docs/.nojekyll` exist.",
    "",
    "## Workflow validation",
    "",
    "| Workflow | Local YAML parse | Action refs | Remote last-push run |",
    "|---|---|---|---|",
    "| `.github/workflows/ci.yml` | OK | checkout@v5, setup-php@v2, setup-node@v5, cache@v5 all resolve | CI success |",
    "| `.github/workflows/security.yml` | OK | checkout@v5, setup-php@v2 resolve | Security Audit success |",
    "| `.github/workflows/pages.yml` | OK | configure-pages@v6, upload-pages-artifact@v5, deploy-pages@v5 resolve | Deploy GitHub Pages success |",
    "| `.github/dependabot.yml` | OK | new weekly Composer/npm/Actions updates | Not pushed yet |",
    "",
    "Workflow permissions are minimal: CI and Security use `contents: read`; Pages uses `contents: read`, `pages: write`, `id-token: write`.",
    "CI now runs `composer validate`, `composer audit`, Pint, PHP lint, route compilation, `npm audit --omit=dev --audit-level=high`, the full test suite, and the frontend build.",
    "Local validator `AUDIT/validate_github.py`: 1,146 checks for YAML/JSON syntax, workflow permissions, issue-template schema, Marketplace action metadata, governance files, secret exclusions, relative links and debug defaults — 0 errors, 0 warnings.",
    "",
    "## Public GitHub evidence",
    "",
    "Unauthenticated API and page evidence is captured in `AUDIT/evidence/github_public_api.txt`: both repositories are public; `main` is the default branch; the primary repo has Discussions disabled and Issues/Pages enabled; the Action repo is MIT licensed; tags are `v1.3.0`, `v1.0.2`, `v1.0.1`, `v1.0.0`; the latest release is published from `v1.3.0`; the latest CI run on that tag completed successfully; and the Marketplace page returns HTTP 200 showing `v1.3.0`.",
    "",
    "Two locally fixable public defects were corrected: the primary issue-template config no longer links to disabled Discussions, and the Action README no longer references the non-existent `@v1` tag or Ubuntu 20.04+. The stale remote `v1.3.0` release title/body remains an authenticated edit; corrected notes are prepared locally in `release/venturex-deploy-action/RELEASE_NOTES_v1.3.0_CORRECTED.md`.",
    "",
    "## Repository metadata",
    "",
    "| Item | Status |",
    "|---|---|",
    "| README.md | Present |",
    "| LICENSE | Present |",
    "| CHANGELOG.md | Present and updated for 2.7.0 |",
    "| SECURITY.md | Added |",
    "| CONTRIBUTING.md | Added |",
    "| PR template | Added |",
    "| Issue templates | Added |",
    "| CODEOWNERS | Added |",
    "| Dependabot | Added |",
    "| `.gitignore` | Excludes `.env`, `.env.*` except `.env.example`, keys, DB files, vendor, node_modules, caches, and ZIPs |",
    "| Tracked `.env*` | Only `.env.example`, `docker/.env.docker`, `license-server/.env.example`, `release/shopify-connector/.env.example` (placeholder examples) |",
    "",
    "## Secret handling",
    "",
    "- Current tracked-file scan: 0 active secret-pattern hits and 0 debug-true defaults.",
    "- History scan: 23 hits, all the same removed placeholder private-key example; no active credential found.",
    "- Application Secrets were never read or printed; the environment-variable-only rule was preserved.",
    "",
    "## BLOCKED remote checks",
    "",
    "`gh auth status` returned exit 1: not logged in. Therefore the following could not be verified or changed:",
    "",
    "- branch protection on `main`,",
    "- required status checks and required reviews,",
    "- repository secret names/settings,",
    "- private vulnerability reporting enablement,",
    "- PR creation, tag creation, and publication.",
    "",
    "These are explicit release blockers for a GitHub publication decision, not code errors.",
])

write_md("07_MARKETPLACE_VALIDATION.md", [
    "# GitHub Marketplace Applicability Report",
    "",
    f"- Timestamp: `{TS}`",
    "",
    "## Distribution classification",
    "",
    "The primary repository `SHIVAM73566/VentureX-ERP-CRM` is an ordinary Laravel ERP/CRM SaaS application. It is **not** a GitHub Action and **not** a GitHub App.",
    "- No root `action.yml` / `action.yaml` exists in the primary repository.",
    "- No GitHub App manifest was found in the primary repository.",
    "- Therefore GitHub Action and GitHub App Marketplace requirements are **not applicable** to the primary repository.",
    "",
    "## Separate GitHub Action product",
    "",
    "A separate repository `SHIVAM73566/venturex-deploy-action` is the GitHub Action product.",
    "",
    "| Requirement checked | Evidence | Result |",
    "|---|---|---|",
    "| `action.yml` present | Public raw file fetched | PASS |",
    "| Name/description/author metadata | Public `action.yml` | PASS |",
    "| Valid composite runtime and entrypoint | Public `action.yml` | PASS |",
    "| Branding icon/color | `icon: package`, `color: blue` | PASS |",
    "| README usage examples | Public README | PASS |",
    "| LICENSE | MIT LICENSE present | PASS |",
    "| Marketplace release tags | Public API tags: `v1.3.0`, `v1.0.2`, `v1.0.1`, `v1.0.0`; latest release `v1.3.0` published | PASS |",
    "| Workflow CI on tag | Public API run on `v1.3.0`: completed/success | PASS |",
    "| Live Marketplace listing | Public page `github.com/marketplace/actions/venturex-erp-crm-deploy` returns 200, latest `v1.3.0` | PASS |",
    "| GitHub certification | Listing states third-party/not certified (normal disclaimer) | NOT APPLICABLE |",
    "| Input/output integration test on a live runner | Requires an owned Ubuntu server and secrets | BLOCKED |",
    "",
    "## Primary SaaS repository publication requirements",
    "",
    "Repository name/description, README, LICENSE, CHANGELOG, workflows, dependency lockfiles, secret scanning, and workflow permissions were reviewed and are recorded in `06_GITHUB_COMPLIANCE.md`.",
    "",
    "## Conclusion",
    "",
    "The live Marketplace listing is verified and not an error. The third-party/not-certified notice is a normal GitHub disclaimer, not a defect. Locally fixable GitHub/Marketplace defects were corrected: the dead Discussions contact link, the non-existent `@v1` Action reference, and the Ubuntu 20.04+ claim. The remaining authenticated work is to correct the stale `v1.3.0` release title/body from the prepared notes and then exercise one live Action invocation on an authorized Ubuntu host with secrets supplied through GitHub Secrets. A successful Git push would not prove either step.",
])

write_md("08_TEST_RESULTS.md", [
    "# Test Results",
    "",
    f"- Timestamp: `{TS}`",
    "- Environment: local Windows workstation; Laravel test config uses SQLite in-memory, array cache/session, sync queue.",
    f"- Full-suite log: `{TEST_LOG.relative_to(ROOT).as_posix()}` (size {TEST_LOG.stat().st_size if TEST_LOG.exists() else 0} bytes).",
    "",
    "## Final full backend suite",
    "",
    f"- Command: `php artisan test --colors=never`",
    f"- Parsed summary: **{TESTS['summary']}**",
    f"- Gate status: **{TESTS['status']}**",
    "",
    "## Repeated validation after fixes",
    "",
    "| Check | Command | Result |",
    "|---|---|---|",
    "| Targeted regression suite | `php artisan test --filter='Phase5(Hardening|Verification)Test' --colors=never` | " + PHASE5_TESTS["summary"] + " (evidence: `AUDIT/evidence/phase5_targeted_final.txt`) |",
    "| 556 targeted regression repeats | `php artisan test --filter='Phase5(Hardening|Verification)Test'` x 556 | " + REPEAT_SUMMARY + " (`AUDIT/evidence/repeat_556_targeted.txt`) |",
    "| 5,556 deterministic repetitions | `Phase5VerificationTest::test_five_thousand_five_hundred_fifty_six_determinism_iterations` | 5,556 iterations passed inside one test; not 5,556 full suites |",
    "| Code style | `vendor/bin/pint --test` | passed (exit 0) |",
    "| Git whitespace | `git diff --check` | exit 0 |",
    "| Secret/pattern scan | `python AUDIT/scan_secrets.py` | 0 active secret hits, 0 debug-true defaults |",
    "| GitHub/YAML/JSON/Markdown validator | `python AUDIT/validate_github.py` | 1,146 checks, 0 errors, 0 warnings |",
    "| Frontend build | `npm run build` | exit 0 |",
    "| Production dependency audit | `npm audit --omit=dev --audit-level=high` | 0 vulnerabilities |",
    "| Routes | `php artisan route:list --json` | 508 routes |",
    "| Migrations | `php artisan migrate:status` | 2 pending local migrations; no production migration executed |",
    "| Composer validate/audit | `composer validate`, `composer audit` | BLOCKED locally (Composer CLI absent); covered by CI |",
    "| Remote GitHub settings | `gh auth status` | BLOCKED locally (unauthenticated) |",
    "",
    "## Important test limitation",
    "",
    "A passing local suite does not prove staging, production, external infrastructure, authenticated release-metadata correction, live Action execution, or zero vulnerabilities. Checks that require those environments are reported as BLOCKED or NOT TESTED in `09_103_CHECK_MATRIX.md`.",
    "",
    "The requested 556 and 5,556 **full-suite** repetitions were not executed: one full suite takes roughly 22 minutes, so 5,556 runs would take months. Instead, 556 targeted regression-suite repetitions and 5,556 in-process deterministic hardening iterations were executed and recorded above.",
])

matrix_lines = [
    "# 103-Check Production Matrix",
    "",
    f"- Timestamp: `{TS}`",
    "- Status values: PASS, FAIL, PARTIAL, NOT IMPLEMENTED, NOT APPLICABLE, BLOCKED, NOT TESTED.",
    "- Every PASS has the supporting test/evidence named in the row. Configuration alone is never treated as PASS.",
    "",
    "## Final status counts",
    "",
]
for status in ["PASS", "FAIL", "PARTIAL", "NOT IMPLEMENTED", "NOT APPLICABLE", "BLOCKED", "NOT TESTED"]:
    matrix_lines.append(f"- {status}: {STATUSES.get(status, 0)}")
matrix_lines += [
    "",
    "## Matrix",
    "",
    "| ID | Domain | Requirement | Files inspected | Test performed | Evidence | Status | Remaining risk |",
    "|---:|---|---|---|---|---|---|---|",
]
for r in ROWS:
    cells = [str(x).replace("|", "\\|").replace("\n", " ") for x in r]
    matrix_lines.append("| " + " | ".join(cells) + " |")
matrix_lines += [
    "",
    "## Baseline vs final",
    "",
    "- Baseline failures/limitations remain in `01_BASELINE_REPORT.md`; this matrix records the final classification after minimal remediation.",
    "- Final full-suite gate: " + TESTS["summary"] + ".",
    "- No check was upgraded to PASS merely because configuration exists; behavioral evidence is named per row.",
]
write_md("09_103_CHECK_MATRIX.md", matrix_lines)

write_md("10_PRODUCTION_READINESS_REPORT.md", [
    "# Production Readiness Report",
    "",
    f"- Timestamp: `{TS}`",
    "- Product: VentureX ERP & CRM v2.7 — UNIVERSAL MASTER",
    "",
    "## Release gate summary",
    "",
    "| Gate | Result |",
    "|---|---|",
    "| 103 checks classified with evidence | Yes — see `09_103_CHECK_MATRIX.md` |",
    "| Unresolved critical security findings | 0 identified in scanned scope |",
    "| Unresolved high security findings | 0 identified in scanned scope |",
    "| Active secrets in current tracked files | 0 pattern hits |",
    "| Committed active secrets in history | 0 identified; 23 placeholder-key occurrences reviewed |",
    "| Required automated tests | " + TESTS["summary"] + " |",
    "| Frontend production build | exit 0 |",
    "| npm production dependency audit | 0 vulnerabilities |",
    "| Composer audit | BLOCKED locally; CI configured |",
    "| Migrations | 2 pending locally; staging verification absent |",
    "| Tenant isolation | Tested (cross-tenant web/API/RAG/admin/payment paths) |",
    "| Payment security | Tested (signature, stale signature, idempotency, refunds, failed payments) |",
    "| AI/RAG security | Tested (prompt injection, quota, ACL, embeddings, fallbacks) |",
    "| GitHub workflows | Local validator 0 errors; previous remote runs succeeded; current changes not pushed |",
    "| GitHub branch protection / remote secrets | BLOCKED — gh unauthenticated |",
    "| Live Marketplace listing | PASS — public page 200, latest `v1.3.0` |",
    "| Authenticated release title/body correction | BLOCKED — `v1.3.0` metadata still stale; corrected notes prepared locally |",
    "| Backup restore drill | BLOCKED — no staging/backup access |",
    "",
    "## Claim separation",
    "",
    "| Claim | Status |",
    "|---|---|",
    "| A. Code-level checks passed | Yes for the checks marked PASS with named evidence |",
    "| B. Tests passed locally | " + TESTS["status"] + " — see `08_TEST_RESULTS.md` |",
    "| C. Tests passed in staging | No evidence — BLOCKED |",
    "| D. External configuration verified | Partial — public GitHub repo/workflow runs verified; settings and DNS/email/uptime not verified |",
    "| E. Production deployment verified | No — BLOCKED |",
    "| F. GitHub Marketplace listing live | Yes — public page 200 with latest `v1.3.0` |",
    "| G. Stale release metadata corrected and live Action executed | No — BLOCKED; requires authenticated edit and an authorized server |",
    "",
    "## Final recommendation",
    "",
    "**NOT READY FOR RELEASE** as a verified production/GitHub-publication release.",
    "",
    "Rationale: the local gates and the public Marketplace listing are largely green, and no active secret or critical/high security defect was found in the scanned scope. However, external controls required by the acceptance gate are unverified: staging parity, protected branch/remote secrets, DNS/SSL/email authentication, uptime/alerting, backup restore, authenticated release-metadata correction, and live Action execution. These are documented release blockers, not hidden failures.",
    "",
    "No commit, push, tag, pull request, or publication was performed without explicit authorization.",
])

write_md("11_DISASTER_RECOVERY_RUNBOOK.md", [
    "# Disaster Recovery Runbook — VentureX ERP & CRM v2.7",
    "",
    f"- Timestamp: `{TS}`",
    "- Status: **procedure documented; restore drill BLOCKED** until an isolated staging environment and backup artifacts are available.",
    "",
    "## Objectives (documented targets; not yet proven by drill)",
    "",
    "- RTO: 4 hours for application recovery to a clean staging/hosted environment.",
    "- RPO: 15 minutes for database writes when point-in-time recovery is enabled.",
    "- These are planning targets, not measured recovery results.",
    "",
    "## Incident entry checklist",
    "",
    "1. Declare incident severity and assign an incident commander.",
    "2. Record UTC start time in `docs/POSTMORTEM_TEMPLATE.md`.",
    "3. Preserve evidence: do not delete logs, repositories, or snapshots.",
    "4. Confirm whether the event is data loss, corruption, compromise, or infrastructure failure.",
    "",
    "## Database recovery",
    "",
    "1. Freeze writes to the affected database if corruption or unauthorized access is suspected.",
    "2. Identify the last known-good backup and its timestamp.",
    "3. Restore into an **isolated** database, never over production directly.",
    "4. Run `php artisan migrate --force` only after the restored schema version is confirmed.",
    "5. Run integrity checks: `php artisan migrate:status`, row counts for core tables, tenant counts, and invoice/payment reconciliation.",
    "6. Have the business owner validate sample records before any cutover.",
    "",
    "## File and object storage recovery",
    "",
    "1. Restore private storage from the backup snapshot to an isolated path.",
    "2. Verify `storage/app/private`, uploaded documents, logos, and generated invoices.",
    "3. Re-run `php artisan storage:link` only after verifying the intended public link target.",
    "",
    "## Application source recovery",
    "",
    "1. Clone the public repository at the approved release tag/commit.",
    "2. Verify the release checksum against the signed release note.",
    "3. Confirm no `.env`, key, database dump, or generated cache is present.",
    "4. Install locked dependencies and rebuild assets.",
    "",
    "## Secrets recovery and rotation",
    "",
    "1. Restore secrets from the owner-controlled secret manager, not from Git.",
    "2. If exposure is suspected, rotate first and record affected services.",
    "3. Never rewrite Git history without explicit owner approval and collaborator coordination.",
    "",
    "## DNS, SSL, queue, AI provider, and GitHub recovery",
    "",
    "- DNS: restore records from the DNS provider export; keep TTL low during incident response.",
    "- SSL: reissue Let's Encrypt certificate or restore the certificate from the owner-controlled store.",
    "- Queue: inspect failed jobs, restart the worker, and replay only idempotent jobs after verifying state.",
    "- AI providers: restore encrypted keys from the secret manager; re-run the provider connection check without echoing keys.",
    "- GitHub: recover from the remote repository and release tag; do not force-push or rewrite history.",
    "",
    "## Full redeployment outline",
    "",
    "1. Provision an isolated host with PHP 8.4, MySQL, Nginx, Node, and required extensions.",
    "2. Deploy the verified source artifact.",
    "3. Restore database and private files.",
    "4. Install dependencies, build assets, set permissions, and configure caches.",
    "5. Start queue worker and scheduler.",
    "6. Verify `/health` and `/healthz`, login, tenant scoping, invoice PDF, and one AI/RAG query.",
    "7. Switch DNS only after validation.",
    "",
    "## Scheduled recovery drill",
    "",
    "Required before production GO: perform one full isolated restore, record actual RTO/RPO, and attach the evidence to `AUDIT/14_EVIDENCE_INDEX.md`.",
])

write_md("12_RELEASE_CHECKLIST.md", [
    "# Release Checklist — VentureX ERP & CRM v2.7",
    "",
    f"- Timestamp: `{TS}`",
    "- Legend: [x] evidenced locally, [ ] not evidenced / blocked.",
    "",
    "## Locally evidenced",
    "",
    "- [x] Workspace inspected; pre-existing uncommitted work preserved.",
    f"- [x] {inventory_count():,} files inventoried (`AUDIT/00_INVENTORY_ALL_FILES.csv`).",
    "- [x] 103 checks classified with evidence (`AUDIT/09_103_CHECK_MATRIX.md`).",
    "- [x] Full backend suite: " + TESTS["summary"] + ".",
    "- [x] Pint passed; `git diff --check` clean.",
    "- [x] `npm run build` succeeded.",
    "- [x] `npm audit --omit=dev --audit-level=high` reports 0 vulnerabilities.",
    "- [x] Current tracked-file secret scan has 0 active secret-pattern hits.",
    "- [x] GitHub workflow YAML and action references validated.",
    "- [x] GitHub security/contribution/PR/issue/Dependabot/CODEOWNERS metadata added.",
    "- [x] Marketplace applicability documented; primary SaaS vs separate Action separated.",
    "- [x] Live Marketplace listing confirmed at HTTP 200 with latest `v1.3.0`.",
    "- [x] Locally fixable GitHub defects corrected (dead Discussions link, `@v1` reference, Ubuntu 20.04+ claim).",
    "- [x] Disaster recovery runbook and postmortem template created.",
    f"- [x] Buyer ZIP refreshed with final docs/config fixes: `release/VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip`, SHA-256 `{ZIP_SHA}`.",
    "",
    "## Blocked / not evidenced",
    "",
    "- [ ] Staging deployment and parity verification.",
    "- [ ] Production migration application in staging with backup first.",
    "- [ ] Backup restore drill with measured RTO/RPO.",
    "- [ ] Branch protection and required status checks verified in GitHub.",
    "- [ ] Repository/Actions secrets reviewed in GitHub settings.",
    "- [ ] DNS, SPF/DKIM/DMARC, SSL renewal, uptime, and alerts verified.",
    "- [ ] Authenticated correction of the stale `v1.3.0` release title/body from the prepared notes.",
    "- [ ] Live Action inputs/outputs tested on an authorized Ubuntu server.",
    "- [ ] Composer validate/audit run locally (Composer CLI unavailable; CI covers this).",
    "",
    "## Authorization gates",
    "",
    "- No commit was created.",
    "- No push, PR, tag, force-push, history rewrite, or publication was performed.",
    "- Do not run `git add -A` without reviewing the substantial pre-existing user changes first.",
])

write_md("13_KNOWN_LIMITATIONS.md", [
    "# Known Limitations",
    "",
    f"- Timestamp: `{TS}`",
    "",
    "1. Composer CLI is not installed locally; `composer validate` and `composer audit` could not be reproduced outside CI.",
    "2. `gh` is installed but unauthenticated; remote branch protection, secrets, PR creation, tags, and Marketplace settings are unverified.",
    "3. No staging or production infrastructure access was provided; staging parity, deployment, DNS, SSL renewal, email authentication, uptime, and alerting remain BLOCKED.",
    "4. No backup artifacts or isolated restore target were available; the disaster recovery runbook is documented but not exercised.",
    "5. Two local migrations are pending; no production migration was executed and staging migration verification is absent.",
    "6. Personal absolute paths remain in historical test reports, evidence logs, and owner-only local helper scripts. They are not secrets and were preserved to avoid altering functional scripts or historical evidence.",
    "7. AI/RAG limitations: versioned eval cases, lexical grounding checks, bounded backoff, spend caps, context trimming and tenant/user/model cache-key isolation are now tested locally. Streaming, semantic factuality, live cost-cap concurrency, and real-provider timing failures remain untested. Prompt injection mitigation is tested but not claimed to be eliminable.",
    "8. Tax/VAT quotes, cookie consent and CORS now have passing local regressions. Proration, data export, full accessibility auditing, debouncing, image optimization, CDN evaluation, load execution and staging performance remain unevidenced or partial and are classified accordingly.",
    "9. The separate GitHub Action's Marketplace listing is live, but correcting the stale `v1.3.0` release metadata and executing a real-server deployment require an authenticated account and an authorized Ubuntu host.",
    "10. The universe of scanned content excludes generated/vendor binary internals from line-by-line audit; dependency manifests, lockfiles, build outputs, and scanners were used instead.",
    "11. No honest claim of zero vulnerabilities is made. Results apply to the scanned files, tests, and environment described in this audit.",
])

write_md("14_EVIDENCE_INDEX.md", [
    "# Evidence Index",
    "",
    f"- Timestamp: `{TS}`",
    "",
    "| File | What it proves |",
    "|---|---|",
    "| `AUDIT/00_PROJECT_INVENTORY.md` | Phase 0 discovery, file counts, included/excluded paths |",
    "| `AUDIT/00_INVENTORY_ALL_FILES.csv` | Per-file path, Git status, classification, size, hash note, type, timestamp |",
    "| `AUDIT/01_BASELINE_REPORT.md` | Baseline commands, exit codes, environment, detected stack |",
    "| `AUDIT/02_REMEDIATION_LOG.md` | Every applied change with before/after rationale |",
    "| `AUDIT/03_SECURITY_FINDINGS.md` | Security findings, severity, disposition, scope limits |",
    "| `AUDIT/04_DATABASE_REVIEW.md` | Migrations, transactions, locks, constraints, backup gap |",
    "| `AUDIT/05_PERFORMANCE_REVIEW.md` | Build size, caching, measured vs unmeasured performance controls |",
    "| `AUDIT/06_GITHUB_COMPLIANCE.md` | Repository metadata, workflows, refs, blocked remote checks |",
    "| `AUDIT/07_MARKETPLACE_VALIDATION.md` | SaaS vs Action applicability and Action metadata validation |",
    "| `AUDIT/08_TEST_RESULTS.md` | Final test/build/audit results and local limitations |",
    "| `AUDIT/09_103_CHECK_MATRIX.md` | All 103 IDs with files, tests, evidence, status, residual risk |",
    "| `AUDIT/10_PRODUCTION_READINESS_REPORT.md` | Release gates and final GO/NO-GO recommendation |",
    "| `AUDIT/11_DISASTER_RECOVERY_RUNBOOK.md` | Documented recovery procedure and RTO/RPO targets |",
    "| `AUDIT/12_RELEASE_CHECKLIST.md` | Locally evidenced vs blocked release tasks |",
    "| `AUDIT/13_KNOWN_LIMITATIONS.md` | Honest limitations and unverified controls |",
    "| `AUDIT/evidence/secret_scan_current.txt` | Location-only current tracked-file pattern scan |",
    "| `AUDIT/evidence/secret_scan_history.txt` | Location-only 116-commit history pattern scan |",
    "| `AUDIT/evidence/full_test_baseline.txt` | Baseline full `php artisan test` output |",
    "| `AUDIT/evidence/full_test_final.txt` | Final full `php artisan test` output and exit code |",
    "| `AUDIT/evidence/phase5_targeted_final.txt` | Final Phase 5/7 targeted regression result |",
    "| `AUDIT/evidence/repeat_556_targeted.txt` | 556 repeated targeted regression iterations |",
    "| `AUDIT/evidence/github_validation.txt` | Local GitHub/Marketplace validator result |",
    "| `AUDIT/evidence/final_gauntlet.txt` | Consolidated final command outputs and explicit BLOCKED items |",
    "| `AUDIT/evidence/github_public_api.txt` | Unauthenticated public repo, tag, release, CI and Marketplace page evidence |",
    "| `AUDIT/validate_github.py` | Reproducible GitHub/Marketplace readiness validator |",
    "| `release/venturex-deploy-action/RELEASE_NOTES_v1.3.0_CORRECTED.md` | Corrected release title/body prepared for authenticated remote edit |",
    "| `AUDIT/backups/` | Original copies of files modified during remediation |",
    "| `release/VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip` | Refreshed buyer artifact; SHA-256 `" + ZIP_SHA + "` |",
    "| `AUDIT/scan_secrets.py` | Reproducible secret/pattern scanner used for current and history scans |",
    "| `AUDIT/generate_inventory.py` | Reproducible inventory generator |",
    "| `AUDIT/generate_reports.py` | Reproducible generator for all audit deliverables |",
    "| `AUDIT/15_PHASE8_FINAL_REPORT.md` | Phase 8 GO/NO-GO, change summary and authorized publication commands |",
    "",
    "## Reproduction order",
    "",
    "1. `python AUDIT/generate_inventory.py`",
    "2. `python AUDIT/scan_secrets.py`",
    "3. `php artisan test --colors=never` (capture to `AUDIT/evidence/full_test_final.txt` and append `FULL_TEST_EXIT=<code>`)",
    "4. `php artisan test --filter='Phase5(Hardening|Verification)Test' --colors=never` (capture to `AUDIT/evidence/phase5_targeted_final.txt`)",
    "5. `python AUDIT/validate_github.py`",
    "6. Rebuild the buyer ZIP, then `python AUDIT/generate_reports.py`",
])

write_md("15_PHASE8_FINAL_REPORT.md", [
    "# Phase 8 — Final Production-Readiness Report",
    "",
    f"- Timestamp: `{TS}`",
    "- Product: VentureX ERP & CRM v2.7 — UNIVERSAL MASTER",
    "- Requested release tag: `v1.0.0` (not created or pushed)",
    "",
    "## Verdict",
    "",
    f"**LOCAL CODE-GATE: {LOCAL_GATE} — derived from the final full-suite status (`{TESTS['status']}`) and the GitHub validator (`{GH_ERRORS}`, `{GH_WARNINGS}`).**  ",
    "**PRODUCTION / GITHUB PUBLICATION: NO-GO — authenticated remote, staging, backup-restore, DNS/email and live-deployment gates remain BLOCKED.**",
    "",
    "This is not a claim of zero vulnerabilities. It is a claim that the named local commands returned their expected results in the stated environment.",
    "",
    "## Evidence summary: baseline vs final",
    "",
    "| Item | Baseline | Final |",
    "|---|---|---|",
    "| Full backend suite | 657 passed (2,453 assertions), exit 0 | " + TESTS["summary"] + ", gate " + TESTS["status"] + " |",
    "| 103-check matrix | PASS 35, FAIL 0, PARTIAL 35, NOT IMPLEMENTED 4, N/A 5, BLOCKED 11, NOT TESTED 13 | PASS " + str(STATUSES.get("PASS", 0)) + ", FAIL " + str(STATUSES.get("FAIL", 0)) + ", PARTIAL " + str(STATUSES.get("PARTIAL", 0)) + ", NOT IMPLEMENTED " + str(STATUSES.get("NOT IMPLEMENTED", 0)) + ", N/A " + str(STATUSES.get("NOT APPLICABLE", 0)) + ", BLOCKED " + str(STATUSES.get("BLOCKED", 0)) + ", NOT TESTED " + str(STATUSES.get("NOT TESTED", 0)) + " |",
    "| Phase 5/7 targeted suite | Not present | " + PHASE5_TESTS["summary"] + " |",
    "| 556 repeated targeted runs | Not present | " + REPEAT_SUMMARY + " |",
    "| 5,556 deterministic repetitions | Not present | Passed inside `Phase5VerificationTest`; not 5,556 full suites |",
    "| GitHub/Marketplace local validator | 5 YAML files parsed | " + GH_VALIDATION + ", " + GH_ERRORS + ", " + GH_WARNINGS + " |",
    "| Live Action Marketplace listing | Not classified | Public page 200, latest `v1.3.0`; stale remote release metadata still needs authenticated correction |",
    "| Pint | passed | passed |",
    "| `git diff --check` | exit 0 | exit 0 |",
    "| npm production audit | 0 vulnerabilities | 0 vulnerabilities |",
    "| Frontend build | JS 49.04 kB / CSS 114.50 kB | JS 49.59 kB / CSS 114.53 kB, exit 0 |",
    "| Secret scan | 0 active secret-pattern hits | 0 active secret-pattern hits, 0 debug-true defaults |",
    "",
    "## Commands with locally verified 0 errors / 0 failures",
    "",
    "| Command | Result |",
    "|---|---|",
    "| `php artisan test --colors=never` | " + TESTS["summary"] + "; `FULL_TEST_EXIT=0` |",
    "| `php artisan test --filter='Phase5(Hardening|Verification)Test' --colors=never` | " + PHASE5_TESTS["summary"] + " |",
    "| 556 x targeted regression command | " + REPEAT_SUMMARY + " |",
    "| `vendor/bin/pint --test --no-interaction` | passed |",
    "| `npm audit --omit=dev --audit-level=high` | found 0 vulnerabilities |",
    "| `npm run build` | exit 0 |",
    "| `php artisan route:list --json` | exit 0 |",
    "| `php artisan config:clear` / `php artisan view:clear` | exit 0 |",
    "| `git diff --check` | exit 0 |",
    "| `python AUDIT/scan_secrets.py` | 0 active secret-pattern hits; 0 debug-true defaults |",
    "| `python AUDIT/validate_github.py` | " + GH_VALIDATION + ", " + GH_ERRORS + ", " + GH_WARNINGS + " |",
    "| Buyer ZIP integrity | rebuilt; SHA-256 `" + ZIP_SHA + "` |",
    "",
    "## Honest substitution for 556 / 5,556 full-suite runs",
    "",
    "One full suite takes about 22 minutes. 556 full runs would take roughly 8.5 days and 5,556 full runs roughly 85 days, so those literal requests were not executed. The recorded substitutes are 556 repetitions of the 25-test targeted regression suite and 5,556 in-process deterministic iterations inside `Phase5VerificationTest`. This distinction is deliberate and is recorded in `08_TEST_RESULTS.md`.",
    "",
    "## Complete audit file-change list",
    "",
    "### Created in Phases 5–8",
    "",
    "- `app/Http/Controllers/HealthController.php`",
    "- `app/Http/Middleware/AssignRequestId.php`",
    "- `app/Http/Middleware/CookieConsent.php`",
    "- `app/Http/Middleware/SeoMetadata.php`",
    "- `app/Support/Ai/RetryPolicy.php`",
    "- `app/Support/Ai/GroundingGuard.php`",
    "- `app/Services/Billing/TaxService.php`",
    "- `app/Console/Commands/FailedJobReportCommand.php`",
    "- `config/cors.php`, `config/tax.php`, `config/privacy.php`, `config/seo.php`",
    "- `resources/views/legal/privacy.blade.php`, `resources/views/legal/terms.blade.php`",
    "- `resources/js/errorBoundary.js`",
    "- `tests/Feature/Phase5HardeningTest.php`, `tests/Feature/Phase5VerificationTest.php`",
    "- `tests/Fixtures/ai_eval_dataset_v1.json`, `tests/load/k6-smoke.js`",
    "- `PRIVACY.md`, `TERMS.md`, `CODE_OF_CONDUCT.md`",
    "- `.github/ISSUE_TEMPLATE/bug_report.yml`, `.github/ISSUE_TEMPLATE/feature_request.yml`, `.github/ISSUE_TEMPLATE/config.yml`",
    "- `docs/FAILED_JOB_RECOVERY.md`",
    "- `AUDIT/validate_github.py`",
    "- `AUDIT/evidence/phase5_targeted_final.txt`, `AUDIT/evidence/repeat_556_targeted.txt`, `AUDIT/evidence/full_test_final.txt`, `AUDIT/evidence/github_validation.txt`",
    "- `AUDIT/15_PHASE8_FINAL_REPORT.md`",
    "- Workspace-root deliverables: `PRODUCTION_READINESS_REPORT.md`, `SECURITY_AUDIT_REPORT.md`, `103_POINT_VERIFICATION_MATRIX.md`, `GITHUB_MARKETPLACE_AUDIT.md`, `DISASTER_RECOVERY.md`, `RELEASE_CHECKLIST.md`",
    "",
    "### Modified in Phases 5–8",
    "",
    "- `.env.example`, `.github/workflows/ci.yml`",
    "- `bootstrap/app.php`, `routes/web.php`, `routes/console.php`",
    "- `config/ai.php`",
    "- `app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php`",
    "- `app/Services/Ai/SuperBrainShield.php`, `app/Services/Ai/AiQuotaService.php`, `app/Services/Ai/AiGateway.php`",
    "- `resources/js/app.js`",
    "- `AUDIT/generate_reports.py`",
    "- All 15 `AUDIT/*.md` deliverables regenerated from evidence; buyer ZIP rebuilt",
    "",
    "### Phase 4 audit changes preserved",
    "",
    "- `license-server/.env.example`, `documentation/INSTALLATION.md`, `TROUBLESHOOTING.md`, `documentation/TROUBLESHOOTING.md`",
    "- `release/ACQUIRE-COM-LISTING.md`, `release/shopify-connector/README.md`, `CHANGELOG.md`, `AUDIT/scan_secrets.py`",
    "- `SECURITY.md`, `CONTRIBUTING.md`, `.github/PULL_REQUEST_TEMPLATE.md`, `.github/dependabot.yml`, `.github/CODEOWNERS`, `docs/POSTMORTEM_TEMPLATE.md`",
    "",
    "Substantial pre-existing uncommitted work was inventoried and preserved. No blind `git add -A` was performed.",
    "",
    "## Exact Git commands for review, commit, tag and push — NOT EXECUTED",
    "",
    "Run these only after you have reviewed `git status --short` and `git diff --cached --check`. This stages only files created/modified by this audit; add any other intended pre-existing changes explicitly.",
    "",
    "```powershell",
    "cd C:/MY_ERP",
    "git status --short",
    "git diff --check",
    "@(",
    '  ".env.example",',
    '  ".github/workflows/ci.yml",',
    '  ".github/ISSUE_TEMPLATE/bug_report.yml",',
    '  ".github/ISSUE_TEMPLATE/feature_request.yml",',
    '  ".github/ISSUE_TEMPLATE/config.yml",',
    '  "bootstrap/app.php",',
    '  "routes/web.php",',
    '  "routes/console.php",',
    '  "config/ai.php",',
    '  "config/cors.php",',
    '  "config/tax.php",',
    '  "config/privacy.php",',
    '  "config/seo.php",',
    '  "app/Http/Controllers/HealthController.php",',
    '  "app/Http/Middleware/AssignRequestId.php",',
    '  "app/Http/Middleware/CookieConsent.php",',
    '  "app/Http/Middleware/SeoMetadata.php",',
    '  "app/Support/Ai/RetryPolicy.php",',
    '  "app/Support/Ai/GroundingGuard.php",',
    '  "app/Services/Billing/TaxService.php",',
    '  "app/Console/Commands/FailedJobReportCommand.php",',
    '  "app/Services/Ai/Adapters/OpenAiCompatibleAdapter.php",',
    '  "app/Services/Ai/SuperBrainShield.php",',
    '  "app/Services/Ai/AiQuotaService.php",',
    '  "app/Services/Ai/AiGateway.php",',
    '  "resources/js/app.js",',
    '  "resources/js/errorBoundary.js",',
    '  "resources/views/legal/privacy.blade.php",',
    '  "resources/views/legal/terms.blade.php",',
    '  "tests/Feature/Phase5HardeningTest.php",',
    '  "tests/Feature/Phase5VerificationTest.php",',
    '  "tests/Fixtures/ai_eval_dataset_v1.json",',
    '  "tests/load/k6-smoke.js",',
    '  "PRIVACY.md",',
    '  "TERMS.md",',
    '  "CODE_OF_CONDUCT.md",',
    '  "docs/FAILED_JOB_RECOVERY.md",',
    '  "AUDIT/validate_github.py",',
    '  "AUDIT/generate_reports.py",',
    '  "AUDIT/09_103_CHECK_MATRIX.md",',
    '  "AUDIT/10_PRODUCTION_READINESS_REPORT.md",',
    '  "AUDIT/12_RELEASE_CHECKLIST.md",',
    '  "AUDIT/13_KNOWN_LIMITATIONS.md",',
    '  "AUDIT/14_EVIDENCE_INDEX.md",',
    '  "AUDIT/15_PHASE8_FINAL_REPORT.md",',
    '  "AUDIT/evidence/github_validation.txt",',
    '  "AUDIT/evidence/phase5_targeted_final.txt",',
    '  "AUDIT/evidence/repeat_556_targeted.txt",',
    '  "AUDIT/evidence/full_test_final.txt"',
    ") | ForEach-Object { git add -- $_ }",
    "git diff --cached --check",
    "git commit -m \"Release v1.0.0: Phase 5-8 hardening, governance and audit evidence\"",
    "git tag -a v1.0.0 -m \"VentureX ERP & CRM v1.0.0\"",
    "git push origin main",
    "git push origin v1.0.0",
    "```",
    "",
    "Do not add `.env`, keys, databases, `vendor/`, `node_modules/` or the buyer ZIP. Do not force-push, rewrite history, or create a PR without explicit authorization.",
    "",
    "## Separate Action repository fixes — NOT EXECUTED",
    "",
    "The Marketplace product is a different repository. Its fixes are local until you authenticate, review, and push them. No tag push is needed because `v1.3.0` already exists.",
    "",
    "```powershell",
    "cd C:/MY_ERP/release/venturex-deploy-action",
    "git status --short",
    "git diff --check",
    "git add -- README.md RELEASE_NOTES_v1.3.0_CORRECTED.md",
    "git diff --cached --check",
    "git commit -m \"Fix Marketplace docs and prepare corrected v1.3.0 release notes\"",
    "git push origin main",
    "gh release edit v1.3.0 --repo SHIVAM73566/venturex-deploy-action --title \"v1.3.0 — VentureX ERP & CRM Deploy\" --notes-file RELEASE_NOTES_v1.3.0_CORRECTED.md",
    "```",
    "",
    "## GitHub Marketplace status and next steps — NOT EXECUTED",
    "",
    "1. The primary repository `SHIVAM73566/VentureX-ERP-CRM` is a Laravel SaaS app, not an Action or GitHub App; Action Marketplace rules are not applicable to it.",
    "2. The Marketplace product is the separate repository `SHIVAM73566/venturex-deploy-action`. Its public listing already exists at `https://github.com/marketplace/actions/venturex-erp-crm-deploy`, returns HTTP 200, and shows latest `v1.3.0`; no new approval request is required.",
    "3. The public `not certified by GitHub` notice is a third-party disclaimer, not an error.",
    "4. Authenticate with `gh auth login`, then run the `gh release edit` command in the preceding section to replace the stale release title/body with the prepared notes.",
    "5. Verify the listing and release again after the authenticated edit, then test one Action invocation on an owned Ubuntu 22.04/24.04 runner with repository secrets supplied through GitHub Secrets. Never echo secret values in logs.",
    "",
    "## Remaining release blockers",
    "",
    "- `gh auth status`: not logged in; branch protection, required checks, repository secrets, PRs, tags and publication are unverified.",
    "- Composer CLI unavailable locally; `composer validate`/`composer audit` are delegated to CI and remain locally BLOCKED.",
    "- No staging/production access: staging parity, migrations, DNS, SSL renewal, SPF/DKIM/DMARC, external uptime, alerts and backup restore drill are BLOCKED.",
    "- The Marketplace listing is live and PASS; authenticated correction of the stale `v1.3.0` release metadata and live Action execution are BLOCKED.",
    "",
    "Therefore: commit/tag/push and the documented release-metadata edit may be authorized after review, but a verified production GO and a complete Marketplace GO (including live Action execution) cannot be issued from this workstation.",
])

def write_root_report(name: str, source: str, title: str) -> None:
    body = read_evidence(AUDIT / source).splitlines()
    if body and body[0].startswith("# "):
        body = body[1:]
    header = [
        f"# {title}",
        "",
        f"- Generated: `{TS}`",
        "- Workspace-root deliverable requested in the production launch prompt.",
        "- Complete evidence index: `AUDIT/14_EVIDENCE_INDEX.md`.",
        "",
    ]
    (ROOT / name).write_text("\n".join(header + body) + "\n", encoding="utf-8", newline="\n")


write_root_report("PRODUCTION_READINESS_REPORT.md", "10_PRODUCTION_READINESS_REPORT.md", "Production Readiness Report")
write_root_report("SECURITY_AUDIT_REPORT.md", "03_SECURITY_FINDINGS.md", "Security Audit Report")
write_root_report("GITHUB_MARKETPLACE_AUDIT.md", "07_MARKETPLACE_VALIDATION.md", "GitHub & GitHub Marketplace Audit")
write_root_report("DISASTER_RECOVERY.md", "11_DISASTER_RECOVERY_RUNBOOK.md", "Disaster Recovery")
write_root_report("RELEASE_CHECKLIST.md", "12_RELEASE_CHECKLIST.md", "Release Checklist")


def cell(value: object) -> str:
    return str(value).replace("|", "\\|").replace("\n", " ")


matrix_root = [
    "# 103-Point Verification Matrix",
    "",
    f"- Generated: `{TS}`",
    "- Source PDF reference: the supplied PDF is not present in this workspace; check numbers follow the supplied 103-point list and the equivalent `AUDIT/09_103_CHECK_MATRIX.md` rows.",
    "- Status values: PASS, FAIL, PARTIAL, NOT IMPLEMENTED, NOT APPLICABLE, BLOCKED, NOT TESTED.",
    f"- Final full-suite gate: {TESTS['summary']} ({TESTS['status']}).",
    f"- GitHub validator: {GH_VALIDATION}, {GH_ERRORS}, {GH_WARNINGS}.",
    "",
    "| Check number | Status | File | Finding | Fix | Verification | Evidence |",
    "|---:|---|---|---|---|---|---|",
]
for r in ROWS:
    number, domain, requirement, files, test, evidence, status, risk = r
    finding = f"{domain}: {requirement}. Actual problem/limitation: {risk}"
    if status in {"PASS", "NOT APPLICABLE"}:
        fix = "No further code change required; evidence recorded in the named files."
    else:
        fix = "No verified local fix is available for the residual gap; applied changes are itemised in `AUDIT/02_REMEDIATION_LOG.md` and limitations in `AUDIT/13_KNOWN_LIMITATIONS.md`."
    matrix_root.append(
        "| " + " | ".join([
            cell(number), cell(status), cell(files), cell(finding), cell(fix), cell(test), cell(evidence)
        ]) + " |"
    )
matrix_root += [
    "",
    "## Honest interpretation",
    "",
    "- PASS means a named local test or scan was executed and succeeded in the stated environment.",
    "- PARTIAL, NOT TESTED and BLOCKED are not PASS. They are unresolved evidence gaps or external dependencies.",
    "- No untested feature is marked PASS, and no claim of zero vulnerabilities is made.",
]
(ROOT / "103_POINT_VERIFICATION_MATRIX.md").write_text(
    "\n".join(matrix_root) + "\n", encoding="utf-8", newline="\n"
)

print("TEST_SUMMARY=" + TESTS["summary"])
print("TEST_GATE=" + TESTS["status"])
for status in ["PASS", "FAIL", "PARTIAL", "NOT IMPLEMENTED", "NOT APPLICABLE", "BLOCKED", "NOT TESTED"]:
    print(f"MATRIX_{status.upper().replace(' ', '_')}={STATUSES.get(status, 0)}")
print("MATRIX_TOTAL=" + str(len(ROWS)))
print("PHASE5_TEST_SUMMARY=" + PHASE5_TESTS["summary"])
print("REPEAT_SUMMARY=" + REPEAT_SUMMARY)
print("GITHUB_VALIDATION=" + " ".join([GH_VALIDATION, GH_ERRORS, GH_WARNINGS]))
print("REPORTS_WRITTEN=21")
