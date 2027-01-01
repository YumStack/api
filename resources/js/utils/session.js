import { safeGet, safeKeys, safeReadJson } from './safeStorage';

export const SESSION_KEY = 'yeha_auth_session';
export const REMEMBER_KEY = 'yeha_auth_remember';

export function isValidSessionRecord(parsed) {
  return Boolean(
    parsed &&
      typeof parsed === 'object' &&
      parsed.user &&
      typeof parsed.user === 'object' &&
      !Array.isArray(parsed.user) &&
      typeof parsed.token === 'string' &&
      parsed.token.trim() !== ''
  );
}

/**
 * Reads one stored auth session without removing or modifying any browser data.
 * Corrupt or partial values are ignored so login can still proceed normally.
 */
export function findStoredSession(storageName) {
  const legacy = safeReadJson(storageName, SESSION_KEY, isValidSessionRecord);
  if (legacy) {
    return { user: legacy.user, token: legacy.token, roleKey: null };
  }

  for (const key of safeKeys(storageName)) {
    if (!key.startsWith(`${SESSION_KEY}_`)) continue;
    const parsed = safeReadJson(storageName, key, isValidSessionRecord);
    if (parsed) {
      return { user: parsed.user, token: parsed.token, roleKey: key };
    }
  }

  return null;
}

export function isRemembered(storageName = 'localStorage') {
  return safeGet(storageName, REMEMBER_KEY) === '1';
}
