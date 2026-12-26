<?php

namespace App\Models\Billing;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'tier', 'days_granted', 'amount_paid_usd', 'starts_at', 'ends_at', 'payment_reference',
])]
class TrialCycle extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'amount_paid_usd' => 'decimal:2'];
    }
}
