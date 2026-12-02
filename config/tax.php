<?php

return [

    /*
     * Decimal rates applied by App\Services\Billing\TaxService.
     * Add or override rates for the jurisdictions where you sell.
     */
    'rates' => [
        'US' => (float) env('TAX_RATE_US', 0),
        'GB' => (float) env('TAX_RATE_GB', 0.20),
        'DE' => (float) env('TAX_RATE_DE', 0.19),
        'FR' => (float) env('TAX_RATE_FR', 0.20),
        'IN' => (float) env('TAX_RATE_IN', 0.18),
        'AU' => (float) env('TAX_RATE_AU', 0.10),
    ],

    'reverse_charge' => (bool) env('TAX_REVERSE_CHARGE', true),

];
