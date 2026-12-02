<?php

return [

    'enabled' => (bool) env('SEO_ENABLED', true),

    'site_name' => env('SEO_SITE_NAME', config('app.name', 'VentureX ERP & CRM')),

    'description' => env('SEO_DESCRIPTION', 'VentureX ERP & CRM — unified operations, CRM, inventory and finance.'),

];
