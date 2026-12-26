<?php

namespace App\Models\Billing;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'credited_usd', 'applied_usd', 'first_paid_plan', 'status', 'applied_at'])]
class TrialCreditRebate extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['credited_usd' => 'decimal:2', 'applied_usd' => 'decimal:2', 'applied_at' => 'datetime'];
    }
}
