<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Services\CompanyContext;
use Illuminate\Support\Facades\Cache;

/**
 * Tenant-scoped employee headcount metrics.
 *
 * At 500,000 employees a single tenant, exact dashboard counts still scan a
 * meaningful slice of the tenant's rows even with covering indexes. The HR
 * dashboard asks for four counts on every page load, so they are cached for a
 * short TTL per tenant. Employee model events invalidate the tenant entry
 * immediately, which keeps the cache consistent for normal create/update/
 * archive flows; bulk query-builder writes are covered by the TTL.
 */
class EmployeeMetrics
{
    public const TTL_SECONDS = 60;

    /**
     * @return array{total: int, active: int, on_leave: int, new_hires: int, cached: bool}
     */
    public static function summary(?int $companyId = null): array
    {
        $companyId = $companyId ?? CompanyContext::id();

        if ($companyId === null) {
            return self::compute(null) + ['cached' => false];
        }

        $key = self::key($companyId);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached + ['cached' => true];
        }

        $metrics = self::compute($companyId);
        Cache::put($key, $metrics, self::TTL_SECONDS);

        return $metrics + ['cached' => false];
    }

    public static function forget(?int $companyId = null): void
    {
        $companyId = $companyId ?? CompanyContext::id();

        if ($companyId !== null) {
            Cache::forget(self::key($companyId));
        }
    }

    public static function key(int $companyId): string
    {
        return 'hr:employee_metrics:'.$companyId;
    }

    /**
     * @return array{total: int, active: int, on_leave: int, new_hires: int}
     */
    private static function compute(?int $companyId): array
    {
        $scope = fn () => Employee::query()->when(
            $companyId !== null,
            fn ($query) => $query->where('company_id', $companyId)
        );

        return [
            'total' => (int) $scope()->count(),
            'active' => (int) $scope()->active()->count(),
            'on_leave' => (int) $scope()->where('status', 'on_leave')->count(),
            'new_hires' => (int) $scope()
                ->whereBetween('hire_date', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])
                ->count(),
        ];
    }
}
