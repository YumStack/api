import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { authService } from '@/services/auth';
import { settingsService } from '@/modules/settings/services/settingsService';
import { registerHttpContext } from '@/services/api';
import { realtimeService } from '@/services/realtime';
import { useTenantStore } from '@/stores/app';
import { safeKeys, safeRemove, safeSet } from '@/utils/safeStorage';
import {
  SESSION_KEY,
  REMEMBER_KEY,
  findStoredSession,
  isRemembered,
} from '@/utils/session';

export const useAuthStore = defineStore('auth', () => {
  const user = ref(null);
  const token = ref(null);
  const roles = ref([]);
  const loading = ref(false);
  const sessionExpiredMessage = ref(false);
  const rememberMe = ref(false);

  function sessionKeyForRole(role) {
    return typeof role === 'string' && role
      ? `${SESSION_KEY}_${role}`
      : SESSION_KEY;
  }

  function clearStoredSession(storageName) {
    for (const key of safeKeys(storageName)) {
      if (key === SESSION_KEY || key.startsWith(`${SESSION_KEY}_`)) {
        safeRemove(storageName, key);
      }
    }
  }

  // Restore session. "Remember me" uses localStorage (this terminal only by browser profile);
  // otherwise sessionStorage keeps the session for the browser tab lifetime.
  // Blocked/corrupt storage must never stop Vue from mounting.
  try {
    const remembered = isRemembered('localStorage');
    rememberMe.value = remembered;
    const primaryName = remembered ? 'localStorage' : 'sessionStorage';
    const secondaryName = remembered ? 'sessionStorage' : 'localStorage';
    const restored =
      findStoredSession(primaryName) || findStoredSession(secondaryName);
    if (restored) {
      user.value = restored.user;
      token.value = restored.token;
    }
  } catch (error) {
    console.warn('Session restoration skipped due to browser storage error', error);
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
    const perms = roleDef.permissions?.[module] || [];
    return Array.isArray(perms) && perms.includes(action);
  }

  async function syncRoles() {
    roles.value = await settingsService.listRoles();
  }

  function persistSession() {
    const key = sessionKeyForRole(user.value?.role);
    const primary = rememberMe.value ? 'localStorage' : 'sessionStorage';
    const secondary = rememberMe.value ? 'sessionStorage' : 'localStorage';

    clearStoredSession(secondary);
    if (user.value?.role) {
      safeRemove(primary, SESSION_KEY);
      safeRemove(secondary, SESSION_KEY);
    }

    if (user.value && token.value) {
      safeSet(primary, key, JSON.stringify({ user: user.value, token: token.value }));
      safeSet('localStorage', REMEMBER_KEY, rememberMe.value ? '1' : '0');
    } else {
      clearStoredSession(primary);
      safeRemove('localStorage', REMEMBER_KEY);
    }
  }

  function applySession(authUser, authToken, persist = rememberMe.value) {
    user.value = authUser;
    token.value = authToken;
    rememberMe.value = Boolean(persist);
    sessionExpiredMessage.value = false;
    persistSession();

    try {
      const tenantStore = useTenantStore();
      tenantStore.setActiveTenant(authUser.companyId);
      void realtimeService.connect(authUser.companyId).catch((error) => {
        console.warn('Realtime unavailable, continuing with polling', error);
      });
    } catch (error) {
      console.warn('Post-login initialization degraded', error);
    }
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
      clearStoredSession('localStorage');
      clearStoredSession('sessionStorage');
      safeRemove('localStorage', REMEMBER_KEY);
      rememberMe.value = false;
      try {
        realtimeService.disconnect();
      } catch (error) {
        console.warn('Realtime disconnect failed during logout', error);
      }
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
    try {
      const tenantStore = useTenantStore();
      tenantStore.setActiveTenant(user.value.companyId);
      void realtimeService.connect(user.value.companyId).catch((error) => {
        console.warn('Realtime unavailable, continuing with polling', error);
      });
    } catch (error) {
      console.warn('Restored session initialization degraded', error);
    }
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
