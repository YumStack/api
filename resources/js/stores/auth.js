import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { authService } from '@/services/auth';
import { settingsService } from '@/modules/settings/services/settingsService';
import { registerHttpContext } from '@/services/api';
import { realtimeService } from '@/services/realtime';
import { useTenantStore } from '@/stores/app';

const SESSION_KEY = 'yeha_auth_session';
const REMEMBER_KEY = 'yeha_auth_remember';

export const useAuthStore = defineStore('auth', () => {
  const user = ref(null);
  const token = ref(null);
  const roles = ref([]);
  const loading = ref(false);
  const sessionExpiredMessage = ref(false);
  const rememberMe = ref(false);

  function sessionKeyForRole(role) {
    return role ? `${SESSION_KEY}_${role}` : SESSION_KEY;
  }

  function readStoredSession(storage) {
    const legacy = storage.getItem(SESSION_KEY);
    if (legacy) {
      try {
        const parsed = JSON.parse(legacy);
        if (parsed?.user && parsed?.token) return { user: parsed.user, token: parsed.token, roleKey: null };
      } catch {
        storage.removeItem(SESSION_KEY);
      }
    }
    for (const key of Object.keys(storage)) {
      if (key.startsWith(SESSION_KEY + '_')) {
        try {
          const parsed = JSON.parse(storage.getItem(key) || '{}');
          if (parsed?.user && parsed?.token) {
            return { user: parsed.user, token: parsed.token, roleKey: key };
          }
        } catch {
          // ignore
        }
      }
    }
    return null;
  }

  function clearStoredSession(storage) {
    const keysToRemove = [];
    for (const key of Object.keys(storage)) {
      if (key === SESSION_KEY || key.startsWith(SESSION_KEY + '_')) keysToRemove.push(key);
    }
    keysToRemove.forEach((key) => storage.removeItem(key));
  }

  // Restore session. "Remember me" uses localStorage (this terminal only by browser profile);
  // otherwise sessionStorage keeps the session for the browser tab lifetime.
  if (typeof window !== 'undefined') {
    const remembered = window.localStorage.getItem(REMEMBER_KEY) === '1';
    rememberMe.value = remembered;
    const primary = readStoredSession(remembered ? window.localStorage : window.sessionStorage);
    const fallback = primary ? null : readStoredSession(remembered ? window.sessionStorage : window.localStorage);
    const restored = primary || fallback;
    if (restored) {
      user.value = restored.user;
      token.value = restored.token;
    }
  }

  const isAuthenticated = computed(() => Boolean(user.value && token.value));
  const isSuperAdmin = computed(() => user.value?.role === 'super_admin');

  const currentRoleDef = computed(() => {
    if (!user.value) return undefined;
    return roles.value.find((r) => r.key === user.value.role);
  });

  const defaultRoute = computed(() => {
    return currentRoleDef.value?.defaultRoute || '/admin';
  });

  function can(module, action = 'view') {
    if (!user.value) return false;
    if (user.value.role === 'super_admin') return true;
    const roleDef = currentRoleDef.value;
    if (!roleDef) return false;
    const perms = roleDef.permissions[module] || [];
    return perms.includes(action);
  }

  async function syncRoles() {
    roles.value = await settingsService.listRoles();
  }

  function persistSession() {
    if (typeof window === 'undefined') return;
    const key = sessionKeyForRole(user.value?.role);
    const primary = rememberMe.value ? window.localStorage : window.sessionStorage;
    const secondary = rememberMe.value ? window.sessionStorage : window.localStorage;

    clearStoredSession(secondary);
    if (user.value?.role) {
      primary.removeItem(SESSION_KEY);
      secondary.removeItem(SESSION_KEY);
    }

    if (user.value && token.value) {
      primary.setItem(key, JSON.stringify({ user: user.value, token: token.value }));
      window.localStorage.setItem(REMEMBER_KEY, rememberMe.value ? '1' : '0');
    } else {
      clearStoredSession(primary);
      window.localStorage.removeItem(REMEMBER_KEY);
    }
  }

  function applySession(authUser, authToken, persist = rememberMe.value) {
    user.value = authUser;
    token.value = authToken;
    rememberMe.value = Boolean(persist);
    sessionExpiredMessage.value = false;
    persistSession();

    const tenantStore = useTenantStore();
    tenantStore.setActiveTenant(authUser.companyId);
    void realtimeService.connect(authUser.companyId).catch((error) => {
      console.warn('Realtime unavailable, continuing with polling', error);
    });
  }

  async function login(payload) {
    loading.value = true;
    try {
      const res = await authService.login(payload);
      applySession(res.user, res.token, Boolean(payload?.rememberMe));
      await syncRoles();
      return defaultRoute.value;
    } finally {
      loading.value = false;
    }
  }

  async function loginDemoRole(role) {
    loading.value = true;
    try {
      const res = await authService.loginWithDemoRole(role);
      applySession(res.user, res.token);
      await syncRoles();
      return defaultRoute.value;
    } finally {
      loading.value = false;
    }
  }

  function updateSessionUser(nextUser) {
    if (!nextUser) return;
    user.value = { ...(user.value || {}), ...nextUser };
    persistSession();
  }

  async function logout(expired = false) {
    try {
      if (!expired && token.value) {
        await authService.logout();
      }
    } finally {
      user.value = null;
      token.value = null;
      sessionExpiredMessage.value = expired;
      if (typeof window !== 'undefined') {
        clearStoredSession(window.localStorage);
        clearStoredSession(window.sessionStorage);
        window.localStorage.removeItem(REMEMBER_KEY);
      }
      rememberMe.value = false;
      realtimeService.disconnect();
    }
  }

  // Wire centralized Axios context
  registerHttpContext({
    getToken: () => token.value,
    getTenantId: () => {
      const tenantStore = useTenantStore();
      return user.value?.role === 'super_admin'
        ? tenantStore.activeCompanyId
        : user.value?.companyId || null;
    },
    onUnauthorized: () => {
      void logout(true);
    },
  });

  if (user.value) {
    const tenantStore = useTenantStore();
    tenantStore.setActiveTenant(user.value.companyId);
    void realtimeService.connect(user.value.companyId).catch((error) => {
      console.warn('Realtime unavailable, continuing with polling', error);
    });
  }

  return {
    user,
    token,
    roles,
    loading,
    sessionExpiredMessage,
    isAuthenticated,
    isSuperAdmin,
    currentRoleDef,
    defaultRoute,
    can,
    syncRoles,
    login,
    loginDemoRole,
    updateSessionUser,
    logout,
  };
});
