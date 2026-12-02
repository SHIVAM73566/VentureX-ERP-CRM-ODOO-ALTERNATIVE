<?php

return [

    'cookie_consent' => [
        'enabled' => (bool) env('COOKIE_CONSENT_ENABLED', true),
    ],

    'privacy_policy_url' => '/privacy',
    'terms_url' => '/terms',

];
