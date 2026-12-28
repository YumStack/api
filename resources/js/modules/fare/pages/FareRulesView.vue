<script setup>
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { appEnv } from '@/config/env';
import { settingsService } from '@/modules/settings/services/settingsService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const fareForm = ref({ ...tenantStore.fareConfig });

function syncForm() {
  fareForm.value = { ...tenantStore.fareConfig };
}

async function savePricing() {
  try {
    const saved = await tenantStore.updateFareConfig(fareForm.value);
    fareForm.value = {
      ...fareForm.value,
      category: saved.category,
      label: saved.label,
      currency: saved.currency,
      baseFare: saved.baseFare,
      perKm: saved.perKm,
      perMinute: saved.perMinute,
      minimumFare: saved.minimumFare,
      commissionPercent: saved.commissionPercent,
    };
    await tenantStore.fetchFareConfig();
    syncForm();
    settingsService.recordAudit({
      companyId: tenantStore.activeCompanyId,
      actorName: authStore.user?.name || 'Admin',
      actorRole: authStore.user?.role || 'company_admin',
      action: 'settings.fare_updated',
      resource: 'Fare Configuration',
      details: `Base ${fareForm.value.baseFare}, PerKm ${fareForm.value.perKm}, Commission ${fareForm.value.commissionPercent}%`,
    });
    toastStore.push({ title: t('settings.pricing'), description: t('app.save'), variant: 'success' });
  } catch (error) {
    toastStore.push({
      title: t('settings.pricing'),
      description: error?.message || 'Could not save fare settings.',
      variant: 'error',
    });
  }
}

onMounted(async () => {
  if (appEnv.apiMode === 'laravel') {
    await tenantStore.fetchFareConfig();
  }
  syncForm();
});

watch(() => tenantStore.activeCompanyId, () => {
  syncForm();
});

watch(() => tenantStore.fareConfig, () => syncForm(), { deep: true });
</script>

<template>
  <div class="space-y-6">
    <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="mb-5">
        <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Fare &amp; Commission Rules</h2>
        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Set ride and delivery pricing, per-minute rates, and platform commission.</p>
      </div>

      <form class="space-y-4 max-w-2xl" @submit.prevent="savePricing">
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.baseFare') }} ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.baseFare" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.perKm') }} ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.perKm" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.perMinute') }} ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.perMinute" type="number" step="0.5" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.commission') }} (%)</label>
            <input v-model.number="fareForm.commissionPercent" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Delivery Base Fare ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.deliveryBaseFare" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Delivery Per Km ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.deliveryPerKm" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
        </div>
        <button type="submit" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          {{ t('app.save') }}
        </button>
      </form>
    </div>
  </div>
</template>
