<?php

return [
    // Centrifugo v6 (self-hosted). Secrets are server-side only.
    'api_url' => env('CENTRIFUGO_API_URL', 'http://127.0.0.1:8000/api'),
    'ws_url' => env('CENTRIFUGO_WS_URL', 'wss://socket.yehatransport.com/connection/websocket'),
    'api_key' => env('CENTRIFUGO_API_KEY', ''),
    'token_hmac_secret_key' => env('CENTRIFUGO_TOKEN_HMAC_SECRET_KEY', ''),
    'channel_prefix' => env('CENTRIFUGO_CHANNEL_PREFIX', env('ABLY_CHANNEL_PREFIX', 'yeha')),
    'token_ttl_seconds' => (int) env('CENTRIFUGO_TOKEN_TTL_SECONDS', 3600),
    'heartbeat_interval_seconds' => (int) env('CENTRIFUGO_HEARTBEAT_INTERVAL_SECONDS', 45),
    'stale_timeout_seconds' => (int) env('CENTRIFUGO_STALE_TIMEOUT_SECONDS', env('ABLY_STALE_TIMEOUT_SECONDS', 180)),
];
