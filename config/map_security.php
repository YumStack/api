<?php

return [
    /*
     |--------------------------------------------------------------------------
     | Self-hosted map access control
     |--------------------------------------------------------------------------
     |
     | Laravel signs short-lived map access tokens with MAP_TILE_TOKEN_SECRET
     | (derived from APP_KEY when unset). Nginx never sees the signing secret;
     | it delegates every tile authorization to /api/v1/map/authorize.
     |
     */
    'token_secret' => env('MAP_TILE_TOKEN_SECRET', ''),
    'telemetry_secret' => env('MAP_TELEMETRY_SECRET', ''),
    'enabled' => (bool) env('MAP_ACCESS_ENABLED', true),
    'token_ttl_seconds' => (int) env('MAP_TOKEN_TTL_SECONDS', 900),
    'revoke_ttl_seconds' => (int) env('MAP_REVOKE_TTL_SECONDS', 1800),

    // Applied at the Laravel authorize endpoint on top of Nginx hard caps.
    // Changing these in the admin dashboard takes effect immediately.
    'rate' => [
        'ip_rps' => (int) env('MAP_RATE_IP_RPS', 40),
        'ip_burst' => (int) env('MAP_RATE_IP_BURST', 80),
        'subject_rps' => (int) env('MAP_RATE_SUBJECT_RPS', 25),
        'subject_burst' => (int) env('MAP_RATE_SUBJECT_BURST', 50),
    ],

    'auth_endpoint' => '/api/v1/map/authorize',
    'telemetry_cache_key' => 'map:security:telemetry',
    'denials_cache_key' => 'map:security:denials',
    'stats_cache_prefix' => 'map:security:hour:',
];
