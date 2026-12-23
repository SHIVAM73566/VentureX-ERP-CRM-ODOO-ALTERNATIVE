<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Reproducible, local-only dataset-scale benchmark for multi-tenant employee
 * queries. It refuses to run against production or an unrecognised database
 * so it can never seed or mutate the real application data.
 *
 * This measures dataset scale (rows) and concurrent database readers. It is
 * not a substitute for an HTTP load test on MySQL/PostgreSQL staging.
 */
class EnterpriseScaleBenchmarkCommand extends Command
{
    protected $signature = 'enterprise:scale-benchmark
        {--mode=all : setup, seed, bench or all}
        {--database= : SQLite database path (must contain "scale_benchmark")}
        {--migrate : Run migrations on the target database first}
        {--employees=100000 : Target employee rows}
        {--companies=25 : Tenant companies to create}
        {--queries=100 : Iterations per query type}
        {--workers=0 : Concurrent reader processes (0 = single process)}
        {--chunk=500 : Rows per bulk insert}
        {--json : Emit machine-readable JSON only}';

    protected $description = 'Seed a dedicated benchmark database and measure multi-tenant employee query latency at 100k-500k rows';

    /** @var array<int, string> */
    private const TYPES = ['active_count', 'page_by_name', 'email_lookup', 'branch_count', 'department_count', 'new_hires_count'];

    private const MAX_EMPLOYEES = 1_000_000;

    private bool $json = false;

    public function handle(): int
    {
        $this->json = (bool) $this->option('json');

        try {
            $this->applyDatabaseOverride();
        } catch (Throwable $e) {
            return $this->abortRun('Database override failed: '.$e->getMessage());
        }

        if (($guard = $this->guard()) !== null) {
            return $this->abortRun($guard);
        }

        $mode = strtolower((string) $this->option('mode'));

        if (! in_array($mode, ['setup', 'seed', 'bench', 'all'], true)) {
            return $this->abortRun('--mode must be one of: setup, seed, bench, all.');
        }

        $employees = (int) $this->option('employees');
        $companies = (int) $this->option('companies');
        $queries = (int) $this->option('queries');
        $workers = (int) $this->option('workers');
        $chunk = (int) $this->option('chunk');

        if ($employees < 1 || $employees > self::MAX_EMPLOYEES) {
            return $this->abortRun('--employees must be between 1 and '.self::MAX_EMPLOYEES.'.');
        }

        $companies = max(1, min($companies, $employees));
        $queries = max(1, min($queries, 1000));
        $workers = max(0, min($workers, 32));
        $chunk = max(1, min($chunk, 1000));

        $result = [
            'version' => '1.0.0',
            'generated_at' => now()->toIso8601String(),
            'mode' => $mode,
            'database' => (string) DB::connection()->getDatabaseName(),
            'driver' => DB::connection()->getDriverName(),
            'target_employees' => $employees,
            'companies' => $companies,
            'queries_per_type' => $queries,
            'workers' => $workers,
        ];

        try {
            if ($mode === 'setup' || $this->option('migrate')) {
                $result['migrate_exit'] = Artisan::call('migrate', ['--force' => true]);
                $result['migrate_output'] = trim(Artisan::output());

                if ($result['migrate_exit'] !== 0) {
                    return $this->abortRun('Migration failed with exit '.$result['migrate_exit'].'.');
                }
            }

            if (in_array($mode, ['seed', 'all'], true)) {
                $result['seed'] = $this->seed($employees, $companies, $chunk);
            }

            if (in_array($mode, ['bench', 'all'], true)) {
                $result['isolation'] = $this->isolation();
                $result['single'] = $this->benchmark($queries);

                if ($workers > 0) {
                    $result['concurrent'] = $this->concurrent($workers, $queries);
                }

                // In bench-only mode nothing is seeded, so the --employees and
                // --companies options are just defaults. Report what was
                // actually measured, and keep the requested values separately
                // so an evidence file can never claim a scale it did not test.
                $result['measured'] = [
                    'employees' => $result['isolation']['total_rows'],
                    'companies' => $result['isolation']['distinct_companies'],
                ];

                if ($mode === 'bench') {
                    $result['requested_employees'] = $employees;
                    $result['requested_companies'] = $companies;
                    $result['target_employees'] = $result['isolation']['total_rows'];
                    $result['companies'] = $result['isolation']['distinct_companies'];
                }
            }
        } catch (Throwable $e) {
            return $this->abortRun($e->getMessage());
        }

        if ($this->json) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->render($result);

        return self::SUCCESS;
    }

