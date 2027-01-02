<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { settingsService } from '@/modules/settings/services/settingsService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';
import { formatDateTime } from '@/utils/formatters';
import { safeSet } from '@/utils/safeStorage';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const activeTab = ref('branding');

const brandForm = ref({ ...tenantStore.branding });
const moduleForm = ref({ ...tenantStore.modules });

const smsForm = ref({
  provider: window.config?.smsProvider || 'sms_ethiopia',
  baseUrl: window.config?.smsBaseUrl || 'https://smsethiopia.com',
  apiKey: '',
  sendPath: '/api/v2/sms/send',
  statusPathPrefix: '/api/v2/sms/',
});
const smsConfiguredOnServer = Boolean(window.config?.smsConfigured);

const appUpdateForm = ref({
  latestVersion: '1.0.0',
  latestBuild: 1,
  minSupportedBuild: 1,
  force: false,
  title: 'Update available',
  message: '',
  apkUrl: '',
  updatedAt: null,
});
const savingAppUpdate = ref(false);

const driverMapForm = ref({
  provider: 'yeha',
  tileUrl: window.config?.mapTileUrl || 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png',
  minZoom: Number(window.config?.mapMinZoom || 8),
  maxZoom: Number(window.config?.mapMaxZoom || 16),
  attribution: window.config?.mapAttribution || '© OpenMapTiles © OpenStreetMap contributors',
  updatedAt: null,
});
const loadingDriverMap = ref(false);
const savingDriverMap = ref(false);
const canEditDriverMap = computed(() => authStore.can('settings', 'edit'));

const mapSecurityForm = ref({
  enabled: true,
  ip_rps: 40,
  ip_burst: 80,
  subject_rps: 25,
  subject_burst: 50,
  token_ttl_seconds: 900,
});
const mapSecurityStats = ref({ totals: { requests: 0, bytes: 0, blocked: 0, bandwidth_mb: 0 }, hourly: [], recent_denials: [], suspicious_ips: [] });
const mapRevokeSubject = ref('');
const loadingMapSecurity = ref(false);
const savingMapSecurity = ref(false);

async function loadMapSecurity() {
  loadingMapSecurity.value = true;
  try {
    const [settings, stats] = await Promise.all([
      settingsService.getMapSecuritySettings(),
      settingsService.getMapSecurityStats(24),
    ]);
    mapSecurityForm.value = {
      enabled: settings.enabled !== false,
      ip_rps: Number(settings.ip_rps || 40),
      ip_burst: Number(settings.ip_burst || 80),
      subject_rps: Number(settings.subject_rps || 25),
      subject_burst: Number(settings.subject_burst || 50),
      token_ttl_seconds: Number(settings.token_ttl_seconds || 900),
    };
    mapSecurityStats.value = stats;
  } catch (error) {
    toastStore.push({
      title: 'Map Security',
      description: error?.response?.data?.message || 'Could not load map security controls.',
      variant: 'error',
    });
  } finally {
    loadingMapSecurity.value = false;
  }
}

async function saveMapSecurity() {
  if (!canEditDriverMap.value) return;
  savingMapSecurity.value = true;
  try {
    mapSecurityForm.value = await settingsService.updateMapSecuritySettings({
      enabled: mapSecurityForm.value.enabled,
      ip_rps: Number(mapSecurityForm.value.ip_rps),
      ip_burst: Number(mapSecurityForm.value.ip_burst),
      subject_rps: Number(mapSecurityForm.value.subject_rps),
      subject_burst: Number(mapSecurityForm.value.subject_burst),
      token_ttl_seconds: Number(mapSecurityForm.value.token_ttl_seconds),
    });
    toastStore.push({ title: 'Map Security', description: 'Access limits saved and applied immediately.', variant: 'success' });
    await loadMapSecurity();
  } catch (error) {
    toastStore.push({
      title: 'Map Security',
      description: error?.response?.data?.message || 'Could not save map security settings.',
      variant: 'error',
    });
  } finally {
    savingMapSecurity.value = false;
  }
}

async function revokeMapAccess() {
  const subject = mapRevokeSubject.value.trim();
  if (!subject || !canEditDriverMap.value) return;
  try {
    await settingsService.revokeMapSubject(subject);
    mapRevokeSubject.value = '';
    toastStore.push({ title: 'Map Security', description: `Revoked map access for ${subject}.`, variant: 'success' });
  } catch (error) {
    toastStore.push({ title: 'Map Security', description: error?.response?.data?.message || 'Revoke failed.', variant: 'error' });
  }
}

async function restoreMapAccess(subject) {
  try {
    await settingsService.restoreMapSubject(subject);
    await loadMapSecurity();
    toastStore.push({ title: 'Map Security', description: `Restored map access for ${subject}.`, variant: 'success' });
  } catch (error) {
    toastStore.push({ title: 'Map Security', description: error?.response?.data?.message || 'Restore failed.', variant: 'error' });
  }
}

