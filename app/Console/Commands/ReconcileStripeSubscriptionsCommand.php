<?php

namespace App\Console\Commands;

use App\Models\LayerEntitlement;
use App\Services\Billing\EntitlementActivationService;
use App\Support\StripeUrlGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class ReconcileStripeSubscriptionsCommand extends Command
{
    protected $signature = 'billing:reconcile';

    protected $description = 'Reconcile Stripe subscription state into tenant entitlements without touching business data';

    public function handle(EntitlementActivationService $entitlements): int
    {
        $secret = (string) config('services.stripe.secret');

        if ($secret === '') {
            $this->error('Stripe secret is not configured; reconciliation skipped.');

            return self::FAILURE;
        }

        $rows = LayerEntitlement::query()
            ->whereNotNull('stripe_subscription_id')
            ->whereIn('status', ['active', 'grace'])
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No subscription entitlements require reconciliation.');

            return self::SUCCESS;
        }

        $activated = 0;
        $graced = 0;
        $revoked = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $subscriptionId = (string) $row->stripe_subscription_id;
            $response = Http::timeout(20)
                ->retry(2, 200)
                ->withToken($secret)
                ->get(StripeUrlGuard::apiBase().'/v1/subscriptions/'.rawurlencode($subscriptionId));

            if (! $response->successful()) {
                // Status only. Never log the body, key, or account details.
                $this->warn("Subscription [{$subscriptionId}] returned HTTP {$response->status()}.");
                $skipped++;

                continue;
            }

            $data = (array) $response->json();
            $status = (string) ($data['status'] ?? '');
            $eventAt = CarbonImmutable::now();
            $stripe = [
                'event_id' => 'reconcile:'.$subscriptionId.':'.$status,
                'event_type' => 'billing.reconcile',
                'event_created_at' => $eventAt->toIso8601String(),
                'subscription_id' => $subscriptionId,
                'customer_id' => $this->stringId($data['customer'] ?? null),
            ];

            $companyId = (int) $row->company_id;
            $layerKey = (string) $row->layer_key;

            if (in_array($status, ['active', 'trialing'], true)) {
                $entitlements->activate(
                    $companyId,
                    $layerKey,
                    'active',
                    $this->periodEnd($data['current_period_end'] ?? null),
                    $stripe
                );
                $activated++;

                continue;
            }

            if (in_array($status, ['past_due', 'unpaid'], true)) {
                $entitlements->activate(
                    $companyId,
                    $layerKey,
                    'grace',
                    CarbonImmutable::now()->addDays(max(1, (int) config('services.stripe.grace_days', 7))),
                    $stripe
                );
                $graced++;

                continue;
            }

            if (in_array($status, ['canceled', 'incomplete_expired'], true)) {
                $entitlements->revoke($companyId, $layerKey, $stripe);
                $revoked++;

                continue;
            }

            // "incomplete" and unknown states are not proof of payment.
            $skipped++;
        }

        $this->info("Reconciled {$rows->count()} subscriptions: {$activated} active, {$graced} grace, {$revoked} revoked, {$skipped} skipped.");

        return self::SUCCESS;
    }

    protected function periodEnd(mixed $timestamp): ?CarbonImmutable
    {
        if (! is_numeric($timestamp) || (int) $timestamp <= 0) {
            return null;
        }

        return CarbonImmutable::createFromTimestampUTC((int) $timestamp);
    }

    protected function stringId(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
