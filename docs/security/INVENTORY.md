# Sentinel Brain — Component Inventory

Product: **VentureX ERP & CRM**
Version: `2.7.1` (release archives `v2.7`)
Branch: `feature/sentinel-brain-integration`
Document status: verified against the working tree on 2026-12-13.

This document inventories every component that makes up the Sentinel Brain
security layer, the enterprise dataset that feeds the AI/knowledge plane, and
the verification assets that prove the layer behaves as designed.

---

## 1. Sentinel runtime

| Component | Path | Responsibility |
|---|---|---|
| Runtime facade | `app/Sentinel/Sentinel.php` | Request scoring orchestration, HMAC-SHA-256 telemetry append, AI prompt inspection, containment, operational status snapshot. |
| Request guard | `app/Sentinel/SentinelGuard.php` | HTTP middleware. Fails **open** on detection faults, denies only in `enforce` mode, returns 403/429 responses. |
| Service provider | `app/Sentinel/SentinelServiceProvider.php` | Binds the keyring, audit chain, vault, scorer and governance singletons; registers commands. |
| Threat scorer | `app/Sentinel/Core/ThreatScorer.php` | Deterministic 0–100 scoring. Content-only detection is capped at `PATTERN_CAP = 50`; blocking requires corroborating behavioural signals. |
| Audit chain | `app/Sentinel/Core/AuditChain.php` | Independent HMAC-SHA-256 hash chain (genesis → sealed records). Verifies sequence continuity, payload tampering and checkpoint hashes. |
| Crypto vault | `app/Sentinel/Core/CryptoVault.php` | AES-256-GCM envelope encryption bound to a context string (tenant/resource/row), so ciphertext cannot be replayed across contexts. |
| Keyring | `app/Sentinel/Core/Keyring.php` | Key resolution order: explicit env keyring → atomic key file (`storage/app/private/sentinel/*-keys.json`, mode 0600) → `APP_KEY`-derived fallback. |

The Sentinel chain is **separate** from the existing Rust/PHP audit chain
(`app/Services/Security/AuditChain.php`, SHA-256 + HMAC-SHA512). Both are kept
so existing ledger history and verification stay valid.

## 2. Governance

| Component | Path | Responsibility |
|---|---|---|
| Proposal queue | `app/Sentinel/Governance/ProposalQueue.php` | AI/self-training may only **propose**. A human approves, then only bounded `rag_weight_batch` changes are applied. Out-of-envelope values are rejected, not clamped. |
| Incident manager | `app/Sentinel/Governance/IncidentManager.php` | Open → contain → resolve incident lifecycle, each transition chained to telemetry. |
| AI evaluator | `app/Sentinel/Governance/AiEvaluator.php` | Records quality, cost and latency per AI call and exposes aggregate gate results. |
| Self-model | `app/Sentinel/Autonomy/SelfModel.php` | Implements the eight self-* verbs (understand, assess, plan, decide, improve, heal, protect, train) with approval enforcement. Reports state; never executes unapproved actions. |

## 3. HTTP surface and UI

| Component | Path | Responsibility |
|---|---|---|
| Security controller | `app/Http/Controllers/SecurityController.php` | Posture, cached self-assessment, pending proposals, open incidents; approve/reject/contain/resolve actions. |
| Security verification controller | `app/Http/Controllers/SecurityVerificationController.php` | Live telemetry and verification endpoints. |
| Admin dashboard | `resources/views/admin/security/index.blade.php` | Sentinel posture, chain head, proposals, incidents, approve/contain controls. |
| Frontend vault | `resources/js/cryptoVault.js` | Browser-side `window.VentureXVault` helper for the same AES-GCM envelope contract; imported by `resources/js/app.js`. |

## 4. CLI

| Command | Path | Purpose |
|---|---|---|
| `sentinel:verify` | `app/Console/Commands/SentinelVerifyCommand.php` | Recomputes and verifies the whole telemetry chain; exit code 0 only when intact. |
| `sentinel:self-audit` | `app/Console/Commands/SentinelSelfAuditCommand.php` | Self-assessment; WARN findings in `monitor` mode are expected until tuning and training baselines exist. |
| `sentinel:governance` | `app/Console/Commands/SentinelGovernanceCommand.php` | Lists pending proposals/incidents and applies approved bounded changes. |

