<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'source_type', 'source_id', 'target_type', 'target_id', 'reason', 'created_by'])]
class ContactMerge extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_contact_merges';
}
