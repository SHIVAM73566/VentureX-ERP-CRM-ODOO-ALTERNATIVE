<?php

return [
    /*
     * Codes are stored only as HMAC hashes. Set a dedicated pepper on the
     * server before importing buyer codes. If it changes, previously imported
     * codes must be imported again.
     */
    'pepper' => env('APPSUMO_CODE_PEPPER', env('APP_KEY')),
    'max_codes' => 2,
];