async function rotateMapEpoch() {
  if (!canEditDriverMap.value) return;
  try {
    await settingsService.rotateMapTokenEpoch();
    toastStore.push({ title: 'Map Security', description: 'All issued map tokens revoked. Official apps will refresh automatically.', variant: 'success' });
  } catch (error) {
    toastStore.push({ title: 'Map Security', description: error?.response?.data?.message || 'Epoch rotation failed.', variant: 'error' });
  }
}

async function loadDriverMapSettings() {
  loadingDriverMap.value = true;
  try {
    const data = await settingsService.getDriverMapSettings();
    driverMapForm.value = {
      provider: data.driver_map_provider || 'yeha',
      tileUrl: data.driver_map_tile_url || driverMapForm.value.tileUrl,
      minZoom: Number(data.driver_map_min_zoom || 8),
      maxZoom: Number(data.driver_map_max_zoom || 16),
      attribution: data.driver_map_attribution || driverMapForm.value.attribution,
      updatedAt: data.updated_at || null,
    };
  } catch (error) {
    toastStore.push({
      title: 'Driver Map',
      description: error?.response?.data?.message || 'Could not load map provider settings.',
      variant: 'error',
    });
  } finally {
    loadingDriverMap.value = false;
  }
}

async function saveDriverMapSettings() {
  if (!canEditDriverMap.value) return;
  savingDriverMap.value = true;
  try {
    const saved = await settingsService.updateDriverMapSettings({
      provider: driverMapForm.value.provider,
      tile_url: driverMapForm.value.tileUrl,
      min_zoom: Number(driverMapForm.value.minZoom),
      max_zoom: Number(driverMapForm.value.maxZoom),
      attribution: driverMapForm.value.attribution,
    });
    driverMapForm.value = {
      ...driverMapForm.value,
      provider: saved.driver_map_provider || driverMapForm.value.provider,
      updatedAt: saved.updated_at || null,
    };
    toastStore.push({ title: 'Driver Map', description: 'Driver App Map Provider saved. Driver apps apply it automatically.', variant: 'success' });
  } catch (error) {
    toastStore.push({
      title: 'Driver Map',
      description: error?.response?.data?.message || 'Could not save map provider settings.',
      variant: 'error',
    });
  } finally {
    savingDriverMap.value = false;
  }
}

const accountForm = ref({
  name: '',
  username: '',
  email: '',
  currentPassword: '',
  newPassword: '',
  newPasswordConfirmation: '',
});
const savingAccount = ref(false);
const showAccountPassword = ref(false);

const auditLogs = ref([]);

function smsStorageKey() {
  return `yr_sms_gateway_${tenantStore.activeCompanyId || 'default'}`;
}

function loadSmsConfig() {
  const fromCompany = tenantStore.activeTenant?.modules?.smsGateway || {};
  smsForm.value = {
    ...smsForm.value,
    provider: fromCompany.provider || window.config?.smsProvider || 'sms_ethiopia',
    baseUrl: fromCompany.baseUrl || window.config?.smsBaseUrl || 'https://smsethiopia.com',
    sendPath: fromCompany.sendPath || '/api/v2/sms/send',
    statusPathPrefix: fromCompany.statusPathPrefix || '/api/v2/sms/',
  };
  try {
    const raw = localStorage.getItem(smsStorageKey());
    if (raw) {
      const parsed = JSON.parse(raw);
      if (parsed.apiKey) smsForm.value.apiKey = parsed.apiKey;
    }
  } catch {
    // ignore local config errors
  }
}

async function saveSmsConfig() {
  const payload = {
    provider: smsForm.value.provider,
    baseUrl: smsForm.value.baseUrl,
    sendPath: smsForm.value.sendPath,
    statusPathPrefix: smsForm.value.statusPathPrefix,
  };
  await tenantStore.updateModules({
    ...(tenantStore.activeTenant?.modules || {}),
    smsGateway: payload,
  });
  safeSet('localStorage', smsStorageKey(), JSON.stringify({ apiKey: smsForm.value.apiKey || '' }));
  settingsService.recordAudit({
    companyId: tenantStore.activeCompanyId,
    actorName: authStore.user?.name || 'Admin',
    actorRole: authStore.user?.role || 'company_admin',
    action: 'settings.sms_gateway_updated',
    resource: 'SMS Gateway',
    details: `Provider ${payload.provider}, Base URL ${payload.baseUrl}`,
  });
  toastStore.push({ title: 'SMS Gateway', description: t('app.save'), variant: 'success' });
}

async function loadAppUpdateSettings() {
  try {
    const data = await settingsService.getAppUpdateSettings();
    appUpdateForm.value = { ...appUpdateForm.value, ...data };
  } catch (error) {
    // keep defaults if endpoint unavailable
  }
}

