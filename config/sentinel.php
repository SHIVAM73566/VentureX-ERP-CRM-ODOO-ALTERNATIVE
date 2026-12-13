<?php

return [
    // Master switch. Set SENTINEL_ENABLED=false only for local debugging.
    'enabled' => (bool) env('SENTINEL_ENABLED', true),

    // 'monitor' records only. Switch to 'enforce' after reviewing false positives.
    'mode' => env('SENTINEL_MODE', 'monitor'),

    'thresholds' => [
        'monitor' => (int) env('SENTINEL_THRESHOLD_MONITOR', 30),
        'throttle' => (int) env('SENTINEL_THRESHOLD_THROTTLE', 60),
        'block' => (int) env('SENTINEL_THRESHOLD_BLOCK', 80),
    ],

    'rate_per_minute' => (int) env('SENTINEL_RATE_PER_MINUTE', 300),
    'auth_failures_per_10m' => (int) env('SENTINEL_AUTH_FAILURES_PER_10M', 8),
    'accounts_per_ip_per_10m' => (int) env('SENTINEL_ACCOUNTS_PER_IP_PER_10M', 5),
    'forbidden_per_10m' => (int) env('SENTINEL_FORBIDDEN_PER_10M', 10),

    // Set to real CRM paths after inspection, e.g. ['leads/*'].
    'enumeration_paths' => [],
    'enumeration_per_minute' => (int) env('SENTINEL_ENUMERATION_PER_MINUTE', 60),

    'ban_minutes' => (int) env('SENTINEL_BAN_MINUTES', 15),
    'allow_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('SENTINEL_ALLOW_IPS', ''))))),

    'skip_fields' => [
        'password', 'password_confirmation', 'current_password', '_token',
        'token', 'secret', 'api_key', 'authorization',
    ],

    // Column on the user model that identifies the tenant; null for single-tenant.
    'tenant_attribute' => env('SENTINEL_TENANT_ATTRIBUTE'),

    /*
    |--------------------------------------------------------------------------
    | Keyring
    |--------------------------------------------------------------------------
    | Format: "v1:<base64 32 bytes>,v2:<base64 32 bytes>". When unset, an
    | atomic key file is created under key_path (0600). The APP_KEY-derived
    | fallback is only used when storage is read-only.
    */
    'audit_keys' => env('SENTINEL_AUDIT_KEYS', ''),
    'audit_key_current' => env('SENTINEL_AUDIT_KEY_CURRENT', 'v1'),
    'vault_keys' => env('SENTINEL_VAULT_KEYS', ''),
    'vault_key_current' => env('SENTINEL_VAULT_KEY_CURRENT', 'v1'),
    'key_path' => env('SENTINEL_KEY_PATH', storage_path('app/private/sentinel')),

    // Score prompts before they leave the server (metadata only, never text).
    'ai_inspection' => (bool) env('SENTINEL_AI_INSPECTION', true),

    /*
    |--------------------------------------------------------------------------
    | Self-training governance
    |--------------------------------------------------------------------------
    | AI must never silently mutate retrieval weights or deploy unvalidated
    | behaviour. When approval is required the nightly job writes proposals
    | instead, and only an authorised human can apply them.
    */
    'self_training' => [
        'approval_required' => (bool) env('SENTINEL_SELF_TRAINING_APPROVAL', true),
        'max_weight' => 2.0,
        'min_weight' => 0.25,
    ],

    'governance' => [
        'max_open_incidents' => 50,
        'proposal_ttl_days' => 30,
        'ai_min_quality' => (float) env('SENTINEL_AI_MIN_QUALITY', 0.55),
        'ai_max_latency_ms' => (int) env('SENTINEL_AI_MAX_LATENCY_MS', 20000),
        'ai_max_cost_usd' => (float) env('SENTINEL_AI_MAX_COST_USD', 0.25),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agentic autonomy gate
    |--------------------------------------------------------------------------
    | The AERO X Agentic Engine ships with reversible, low-risk rules, but any
    | unattended run can still create purchase orders or change records. Unless
    | an operator explicitly opts in, scheduled runs with no authenticated
    | human present are skipped and recorded as requiring approval. Run
    | `php artisan agents:run --approved-by=<user-id>` to attribute and approve
    | a run, or set SENTINEL_AGENT_ALLOW_UNATTENDED=true after review.
    */
    'agentic' => [
        'allow_unattended' => (bool) env('SENTINEL_AGENT_ALLOW_UNATTENDED', false),
        'force_approval' => (bool) env('SENTINEL_AGENT_FORCE_APPROVAL', false),
    ],
];
