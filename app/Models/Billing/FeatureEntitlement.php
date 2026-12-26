<?php

namespace App\Models\Billing;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'feature_key', 'enabled', 'limit_value', 'source', 'expires_at'])]
class FeatureEntitlement extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'expires_at' => 'datetime'];
    }
}