async function loadSuperAdminAccount() {
  if (!authStore.isSuperAdmin) return;
  try {
    const data = await settingsService.getSuperAdminAccount();
    accountForm.value = {
      ...accountForm.value,
      name: data.name || '',
      username: data.username || '',
      email: data.email || '',
      currentPassword: '',
      newPassword: '',
      newPasswordConfirmation: '',
    };
  } catch (error) {
    // keep defaults
  }
}

async function saveSuperAdminAccount() {
  if (!authStore.isSuperAdmin) return;
  if (!accountForm.value.currentPassword) {
    toastStore.push({ title: 'Account', description: 'Current password is required.', variant: 'danger' });
    return;
  }
  if (accountForm.value.newPassword && accountForm.value.newPassword !== accountForm.value.newPasswordConfirmation) {
    toastStore.push({ title: 'Account', description: 'New password confirmation does not match.', variant: 'danger' });
    return;
  }

  savingAccount.value = true;
  try {
    const payload = {
      name: accountForm.value.name,
      username: accountForm.value.username,
      email: accountForm.value.email,
      current_password: accountForm.value.currentPassword,
    };
    if (accountForm.value.newPassword) {
      payload.new_password = accountForm.value.newPassword;
      payload.new_password_confirmation = accountForm.value.newPasswordConfirmation;
    }
    const res = await settingsService.updateSuperAdminAccount(payload);

    const updated = res?.user || res?.account;
    if (updated && typeof authStore.updateSessionUser === 'function') {
      authStore.updateSessionUser(updated);
    } else if (updated) {
      authStore.user = { ...(authStore.user || {}), ...updated };
    }

    accountForm.value.currentPassword = '';
    accountForm.value.newPassword = '';
    accountForm.value.newPasswordConfirmation = '';
    toastStore.push({ title: 'Account', description: res?.message || 'Super admin account updated.', variant: 'success' });
    await loadSuperAdminAccount();
  } catch (error) {
    toastStore.push({
      title: 'Account',
      description: error?.response?.data?.message || error?.message || 'Could not update account.',
      variant: 'danger',
    });
  } finally {
    savingAccount.value = false;
  }
}

async function saveAppUpdateSettings() {
  savingAppUpdate.value = true;
  try {
    const saved = await settingsService.updateAppUpdateSettings({
      latestVersion: appUpdateForm.value.latestVersion,
      latestBuild: Number(appUpdateForm.value.latestBuild || 0),
      minSupportedBuild: Number(appUpdateForm.value.minSupportedBuild || 0),
      force: Boolean(appUpdateForm.value.force),
      title: appUpdateForm.value.title,
      message: appUpdateForm.value.message,
      apkUrl: appUpdateForm.value.apkUrl,
    });
    appUpdateForm.value = { ...appUpdateForm.value, ...saved };
    toastStore.push({ title: 'App Update', description: 'Update settings saved.', variant: 'success' });
  } catch (error) {
    toastStore.push({ title: 'App Update', description: error?.message || 'Could not save update settings.', variant: 'danger' });
  } finally {
    savingAppUpdate.value = false;
  }
}

function syncForms() {
  brandForm.value = { ...tenantStore.branding };
  moduleForm.value = { ...tenantStore.modules };
  loadSmsConfig();
}

async function loadSecurityData() {
  try {
    auditLogs.value = await settingsService.listAuditLogs(tenantStore.activeCompanyId, authStore.isSuperAdmin);
  } catch (e) {
    auditLogs.value = [];
  }
}

async function saveBranding() {
  await tenantStore.updateBranding(brandForm.value);
  settingsService.recordAudit({
    companyId: tenantStore.activeCompanyId,
    actorName: authStore.user?.name || 'Admin',
    actorRole: authStore.user?.role || 'company_admin',
    action: 'settings.branding_updated',
    resource: brandForm.value.companyName,
    details: 'Updated white-label branding and localization settings.',
  });
  await loadSecurityData();
  toastStore.push({ title: t('settings.branding'), description: t('app.save'), variant: 'success' });
}

