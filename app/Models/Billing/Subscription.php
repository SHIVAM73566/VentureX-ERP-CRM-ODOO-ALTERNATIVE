<?php

namespace App\Models\Billing;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'plan_key', 'status', 'billing_provider', 'provider_subscription_id',
    'price_usd', 'starts_at', 'ends_at', 'auto_renew',
])]
class Subscription extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'price_usd' => 'decimal:2', 'auto_renew' => 'boolean'];
    }
}
