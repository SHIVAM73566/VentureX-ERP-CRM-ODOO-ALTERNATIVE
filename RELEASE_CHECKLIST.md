# Release Checklist

- Generated: `2026-12-01 17:25 UTC`
- Workspace-root deliverable requested in the production launch prompt.
- Complete evidence index: `AUDIT/14_EVIDENCE_INDEX.md`.


- Timestamp: `2026-12-01 17:25 UTC`
- Legend: [x] evidenced locally, [ ] not evidenced / blocked.

## Locally evidenced

- [x] Workspace inspected; pre-existing uncommitted work preserved.
- [x] 12,385 files inventoried (`AUDIT/00_INVENTORY_ALL_FILES.csv`).
- [x] 103 checks classified with evidence (`AUDIT/09_103_CHECK_MATRIX.md`).
- [x] Full backend suite: 690 passed, 24842 assertions, 0 FAIL, 0 ERROR.
- [x] Pint passed; `git diff --check` clean.
- [x] `npm run build` succeeded.
- [x] `npm audit --omit=dev --audit-level=high` reports 0 vulnerabilities.
- [x] Current tracked-file secret scan has 0 active secret-pattern hits.
- [x] GitHub workflow YAML and action references validated.
- [x] GitHub security/contribution/PR/issue/Dependabot/CODEOWNERS metadata added.
- [x] Marketplace applicability documented; primary SaaS vs separate Action separated.
- [x] Live Marketplace listing confirmed at HTTP 200 with latest `v1.3.0`.
- [x] Locally fixable GitHub defects corrected (dead Discussions link, `@v1` reference, Ubuntu 20.04+ claim).
- [x] Disaster recovery runbook and postmortem template created.
- [x] Buyer ZIP refreshed with final docs/config fixes: `release/VentureX-ERP-CRM-v2.7-UNIVERSAL-MASTER.zip`, SHA-256 `73aa1c1f8148de27158cc2c0410c7d895a1e49c50461e7d555be6ba275abe930`.

## Blocked / not evidenced

- [ ] Staging deployment and parity verification.
- [ ] Production migration application in staging with backup first.
- [ ] Backup restore drill with measured RTO/RPO.
- [ ] Branch protection and required status checks verified in GitHub.
- [ ] Repository/Actions secrets reviewed in GitHub settings.
- [ ] DNS, SPF/DKIM/DMARC, SSL renewal, uptime, and alerts verified.
- [ ] Authenticated correction of the stale `v1.3.0` release title/body from the prepared notes.
- [ ] Live Action inputs/outputs tested on an authorized Ubuntu server.
- [ ] Composer validate/audit run locally (Composer CLI unavailable; CI covers this).

## Authorization gates

- No commit was created.
- No push, PR, tag, force-push, history rewrite, or publication was performed.
- Do not run `git add -A` without reviewing the substantial pre-existing user changes first.
