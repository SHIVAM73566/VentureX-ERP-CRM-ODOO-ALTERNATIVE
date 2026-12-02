<?php

namespace App\Services;

use App\Models\AppSumoCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Card-free AppSumo code redemption.
 *
 * Raw codes are never stored. Codes are normalised and hashed with a server-side
 * pepper, then bound to a single company. A company can redeem at most two codes.
 */
class AppSumoRedemptionService
{
    public function __construct(protected SettingService $settings) {}

    public function normalize(string $code): string
    {
        return preg_replace('/\s+/', '', mb_strtoupper(trim($code))) ?? '';
    }

    public function hash(string $code): string
    {
        $pepper = (string) config('appsumo.pepper');

        return hash_hmac('sha256', $this->normalize($code), $pepper);
    }

    /**
     * @return array{ok: bool, message: string, count?: int, tier?: int}
     */
    public function redeem(int $companyId, string $code): array
    {
        $normalized = $this->normalize($code);
        if ($normalized === '' || mb_strlen($normalized) > 128) {
            return ['ok' => false, 'message' => 'Enter a valid AppSumo code.'];
        }

        $hash = $this->hash($normalized);

        try {
            return DB::transaction(function () use ($companyId, $hash) {
                $row = AppSumoCode::query()
                    ->where('code_hash', $hash)
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    return ['ok' => false, 'message' => 'This AppSumo code was not found.'];
                }

                $count = (int) AppSumoCode::query()
                    ->where('company_id', $companyId)
                    ->count();

                if ($row->company_id !== null) {
                    return (int) $row->company_id === $companyId
                        ? ['ok' => false, 'message' => 'This code is already applied to this workspace.']
                        : ['ok' => false, 'message' => 'This code has already been used by another workspace.'];
                }

                $max = max(1, (int) config('appsumo.max_codes', 2));
                if ($count >= $max) {
                    return ['ok' => false, 'message' => "This deal allows a maximum of {$max} codes."];
                }

                $row->company_id = $companyId;
                $row->redeemed_at = now();
                $row->save();

                $newCount = $count + 1;
                $tier = $newCount >= 2 ? 2 : 1;

                $this->settings->set('appsumo.code_count', $newCount, [
                    'company_id' => $companyId,
                    'group' => 'plan',
                ]);
                $this->settings->set('appsumo.tier', $tier, [
                    'company_id' => $companyId,
                    'group' => 'plan',
                ]);

                AuditLogger::log('update', 'appsumo_code', $row, [
                    'company_id' => null,
                    'redeemed_at' => null,
                ], [
                    'company_id' => $companyId,
                    'redeemed_at' => $row->redeemed_at?->toISOString(),
                ]);

                return [
                    'ok' => true,
                    'message' => $tier === 2
                        ? 'Second code applied. Two-code tier is active.'
                        : 'AppSumo code applied. One-code tier is active.',
                    'count' => $newCount,
                    'tier' => $tier,
                ];
            });
        } catch (Throwable $e) {
            Log::warning('appsumo.redemption_failed', ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'Redemption could not be completed. Please try again.'];
        }
    }

    /**
     * @return array{count: int, tier: int, max: int}
     */
    public function status(int $companyId): array
    {
        $count = (int) AppSumoCode::query()->where('company_id', $companyId)->count();
        $max = max(1, (int) config('appsumo.max_codes', 2));

        return [
            'count' => $count,
            'tier' => $count >= 2 ? 2 : ($count === 1 ? 1 : 0),
            'max' => $max,
        ];
    }

    /**
     * Used by the import command. Returns the number of new codes inserted.
     */
    public function import(array $codes): int
    {
        $inserted = 0;

        foreach ($codes as $code) {
            $hash = $this->hash((string) $code);
            if ($hash === '' || $hash === hash_hmac('sha256', '', (string) config('appsumo.pepper'))) {
                continue;
            }

            $created = AppSumoCode::query()->firstOrCreate(['code_hash' => $hash]);
            if ($created->wasRecentlyCreated) {
                $inserted++;
            }
        }

        return $inserted;
    }
}
