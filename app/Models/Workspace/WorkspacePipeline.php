<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'name', 'kind', 'stages', 'is_default'])]
class WorkspacePipeline extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_pipelines';

    protected function casts(): array
    {
        return ['stages' => 'array', 'is_default' => 'boolean'];
    }
}
