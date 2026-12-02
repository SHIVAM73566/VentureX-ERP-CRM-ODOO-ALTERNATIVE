# Failed Job (Dead Letter) Recovery Runbook

VentureX queues heavy work (self-training, agent rules, billing reconciliation) on the configured queue driver. Failed jobs are captured in the `failed_jobs` table.

## Inspect

```bash
php artisan queue:failed:report
php artisan queue:failed:report --json
php artisan queue:failed
```

The report shows id, connection, queue, failure time and exception class. Payloads are never printed because they may contain business data.

## Retry

```bash
php artisan queue:retry <id>       # one dead-lettered job
php artisan queue:retry all        # all dead-lettered jobs
php artisan queue:forget <id>      # discard a job that cannot be retried
```

Before a bulk retry, fix the root cause (missing provider key, unavailable database, bad payload) and verify the worker can process a single job:

```bash
php artisan queue:work --stop-when-empty --tries=3 --backoff=10
```

## Monitoring

- `php artisan schedule:heartbeat` is scheduled every 5 minutes. Alert if the `schedule:heartbeat` cache key is older than 15 minutes: `php artisan tinker --execute="echo cache('schedule:heartbeat');"`.
- `queue:failed:report` is scheduled daily at 04:00. Alert on a non-zero failed-job count.
- After a worker outage, reconcile billing with `php artisan billing:reconcile` (requires `STRIPE_SECRET`).

## Escalation

If failures span multiple queues or a migration is involved, stop workers, snapshot the database, capture the exception classes from the report and follow `docs/POSTMORTEM_TEMPLATE.md` after recovery.