## 5. Rust hardening

| Component | Path | Purpose |
|---|---|---|
| Engine binary | `rust-core/target/release/venturex-security-engine.exe` | Five-layer security engine (zero-trust, crypto, license, redaction). |
| New CLI commands | `rust-core/src/main.rs` | `tenant-policy` (cross-tenant / destructive-wipe denial, AppSumo stacking rules) and `sanitize-diagnostic` (secret redaction before logs). |
| PHP facade | `app/Services/RustEngine.php`, `app/Services/RustSecurityBridge.php` | Direct argv execution (no shell), allowed command/method whitelist, fail-safe fallback to PHP. |

Existing Rust coverage: 39 library tests + 2 CLI tests + 2 integration tests
(43 total) pass in the release profile.

## 6. Enterprise dataset (AI/knowledge plane)

Generator: `database/seeders/generate_venturex_enterprise_data.py`
Output: `storage/app/enterprise_training_data/` (CSV mirrors + human-readable XLSX + `_manifest.json`)

| Dataset | Rows |
|---|---:|
| Employees | 5,000 |
| Suppliers | 10,000 |
| Products / SKUs | 25,000 |
| Purchase orders | 50,000 |
| Customers (CSV) | 800,000 |
| Customers (Excel subset) | 50,000 |
| Sales pipeline / deals | 100,000 |
| Daily sales / invoices | 250,000 |
| General ledger | 150,000 |
| AP/AR aging | 4 |
| **Total imported** | **1,390,004** |

Verified properties:

- `audit_human_datasets()` gate is loud and calls `sys.exit(1)` on any finding;
  the last full run reported `AUDIT PASSED: 0 errors across 7 datasets`.
- General ledger balances exactly: `9,015,023,545.77 == 9,015,023,545.77`.
- 800,000 contiguous unique customer IDs; all foreign keys resolve.
- Locale-accurate names/phones/emails and B2B pricing/seasonality; no robotic
  placeholders.

Importer: `php artisan venturex:import-enterprise-data` streams 5,000-row chunks
into separate `enterprise_*` analytics tables. It never touches live tenant ERP
tables. Last full import: 1,390,004 rows across 9 datasets in 359.4 s, peak
memory 52 MB, 0 errors.

Benchmark: `php artisan venturex:benchmark-enterprise-data` ran 16 probes, every
probe confirmed index-backed, median latency 0.11–13.25 ms (`<100 ms` budget),
result `Benchmark PASSED`.

## 7. Configuration and migrations

- `config/sentinel.php` — mode, thresholds, rate/abuse limits, keyring,
  AI inspection, self-training approval gate, agentic autonomy gate.
- `.env.example` — documented `SENTINEL_*` and agentic flags (no secrets).
- `database/migrations/2026_12_11_000000_create_sentinel_tables.php` — events,
  chain head, incidents, proposals, AI evaluations.
- `database/migrations/2026_12_11_000002_create_sentinel_governance_tables.php` —
  governance/proposal support tables.
- `database/migrations/2026_12_11_000001_create_enterprise_dataset_tables.php` —
  `enterprise_*` analytics tables plus composite indexes.

## 8. Verification assets

| Asset | Evidence |
|---|---|
| PHP suite | 703 tests / 24,920 assertions / 0 failures (pre-Sentinel baseline). Sentinel adds `tests/Feature/SentinelBrainTest.php` (11 tests). |
| Sentinel tests | `SentinelBrainTest`: 11 passed, 61 assertions. |
| Rust suite | 43 passed, 0 failed. |
| Python repetition gate | `requested=5556, completed=5556, failed=0, skipped=0` (6,554 s). |
| Repository scanner | 39 leads, all manually verified benign. |
| Stress evidence | `C:\Users\chatu\vx-evidence-2026-12-11\` (logs, JUnit XML, state JSON). |

## 9. Explicit non-goals / protected artifacts

- No migration of the application wholesale to Rust.
- No force-push; no rewriting history.
- No secrets, `.env`, `.env.bak-*`, AppSumo code CSVs, or generated ~300 MB
  datasets in commits or buyer ZIPs.
- Unreviewed Dependabot major upgrades are not merged without owner approval.
