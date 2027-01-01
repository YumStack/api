<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ config('app.name', 'Yeha Ride') }}</title>

    <!-- Inline boot styles: visible even when a Vite asset fails to load -->
    <style>
        html, body { margin: 0; min-height: 100%; background: #fafafa; color: #171717; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
        .yeha-boot { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; box-sizing: border-box; }
        .yeha-boot-card { width: min(440px, 100%); display: flex; flex-direction: column; align-items: center; gap: 12px; text-align: center; padding: 28px; border: 1px solid #e5e5e5; border-radius: 14px; background: #fff; box-shadow: 0 8px 30px rgba(0, 0, 0, 0.05); }
        .yeha-boot-card strong { font-size: 16px; }
        .yeha-boot-card span { font-size: 14px; line-height: 1.5; color: #525252; }
        .yeha-boot-spinner { width: 28px; height: 28px; border: 3px solid #e5e5e5; border-top-color: #d97706; border-radius: 50%; animation: yeha-spin 0.8s linear infinite; }
        @keyframes yeha-spin { to { transform: rotate(360deg); } }
        .yeha-boot-error { align-items: flex-start; text-align: left; }
        .yeha-boot-error strong, .yeha-boot-error span { width: 100%; }
        .yeha-boot-retry { margin-top: 4px; padding: 10px 18px; border: 0; border-radius: 8px; background: #d97706; color: #fff; font-weight: 600; font-size: 14px; cursor: pointer; }
        .yeha-boot-retry:hover { background: #b45309; }
        .yeha-boot-error details { width: 100%; margin-top: 8px; font-size: 12px; color: #737373; }
        .yeha-boot-error summary { cursor: pointer; }
        .yeha-boot-error code { display: block; margin-top: 6px; padding: 8px; border-radius: 6px; background: #f5f5f5; white-space: pre-wrap; word-break: break-word; }
    </style>

    <!-- App Configuration (runtime, injected by Laravel) -->
    @php
        $apiBase = config('frontend.api_base_url', '/api/v1');
        $appBase = rtrim(request()->getBaseUrl(), '/'); // supports subfolder (e.g. /public) and root
        $apiBaseUrl = \Illuminate\Support\Str::startsWith($apiBase, ['http://', 'https://'])
            ? $apiBase
            : $appBase . '/' . ltrim($apiBase, '/');
    @endphp
    <script>
        window.config = {
            appName: @json(config('frontend.app_name', config('app.name', 'Yeha Ride'))),
            appBaseUrl: @json($appBase),
            apiBaseUrl: @json(rtrim($apiBaseUrl, '/')),
            apiMode: @json(config('frontend.api_mode', 'laravel')),
            defaultLanguage: @json(config('frontend.default_language', 'en')),
            googleMapsApiKey: @json(config('frontend.google_maps_api_key', '')),
            googleMapsMapId: @json(config('frontend.google_maps_map_id', 'DEMO_MAP_ID')),
            mapTileUrl: @json(config('services.map.tile_url', '')),
            mapMinZoom: @json((int) config('services.map.min_zoom', 8)),
            mapMaxZoom: @json((int) config('services.map.max_zoom', 16)),
            mapAttribution: @json(config('services.map.attribution', '')),
            centrifugoWsUrl: @json(config('frontend.centrifugo_ws_url', '')),
            smsProvider: @json(config('frontend.sms_provider', 'sms_ethiopia')),
            smsBaseUrl: @json(config('frontend.sms_base_url', 'https://smsethiopia.com')),
            smsConfigured: @json((bool) config('frontend.sms_configured', false)),
            locale: @json(app()->getLocale()),
        };
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="antialiased bg-neutral-50 dark:bg-neutral-950">
    <div id="app">
        <div id="app-boot" class="yeha-boot" role="status" aria-live="polite">
            <div class="yeha-boot-card">
                <div class="yeha-boot-spinner" aria-hidden="true"></div>
                <strong>Loading Yeha Transport…</strong>
                <span>Preparing your dashboard</span>
            </div>
        </div>
    </div>
</body>
</html>
