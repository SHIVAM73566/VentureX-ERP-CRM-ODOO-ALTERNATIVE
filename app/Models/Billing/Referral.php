<?php

namespace App\Models\Billing;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'referrer_user_id', 'referral_code', 'referred_email',
    'referred_company_id', 'status', 'reward_usd',
])]
class Referral extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['reward_usd' => 'decimal:2'];
    }
}
