<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Failed-job (dead letter) inspection. Operators can list recent failures
 * and then use Laravel's built-in `queue:retry <id>` or `queue:retry all`.
 */
class FailedJobReportCommand extends Command
{
    protected $signature = 'queue:failed:report {--json : Emit JSON instead of a table}';

    protected $description = 'Report dead-lettered (failed) queue jobs without exposing payloads';

    public function handle(): int
    {
        if (! Schema::hasTable('failed_jobs')) {
            $this->warn('The failed_jobs table is not present. Run migrations first.');

            return self::SUCCESS;
        }

        try {
            $jobs = DB::table('failed_jobs')
                ->orderByDesc('id')
                ->limit(100)
                ->get(['id', 'uuid', 'connection', 'queue', 'exception', 'failed_at']);
        } catch (Throwable) {
            $this->error('Unable to read the failed_jobs table.');

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'count' => $jobs->count(),
                'jobs' => $jobs->all(),
            ]));

            return self::SUCCESS;
        }

        $this->info('Failed jobs (most recent first): '.$jobs->count());
        foreach ($jobs as $job) {
            $this->line(sprintf(
                '#%s | %s | %s | %s | %s',
                $job->id,
                $job->connection,
                $job->queue,
                $job->failed_at,
                class_basename((string) $job->exception)
            ));
        }
        $this->comment('Retry with: php artisan queue:retry <id>  (or queue:retry all)');

        return self::SUCCESS;
    }
}
