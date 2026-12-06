<?php

namespace App\Services;

use App\Models\Invoice;
use App\Services\Security\RustEngine;
use Illuminate\Support\Facades\Log;

/**
 * Cross-checks PHP-computed invoice totals against the Rust exact-decimal
 * ledger (layer 5).
 *
 * The PHP write path stays authoritative: the engine is a guard that detects
 * rounding drift and arithmetic tampering. Values that the Rust engine cannot
 * represent exactly (more than 3 quantity decimals, more than 2 price
 * decimals, more than 2 percentage decimals, or a per-line discount) are
 * skipped rather than reported as failures.
 */
class FinancialIntegrityService
{
    /** Rounding tolerance in currency units, per line, plus a base cent. */
    private const LINE_TOLERANCE = 0.01;

    public function __construct(private readonly RustEngine $engine) {}

    public function available(): bool
    {
        return $this->engine->available();
    }

    /**
     * @return array{
     *     ok:bool,
     *     reason:?string,
     *     tolerance:float,
     *     app:array{subtotal:float,tax:float,total:float},
     *     rust:array{subtotal:float,tax:float,total:float},
     *     differences:array{subtotal:float,tax:float,total:float}
     * }|null
     */
    public function verifyInvoice(Invoice $invoice): ?array
    {
        if (! (bool) config('rust.financial_engine_enabled', true) || ! $this->available()) {
            return null;
        }

        $invoice->loadMissing('items');

        if ($invoice->items->isEmpty()) {
            return null;
        }

        $lines = [];

        foreach ($invoice->items as $item) {
            // The engine has no per-line discount model. Skip instead of
            // producing a false mismatch.
            $discount = $this->decimal($item->discount);
            if ($discount === null || $this->isNonZero($discount)) {
                return null;
            }

            $quantity = $this->normalize($this->decimal($item->quantity), 3);
            $unitPrice = $this->normalize($this->decimal($item->unit_price), 2);
            $taxRate = $this->percentToFraction($this->decimal($item->tax_rate), 4);

            if ($quantity === null || $unitPrice === null || $taxRate === null) {
                return null;
            }

            $lines[] = [
                'description' => mb_substr((string) $item->description, 0, 200),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'tax_rate' => $taxRate,
            ];
        }

        $ledger = $this->engine->calculateLedger($lines, (string) config('app.currency', 'USD'));
        if ($ledger === null) {
            return null;
        }

        $app = [
            'subtotal' => (float) $invoice->subtotal,
            'tax' => (float) $invoice->tax,
            'total' => (float) $invoice->total,
        ];
        $rust = [
            'subtotal' => (float) ($ledger['subtotal'] ?? 0),
            'tax' => (float) ($ledger['tax'] ?? 0),
            'total' => (float) ($ledger['total'] ?? 0),
        ];

        $differences = [
            'subtotal' => round($app['subtotal'] - $rust['subtotal'], 4),
            'tax' => round($app['tax'] - $rust['tax'], 4),
            'total' => round($app['total'] - $rust['total'], 4),
        ];

        $tolerance = round(self::LINE_TOLERANCE * max(1, $invoice->items->count()) + self::LINE_TOLERANCE, 4);

        $ok = abs($differences['subtotal']) <= $tolerance
            && abs($differences['tax']) <= $tolerance
            && abs($differences['total']) <= $tolerance;

        return [
            'ok' => $ok,
            'reason' => $ok
                ? null
                : 'Invoice totals differ from the exact-decimal ledger beyond the rounding tolerance.',
            'tolerance' => $tolerance,
            'app' => $app,
            'rust' => $rust,
            'differences' => $differences,
        ];
    }

    /**
     * Guard one invoice. A mismatch is logged, never thrown: the invoice is
     * already persisted and the PHP result remains authoritative.
     */
    public function guardInvoice(Invoice $invoice): void
    {
        try {
            $result = $this->verifyInvoice($invoice);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        if ($result === null || ($result['ok'] ?? false) === true) {
            return;
        }

        Log::warning('Financial integrity check failed for invoice.', [
            'invoice_id' => $invoice->getKey(),
            'invoice_number' => $invoice->invoice_number,
            'company_id' => $invoice->company_id,
            'differences' => $result['differences'],
            'tolerance' => $result['tolerance'],
        ]);
    }

    private function decimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }

        return trim((string) $value);
    }

    private function isNonZero(string $value): bool
    {
        return preg_match('/[1-9]/', $value) === 1;
    }

    /**
     * Normalise a fixed-point string, trimming insignificant zeros and
     * rejecting values that need more than $maxScale decimals.
     */
    private function normalize(string $value, int $maxScale): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return '0';
        }

        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $value, $matches) !== 1) {
            return null;
        }

        $sign = $matches[1] === '-' ? '-' : '';
        $whole = ltrim($matches[2], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim($matches[3] ?? '', '0');

        if (strlen($fraction) > $maxScale) {
            return null;
        }

        $result = $sign.$whole.($fraction !== '' ? '.'.$fraction : '');

        return $result === '-0' ? '0' : $result;
    }

    /**
     * Convert a percentage (e.g. "18.0000") to the engine's fraction scale
     * (e.g. "0.1800") without touching floating point.
     */
    private function percentToFraction(string $percent, int $maxScale): ?string
    {
        $percent = trim($percent);

        if ($percent === '') {
            return '0';
        }

        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $percent, $matches) !== 1) {
            return null;
        }

        $sign = $matches[1] === '-' ? '-' : '';
        $whole = $matches[2];
        $fraction = $matches[3] ?? '';
        $digits = $whole.$fraction;
        $point = strlen($whole) - 2;

        if ($point <= 0) {
            $newWhole = '0';
            $newFraction = str_repeat('0', -$point).$digits;
        } else {
            $newWhole = substr($digits, 0, $point);
            $newFraction = substr($digits, $point);
        }

        return $this->normalize($sign.$newWhole.'.'.$newFraction, $maxScale);
    }
}
