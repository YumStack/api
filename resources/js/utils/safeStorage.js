/**
 * Fail-closed browser storage access.
 *
 * Chrome can throw SecurityError simply by touching window.localStorage or
 * window.sessionStorage when site data is blocked, in private contexts, or
 * after cookie/site-data changes. Storage may also be full or contain corrupt
 * JSON. All access here degrades to an in-memory no-op without clearing any
 * user data.
 */

const MAX_KEYS = 2000;

function storage(name) {
  if (typeof window === 'undefined') return null;
  try {
    return window[name] || null;
  } catch {
    return null;
  }
}

export function safeGet(name, key) {
  const store = storage(name);
  if (!store) return null;
  try {
    return store.getItem(key);
  } catch {
    return null;
  }
}

export function safeSet(name, key, value) {
  const store = storage(name);
  if (!store) return false;
  try {
    store.setItem(key, String(value));
    return true;
  } catch {
    return false;
  }
}

export function safeRemove(name, key) {
  const store = storage(name);
  if (!store) return false;
  try {
    store.removeItem(key);
    return true;
  } catch {
    return false;
  }
}

export function safeKeys(name) {
  const store = storage(name);
  if (!store) return [];
  const keys = [];
  try {
    const length = Math.min(Number(store.length) || 0, MAX_KEYS);
    for (let i = 0; i < length; i += 1) {
      const key = store.key(i);
      if (typeof key === 'string') keys.push(key);
    }
  } catch {
    return [];
  }
  return keys;
}

export function safeReadJson(name, key, isValid = () => true) {
  const raw = safeGet(name, key);
  if (!raw) return null;
  try {
    const parsed = JSON.parse(raw);
    return isValid(parsed) ? parsed : null;
  } catch {
    return null;
  }
}
