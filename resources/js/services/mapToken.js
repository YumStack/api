import { httpClient } from '@/services/api';

// Short-lived signed map tokens live in browser memory only. Never persist them
// to localStorage, sessionStorage, or the build-time window.config payload.
let cachedToken = '';
let expiresAtMs = 0;
let inFlight = null;

const SKEW_MS = 60_000;

export async function fetchMapToken(force = false) {
  if (!force && cachedToken && expiresAtMs - SKEW_MS > Date.now()) {
    return cachedToken;
  }
  if (inFlight) return inFlight;

  inFlight = (async () => {
    const { data } = await httpClient.get('/settings/map-token');
    cachedToken = String(data?.map_access_token || '');
    const parsed = Date.parse(String(data?.map_token_expires_at || ''));
    expiresAtMs = Number.isFinite(parsed) ? parsed : 0;
    return cachedToken;
  })();

  try {
    return await inFlight;
  } finally {
    inFlight = null;
  }
}

export function clearMapToken() {
  cachedToken = '';
  expiresAtMs = 0;
}

export async function withMapToken(tileUrl) {
  if (!tileUrl || typeof tileUrl !== 'string') return tileUrl;
  try {
    const url = new URL(tileUrl, window.location.origin);
    if (url.protocol !== 'https:') return tileUrl;
    const token = await fetchMapToken();
    if (!token) return tileUrl;
    url.searchParams.set('mt', token);
    return url.toString();
  } catch {
    return tileUrl;
  }
}
