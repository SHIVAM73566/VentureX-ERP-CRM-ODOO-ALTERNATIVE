<?php

namespace App\Http\Controllers;

use App\Models\StripeEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Self-contained, signature-verified and idempotent Stripe webhook receiver
 * for the standalone license-server template.
 *
 * No Cashier dependency is required for verification: the raw body is signed
 * with "<t>.<raw>" using STRIPE_WEBHOOK_SECRET, replay window is bounded, and
 * every event id is claimed in `stripe_events` before business effects run.
 * Entitlement revocation never deletes customer or license records.
 */
class StripeWebhookController extends Controller
{
    private const TOLERANCE_SECONDS = 300;

    public function handleWebhook(Request $request): Response
    {
        $raw = $request->getContent();
        $event = $this->verify($raw, $request->header('Stripe-Signature'));

        if ($event === null) {
            Log::warning('license_server.stripe.webhook.rejected', ['ip' => $request->ip()]);

            return response('Invalid Stripe signature', 400);
        }

        $eventId = (string) ($event['id'] ?? '');
        $eventType = (string) ($event['type'] ?? '');
        if ($eventId === '' || strlen($eventId) > 128) {
            return response('Invalid Stripe event id', 400);
        }

        // Unique event_id enforces idempotency even under concurrent deliveries.
        $claim = StripeEvent::firstOrCreate([
            'event_id' => $eventId,
        ], [
            'event_type' => $eventType,
            'status' => 'processing',
        ]);

        if (! $claim->wasRecentlyCreated && $claim->status === 'processed') {
            return response('OK', 200);
        }

        try {
            $this->process($eventType, (array) data_get($event, 'data.object', []));
            $claim->forceFill(['status' => 'processed', 'processed_at' => now()])->save();
        } catch (\Throwable $e) {
            $claim->forceFill([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 500),
            ])->save();
            Log::error('license_server.stripe.webhook.failed', [
                'event_id' => $eventId,
                'event_type' => $eventType,
            ]);

            return response('Webhook processing failed', 500);
        }

        return response('OK', 200);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function verify(string $raw, ?string $signatureHeader): ?array
    {
        $secret = trim((string) env('STRIPE_WEBHOOK_SECRET'));
        if ($secret === '' || $raw === '' || strlen($raw) > 1048576) {
            return null;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', (string) $signatureHeader) as $pair) {
            [$key, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && ctype_xdigit($value)) {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === [] || abs(time() - $timestamp) > self::TOLERANCE_SECONDS) {
            return null;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$raw, $secret);
        $valid = false;
        foreach ($signatures as $signature) {
            $valid = $valid || hash_equals($expected, $signature);
        }
        if (! $valid) {
            return null;
        }

        $event = json_decode($raw, true);

        return is_array($event) && is_string($event['id'] ?? null) ? $event : null;
    }

    /**
     * Replace these hooks with your entitlement store writes. All transitions
     * are additive or status-only; never delete business data.
     *
     * @param  array<string, mixed>  $object
     */
    private function process(string $eventType, array $object): void
    {
        switch ($eventType) {
            case 'checkout.session.completed':
                if (($object['payment_status'] ?? null) === 'paid') {
                    Log::info('license_server.stripe.checkout_paid', [
                        'session_id' => $object['id'] ?? null,
                    ]);
                }
                break;
            case 'invoice.paid':
                Log::info('license_server.stripe.invoice_paid', ['invoice_id' => $object['id'] ?? null]);
                break;
            case 'invoice.payment_failed':
                // Mark grace window only; retain access to exports and data.
                Log::warning('license_server.stripe.invoice_payment_failed', ['invoice_id' => $object['id'] ?? null]);
                break;
            case 'customer.subscription.updated':
            case 'customer.subscription.deleted':
                // Status-only downgrade; never wipe tenant records.
                Log::info('license_server.stripe.subscription_status', [
                    'subscription_id' => $object['id'] ?? null,
                    'status' => $object['status'] ?? null,
                ]);
                break;
        }
    }
}
