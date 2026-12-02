<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Platform administrators
    |--------------------------------------------------------------------------
    |
    | Comma-separated email addresses allowed to manage global roles,
    | companies, and other cross-tenant control-plane actions. Leave empty to
    | fail closed. Tenant super admins are not platform admins by default.
    |
    | The value is an email allowlist only. No secret values belong here.
    |
    */
    'admin_emails' => env('PLATFORM_ADMIN_EMAILS', ''),
];
