<?php

namespace App\Services\Billing;

/**
 * Deterministic sales-tax/VAT quotes.
 *
 * Operators configure rates per country in config/tax.php. A syntactically
 * valid foreign VAT number triggers reverse charge instead of a local rate.
 * This is a quote helper, not a filing engine; filing remains an operator
 * responsibility in the jurisdiction of record.
 */
class TaxService
{
    /** @return array{subtotal: float, country: string, rate: float, tax: float, total: float, reverse_charge: bool} */
    public function quote(float $subtotal, string $country, ?string $vatNumber = null): array
    {
        $country = strtoupper(trim($country));
        $rate = (float) config('tax.rates.'.$country, 0);
        $vat = $vatNumber === null ? null : strtoupper(trim($vatNumber));

        $reverseCharge = $rate > 0
            && (bool) config('tax.reverse_charge', true)
            && $vat !== null
            && preg_match('/^[A-Z]{2}[A-Z0-9]{8,12}$/', $vat) === 1;

        $tax = $reverseCharge ? 0.0 : round($subtotal * $rate, 2);

        return [
            'subtotal' => round($subtotal, 2),
            'country' => $country,
            'rate' => $rate,
            'tax' => $tax,
            'total' => round($subtotal + $tax, 2),
            'reverse_charge' => $reverseCharge,
        ];
    }
}
