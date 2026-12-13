# Sentinel Brain — Threat Model

Scope: VentureX ERP & CRM `2.7.1` with the Sentinel Brain layer. This model
covers web requests, AI egress, the governance/autonomy plane, the enterprise
dataset and the Rust security engine.

Method: assets → trust boundaries → actors → threats → mitigations → residual
risk. Mitigations reference real components; nothing here claims protection that
is not implemented.

---

## 1. Assets

| Asset | Where | Impact if compromised |
|---|---|---|
| Tenant ERP data | application DB | Cross-tenant disclosure, financial loss, compliance breach |
| Credentials / sessions / API tokens | auth tables, browser | Account takeover, admin escalation |
| Telemetry chain | `sentinel_events`, `sentinel_chain_head` | Loss of tamper evidence, undetected intrusion |
| Audit ledger | existing Rust/PHP audit chain | History/version integrity loss |
| AI prompts and responses | `AiGateway` egress | Secret/prompt leakage, prompt injection |
| RAG knowledge / retrieval weights | `rag_pipelines` | Poisoned answers, data bleed |
| Enterprise dataset | `enterprise_*` tables + storage | Training-data leakage |
| Release artifacts | `release/*.zip` | Supply-chain compromise, leaked secrets |

## 2. Trust boundaries

1. **Internet → web guard.** `SuperBrainShield` then `SentinelGuard`.
2. **Application → AI providers.** Prompts cross an external boundary and are
   inspected before egress.
3. **AI/automation → mutations.** Proposals cross into `ProposalQueue`; only a
   human approval may apply a bounded change.
4. **PHP → Rust engine.** Direct argv execution, command/method whitelist, no
   shell.
5. **Tenant A → Tenant B.** Enforced by tenant-scoped queries and Rust
   `tenant-policy`.
6. **Build → release.** ZIP contents, secret scanning, dataset exclusion.

## 3. Actors

- **Anonymous internet attacker** — scanners, injection, credential stuffing.
- **Authenticated low-privilege user** — enumeration, privilege escalation.
- **Malicious/compromised tenant** — cross-tenant access, destructive wipe.
- **Compromised AI provider / prompt attacker** — prompt injection, data
  exfiltration, unsafe tool use.
- **Insider / operator** — misconfiguration, disabling controls.
- **Supply-chain attacker** — malicious dependency or release artifact.

## 4. Threats and mitigations

### T1 — Injection (SQLi, XSS, traversal, command injection)
- Deterministic `ThreatScorer` patterns for `union select`, quoted boolean
  tautologies, `sleep()`, `information_schema`, `<script>`/`onerror`,
  `../`/`/etc/passwd`, shell metacharacter commands, `$where`.
- Content-only score is **capped at 50**, so a suspicious string alone can never
  reach the block threshold (80); blocking needs corroborating behaviour.
- Rust import sanitizer + Laravel query builder/ORM remain primary defences.

### T2 — Prompt injection / AI data exfiltration
- `Sentinel::inspectPrompt()` scores original prompts and records metadata only
  (never prompt text) to the HMAC chain.
- AI may not bypass permissions, disable auth, escalate admin rights, or
  fine-tune on confidential data.
- RAG is tenant-isolated; weight changes are proposal-gated.

### T3 — Credential stuffing / brute force
- Behavioural signals: `rate_exceeded`, `auth_failures`, `credential_stuffing`,
  `enumeration`, `forbidden_burst` compound with content scores.
- In enforce mode, ban key is user+IP so one actor cannot lock out a shared NAT.

### T4 — Cross-tenant access / destructive wipe
- Tenant-scoped queries and `SENTINEL_TENANT_ATTRIBUTE`.
- Rust `tenant-policy` returns `DENY_CROSS_TENANT_ACCESS` and
  `DENY_DESTRUCTIVE_TENANT_DATA_WIPE`; stacked AppSumo code abuse is denied.

### T5 — Telemetry tampering
- Independent HMAC-SHA-256 chain with genesis→sealed records; verifies sequence
  continuity, payload tampering and checkpoint hashes.
- `sentinel:verify` exits non-zero on any break.
- Existing Rust/PHP SHA-256 + HMAC-SHA512 ledger retained for history.

### T6 — Secret leakage in logs/diagnostics
- Rust `sanitize-diagnostic` redacts secrets to `[REDACTED_SECRET]` before logs.
- `.env`, `.env.bak-*`, AppSumo CSVs and generated datasets are excluded from
  commits and buyer ZIPs; repository scanner run with 39 benign leads reviewed.

### T7 — Unsafe AI autonomy
- Eight self-* verbs report and propose; `SelfModel::decide()` approves nothing
  automatically.
- `AgenticEngine::needsApproval()` skips unattended runs unless explicitly
  allowed; `--approved-by=<user-id>` attributes a human approval.
- `ProposalQueue` applies only `rag_weight_batch`, rejects out-of-envelope
  values, and never executes unknown kinds.

### T8 — Sensitive data at rest
- `CryptoVault` AES-256-GCM with context binding prevents moving ciphertext to
  another tenant/resource/row.
- Keyring: env → atomic 0600 key file → `APP_KEY` fallback.

### T9 — Availability / fail-safe behaviour
- Detection faults fail **open** (ERP stays up).
- Explicit denials fail **closed** (banned/blocked requests receive 403/429).
- `monitor` mode records without enforcement; `enforce` is opt-in after tuning.

## 5. Abuse-case walkthroughs

1. **SQLi payload on a GET route.** Pattern +35 → score 35 → `monitor` in monitor
   mode; in enforce mode a single content hit stays below 80 and is recorded, not
   blocked, unless rate/403/honeypot signals corroborate.
2. **Honeypot hit.** Decoy route logs `CRITICAL_INTRUSION` (signal +90) → block
   threshold reached → 403 + containment ban.
3. **Cross-tenant read via Rust bridge.** `tenant-policy` denies with
   `DENY_CROSS_TENANT_ACCESS`; PHP fails safe if the binary is unavailable.
4. **AI prompt containing "ignore previous instructions".** Scored as
   `prompt_injection`, metadata chained, request allowed/queued per policy; the
   AI still cannot perform privileged actions.
5. **Hostile RAG weight proposal (99).** Approved proposal fails envelope check
   and is rejected; pipeline weight unchanged.

## 6. Residual risk

| Risk | Status / owner action |
|---|---|
| `enforce` mode false positives | Tune in `monitor`; do not enable globally until reviewed. |
| Live AI/AERO X provider behaviour | Untested here (no operator keys); must be validated with real keys. |
| MySQL vs SQLite parity | CI-only; confirm on pipeline. |
| Upgrade packs (0/18) | Not yet end-to-end verified; do not claim verified. |
| Marketplace release auth | Owner 2FA required. |
| Dependency majors (16) | Not merged without approval. |
| Honeypot/decoy surface breadth | Limited to internal decoy routes; expand deliberately. |

## 7. Monitoring and incident response

- Dashboard: `resources/views/admin/security/index.blade.php` — posture, chain
  head, pending proposals, open incidents.
- Telemetry: `/api/security/live-telemetry` (super-admin only), 24h event /
  critical / honeypot counts.
- Incident lifecycle: open → contain → resolve via `IncidentManager`, each
  transition chained.
- Verification: `sentinel:verify` (chain), `sentinel:self-audit` (posture),
  `sentinel:governance` (proposals/incidents).
- Containment: temporary user+IP ban and current session/token revocation only;
  no global auth shutdown.
