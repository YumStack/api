/**
 * Public runtime configuration.
 *
 * Priority: runtime window.config (injected by Laravel Blade) -> Vite build-time env -> defaults.
 * This allows configuring maps/realtime/API from Laravel .env without rebuilding frontend assets.
 */
const runtime = (typeof window !== 'undefined' && window.config) ? window.config : {};

export const appEnv = {
  appName: runtime.appName || import.meta.env.VITE_APP_NAME || 'Yeha Ride',
  apiBaseUrl: (runtime.apiBaseUrl || import.meta.env.VITE_API_BASE_URL || '/api/v1').replace(/\/+$/, ''),
  apiMode: runtime.apiMode || import.meta.env.VITE_API_MODE || 'laravel',
  defaultLanguage: runtime.defaultLanguage || import.meta.env.VITE_DEFAULT_LANGUAGE || 'en',
  googleMapsApiKey: runtime.googleMapsApiKey || import.meta.env.VITE_GOOGLE_MAPS_API_KEY || '',
  googleMapsMapId: runtime.googleMapsMapId || import.meta.env.VITE_GOOGLE_MAPS_MAP_ID || 'DEMO_MAP_ID',
  mapTileUrl: runtime.mapTileUrl || '',
  mapMinZoom: Number(runtime.mapMinZoom || 8),
  mapMaxZoom: Number(runtime.mapMaxZoom || 16),
  mapAttribution: runtime.mapAttribution || '',
  centrifugoWsUrl: runtime.centrifugoWsUrl || import.meta.env.VITE_CENTRIFUGO_WS_URL || '',
  smsProvider: runtime.smsProvider || 'sms_ethiopia',
  smsBaseUrl: runtime.smsBaseUrl || 'https://smsethiopia.com',
  smsConfigured: Boolean(runtime.smsConfigured),
};
