# What Improved After Integrating Rust Into VentureX ERP & CRM

**Engine:** `rust-core/` — `venturex-security-engine` v0.1.0
**Bridge:** `app/Services/RustSecurityBridge.php` (shell-free, argv-only, JSON stdin/stdout)
**Verification command:** `php artisan security:verify`

The Rust engine is an **optional hardening layer**. The Laravel application still runs without it; when the binary is missing, security-sensitive screens show a clear "not built" state instead of crashing. That keeps first-time setup simple while giving production deployments a stronger path.

---

## 1. Security improvements

| Layer | What changed | Business benefit |
|---|---|---|
| Encryption | RSA-4096 OAEP + AES-256-GCM hybrid envelopes | Sensitive payloads can be encrypted at rest/in transit without inventing custom crypto |
| Audit integrity | SHA-256 hash chain + HMAC-SHA512 authentication | Any edited, reordered, or deleted audit entry is detectable |
| Licensing | HMAC, RSA-PSS, and Ed25519 token verification | Offline and online license checks share one verified implementation |
| Import safety | Streaming CSV/JSON sanitizer | Formula injection (`=`, `+`, `-`, `@`), NUL bytes, and oversized cells are neutralized before import |
| Financial math | Exact `i128` integer arithmetic in cents/thousandths/basis points | No floating-point rounding drift in invoices, tax, or ledger totals |
| Tamper detection | AES-GCM authentication tag and audit-chain verification | A modified ciphertext or audit record fails verification instead of silently passing |

The bridge itself adds defense in depth:

- Only ten named commands are allowed.
- The binary is executed directly — **no shell string is built**.
- Input is JSON over stdin and output is validated before use.
- A hard timeout is enforced.
- Secret key material is never logged or returned.

## 2. Integration into real application flows

The engine is no longer only a self-test surface. Each hook is **fail-safe**:
when the binary is missing or returns an error, the existing PHP path runs
unchanged.

| Flow | Integration point | Behaviour |
|---|---|---|
| Audit trail | `App\Services\AuditLogger` + `App\Services\Security\AuditChain` | Every new `audit_logs` row is sealed into a global SHA-256/HMAC-SHA512 chain (`chain_hash`, `chain_mac`, `chain_prev_hash`) |
| Audit verification | `php artisan audit:verify` | Recomputes each payload, verifies every hash/MAC/link, fails non-zero on tampering or reordering |
| Imports (CSV/XLSX) | `App\Services\Import\ImportService::sanitizeRows` and `ProcessImportJob` | Parsed rows pass through the Rust formula-injection sanitizer before preview, storage or import; genuine negative numbers are restored |
| Invoice math | `App\Services\FinancialIntegrityService` + `AutoJournalService::recordInvoice` | PHP stays authoritative; the exact-decimal ledger cross-checks persisted totals and logs any drift beyond the rounding tolerance |
| Financial audit | `php artisan finance:verify` | Re-verifies persisted invoices against the engine and fails non-zero on mismatch |
| Client licences | `App\Services\ClientLicenseService` | Detached Ed25519 tokens are verified by Rust first, with a libsodium fallback |

Integration flags (all default to enabled):

```dotenv
VENTUREX_RUST_AUDIT_CHAIN=true
VENTUREX_RUST_IMPORT_SANITIZER=true
VENTUREX_RUST_FINANCIAL_ENGINE=true
# Optional: separate audit HMAC secret (defaults to APP_KEY)
VENTUREX_RUST_AUDIT_SECRET=
```

## 3. Application reliability improvements

- `php artisan security:verify` runs an end-to-end self-test: engine health, RSA-4096/AES-256-GCM roundtrip, tamper rejection, audit-chain validity, CSV formula blocking, and exact-decimal totals.
- `php artisan audit:verify` validates the live audit chain, and `php artisan finance:verify` re-checks persisted invoices.
- `SystemHealthController` now degrades cleanly when PHP shell functions are disabled (the hardened Docker image), so the health page no longer reports a false failure for Node.js or queue-worker probes.
- Document uploads fail closed: if no scanner is configured, the file is quarantined rather than silently trusted. A scanner can now be configured with `SECURITY_UPLOAD_SCAN_COMMANDS`.
- Release packages include the full Rust source, manifests, and lockfile, so buyers can audit and rebuild the engine.

## 4. Measured verification (current run)

