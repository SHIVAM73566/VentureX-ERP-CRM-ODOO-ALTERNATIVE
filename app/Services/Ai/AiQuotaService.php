<?php

namespace App\Services\Ai;

use App\Services\CompanyContext;
use App\Services\SettingService;
use Illuminate\Support\Facades\Cache;

/**
 * Enforces daily and weekly AI quotas per user based on role-based defaults
 * with optional per-company overrides stored in the settings table.
 */
class AiQuotaService
{
    public function __construct(
        protected AiUsageMonitor $usage,
        protected SettingService $settings,
    ) {}

    /**
     * Check whether the current user has quota remaining for today and this week.
     */
    public function check(): array
    {
        $user = auth()->user();
        if (! $user) {
            return $this->denied();
        }

        $limits = $this->resolveLimits($user);
        $dailyUsed = $this->dailyUsed($user->id);
        $weeklyUsed = $this->weeklyUsed($user->id);
        $spendCap = $this->spendCap();
        $spendUsed = $spendCap > 0 ? $this->spendUsed($user->id) : 0.0;

        $dailyRemaining = max(0, $limits['daily'] - $dailyUsed);
        $weeklyRemaining = max(0, $limits['weekly'] - $weeklyUsed);

        // A configured daily USD cap is an additional hard stop, independent
        // of the request-count quota.
        $allowed = $dailyRemaining > 0 && $weeklyRemaining > 0
            && ($spendCap <= 0 || $spendUsed < $spendCap);

        $alerts = $this->computeAlerts($dailyUsed, $limits['daily'], $weeklyUsed, $limits['weekly']);

        return [
            'allowed' => $allowed,
            'daily_remaining' => $dailyRemaining,
            'weekly_remaining' => $weeklyRemaining,
            'daily_limit' => $limits['daily'],
            'weekly_limit' => $limits['weekly'],
            'daily_used' => $dailyUsed,
            'weekly_used' => $weeklyUsed,
            'spend_cap_usd' => $spendCap,
            'spend_used_usd' => $spendUsed,
            'spend_remaining_usd' => $spendCap > 0 ? max(0.0, $spendCap - $spendUsed) : null,
            'alerts' => $alerts,
        ];
    }

    public function spendCap(): float
    {
        return max(0.0, (float) config('ai.spend.daily_usd_cap', 0));
    }

    public function spendUsed(int $userId): float
    {
        return (float) Cache::get($this->spendKey($userId), 0.0);
    }

    public function recordSpend(?int $userId, float $usd): void
    {
        if ($userId === null || $userId <= 0 || $usd <= 0) {
            return;
        }

        Cache::put($this->spendKey($userId), $this->spendUsed($userId) + $usd, 172800);
    }

    private function spendKey(int $userId): string
    {
        return 'ai:spend:day:'.$userId.':'.now()->format('Y-m-d');
    }

    public function record(int $userId): void
    {
        $day = now()->format('Y-m-d');
        $week = now()->format('Y-W');

        Cache::increment("ai:quota:day:{$userId}:{$day}", 1, 172800);
        Cache::increment("ai:quota:week:{$userId}:{$week}", 1, 604800);
    }

    public function dailyUsed(int $userId): int
    {
        $day = now()->format('Y-m-d');

        return (int) Cache::get("ai:quota:day:{$userId}:{$day}", 0);
    }

    public function weeklyUsed(int $userId): int
    {
        $week = now()->format('Y-W');

        return (int) Cache::get("ai:quota:week:{$userId}:{$week}", 0);
    }

    public function resolveLimits($user): array
    {
        $defaults = config('ai.quota.defaults', []);
        $overrides = $this->getOverrides();

        $roles = $user->getRoleNames()->toArray();
        $best = null;

        foreach ($roles as $roleName) {
            $effective = $overrides[$roleName] ?? $defaults[$roleName] ?? null;
            if ($effective) {
                if ($best === null || ($effective['daily'] ?? 0) > ($best['daily'] ?? 0)) {
                    $best = $effective;
                }
            }
        }

        return $best ?? ['daily' => 1, 'weekly' => 3];
    }

    /**
     * Get all current quota overrides from the settings table.
     */
    public function getOverrides(?int $companyId = null): array
    {
        $companyId ??= (int) CompanyContext::id();

        if ($companyId === 0) {
            return [];
        }

        // SettingService JSON-encodes on write and decodes on read. Writing a
        // raw array straight into the text column caused "Array to string
        // conversion" and made overrides impossible to save.
        $stored = $this->settings->get('ai.quota.overrides', [], $companyId);

        return is_array($stored) ? $stored : [];
    }

    /**
     * Save quota overrides for one or more roles in the current tenant only.
     */
    public function saveOverrides(array $overrides, ?int $companyId = null): void
    {
        $companyId ??= (int) CompanyContext::id();

        if ($companyId === 0) {
            abort(403, 'A tenant context is required for AI quota settings.');
        }

        $this->settings->set('ai.quota.overrides', $overrides, [
            'company_id' => $companyId,
            'group' => 'ai',
        ]);
        Cache::forget("ai:quota:overrides:{$companyId}");
    }

    /**
     * Get the full quota table for all roles (defaults + overrides).
     */
    public function getAllQuotas(): array
    {
        $defaults = config('ai.quota.defaults', []);
        $overrides = $this->getOverrides();
        $result = [];

        foreach ($defaults as $role => $limits) {
            $result[$role] = [
                'daily' => $overrides[$role]['daily'] ?? $limits['daily'],
                'weekly' => $overrides[$role]['weekly'] ?? $limits['weekly'],
                'overridden' => isset($overrides[$role]),
            ];
        }

        return $result;
    }

    protected function computeAlerts(int $dailyUsed, int $dailyLimit, int $weeklyUsed, int $weeklyLimit): array
    {
        $thresholds = config('ai.quota.alert_thresholds', [50, 75, 90, 100]);
        $alerts = [];

        $dailyPct = $dailyLimit > 0 ? ($dailyUsed / $dailyLimit) * 100 : 0;
        $weeklyPct = $weeklyLimit > 0 ? ($weeklyUsed / $weeklyLimit) * 100 : 0;

        foreach ($thresholds as $t) {
            if ($dailyPct >= $t || $weeklyPct >= $t) {
                $alerts[] = $t;
            }
        }

        return $alerts;
    }

    protected function denied(): array
    {
        return [
            'allowed' => false,
            'daily_remaining' => 0,
            'weekly_remaining' => 0,
            'daily_limit' => 0,
            'weekly_limit' => 0,
            'daily_used' => 0,
            'weekly_used' => 0,
            'spend_cap_usd' => $this->spendCap(),
            'spend_used_usd' => 0.0,
            'spend_remaining_usd' => null,
            'alerts' => [100],
        ];
    }
}
