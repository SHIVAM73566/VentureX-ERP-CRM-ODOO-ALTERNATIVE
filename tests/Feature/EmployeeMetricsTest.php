<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Services\CompanyContext;
use App\Services\Hr\EmployeeMetrics;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The HR dashboard asks for four exact counts per request. At 500k employees
 * per tenant those are cached briefly per tenant and invalidated by model
 * events. These tests prove the cache is tenant-scoped, actually hits, and is
 * invalidated when an employee is created, updated or archived.
 */
class EmployeeMetricsTest extends TestCase
{
    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Metrics Corp',
            'is_active' => true,
            'currency_code' => 'USD',
        ]);

        CompanyContext::set($this->company->id);
    }

    public function test_summary_counts_and_cache_hit_are_reported(): void
    {
        $this->makeEmployee(['status' => 'active']);
        $this->makeEmployee(['status' => 'on_leave', 'employee_number' => 'EMP-2']);

        $first = EmployeeMetrics::summary();

        $this->assertSame(2, $first['total']);
        $this->assertSame(2, $first['active'], 'active() includes onboarding-adjacent statuses');
        $this->assertSame(1, $first['on_leave']);
        $this->assertSame(2, $first['new_hires']);
        $this->assertFalse($first['cached']);

        $second = EmployeeMetrics::summary();

        $this->assertTrue($second['cached'], 'Second call must be served from cache');
        $this->assertSame($first['total'], $second['total']);
    }

    public function test_model_events_invalidate_the_tenant_cache(): void
    {
        $employee = $this->makeEmployee(['status' => 'active']);

        $this->assertSame(1, EmployeeMetrics::summary()['total']);
        $this->assertTrue(EmployeeMetrics::summary()['cached']);

        $employee->update(['status' => 'on_leave']);

        $afterUpdate = EmployeeMetrics::summary();
        $this->assertFalse($afterUpdate['cached'], 'Update must invalidate');
        $this->assertSame(1, $afterUpdate['on_leave']);

        $employee->delete();

        $afterDelete = EmployeeMetrics::summary();
        $this->assertFalse($afterDelete['cached'], 'Delete must invalidate');
        $this->assertSame(0, $afterDelete['total']);
    }

    public function test_cache_is_isolated_between_tenants(): void
    {
        $other = Company::create([
            'name' => 'Other Metrics Corp',
            'is_active' => true,
            'currency_code' => 'USD',
        ]);

        $this->makeEmployee(['status' => 'active']);

        CompanyContext::set($other->id);
        $this->makeEmployee(['company_id' => $other->id, 'status' => 'active', 'employee_number' => 'EMP-B1']);
        $this->makeEmployee(['company_id' => $other->id, 'status' => 'active', 'employee_number' => 'EMP-B2']);

        $otherSummary = EmployeeMetrics::summary();
        $this->assertSame(2, $otherSummary['total']);

        CompanyContext::set($this->company->id);
        $ownSummary = EmployeeMetrics::summary();
        $this->assertSame(1, $ownSummary['total']);

        $this->assertNotNull(Cache::get(EmployeeMetrics::key($this->company->id)));
        $this->assertNotNull(Cache::get(EmployeeMetrics::key($other->id)));
        $this->assertNotSame($otherSummary['total'], $ownSummary['total']);
    }

    /** @param array<string, mixed> $overrides */
    private function makeEmployee(array $overrides = []): Employee
    {
        static $sequence = 0;
        $sequence++;

        return Employee::create(array_merge([
            'company_id' => $this->company->id,
            'employee_number' => 'EMP-'.$sequence,
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'email' => 'grace'.$sequence.'@metrics.test',
            'employment_type' => 'full_time',
            'status' => 'active',
            'hire_date' => now()->toDateString(),
            'base_salary' => 1000,
            'currency_code' => 'USD',
            'pay_frequency' => 'monthly',
        ], $overrides));
    }
}
