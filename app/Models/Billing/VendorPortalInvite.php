<?php

namespace App\Models\Billing;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'vendor_email', 'document_type', 'document_id', 'token_hash', 'status'])]
class VendorPortalInvite extends Model
{
    use BelongsToCompany;
}
