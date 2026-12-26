<?php

/*
|--------------------------------------------------------------------------
| VentureX Micro-Trial, Flat-Rate Upscale & PLG configuration
|--------------------------------------------------------------------------
| Prices are in USD. No gateway secrets, price IDs or keys live in this file;
| checkout sessions must resolve provider price identifiers server-side.
| Trial expiry NEVER deletes tenant data — it only prompts an upgrade.
*/
return [
    'trial_cap_days' => 30,
    'rebate_percent' => 100,
    'webhooks' => [
        'razorpay_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],

    'tiers' => [
        'trial_0a' => [
            'name' => 'Activation Pass',
            'price_usd' => 1.00,
            'days' => 5,
            'repeatable' => false,
            'limits' => [
                'users' => 3,
                'storage_gb' => 2,
                'pipelines' => 1,
                'contacts' => 500,
                'ai_credits' => 10,
            ],
            'features' => ['kanban_tasks', 'list_tasks', 'team_chat', 'powered_by_footer'],
            'locks' => ['multi_warehouse_erp', 'payroll', 'spa', 'gantt', 'scrum', 'webhooks'],
            'day5_copy' => 'Your $1 Activation Pass ends soon. Extend for $1.99 and keep every record you entered.',
        ],
        'trial_0b' => [
            'name' => 'Extended Trial Pass',
            'price_usd' => 1.99,
            'days' => 7,
            'repeatable' => true,
            'limits' => [
                'users' => 3,
                'storage_gb' => 2,
                'pipelines' => 1,
                'contacts' => 500,
                'ai_credits' => 10,
            ],
            'features' => ['kanban_tasks', 'list_tasks', 'team_chat', 'powered_by_footer'],
            'locks' => ['multi_warehouse_erp', 'payroll', 'spa', 'gantt', 'scrum', 'webhooks'],
            'day28_copy' => 'Day 28: your trial is nearly complete. Move to a flat-rate plan on Day 30 — all your data stays intact.',
        ],
        'starter' => [
            'name' => 'Starter',
            'price_usd' => 39.00,
            'limits' => ['users' => 10, 'storage_gb' => 25, 'pipelines' => 5, 'ai_credits_month' => 500],
            'features' => ['whatsapp_email_sync', 'basic_inventory', 'invoicing', 'kanban_tasks', 'list_tasks', 'team_chat'],
            'locks' => ['multi_warehouse_erp', 'payroll', 'spa', 'gantt', 'scrum', 'unlimited_robots'],
        ],
        'growth' => [
            'name' => 'Growth',
            'price_usd' => 89.00,
            'limits' => ['users' => 50, 'storage_gb' => 100, 'robots' => 50, 'ai_credits_month' => 2500],
            'features' => [
                'full_erp_accounting', 'multi_warehouse_erp', 'gantt', 'scrum', 'hr_attendance',
                'robots', 'webhooks', 'whatsapp_email_sync', 'basic_inventory', 'invoicing',
            ],
            'locks' => ['unlimited_robots', 'unlimited_spa', 'global_sourcing', 'full_payroll'],
        ],
        'scale' => [
            'name' => 'Scale',
            'price_usd' => 179.00,
            'limits' => ['users' => null, 'storage_gb' => 1024, 'robots' => null, 'ai_credits_month' => null],
            'features' => [
                'unlimited_robots', 'unlimited_spa', 'global_sourcing', 'full_payroll',
                'unlimited_ai_copilot', 'full_rest_api', 'webhooks', 'full_erp_accounting',
                'multi_warehouse_erp', 'gantt', 'scrum', 'hr_attendance',
            ],
            'locks' => [],
        ],
    ],

    'bundles' => [
        'founders_bundle' => [
            'name' => 'VentureX + V Office All-In-One Founders Bundle',
            'includes' => ['Scale plan', 'V Office workspace pack', 'priority onboarding', 'annual lock-in guarantee'],
        ],
        'addon_packs' => [
            'extra_storage_25gb' => ['name' => '25 GB Storage Pack', 'price_usd' => 9.00],
            'extra_ai_1000' => ['name' => '1,000 AI Credits Pack', 'price_usd' => 15.00],
            'extra_robots_25' => ['name' => '25 Robots Pack', 'price_usd' => 19.00],
        ],
        'annual_guarantee' => 'Lock your flat rate for 12 months; your records remain yours even if you cancel.',
    ],

    'plg' => [
        'referral_sender_reward_usd' => 10.00,
        'referral_receiver_reward_usd' => 10.00,
        'template_referral_code_prefix' => 'VX-REF',
        'viral_footer_text' => 'Powered by VentureX ERP & CRM',
    ],

    'feature_roi' => [
        'multi_warehouse_erp' => ['label' => 'Multi-Warehouse ERP', 'roi' => 'Save ~6 hours/week of manual stock reconciliation.'],
        'payroll' => ['label' => 'Full Payroll', 'roi' => 'Save ~$180/month in payroll processing and errors.'],
        'spa' => ['label' => 'Smart Process Automation', 'roi' => 'Cut onboarding and claims handling time by ~40%.'],
        'gantt' => ['label' => 'Gantt Dependencies', 'roi' => 'Avoid ~3 delayed projects per quarter.'],
        'scrum' => ['label' => 'Scrum Sprints', 'roi' => 'Run predictable 2-week delivery cycles.'],
        'webhooks' => ['label' => 'Webhooks & REST API', 'roi' => 'Remove ~5 hours/week of copy-paste between tools.'],
        'unlimited_robots' => ['label' => 'Unlimited Robots', 'roi' => 'Automate repetitive deal and order follow-ups.'],
    ],
];
