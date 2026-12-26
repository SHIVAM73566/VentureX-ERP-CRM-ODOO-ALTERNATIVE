<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'kind', 'title', 'input_text', 'output_text', 'linked_type', 'linked_id', 'created_by'])]
class CopilotDocument extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_copilot_documents';
}
