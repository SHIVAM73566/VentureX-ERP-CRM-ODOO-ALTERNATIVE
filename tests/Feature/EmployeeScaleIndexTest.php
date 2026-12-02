<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Guards the employee-scale indexes added for 100k-500k row tenants.
 * A dropped or renamed index silently turns tenant lookups into scans, so
 * assert both the names and the leading tenant column.
 */
class EmployeeScaleIndexTest extends TestCase
{
    public function test_employee_scale_indexes_exist_with_tenant_first(): void
    {
        $indexes = collect(Schema::getIndexes('employees'))->keyBy('name');

        $expected = [
            'idx_scale_employees_company_email' => ['company_id', 'email'],
            'idx_scale_employees_company_branch' => ['company_id', 'branch_id'],
            'idx_scale_employees_company_user' => ['company_id', 'user_id'],
            'idx_scale_employees_company_manager' => ['company_id', 'manager_id'],
            'idx_cover_employees_company_status_deleted' => ['company_id', 'status', 'deleted_at'],
            'idx_cover_employees_company_branch_deleted' => ['company_id', 'branch_id', 'deleted_at'],
            'idx_cover_employees_company_department_deleted' => ['company_id', 'department_id', 'deleted_at'],
            'idx_cover_employees_company_hire_date' => ['company_id', 'hire_date'],
        ];

        foreach ($expected as $name => $columns) {
            $this->assertTrue($indexes->has($name), 'Missing employee scale index: '.$name);
            $this->assertSame($columns, $indexes[$name]['columns'], 'Unexpected columns for '.$name);
            $this->assertSame('company_id', $columns[0], 'Tenant column must lead '.$name);
        }
    }

    public function test_email_lookup_is_indexed_for_tenant_scoped_queries(): void
    {
        $indexes = collect(Schema::getIndexes('employees'));

        $emailIndex = $indexes->firstWhere('name', 'idx_scale_employees_company_email');

        $this->assertNotNull($emailIndex);
        $this->assertFalse((bool) ($emailIndex['unique'] ?? false));
        $this->assertSame(['company_id', 'email'], $emailIndex['columns']);
    }
}
