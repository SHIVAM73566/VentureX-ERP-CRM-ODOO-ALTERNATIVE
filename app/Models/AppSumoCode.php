<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'code_hash', 'company_id', 'redeemed_at',
])]
class AppSumoCode extends Model
{
    protected $table = 'appsumo_codes';

    protected function casts(): array
    {
        return ['redeemed_at' => 'datetime'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
