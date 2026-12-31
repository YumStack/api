<?php

return [
    'cache' => [
        'enabled' => env('YEHA_CACHE_ENABLED', true),
        'store' => env('YEHA_CACHE_STORE', env('CACHE_STORE', 'database')),
        'prefix' => env('YEHA_CACHE_PREFIX', 'yeha'),
        'driver_status_ttl' => (int) env('YEHA_DRIVER_STATUS_TTL_SECONDS', 300),
        // Authoritative Redis presence TTL. Must be shorter than the MySQL
        // heartbeat stale timeout (180s by default) so expired presence always
        // removes a driver from dispatch before the DB considers them stale.
        'driver_presence_ttl' => (int) env('YEHA_DRIVER_PRESENCE_TTL_SECONDS', 150),
        'driver_location_ttl' => (int) env('YEHA_DRIVER_LOCATION_TTL_SECONDS', 120),
        'driver_profile_ttl' => (int) env('YEHA_DRIVER_PROFILE_TTL_SECONDS', 600),
        'dashboard_stats_ttl' => (int) env('YEHA_DASHBOARD_STATS_TTL_SECONDS', 30),
        'fare_settings_ttl' => (int) env('YEHA_FARE_SETTINGS_TTL_SECONDS', 1800),
        'online_drivers_ttl' => (int) env('YEHA_ONLINE_DRIVERS_TTL_SECONDS', 60),
        'stale_heartbeat_seconds' => (int) env('CENTRIFUGO_STALE_TIMEOUT_SECONDS', 180),
    ],
];
