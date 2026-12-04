<?php

return [
    // Business-facing timezone (opening hours, "open now"). Storage and app.timezone stay UTC.
    'timezone' => 'Africa/Cairo',

    // auto | postgis | cells. See App\Support\Geo and docs/geo-drivers.md.
    'geo' => ['driver' => env('DALIL_GEO_DRIVER', 'auto')],

    'kyc' => [
        // Secret for salted HMAC-SHA256 of ID / register / tax numbers (PRD section 10).
        // Keep it in a secrets manager or a separate env var, never in the database or the repo.
        'hmac_key' => env('KYC_HMAC_KEY'),
        'hmac_key_version' => (int) env('KYC_HMAC_KEY_VERSION', 1),
    ],
];
