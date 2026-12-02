<?php

/**
 * Adds (and reports) the same covering indexes the production migration
 * creates, on the dedicated single-tenant benchmark database only. It never
 * touches the app DB and refuses any file whose name does not contain
 * "scale_benchmark".
 *
 * Usage: php AUDIT/apply_covering_indexes.php <sqlite-path> [--drop]
 */
$path = $argv[1] ?? '';
$drop = in_array('--drop', $argv, true);

if ($path === '') {
    fwrite(STDERR, "Usage: php AUDIT/apply_covering_indexes.php <sqlite-path> [--drop]\n");
    exit(2);
}

if (stripos(basename($path), 'scale_benchmark') === false) {
    fwrite(STDERR, "Refusing: filename must contain 'scale_benchmark'.\n");
    exit(2);
}

if (! is_file($path)) {
    fwrite(STDERR, "Not found: {$path}\n");
    exit(2);
}

$pdo = new PDO('sqlite:'.$path);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA busy_timeout = 5000');

$indexes = [
    'idx_cover_employees_company_status_deleted' => '(company_id, status, deleted_at)',
    'idx_cover_employees_company_branch_deleted' => '(company_id, branch_id, deleted_at)',
    'idx_cover_employees_company_department_deleted' => '(company_id, department_id, deleted_at)',
    'idx_cover_employees_company_hire_date' => '(company_id, hire_date)',
];

// Names used by the earlier experiment helper, removed to avoid duplicates.
$legacy = [
    'idx_bench_emp_company_status_deleted',
    'idx_bench_emp_company_branch_deleted',
    'idx_bench_emp_company_department_deleted',
];

foreach ($legacy as $name) {
    $pdo->exec('DROP INDEX IF EXISTS '.$name);
}

if ($drop) {
    foreach (array_keys($indexes) as $name) {
        $pdo->exec('DROP INDEX IF EXISTS '.$name);
        echo "DROPPED {$name}\n";
    }
} else {
    foreach ($indexes as $name => $columns) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON employees '.$columns);
        echo "CREATED {$name} ON employees {$columns}\n";
    }
}

echo "INDEXES_NOW:\n";

foreach ($pdo->query("SELECT name, sql FROM sqlite_master WHERE type='index' AND tbl_name='employees' ORDER BY name") as $row) {
    echo '  '.$row['name'].' => '.$row['sql']."\n";
}

$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');

foreach ([
    'active_count' => "SELECT count(*) FROM employees WHERE company_id = 1 AND status IN ('active','probation','on_leave','notice') AND deleted_at IS NULL",
    'branch_count' => 'SELECT count(*) FROM employees WHERE company_id = 1 AND branch_id = 1 AND deleted_at IS NULL',
    'department_count' => 'SELECT count(*) FROM employees WHERE company_id = 1 AND department_id = 1 AND deleted_at IS NULL',
    'new_hires_count' => "SELECT count(*) FROM employees WHERE company_id = 1 AND hire_date BETWEEN '{$monthStart}' AND '{$monthEnd}' AND deleted_at IS NULL",
] as $label => $sql) {
    echo "PLAN {$label}:\n";

    foreach ($pdo->query('EXPLAIN QUERY PLAN '.$sql) as $row) {
        echo '  '.$row['detail']."\n";
    }
}