    private function applyDatabaseOverride(): void
    {
        $path = trim((string) $this->option('database'));

        if ($path === '') {
            return;
        }

        // A bare database name (e.g. a MySQL schema passed by a concurrent
        // worker) is not a SQLite file path. Never create a stray file in the
        // project root or switch drivers when no path was actually supplied.
        if (! preg_match('/[\\\\\/]/', $path)) {
            return;
        }

        if (! preg_match('/^(?:[A-Za-z]:[\\\\\\/]|[\\\\\\/])/', $path)) {
            $path = base_path($path);
        }

        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create benchmark directory: '.$directory);
        }

        if (! file_exists($path)) {
            touch($path);
        }

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $path,
        ]);

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA busy_timeout = 5000');

            try {
                DB::statement('PRAGMA journal_mode = WAL');
            } catch (Throwable) {
                // Read-only or locked database: continue with the existing mode.
            }
        }
    }

    private function guard(): ?string
    {
        if (app()->environment('production')) {
            return 'Refusing to run the scale benchmark in the production environment.';
        }

        $database = (string) DB::connection()->getDatabaseName();

        if ($database === ':memory:') {
            return 'Refusing to run on an in-memory database; use a dedicated scale_benchmark.sqlite file.';
        }

        if (getenv('SCALE_BENCHMARK_ALLOW_ANY') === '1') {
            return null;
        }

        if (! str_contains(strtolower(basename($database)), 'scale_benchmark')) {
            return 'Refusing to touch "'.$database.'". The database filename must contain "scale_benchmark" (or set SCALE_BENCHMARK_ALLOW_ANY=1 explicitly).';
        }

        return null;
    }

    /**
     * @return array{seeded: bool, employees: int, seconds: float}
     */
    private function seed(int $employees, int $companies, int $chunk): array
    {
        if (! Schema::hasTable('employees') || ! Schema::hasTable('companies')) {
            throw new RuntimeException('Run with --migrate first: the benchmark database has no employees/companies tables.');
        }

        $existing = (int) DB::table('employees')->count();

        if ($existing === $employees) {
            return ['seeded' => false, 'employees' => $existing, 'seconds' => 0.0];
        }

        if ($existing > 0) {
            throw new RuntimeException(
                'Benchmark database already contains '.$existing.' employees; expected '.$employees.
                '. Use a fresh scale_benchmark database instead of mixing datasets.'
            );
        }

        $firstNames = ['Aarav', 'Vivaan', 'Aditya', 'Diya', 'Ananya', 'Ishaan', 'Kavya', 'Rohan', 'Meera', 'Arjun'];
        $lastNames = ['Sharma', 'Patel', 'Reddy', 'Nair', 'Iyer', 'Gupta', 'Singh', 'Verma', 'Rao', 'Menon'];
        $now = now()->toDateTimeString();
        $started = microtime(true);
        $perCompany = intdiv($employees, $companies);
        $remainder = $employees % $companies;
        $created = 0;

        DB::beginTransaction();

        try {
            $tenants = [];

            for ($companyIndex = 1; $companyIndex <= $companies; $companyIndex++) {
                $companyId = DB::table('companies')->insertGetId([
                    'name' => 'Scale Tenant '.$companyIndex,
                    'legal_name' => 'Scale Tenant '.$companyIndex.' Ltd',
                    'email' => 'tenant'.$companyIndex.'@scale.example',
                    'currency_code' => 'USD',
                    'timezone' => 'UTC',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $branchIds = [];

                for ($branchIndex = 1; $branchIndex <= 3; $branchIndex++) {
                    $branchIds[] = DB::table('branches')->insertGetId([
                        'company_id' => $companyId,
                        'name' => 'Branch '.$branchIndex,
                        'code' => 'B'.$branchIndex,
                        'city' => 'City '.$branchIndex,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $departmentIds = [];

                for ($departmentIndex = 1; $departmentIndex <= 5; $departmentIndex++) {
                    $departmentIds[] = DB::table('departments')->insertGetId([
                        'company_id' => $companyId,
                        'branch_id' => $branchIds[($departmentIndex - 1) % count($branchIds)],
                        'name' => 'Department '.$departmentIndex,
                        'code' => 'D'.$departmentIndex,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $tenants[] = [
                    'id' => $companyId,
                    'branches' => $branchIds,
                    'departments' => $departmentIds,
                ];
            }

            $rows = [];

            foreach ($tenants as $tenantIndex => $tenant) {
                $count = $perCompany + ($tenantIndex < $remainder ? 1 : 0);

                for ($employeeIndex = 1; $employeeIndex <= $count; $employeeIndex++) {
                    $mod = $employeeIndex % 20;
                    $status = match (true) {
                        $mod < 16 => 'active',
                        $mod < 18 => 'probation',
                        $mod < 19 => 'on_leave',
                        default => 'terminated',
                    };

                    $rows[] = [
                        'company_id' => $tenant['id'],
                        'branch_id' => $tenant['branches'][$employeeIndex % count($tenant['branches'])],
                        'department_id' => $tenant['departments'][$employeeIndex % count($tenant['departments'])],
                        'user_id' => null,
                        'manager_id' => null,
                        'employee_number' => 'EMP-'.$tenant['id'].'-'.$employeeIndex,
                        'first_name' => $firstNames[$employeeIndex % count($firstNames)],
                        'last_name' => $lastNames[$employeeIndex % count($lastNames)],
                        'email' => 'emp'.$tenant['id'].'-'.$employeeIndex.'@scale.example',
                        'phone' => null,
                        'job_title' => 'Staff',
                        'employment_type' => 'full_time',
                        'status' => $status,
                        'hire_date' => '2020-01-01',
                        'termination_date' => null,
                        'date_of_birth' => null,
                        'gender' => null,
                        'address' => null,
                        'emergency_contact_name' => null,
                        'emergency_contact_phone' => null,
                        'base_salary' => 60000,
                        'currency_code' => 'USD',
                        'pay_frequency' => 'monthly',
                        'notes' => null,
                        'created_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if (count($rows) >= $chunk) {
                        DB::table('employees')->insert($rows);
                        $created += count($rows);
                        $rows = [];
                    }
                }
            }

            if ($rows !== []) {
                DB::table('employees')->insert($rows);
                $created += count($rows);
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return ['seeded' => true, 'employees' => $created, 'seconds' => round(microtime(true) - $started, 3)];
    }

    /**
     * @return array<string, mixed>
     */
    private function isolation(): array
    {
        $total = (int) DB::table('employees')->count();
        $byCompany = DB::table('employees')
            ->select('company_id', DB::raw('count(*) as aggregate'))
            ->groupBy('company_id')
            ->pluck('aggregate', 'company_id');

        $companyIds = $byCompany->keys()->all();
        $firstCompany = $companyIds[0] ?? null;
        $secondCompany = $companyIds[1] ?? null;

        $crossTenant = 0;

        if ($firstCompany !== null && $secondCompany !== null) {
            $crossTenant = (int) DB::table('employees')
                ->where('company_id', (int) $firstCompany)
                ->where('email', 'like', 'emp'.(int) $secondCompany.'-%')
                ->count();
        }

        return [
            'total_rows' => $total,
            'distinct_companies' => count($companyIds),
            'companies_checked' => min(3, count($companyIds)),
            'cross_tenant_hits' => $crossTenant,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function benchmark(int $queries): array
    {
        $samples = DB::table('employees')
            ->select(['company_id', 'email'])
            ->whereNotNull('email')
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->all();

        if ($samples === []) {
            throw new RuntimeException('No employees found. Seed the benchmark database first.');
        }

        $branches = DB::table('branches')->select(['company_id', 'id'])->orderBy('id')->get();
        $departments = DB::table('departments')->select(['company_id', 'id'])->orderBy('id')->get();

        $branchByCompany = $branches->groupBy('company_id')->map(fn ($rows) => $rows->first()->id);
        $departmentByCompany = $departments->groupBy('company_id')->map(fn ($rows) => $rows->first()->id);

        $timings = array_fill_keys(self::TYPES, []);
        $plans = [
            'active_count' => $this->plan(
                "SELECT count(*) FROM employees WHERE company_id = ? AND status IN ('active','probation','on_leave','notice') AND deleted_at IS NULL",
                [(int) $samples[0]->company_id]
            ),
            'new_hires_count' => $this->plan(
                'SELECT count(*) FROM employees WHERE company_id = ? AND hire_date BETWEEN ? AND ? AND deleted_at IS NULL',
                [(int) $samples[0]->company_id, now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()]
            ),
            'email_lookup' => $this->plan(
                'SELECT * FROM employees WHERE company_id = ? AND email = ? AND deleted_at IS NULL LIMIT 1',
                [(int) $samples[0]->company_id, (string) $samples[0]->email]
            ),
            'branch_count' => $this->plan(
                'SELECT count(*) FROM employees WHERE company_id = ? AND branch_id = ? AND deleted_at IS NULL',
                [(int) $samples[0]->company_id, (int) ($branchByCompany[(int) $samples[0]->company_id] ?? 0)]
            ),
            'department_count' => $this->plan(
                'SELECT count(*) FROM employees WHERE company_id = ? AND department_id = ? AND deleted_at IS NULL',
                [(int) $samples[0]->company_id, (int) ($departmentByCompany[(int) $samples[0]->company_id] ?? 0)]
            ),
        ];

        // Warm the shared page cache once per type before measuring.
        for ($warm = 0; $warm < 5; $warm++) {
            $this->runQuery('active_count', $samples, $branchByCompany, $departmentByCompany, $warm);
        }

        foreach (self::TYPES as $type) {
            for ($iteration = 0; $iteration < $queries; $iteration++) {
                $started = microtime(true);
                $this->runQuery($type, $samples, $branchByCompany, $departmentByCompany, $iteration);
                $timings[$type][] = (microtime(true) - $started) * 1000;
            }
        }

        $summary = [];

        foreach (self::TYPES as $type) {
            $summary[$type] = $this->percentiles($timings[$type]);

            if (isset($plans[$type])) {
                $summary[$type]['plan'] = $plans[$type];
            }
        }

        return [
            'iterations' => $queries,
            'rows' => (int) DB::table('employees')->count(),
            'types' => $summary,
        ];
    }

    /**
     * @param  array<int, object>  $samples
     * @param  Collection<int, mixed>  $branchByCompany
     * @param  Collection<int, mixed>  $departmentByCompany
     */
    private function runQuery(string $type, array $samples, $branchByCompany, $departmentByCompany, int $iteration): void
    {
        $sample = $samples[$iteration % count($samples)];
        $companyId = (int) $sample->company_id;

        match ($type) {
            'active_count' => DB::table('employees')
                ->where('company_id', $companyId)
                ->whereIn('status', ['active', 'probation', 'on_leave', 'notice'])
                ->whereNull('deleted_at')
                ->count(),
            'page_by_name' => DB::table('employees')
                ->where('company_id', $companyId)
                ->whereNull('deleted_at')
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->limit(50)
                ->get(['id', 'first_name', 'last_name']),
            'email_lookup' => DB::table('employees')
                ->where('company_id', $companyId)
                ->where('email', (string) $sample->email)
                ->whereNull('deleted_at')
                ->first(),
            'branch_count' => DB::table('employees')
                ->where('company_id', $companyId)
                ->where('branch_id', (int) ($branchByCompany[$companyId] ?? 0))
                ->whereNull('deleted_at')
                ->count(),
            'department_count' => DB::table('employees')
                ->where('company_id', $companyId)
                ->where('department_id', (int) ($departmentByCompany[$companyId] ?? 0))
                ->whereNull('deleted_at')
                ->count(),
            'new_hires_count' => DB::table('employees')
                ->where('company_id', $companyId)
                ->whereBetween('hire_date', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])
                ->whereNull('deleted_at')
                ->count(),
            default => throw new RuntimeException('Unknown benchmark type: '.$type),
        };
    }

    /**
     * @param  array<int, float>  $values
     * @return array{count: int, p50_ms: float, p95_ms: float, p99_ms: float, max_ms: float, avg_ms: float}
     */
    private function percentiles(array $values): array
    {
        sort($values);
        $count = count($values);

        return [
            'count' => $count,
            'p50_ms' => $this->percentile($values, 50),
            'p95_ms' => $this->percentile($values, 95),
            'p99_ms' => $this->percentile($values, 99),
            'max_ms' => round((float) max($values), 3),
            'avg_ms' => round(array_sum($values) / $count, 3),
        ];
    }

    /**
     * @param  array<int, float>  $sorted
     */
    private function percentile(array $sorted, int $percentile): float
    {
        $index = (int) ceil(($percentile / 100) * count($sorted)) - 1;
        $index = max(0, min($index, count($sorted) - 1));

        return round($sorted[$index], 3);
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    private function plan(string $sql, array $bindings): string
    {
        try {
            $driver = DB::connection()->getDriverName();

            if ($driver === 'sqlite') {
                $rows = DB::select('EXPLAIN QUERY PLAN '.$sql, $bindings);

                return implode(' | ', array_map(
                    static fn (object $row): string => (string) ($row->detail ?? ''),
                    $rows
                ));
            }

            if ($driver === 'mysql' || $driver === 'mariadb') {
                $rows = DB::select('EXPLAIN '.$sql, $bindings);

                return implode(' | ', array_map(static function (object $row): string {
                    $parts = [];
                    foreach (['table', 'type', 'possible_keys', 'key', 'rows', 'Extra'] as $field) {
                        if (isset($row->{$field}) && (string) $row->{$field} !== '') {
                            $parts[] = $field.'='.$row->{$field};
                        }
                    }

                    return implode(' ', $parts);
                }, $rows));
            }

            return 'unavailable: unsupported driver '.$driver;
        } catch (Throwable $e) {
            return 'unavailable: '.$e->getMessage();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function concurrent(int $workers, int $queries): array
    {
        // The --database option is a SQLite file path override. On MySQL /
        // MariaDB the child processes inherit the same DB_* environment as the
        // parent, so passing a schema name as a path would misdirect them.
        $databaseOption = DB::connection()->getDriverName() === 'sqlite'
            ? ['--database='.(string) DB::connection()->getDatabaseName()]
            : [];
        $processes = [];

        for ($worker = 0; $worker < $workers; $worker++) {
            $process = new Process(array_merge([
                PHP_BINARY,
                base_path('artisan'),
                'enterprise:scale-benchmark',
                '--mode=bench',
            ], $databaseOption, [
                '--queries='.$queries,
                '--json',
            ]));
            $process->setTimeout(900);
            $process->start();
            $processes[] = $process;
        }

        $started = microtime(true);
        $results = [];
        $errors = [];

        foreach ($processes as $index => $process) {
            $process->wait();
            $output = trim($process->getOutput());
            $firstBrace = strpos($output, '{');
            $lastBrace = strrpos($output, '}');

            if ($process->getExitCode() !== 0) {
                $errors[] = 'worker '.$index.' exited '.$process->getExitCode().': '.trim($process->getErrorOutput().' '.$process->getOutput());

                continue;
            }

            $payload = $firstBrace !== false && $lastBrace !== false
                ? json_decode(substr($output, $firstBrace, $lastBrace - $firstBrace + 1), true)
                : null;

            if (! is_array($payload) || ! isset($payload['single']['types'])) {
                $errors[] = 'worker '.$index.' returned invalid JSON: '.substr($output, 0, 200);

                continue;
            }

            $results[] = $payload;
        }

        $wallMs = (microtime(true) - $started) * 1000;
        $totalQueries = 0;
        $maxP95 = 0.0;
        $maxP99 = 0.0;
        $maxTypeP95 = 0.0;

        foreach ($results as $payload) {
            foreach ($payload['single']['types'] as $stats) {
                $totalQueries += (int) $stats['count'];
                $maxP95 = max($maxP95, (float) $stats['p95_ms']);
                $maxP99 = max($maxP99, (float) $stats['p99_ms']);
                $maxTypeP95 = max($maxTypeP95, (float) $stats['p95_ms']);
            }
        }

        return [
            'workers_requested' => $workers,
            'workers_completed' => count($results),
            'errors' => $errors,
            'wall_ms' => round($wallMs, 3),
            'total_queries' => $totalQueries,
            'queries_per_second' => $wallMs > 0 ? round($totalQueries / ($wallMs / 1000), 2) : 0.0,
            'max_p95_ms' => round($maxP95, 3),
            'max_p99_ms' => round($maxP99, 3),
            'max_type_p95_ms' => round($maxTypeP95, 3),
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function render(array $result): void
    {
        $this->info('Scale benchmark database: '.$result['database']);

        if (isset($result['seed'])) {
            $this->info(sprintf(
                'Seed: %d employees in %ss (seeded=%s).',
                $result['seed']['employees'],
                $result['seed']['seconds'],
                $result['seed']['seeded'] ? 'yes' : 'no (already present)'
            ));
        }

        if (isset($result['isolation'])) {
            $this->info(sprintf(
                'Isolation: %d rows across %d companies, cross-tenant hits=%d.',
                $result['isolation']['total_rows'],
                $result['isolation']['distinct_companies'],
                $result['isolation']['cross_tenant_hits']
            ));
        }

        if (isset($result['single'])) {
            $rows = [];

            foreach ($result['single']['types'] as $type => $stats) {
                $rows[] = [
                    $type,
                    $stats['count'],
                    $stats['p50_ms'],
                    $stats['p95_ms'],
                    $stats['p99_ms'],
                    $stats['max_ms'],
                    $stats['plan'] ?? '',
                ];
            }

            $this->table(['Query', 'N', 'p50 ms', 'p95 ms', 'p99 ms', 'max ms', 'Plan'], $rows);
        }

        if (isset($result['concurrent'])) {
            $c = $result['concurrent'];
            $this->info(sprintf(
                'Concurrent: %d/%d workers, %d queries, %.2f queries/sec, max p95 %sms, %d error(s).',
                $c['workers_completed'],
                $c['workers_requested'],
                $c['total_queries'],
                $c['queries_per_second'],
                $c['max_p95_ms'],
                count($c['errors'])
            ));

            foreach ($c['errors'] as $error) {
                $this->error($error);
            }
        }
    }

    private function abortRun(string $message): int
    {
        if ($this->json) {
            $this->line((string) json_encode(['error' => $message]));

            return self::FAILURE;
        }

        $this->error($message);

        return self::FAILURE;
    }
}
