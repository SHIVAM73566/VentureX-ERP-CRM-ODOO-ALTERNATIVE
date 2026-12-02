# Disaster Recovery

- Generated: `2026-12-01 17:25 UTC`
- Workspace-root deliverable requested in the production launch prompt.
- Complete evidence index: `AUDIT/14_EVIDENCE_INDEX.md`.


- Timestamp: `2026-12-01 17:25 UTC`
- Status: **procedure documented; restore drill BLOCKED** until an isolated staging environment and backup artifacts are available.

## Objectives (documented targets; not yet proven by drill)

- RTO: 4 hours for application recovery to a clean staging/hosted environment.
- RPO: 15 minutes for database writes when point-in-time recovery is enabled.
- These are planning targets, not measured recovery results.

## Incident entry checklist

1. Declare incident severity and assign an incident commander.
2. Record UTC start time in `docs/POSTMORTEM_TEMPLATE.md`.
3. Preserve evidence: do not delete logs, repositories, or snapshots.
4. Confirm whether the event is data loss, corruption, compromise, or infrastructure failure.

## Database recovery

1. Freeze writes to the affected database if corruption or unauthorized access is suspected.
2. Identify the last known-good backup and its timestamp.
3. Restore into an **isolated** database, never over production directly.
4. Run `php artisan migrate --force` only after the restored schema version is confirmed.
5. Run integrity checks: `php artisan migrate:status`, row counts for core tables, tenant counts, and invoice/payment reconciliation.
6. Have the business owner validate sample records before any cutover.

## File and object storage recovery

1. Restore private storage from the backup snapshot to an isolated path.
2. Verify `storage/app/private`, uploaded documents, logos, and generated invoices.
3. Re-run `php artisan storage:link` only after verifying the intended public link target.

## Application source recovery

1. Clone the public repository at the approved release tag/commit.
2. Verify the release checksum against the signed release note.
3. Confirm no `.env`, key, database dump, or generated cache is present.
4. Install locked dependencies and rebuild assets.

## Secrets recovery and rotation

1. Restore secrets from the owner-controlled secret manager, not from Git.
2. If exposure is suspected, rotate first and record affected services.
3. Never rewrite Git history without explicit owner approval and collaborator coordination.

## DNS, SSL, queue, AI provider, and GitHub recovery

- DNS: restore records from the DNS provider export; keep TTL low during incident response.
- SSL: reissue Let's Encrypt certificate or restore the certificate from the owner-controlled store.
- Queue: inspect failed jobs, restart the worker, and replay only idempotent jobs after verifying state.
- AI providers: restore encrypted keys from the secret manager; re-run the provider connection check without echoing keys.
- GitHub: recover from the remote repository and release tag; do not force-push or rewrite history.

## Full redeployment outline

1. Provision an isolated host with PHP 8.4, MySQL, Nginx, Node, and required extensions.
2. Deploy the verified source artifact.
3. Restore database and private files.
4. Install dependencies, build assets, set permissions, and configure caches.
5. Start queue worker and scheduler.
6. Verify `/health` and `/healthz`, login, tenant scoping, invoice PDF, and one AI/RAG query.
7. Switch DNS only after validation.

## Scheduled recovery drill

Required before production GO: perform one full isolated restore, record actual RTO/RPO, and attach the evidence to `AUDIT/14_EVIDENCE_INDEX.md`.
