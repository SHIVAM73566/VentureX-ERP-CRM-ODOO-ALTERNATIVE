<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Rust Security Engine Binary
    |--------------------------------------------------------------------------
    |
    | Absolute path to the release binary built from ./rust-core. The bridge
    | never invokes a shell; it executes this path directly with argv.
    |
    */

    'binary' => env(
        'VENTUREX_RUST_BINARY',
        base_path('rust-core/target/release/venturex-security-engine'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '')),
    ),

    'cargo' => env('VENTUREX_CARGO_BINARY'),

    'manifest' => base_path('rust-core/Cargo.toml'),

    'timeout' => (int) env('VENTUREX_RUST_TIMEOUT', 120),

    /*
    |--------------------------------------------------------------------------
    | Private Key Storage
    |--------------------------------------------------------------------------
    |
    | Keys are written under storage/app/private, which is Git-ignored. Files
    | are created with owner-only permissions on POSIX systems.
    |
    */

    'key_dir' => storage_path('app/private/keys'),

    /*
    |--------------------------------------------------------------------------
    | Application Integration
    |--------------------------------------------------------------------------
    |
    | These flags wire the engine into real application flows. Each feature is
    | fail-safe: if the binary is unavailable the PHP fallback is used.
    |
    */

    'audit_chain_enabled' => (bool) env('VENTUREX_RUST_AUDIT_CHAIN', true),

    'audit_secret' => env('VENTUREX_RUST_AUDIT_SECRET', env('APP_KEY')),

    'import_sanitizer_enabled' => (bool) env('VENTUREX_RUST_IMPORT_SANITIZER', true),

    'financial_engine_enabled' => (bool) env('VENTUREX_RUST_FINANCIAL_ENGINE', true),

];