async function uploadLogo(event) {
  const file = event.target?.files?.[0];
  if (!file) return;
  try {
    const updated = await settingsService.uploadCompanyLogo(tenantStore.activeCompanyId, file);
    if (updated?.branding) {
      brandForm.value = { ...brandForm.value, ...updated.branding };
      await tenantStore.fetchCompanies();
      syncForms();
    }
    toastStore.push({ title: 'Logo uploaded', description: 'Company logo updated.', variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Logo upload failed', description: e?.response?.data?.message || 'Could not upload logo.', variant: 'error' });
  }
  if (event.target) event.target.value = '';
}

async function saveModules() {
  await tenantStore.updateModules(moduleForm.value);
  toastStore.push({ title: t('settings.integrations'), description: t('app.save'), variant: 'success' });
}

onMounted(async () => {
  syncForms();
  void loadSecurityData();
  void loadAppUpdateSettings();
  void loadSuperAdminAccount();
  void loadDriverMapSettings();
  void loadMapSecurity();
});

watch(() => tenantStore.activeCompanyId, () => {
  syncForms();
  void loadSecurityData();
});
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center gap-1 rounded-xl border border-neutral-200 bg-white p-1.5 dark:border-neutral-800 dark:bg-neutral-900">
      <button
        v-for="tab in [
          { key: 'branding', label: t('settings.branding') },
          { key: 'integrations', label: t('settings.integrations') },
          { key: 'driver-map', label: 'Driver Map' },
          { key: 'map-security', label: 'Map Security' },
          { key: 'app-update', label: 'App Update' },
          { key: 'backups', label: 'Backups' },
          ...(authStore.isSuperAdmin ? [{ key: 'account', label: 'Admin Account' }] : []),
          { key: 'audit', label: t('settings.auditLogs') },
        ]"
        :key="tab.key"
        type="button"
        @click="activeTab = tab.key; if (tab.key === 'account') loadSuperAdminAccount()"
        class="rounded-lg px-3.5 py-2 text-xs font-bold transition-colors whitespace-nowrap"
        :class="activeTab === tab.key ? 'bg-neutral-950 text-amber-300 dark:bg-amber-400 dark:text-neutral-950' : 'text-neutral-800 hover:bg-neutral-100 dark:text-neutral-200 dark:hover:bg-neutral-800'"
      >
        {{ tab.label }}
      </button>
    </div>

    <div v-if="activeTab === 'branding'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <form class="space-y-5 max-w-3xl" @submit.prevent="saveBranding">
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.companyName') }}</label>
            <input v-model="brandForm.companyName" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Tagline</label>
            <input v-model="brandForm.tagline" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Support Phone</label>
            <input v-model="brandForm.supportPhone" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Support Email</label>
            <input v-model="brandForm.supportEmail" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Currency</label>
            <input v-model="brandForm.currency" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Time Zone</label>
            <select v-model="brandForm.timezone" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="Africa/Addis_Ababa">Africa/Addis_Ababa (EAT, UTC+3)</option>
              <option value="UTC">UTC</option>
              <option value="Africa/Nairobi">Africa/Nairobi (EAT, UTC+3)</option>
              <option value="Europe/London">Europe/London (GMT/BST)</option>
              <option value="America/New_York">America/New_York (EST/EDT)</option>
              <option value="Asia/Dubai">Asia/Dubai (GST, UTC+4)</option>
            </select>
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Company Logo</label>
          <div class="mt-1 flex items-center gap-3">
            <input type="file" accept="image/*" @change="uploadLogo" class="block text-sm text-neutral-700 dark:text-neutral-200" />
          </div>
          <div v-if="brandForm.logoUrl" class="mt-2">
            <img :src="brandForm.logoUrl" alt="Logo" class="h-16 max-w-[200px] object-contain rounded border border-neutral-200 dark:border-neutral-700 bg-white p-1" />
          </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.primaryColor') }}</label>
            <input v-model="brandForm.primaryColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Secondary Gold</label>
            <input v-model="brandForm.secondaryColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.accentColor') }}</label>
            <input v-model="brandForm.accentColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
        </div>

        <div class="border-t border-neutral-200 dark:border-neutral-800 pt-4 mt-2">
          <h3 class="text-xs font-bold text-neutral-900 dark:text-neutral-100 mb-3">Admin Controls</h3>
          <label class="flex items-center gap-2 text-sm text-neutral-800 dark:text-neutral-200">
            <input type="checkbox" v-model="brandForm.allowDriverProfileEdit" class="rounded" />
            Allow drivers to edit profile from app
          </label>
          <label class="flex items-center gap-2 text-sm text-neutral-800 dark:text-neutral-200 mt-2">
            <input type="checkbox" v-model="brandForm.showCompanyLogo" class="rounded" />
            Show company logo in dashboards
          </label>
        </div>

        <button type="submit" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          {{ t('app.save') }}
        </button>
      </form>
    </div>

    <div v-if="activeTab === 'integrations'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="space-y-5 max-w-2xl">
        <div class="space-y-2">
          <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Tenant Feature Modules</h3>
          <label class="flex items-center gap-2.5 text-sm font-medium text-neutral-900 dark:text-neutral-100">
            <input v-model="moduleForm.delivery" type="checkbox" class="rounded text-amber-600" />
            <span>Enable Delivery &amp; Courier Module</span>
          </label>
          <label class="flex items-center gap-2.5 text-sm font-medium text-neutral-900 dark:text-neutral-100">
            <input v-model="moduleForm.walletPayouts" type="checkbox" class="rounded text-amber-600" />
            <span>Enable Driver Wallet &amp; Telebirr/CBE Payouts</span>
          </label>
        </div>

        <div class="border-t border-neutral-200 pt-4 space-y-4 dark:border-neutral-800">
          <div class="flex items-center justify-between gap-3">
            <div>
              <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">SMS Gateway (SMS Ethiopia v2)</h3>
              <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">Configure SMS API for OTP/notifications. Server key should be set in <span class="font-mono">.env</span> (never expose in frontend).</p>
            </div>
            <span class="rounded-full px-2.5 py-1 text-[10px] font-bold" :class="smsConfiguredOnServer ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'">
              {{ smsConfiguredOnServer ? 'Server Key Configured' : 'Server Key Missing' }}
            </span>
          </div>

          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Provider</label>
              <input v-model="smsForm.provider" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Base URL</label>
              <input v-model="smsForm.baseUrl" type="url" placeholder="https://smsethiopia.com" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Send Endpoint (v2)</label>
              <input v-model="smsForm.sendPath" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white font-mono" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Status Endpoint Prefix</label>
              <input v-model="smsForm.statusPathPrefix" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white font-mono" />
            </div>
            <div class="sm:col-span-2">
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">API Key (local reference only)</label>
              <input v-model="smsForm.apiKey" type="password" placeholder="Set real key in server .env: SMS_ETHIOPIA_API_KEY" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
              <p class="mt-1 text-[11px] text-neutral-600 dark:text-neutral-300">For production, set <span class="font-mono">SMS_ETHIOPIA_API_KEY</span> in server <span class="font-mono">.env</span>. This field is stored locally in browser settings for admin reference.</p>
            </div>
          </div>

          <div class="rounded-lg bg-neutral-50 border border-neutral-200 p-3 text-[11px] text-neutral-700 dark:bg-neutral-950 dark:border-neutral-800 dark:text-neutral-200 space-y-1">
            <div><span class="font-semibold">Send URL:</span> <span class="font-mono">{{ (smsForm.baseUrl || '').replace(/\/$/, '') + smsForm.sendPath }}</span></div>
            <div><span class="font-semibold">Status URL:</span> <span class="font-mono">{{ (smsForm.baseUrl || '').replace(/\/$/, '') + smsForm.statusPathPrefix + '{id}' }}</span></div>
            <div><span class="font-semibold">Auth header:</span> <span class="font-mono">KEY: &lt;SMS_ETHIOPIA_API_KEY&gt;</span></div>
          </div>

          <button type="button" @click="saveSmsConfig" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 dark:border-neutral-700 dark:text-white">
            Save SMS Gateway Config
          </button>
        </div>

        <button type="button" @click="saveModules" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          {{ t('app.save') }}
        </button>
      </div>
    </div>

    <div v-if="activeTab === 'driver-map'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h3 class="font-display text-base font-bold text-neutral-950 dark:text-white">Driver App Map Provider</h3>
          <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">Choose which map renderer the Driver app displays. Changes apply automatically without an APK update.</p>
        </div>
        <span class="rounded-full px-3 py-1 text-[10px] font-bold bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">
          Active: {{ driverMapForm.provider === 'google' ? 'Google Maps SDK' : 'Yeha Self-Hosted Map' }}
        </span>
      </div>

      <form class="mt-6 max-w-2xl space-y-5" @submit.prevent="saveDriverMapSettings">
        <fieldset :disabled="!canEditDriverMap || loadingDriverMap || savingDriverMap" class="space-y-3">
          <legend class="text-xs font-bold text-neutral-900 dark:text-neutral-100">Provider selection</legend>
          <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-neutral-200 px-4 py-3 text-sm text-neutral-900 dark:border-neutral-700 dark:text-neutral-100" :class="driverMapForm.provider === 'yeha' ? 'border-amber-500 bg-amber-50/50 dark:bg-amber-950/20' : ''">
            <input v-model="driverMapForm.provider" type="radio" value="yeha" class="h-4 w-4 text-amber-600" />
            <span>
              <span class="block font-bold">Yeha Self-Hosted Map</span>
              <span class="block text-[11px] text-neutral-500 dark:text-neutral-400">Self-hosted tiles with configured zoom limits and attribution.</span>
            </span>
          </label>
          <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-neutral-200 px-4 py-3 text-sm text-neutral-900 dark:border-neutral-700 dark:text-neutral-100" :class="driverMapForm.provider === 'google' ? 'border-amber-500 bg-amber-50/50 dark:bg-amber-950/20' : ''">
            <input v-model="driverMapForm.provider" type="radio" value="google" class="h-4 w-4 text-amber-600" />
            <span>
              <span class="block font-bold">Google Maps SDK</span>
              <span class="block text-[11px] text-neutral-500 dark:text-neutral-400">Native Google Maps renderer bundled in the driver APK.</span>
            </span>
          </label>
        </fieldset>

        <div class="rounded-lg border border-neutral-200 bg-neutral-50 p-3 text-[11px] text-neutral-600 dark:border-neutral-800 dark:bg-neutral-950 dark:text-neutral-300 space-y-1">
          <div><span class="font-semibold">Tile URL:</span> <span class="font-mono">{{ driverMapForm.tileUrl }}</span></div>
          <div><span class="font-semibold">Zoom:</span> {{ driverMapForm.minZoom }}–{{ driverMapForm.maxZoom }}</div>
          <div><span class="font-semibold">Attribution:</span> {{ driverMapForm.attribution }}</div>
        </div>

        <div class="flex items-center gap-3 pt-1">
          <button type="submit" :disabled="!canEditDriverMap || loadingDriverMap || savingDriverMap" class="inline-flex items-center gap-2 rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
            <span v-if="loadingDriverMap || savingDriverMap" class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
            {{ savingDriverMap ? 'Saving...' : 'Save Changes' }}
          </button>
          <span v-if="!canEditDriverMap" class="text-[11px] text-neutral-500">Settings management permission required to change this.</span>
          <span v-else-if="driverMapForm.updatedAt" class="text-[11px] text-neutral-500">Last updated: {{ formatDateTime(driverMapForm.updatedAt) }}</span>
        </div>
      </form>
    </div>

    <div v-if="activeTab === 'map-security'" class="space-y-4">
      <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <h3 class="font-display text-base font-bold text-neutral-950 dark:text-white">Self-Hosted Map Access Control</h3>
            <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">Laravel-issued short-lived signed tokens, rate limits, and instant revocation for map.yehatransport.com.</p>
          </div>
          <span class="rounded-full px-3 py-1 text-[10px] font-bold" :class="mapSecurityForm.enabled ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300'">
            {{ mapSecurityForm.enabled ? 'Map Access Enabled' : 'Map Access Disabled' }}
          </span>
        </div>

        <form class="mt-6 grid max-w-3xl gap-4 sm:grid-cols-2" @submit.prevent="saveMapSecurity">
          <label class="flex items-center gap-2 text-xs font-semibold text-neutral-800 dark:text-neutral-200 sm:col-span-2">
            <input v-model="mapSecurityForm.enabled" type="checkbox" :disabled="!canEditDriverMap || loadingMapSecurity || savingMapSecurity" class="h-4 w-4 text-amber-600" />
            Allow official Driver App and dashboard map access
          </label>
          <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
            Per-IP requests / sec
            <input v-model.number="mapSecurityForm.ip_rps" type="number" min="1" max="500" :disabled="!canEditDriverMap || savingMapSecurity" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </label>
          <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
            Per-IP burst
            <input v-model.number="mapSecurityForm.ip_burst" type="number" min="1" max="2000" :disabled="!canEditDriverMap || savingMapSecurity" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </label>
          <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
            Per-driver requests / sec
            <input v-model.number="mapSecurityForm.subject_rps" type="number" min="1" max="500" :disabled="!canEditDriverMap || savingMapSecurity" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </label>
          <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
            Per-driver burst
            <input v-model.number="mapSecurityForm.subject_burst" type="number" min="1" max="2000" :disabled="!canEditDriverMap || savingMapSecurity" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </label>
          <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
            Token lifetime (seconds)
            <input v-model.number="mapSecurityForm.token_ttl_seconds" type="number" min="60" max="3600" :disabled="!canEditDriverMap || savingMapSecurity" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </label>
          <div class="flex flex-wrap items-center gap-2 sm:col-span-2">
            <button type="submit" :disabled="!canEditDriverMap || loadingMapSecurity || savingMapSecurity" class="inline-flex items-center gap-2 rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
              <span v-if="savingMapSecurity" class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
              {{ savingMapSecurity ? 'Saving...' : 'Save Limits' }}
            </button>
            <button type="button" @click="rotateMapEpoch" :disabled="!canEditDriverMap || savingMapSecurity" class="rounded-lg border border-rose-300 px-4 py-2.5 text-xs font-bold text-rose-700 hover:bg-rose-50 disabled:opacity-60 dark:border-rose-800 dark:text-rose-300 dark:hover:bg-rose-950/30">
              Revoke All Tokens
            </button>
            <button type="button" @click="loadMapSecurity" class="rounded-lg border border-neutral-300 px-4 py-2.5 text-xs font-semibold text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800">
              Refresh Stats
            </button>
          </div>
        </form>

        <div class="mt-6 max-w-xl rounded-lg border border-neutral-200 p-4 dark:border-neutral-800">
          <p class="text-xs font-bold text-neutral-900 dark:text-white">Revoke single driver / staff access</p>
          <p class="mt-1 text-[11px] text-neutral-500 dark:text-neutral-400">Use <code class="font-mono">driver:&lt;id&gt;</code> or <code class="font-mono">staff:&lt;id&gt;</code>. Existing tokens fail immediately; official apps request a new one.</p>
          <div class="mt-3 flex gap-2">
            <input v-model="mapRevokeSubject" type="text" placeholder="driver:drv_..." class="flex-1 rounded-lg border border-neutral-300 bg-white px-3 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            <button type="button" @click="revokeMapAccess" :disabled="!canEditDriverMap || !mapRevokeSubject.trim()" class="rounded-lg bg-rose-600 px-4 py-2 text-xs font-bold text-white disabled:opacity-60">Revoke</button>
          </div>
          <div v-if="mapSecurityStats.recent_denials?.length" class="mt-4 space-y-1">
            <p class="text-[11px] font-bold text-neutral-700 dark:text-neutral-300">Recently denied subjects</p>
            <div v-for="(denial, idx) in mapSecurityStats.recent_denials.slice(0, 6)" :key="idx" class="flex items-center justify-between gap-2 rounded bg-neutral-50 px-2 py-1 text-[11px] dark:bg-neutral-950">
              <span class="font-mono">{{ denial.subject || denial.ip || 'unknown' }}</span>
              <button v-if="denial.subject && canEditDriverMap" type="button" @click="restoreMapAccess(denial.subject)" class="text-emerald-700 hover:underline dark:text-emerald-300">Restore</button>
            </div>
          </div>
        </div>
      </div>

      <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500">Requests (24h)</p>
          <p class="mt-1 text-2xl font-extrabold text-neutral-950 dark:text-white">{{ mapSecurityStats.totals?.requests || 0 }}</p>
        </div>
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500">Bandwidth (24h)</p>
          <p class="mt-1 text-2xl font-extrabold text-neutral-950 dark:text-white">{{ mapSecurityStats.totals?.bandwidth_mb || 0 }} MB</p>
        </div>
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500">Blocked (24h)</p>
          <p class="mt-1 text-2xl font-extrabold text-rose-600 dark:text-rose-400">{{ mapSecurityStats.totals?.blocked || 0 }}</p>
        </div>
      </div>

      <div class="grid gap-4 sm:grid-cols-2">
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <p class="text-xs font-bold text-neutral-900 dark:text-white">Suspicious IPs</p>
          <div v-if="!mapSecurityStats.suspicious_ips?.length" class="mt-2 text-[11px] text-neutral-500">No blocked requests recorded.</div>
          <div v-else class="mt-2 space-y-1.5">
            <div v-for="item in mapSecurityStats.suspicious_ips" :key="item.ip" class="flex items-center justify-between rounded bg-neutral-50 px-2.5 py-1.5 text-[11px] dark:bg-neutral-950">
              <span class="font-mono">{{ item.ip }}</span>
              <span class="font-bold text-rose-600 dark:text-rose-400">{{ item.blocked_requests }} blocked</span>
            </div>
          </div>
        </div>
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <p class="text-xs font-bold text-neutral-900 dark:text-white">Recent blocked requests</p>
          <div v-if="!mapSecurityStats.recent_denials?.length" class="mt-2 text-[11px] text-neutral-500">No denials recorded.</div>
          <div v-else class="mt-2 space-y-1.5">
            <div v-for="(item, idx) in mapSecurityStats.recent_denials.slice(0, 8)" :key="idx" class="rounded bg-neutral-50 px-2.5 py-1.5 text-[11px] dark:bg-neutral-950">
              <span class="font-bold text-rose-600 dark:text-rose-400">{{ item.status }}</span>
              <span class="ml-2 font-mono">{{ item.reason }}</span>
              <span class="ml-2 text-neutral-500">{{ item.ip }} · {{ item.path }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div v-if="activeTab === 'app-update'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="flex items-start justify-between gap-4">
        <div>
          <h3 class="text-lg font-extrabold tracking-tight text-neutral-950 dark:text-white">Android App Update</h3>
          <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">Control the driver app update dialog (version, force update, APK URL).</p>
        </div>
        <span class="rounded-full px-2.5 py-1 text-[10px] font-bold" :class="appUpdateForm.force ? 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'">
          {{ appUpdateForm.force ? 'Force Update ON' : 'Optional Update' }}
        </span>
      </div>

      <form class="mt-6 space-y-4 max-w-3xl" @submit.prevent="saveAppUpdateSettings">
        <div class="grid gap-4 sm:grid-cols-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Latest Version (display)</label>
            <input v-model="appUpdateForm.latestVersion" type="text" placeholder="1.2.0" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Latest Build Number</label>
            <input v-model.number="appUpdateForm.latestBuild" type="number" min="1" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            <p class="mt-1 text-[11px] text-neutral-500">Must be higher than app build to trigger update.</p>
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Minimum Supported Build</label>
            <input v-model.number="appUpdateForm.minSupportedBuild" type="number" min="0" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            <p class="mt-1 text-[11px] text-neutral-500">Older builds will be forced to update.</p>
          </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Dialog Title</label>
            <input v-model="appUpdateForm.title" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div class="flex items-end">
            <label class="inline-flex items-center gap-3 rounded-lg border border-neutral-200 px-4 py-2.5 text-sm font-semibold text-neutral-900 dark:border-neutral-700 dark:text-neutral-100">
              <input v-model="appUpdateForm.force" type="checkbox" class="h-4 w-4 rounded border-neutral-300 text-amber-500 focus:ring-amber-400" />
              Force update (hide Later, fullscreen)
            </label>
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Update Message</label>
          <textarea v-model="appUpdateForm.message" rows="3" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="A new version is available. Please update for the latest fixes."></textarea>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">APK Download URL</label>
          <input v-model="appUpdateForm.apkUrl" type="url" placeholder="https://.../yeha-ride.apk" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          <p class="mt-1 text-[11px] text-neutral-500">Direct HTTPS APK URL. The app downloads and opens the installer automatically.</p>
        </div>

        <div class="flex items-center gap-3 pt-2">
          <button type="submit" :disabled="savingAppUpdate" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
            {{ savingAppUpdate ? 'Saving...' : 'Save App Update Settings' }}
          </button>
          <span v-if="appUpdateForm.updatedAt" class="text-[11px] text-neutral-500">Last updated: {{ formatDateTime(appUpdateForm.updatedAt) }}</span>
        </div>
      </form>
    </div>

    <div v-if="activeTab === 'backups'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="max-w-2xl space-y-4">
        <div>
          <h3 class="text-sm font-bold text-neutral-900 dark:text-neutral-100">Database &amp; Google Drive Backups</h3>
          <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Connect Google Drive and manage database backups/restores from System Settings.</p>
        </div>
        <RouterLink
          to="/settings/backups"
          class="inline-flex items-center rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950"
        >
          Open Backup Settings
        </RouterLink>
      </div>
    </div>

    <div v-if="activeTab === 'account' && authStore.isSuperAdmin" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="max-w-2xl">
        <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Super Admin Account</h2>
        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Change the super admin username or password. Your current password is required to save changes.</p>

        <form class="mt-5 space-y-4" @submit.prevent="saveSuperAdminAccount">
          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Username</label>
              <input v-model="accountForm.username" type="text" autocomplete="username" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="Yeha.superAdmin" />
              <p class="mt-1 text-[11px] text-neutral-500">Use this username to sign in.</p>
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Display Name</label>
              <input v-model="accountForm.name" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="Super Admin" />
            </div>
          </div>

          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Email (optional)</label>
            <input v-model="accountForm.email" type="email" autocomplete="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="superadmin@yeha.local" />
          </div>

          <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-4 dark:border-amber-900/50 dark:bg-amber-950/20">
            <div class="flex items-center justify-between gap-3">
              <p class="text-xs font-bold text-neutral-900 dark:text-neutral-100">Change Password</p>
              <button type="button" @click="showAccountPassword = !showAccountPassword" class="text-[11px] font-semibold text-amber-800 hover:underline dark:text-amber-300">
                {{ showAccountPassword ? 'Hide' : 'Show' }} passwords
              </button>
            </div>
            <div class="mt-3 grid gap-4 sm:grid-cols-2">
              <div class="sm:col-span-2">
                <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Current Password <span class="text-rose-600">*</span></label>
                <input v-model="accountForm.currentPassword" :type="showAccountPassword ? 'text' : 'password'" autocomplete="current-password" required class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
              </div>
              <div>
                <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">New Password</label>
                <input v-model="accountForm.newPassword" :type="showAccountPassword ? 'text' : 'password'" autocomplete="new-password" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="Leave blank to keep current" />
              </div>
              <div>
                <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Confirm New Password</label>
                <input v-model="accountForm.newPasswordConfirmation" :type="showAccountPassword ? 'text' : 'password'" autocomplete="new-password" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="Repeat new password" />
              </div>
            </div>
            <p class="mt-2 text-[11px] text-neutral-500 dark:text-neutral-400">Leave new password blank if you only want to change the username.</p>
          </div>

          <div class="flex items-center gap-3 pt-1">
            <button type="submit" :disabled="savingAccount" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
              {{ savingAccount ? 'Saving...' : 'Save Account Changes' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <div v-if="activeTab === 'audit'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <h2 class="mb-4 font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('settings.auditLogs') }}</h2>
      <div class="divide-y divide-neutral-200 dark:divide-neutral-800">
        <div v-for="log in auditLogs" :key="log.id" class="flex flex-wrap items-center justify-between gap-2 py-3 text-xs">
          <div>
            <div class="font-bold text-neutral-950 dark:text-white">
              {{ log.actorName }} · <span class="font-mono text-amber-800 dark:text-amber-300">{{ log.action }}</span>
            </div>
            <div class="mt-0.5 font-medium text-neutral-700 dark:text-neutral-200">{{ log.resource }} — {{ log.details }}</div>
          </div>
          <div class="font-mono font-medium text-neutral-700 dark:text-neutral-300 text-right">
            <div>{{ formatDateTime(log.createdAt) }}</div>
            <div>{{ log.ipAddress }}</div>
          </div>
        </div>
        <p v-if="!auditLogs.length" class="py-4 text-sm text-neutral-500 dark:text-neutral-400">No audit logs yet.</p>
      </div>
    </div>
  </div>
</template>
