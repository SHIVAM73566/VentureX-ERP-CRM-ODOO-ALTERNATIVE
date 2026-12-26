<?php

namespace App\Models\Billing;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'slug', 'title', 'category', 'description', 'referral_code', 'price_usd', 'status'])]
class TemplateListing extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['price_usd' => 'decimal:2'];
    }
}
