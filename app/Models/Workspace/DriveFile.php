<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'folder', 'name', 'version', 'mime_type', 'content_ref',
    'sha256', 'parent_file_id', 'uploaded_by',
])]
class DriveFile extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_drive_files';
}
