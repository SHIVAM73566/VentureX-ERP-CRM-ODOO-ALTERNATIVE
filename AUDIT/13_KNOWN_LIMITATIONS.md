# Known Limitations

- Timestamp: `2026-12-01 17:25 UTC` (updated `2026-12-02`)

1. Composer CLI is not installed locally; `composer validate` and `composer audit` could not be reproduced outside CI.
2. `gh` is installed but unauthenticated; remote branch protection, secrets, PR creation, tags, and Marketplace settings are unverified.
3. No staging or production infrastructure access was provided; staging parity, deployment, DNS, SSL renewal, email authentication, uptime, and alerting remain BLOCKED.
4. No backup artifacts or isolated restore target were available; the disaster recovery runbook is documented but not exercised.
5. Four local migrations are pending (two pre-existing plus the two new employee-scale index migrations); no production migration was executed and staging migration verification is absent.
6. Personal absolute paths remain in 8 documentation/evidence files. They are not secrets; functional release helper scripts were made portable in this cycle.
7. AI/RAG limitations: versioned eval cases, lexical grounding checks, bounded backoff, spend caps, context trimming and tenant/user/model cache-key isolation are now tested locally. Streaming, semantic factuality, live cost-cap concurrency, and real-provider timing failures remain untested. Prompt injection mitigation is tested but not claimed to be eliminable.
8. Tax/VAT quotes, cookie consent and CORS now have passing local regressions. Proration, data export, full accessibility auditing, debouncing, image optimization, CDN evaluation, load execution and staging performance remain unevidenced or partial and are classified accordingly.
9. The separate GitHub Action's Marketplace listing is live, but correcting the stale `v1.3.0` release metadata and executing a real-server deployment require an authenticated account and an authorized Ubuntu host.
10. The universe of scanned content excludes generated/vendor binary internals from line-by-line audit; dependency manifests, lockfiles, build outputs, and scanners were used instead.
11. No honest claim of zero vulnerabilities is made. Results apply to the scanned files, tests, and environment described in this audit.
