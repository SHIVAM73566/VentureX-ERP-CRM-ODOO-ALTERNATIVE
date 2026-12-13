<?php

use App\Providers\AppServiceProvider;
use App\Providers\SecurityServiceProvider;
use App\Sentinel\SentinelServiceProvider;

return [
    AppServiceProvider::class,
    SecurityServiceProvider::class,
    SentinelServiceProvider::class,
];