```text
cargo fmt --check                                  exit 0
cargo clippy --all-targets -- -D warnings          exit 0, 0 warnings
cargo test --all-targets                           39 unit + 2 integration passed, 0 failed
cargo build --release                              exit 0
php artisan security:verify                        8/8 PASS, exit 0
php artisan test tests/Feature/RustIntegrationTest.php
                                                   5 passed, 19 assertions
python -m unittest discover -s ai-trainer         20 passed, 0 failed
python ai-trainer/venturex_trainer.py --self-test  status OK, exit 0
composer validate --no-check-publish               exit 0
composer audit --locked                            No security vulnerability advisories found, exit 0
```

Evidence files:

- `AUDIT/evidence/phase2_rust_recheck.txt`
- `AUDIT/evidence/phase2_security_verify.txt`
- `AUDIT/evidence/phase1_composer_finalize.txt`

## 5. What did **not** change

- No UI redesign, navigation change, or workflow change.
- No customer, ERP, or CRM data was reset or deleted.
- No AppSumo code, `.env`, private key, or Stripe secret is included in the source or release ZIP.
- Rust is not required to boot the app; it strengthens deployments that build it.

## 6. How to verify it yourself

```bash
# Build and test the engine (GNU toolchain on Windows, default toolchain on Linux/macOS)
cd rust-core
cargo fmt --check
cargo clippy --all-targets -- -D warnings
cargo test --all-targets
cargo build --release

# Verify the Laravel bridge end to end
cd ..
php artisan security:verify
```

On Windows without the MSVC linker, use the GNU toolchain and MinGW:

```powershell
rustup toolchain install stable-x86_64-pc-windows-gnu
$env:PATH = "C:\path\to\mingw64\bin;$env:PATH"
cargo +stable-x86_64-pc-windows-gnu build --release --manifest-path rust-core/Cargo.toml
```

Or use the helper:

```bash
php artisan rust:build
php artisan rust:keys
```

## 7. Zero-trust policy and Python learning modules (2026-12-09)

`rust-core/src/zero_trust.rs` adds deterministic, dependency-free guards:

- `constant_time_eq` for signature, MAC and hash comparison.
- `evaluate_entitlement_policy`: denies cross-tenant access, zero tenants,
  more than two stacked AppSumo codes, and any destructive customer/ERP data
  wipe.
- `sanitize_diagnostic_line`: redacts webhook/API secrets, `VX-****-****`
  vouchers, email addresses and card-like numbers while preserving the
  original spacing, punctuation and newlines.

`ai-trainer/` adds a bounded, offline evaluation engine with gated promotion,
correction capture, structured reflection memory, atomic writes inside
`storage/ai_training/`, and secret redaction. Its self-healing loop repairs
missing domain assertions in an in-memory candidate response and re-evaluates
(capped at three attempts); `--train N` chains evaluate -> self-heal ->
reflection -> gated promotion -> checksum verification (capped at five cycles).
It also exposes a deterministic self-model (capabilities, limits, coverage,
confidence) and per-case reasoning traces; these are bounded self-description,
not consciousness. It never edits live PHP controllers or migrations.

```bash
rustup run stable-x86_64-pc-windows-gnu cargo test --manifest-path rust-core/Cargo.toml --all-targets
python -m unittest discover -s ai-trainer -p "test_*.py" -v
python ai-trainer/venturex_trainer.py --self-test
python ai-trainer/venturex_trainer.py --train 3
python ai-trainer/venturex_trainer.py --self-assess
```

## 8. Measured Rust share and why there is no artificial 79-89% target (2026-12-10)

Counts measured on the current tree (first-party source, excluding `vendor/` and
`node_modules/`):

| Layer | Files | Lines of code |
|---|---|---|
| Rust core (`rust-core/src`) | 9 | 2,130 |
| PHP application (`app/`, `routes/`, `config/`, `database/`) | - | 43,115 |
| Python trainer (`ai-trainer/`) | - | 1,222 |

Rust currently represents about **4.7%** of first-party Rust+PHP source lines.
The Rust core already owns the deterministic, security-sensitive and
accounting-critical primitives where it adds real value: zero-trust policy,
constant-time comparison, sanitisation/redaction, decimal money arithmetic,
billing entitlement policy, audit-chain and licence signing. `cargo test`
covers 39 unit and 2 integration tests (41 passing).

Moving 79-89% of the application to Rust would mean rewriting tens of
thousands of lines of working, tested PHP business logic (controllers,
Eloquent models, migrations, policies, Blade views) and would directly
contradict the engineering rule "preserve working features". It would also
move financial/ERP semantics away from the framework guarantees the tests
already exercise. No such rewrite is performed, and no arbitrary percentage
is reported as achieved.

The correct approach - used here - is to keep Rust on the hot, deterministic
seams and to grow it only with a benchmark and a regression test per component.
