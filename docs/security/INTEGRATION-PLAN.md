# Sentinel Brain — Integration Plan

This plan records how Sentinel was wired into VentureX ERP & CRM without
breaking existing routes, features, data, history or version identity.

Guiding constraints:

- **Monitor first.** Ship in `SENTINEL_MODE=monitor`; enforcement is an explicit
  operator decision after false-positive tuning.
- **Fail open on detection.** A keyring/cache fault must never take the ERP down.
- **Fail closed on authority.** AI may propose but never bypass permissions,
  disable auth, escalate admin rights, fine-tune on confidential data, or deploy
  unvalidated behaviour.
- **Additive only.** New telemetry chain and `enterprise_*` tables sit beside the
  existing audit chain and live tenant data.

---

## Phase 1 — Enterprise dataset

1. Generate six human-realistic datasets plus AP/AR aging with
   `database/seeders/generate_venturex_enterprise_data.py`.
2. Enforce the `audit_human_datasets()` gate; any finding calls `sys.exit(1)`
   and aborts the build.
3. Emit CSV mirrors (byte-identical to workbook sheets), human-readable XLSX
   copies, and `_manifest.json`.
4. Import with `venturex:import-enterprise-data` in 5,000-row chunks into
   `enterprise_*` tables with composite indexes.
5. Prove `<100 ms` indexed reads with `venturex:benchmark-enterprise-data`.

Result: 1,390,004 rows imported, 0 errors, all 16 benchmark probes index-backed.

## Phase 2 — Sentinel core integration

1. Register `SentinelServiceProvider` in `bootstrap/providers.php`.
2. Register the `sentinel` middleware alias and append it to the `web` guard in
   `bootstrap/app.php`, **after** `SuperBrainShield` so existing protection keeps
   first refusal.
3. Add the two Sentinel migrations; run them (SQLite locally, MySQL in CI).
4. Wire AI egress: `AiGateway` calls `Sentinel::inspectPrompt()` on the original
   system/user prompts and `AiEvaluator::record()` for quality/cost/latency.
5. Wire training: `SelfTrainingPipeline` emits `rag_weight_batch` proposals when
   approval is required instead of mutating retrieval weights.
6. Wire autonomy: `AgenticEngine::needsApproval()` plus
   `agents:run --approved-by=<user-id>`; scheduled unattended runs are skipped
   unless `SENTINEL_AGENT_ALLOW_UNATTENDED=true`.
7. Add `resources/js/cryptoVault.js` to the Vite graph as `window.VentureXVault`.
8. Add the admin dashboard at `resources/views/admin/security/index.blade.php`.

## Phase 3 — Rust hardening

1. Add `tenant-policy` and `sanitize-diagnostic` to `rust-core/src/main.rs`,
   reusing the existing `zero_trust` policy/redaction functions.
2. Whitelist both commands in `RustSecurityBridge` and expose façade methods on
   `RustEngine`.
3. Add Rust CLI tests and PHP `RustIntegrationTest` coverage.
4. Build the release binary and verify smoke output:
   - `DENY_CROSS_TENANT_ACCESS` for a cross-tenant request.
   - `[REDACTED_SECRET]` for a diagnostic containing a webhook secret.

## Phase 4 — Verification and release

1. `SentinelBrainTest` — chain, vault, scorer, guard, proposals, incidents,
   self-model, telemetry, honeypots.
2. Full PHP suite, Rust suite, Python repetition/scan, Node vault, Pint,
   PHPStan, JS lint.
3. Rebuild and verify release ZIPs; update SHA/Gumroad metadata.
4. Commit on `feature/sentinel-brain-integration` (no force-push), push, then
   confirm CI / Pages / Security / Marketplace status.

---

## Request lifecycle (enforce mode)

```
Request
  └─ web middleware
       ├─ SuperBrainShield            (existing)
       └─ SentinelGuard
            ├─ enabled? allowlisted IP?      → pass through
            ├─ ban cache hit?                → 403 (deny outside try/catch)
            ├─ Sentinel::evaluate()
            │    ├─ ThreatScorer patterns (capped at 50)
            │    ├─ behavioural signals (rate/enum/auth/403/upload/honeypot)
            │    └─ action: allow | monitor | throttle | block
            ├─ block   → contain() + 403
            ├─ throttle→ 429 after repeated slow hits
            ├─ monitor → record to HMAC chain, pass through
            └─ allow   → pass through
```

## Self-improvement lifecycle

```
nightly job / AI
  └─ ProposalQueue::propose(kind, payload, rationale, risk)
        └─ sentinel_proposals (status=pending)
              └─ human approve()  (admin dashboard / sentinel:governance)
                    └─ ProposalQueue::applyApproved()
                          └─ only bounded `rag_weight_batch`
                                └─ enforce min/max envelope, reject hostile input
```

Unknown proposal kinds are never executed automatically.

## Rollback

- Set `SENTINEL_ENABLED=false` to disable the guard without touching code.
- Keep `SENTINEL_MODE=monitor` to record without enforcement.
- Revert the `web`-guard append and provider registration to remove the layer;
  Sentinel tables are additive and can be dropped without affecting ERP data.
- `enterprise_*` tables are isolated from live tenant tables and can be dropped
  independently.
