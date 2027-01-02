<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'osrm' => [
        // Self-hosted or commercial OSRM instance. The public demo server is
        // fine for local development only; production must override this.
        'base_url' => env('OSRM_BASE_URL', 'https://router.project-osrm.org'),
        'timeout' => env('OSRM_TIMEOUT', 8),
        'cache_minutes' => (int) env('OSRM_CACHE_MINUTES', 10),
    ],

    // Fallback-only routing estimate (used when OSRM is unavailable). These
    // values are clearly labeled as estimates and never replace real GPS/OSRM.
    'routing' => [
        'road_factor' => (float) env('ROUTE_ROAD_FACTOR', 1.28),
        'average_speed_kmh' => (float) env('ROUTE_AVERAGE_SPEED_KMH', 24),
    ],

    'centrifugo' => [
        'api_url' => env('CENTRIFUGO_API_URL', 'http://127.0.0.1:8000/api'),
        'ws_url' => env('CENTRIFUGO_WS_URL', 'wss://socket.yehatransport.com/connection/websocket'),
        'api_key' => env('CENTRIFUGO_API_KEY', ''),
        'token_hmac_secret_key' => env('CENTRIFUGO_TOKEN_HMAC_SECRET_KEY', ''),
        'channel_prefix' => env('CENTRIFUGO_CHANNEL_PREFIX', 'yeha'),
        'token_ttl_seconds' => (int) env('CENTRIFUGO_TOKEN_TTL_SECONDS', 3600),
        'heartbeat_interval_seconds' => (int) env('CENTRIFUGO_HEARTBEAT_INTERVAL_SECONDS', 45),
        'stale_timeout_seconds' => (int) env('CENTRIFUGO_STALE_TIMEOUT_SECONDS', 180),
        // Happy path publishes synchronously (low latency); failed publishes
        // are retried by the existing queue worker with bounded backoff.
        'publish_retry' => (bool) env('CENTRIFUGO_PUBLISH_RETRY', true),
    ],

    'dispatch' => [
        'offer_expiry_seconds' => (int) env('DISPATCH_OFFER_EXPIRY_SECONDS', 60),
        'session_seconds' => (int) env('DISPATCH_SESSION_SECONDS', 180),
        'default_max_drivers' => (int) env('DISPATCH_DEFAULT_MAX_DRIVERS', 3),
        'max_drivers' => (int) env('DISPATCH_MAX_DRIVERS', 10),
        'max_radius_km' => (float) env('DISPATCH_MAX_RADIUS_KM', 15.0),
        'max_attempts' => (int) env('DISPATCH_MAX_ATTEMPTS', 5),
        'location_stale_after_seconds' => (int) env('DISPATCH_LOCATION_STALE_AFTER_SECONDS', 120),
    ],

    'google_drive' => [
        'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_DRIVE_REDIRECT', 'https://ride.sebrisat.com/google-drive/callback'),
        'folder_id' => env('GOOGLE_DRIVE_FOLDER_ID'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'firebase' => [
        'project_id' => env('FCM_PROJECT_ID', env('FIREBASE_PROJECT_ID', '')),
        'credentials' => env('FIREBASE_CREDENTIALS', env('FCM_SERVICE_ACCOUNT', env('GOOGLE_APPLICATION_CREDENTIALS', ''))),
    ],

    'fcm' => [
        'enabled' => (bool) env('FCM_ENABLED', true),
        'project_id' => env('FCM_PROJECT_ID', env('FIREBASE_PROJECT_ID', '')),
        'credentials' => env('FIREBASE_CREDENTIALS', env('FCM_SERVICE_ACCOUNT', env('GOOGLE_APPLICATION_CREDENTIALS', ''))),
        'server_key' => env('FCM_SERVER_KEY', ''),
        'timeout' => (int) env('FCM_TIMEOUT', 15),
    ],

    'map' => [
        'tile_url' => env('MAP_TILE_URL', 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png'),
        'min_zoom' => (int) env('MAP_MIN_ZOOM', 8),
        'max_zoom' => (int) env('MAP_MAX_ZOOM', 16),
        'attribution' => env('MAP_ATTRIBUTION', '© OpenMapTiles © OpenStreetMap contributors'),
    ],

];

