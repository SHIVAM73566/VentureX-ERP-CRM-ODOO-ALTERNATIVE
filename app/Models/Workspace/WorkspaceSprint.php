<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'project_id', 'name', 'starts_at', 'ends_at', 'status'])]
class WorkspaceSprint extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_sprints';

    protected function casts(): array
    {
        return ['starts_at' => 'date', 'ends_at' => 'date'];
    }
}
