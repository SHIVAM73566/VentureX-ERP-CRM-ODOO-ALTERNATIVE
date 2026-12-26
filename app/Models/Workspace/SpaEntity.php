<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'definition_id', 'title', 'stage', 'payload', 'created_by'])]
class SpaEntity extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_spa_entities';

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
