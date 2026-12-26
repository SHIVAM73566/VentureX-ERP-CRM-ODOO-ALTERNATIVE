<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['company_id', 'key', 'name', 'stages', 'form_fields', 'is_system'])]
class SpaDefinition extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_spa_definitions';

    protected function casts(): array
    {
        return ['stages' => 'array', 'form_fields' => 'array', 'is_system' => 'boolean'];
    }

    public function entities(): HasMany
    {
        return $this->hasMany(SpaEntity::class, 'definition_id');
    }
}
