<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { fareService } from '@/modules/fare/services/fareService';
import { useToastStore } from '@/stores/toast';

const { t } = useI18n();
const toastStore = useToastStore();
const loading = ref(false);
const savingId = ref('');
const schedules = ref([]);
const carTypeRules = computed(() => schedules.value.filter((s) => !s.startTime || !s.endTime));
const timeRules = computed(() => schedules.value.filter((s) => s.startTime && s.endTime));
const currentCategory = ref('');
const timezone = ref('Africa/Addis_Ababa');
// Car type pricing = fixed baseline (130 base / 40 per km / 3 per min) + per-car add-ons.
const CAR_TYPE_BASE_FARE = 130;
const CAR_TYPE_BASE_PER_KM = 40;
const CAR_TYPE_BASE_PER_MINUTE = 3;

const form = reactive({
  category: '',
  ruleType: 'time_based', // 'car_type' | 'time_based'
  scheduleKey: '',
  label: '',
  startTime: '06:00',
  endTime: '14:00',
  baseAddOn: 0,
  kmAddOn: 0,
  timeAddOn: 0,
  baseFare: 130,
  perKm: 40,
  perMinute: 3,
  commissionPercent: 15,
  currency: 'ETB',
  isActive: true,
  sortOrder: 0,
});

const effectiveCarBaseFare = computed(() => CAR_TYPE_BASE_FARE + Math.max(0, Number(form.baseAddOn || 0)));
const effectiveCarPerKm = computed(() => CAR_TYPE_BASE_PER_KM + Math.max(0, Number(form.kmAddOn || 0)));
const effectiveCarPerMinute = computed(() => CAR_TYPE_BASE_PER_MINUTE + Math.max(0, Number(form.timeAddOn || 0)));

const preview = reactive({ distanceKm: 5, durationMin: 15, result: null, loading: false, error: '' });

const isEditing = computed(() => !!form.category);

function emptyForm(ruleType = 'time_based') {
  const isTime = ruleType === 'time_based';
  return { category:'', ruleType, scheduleKey:'', label:'', startTime: isTime ? '06:00' : '', endTime: isTime ? '14:00' : '', baseAddOn:0, kmAddOn:0, timeAddOn:0, baseFare:130, perKm:40, perMinute:3, commissionPercent:15, currency:'ETB', isActive: !isTime ? false : true, sortOrder:0 };
}

function resetForm(ruleType = 'time_based') { Object.assign(form, emptyForm(ruleType)); }
function newCarTypeRule() { resetForm('car_type'); }
function newTimeRule() { resetForm('time_based'); }

function editSchedule(s) {
  const ruleType = (s.startTime && s.endTime) ? 'time_based' : 'car_type';
  Object.assign(form, {
    category: s.category || '',
    ruleType,
    scheduleKey: s.scheduleKey || '',
    label: s.label || '',
    startTime: s.startTime || '',
    endTime: s.endTime || '',
    baseAddOn: ruleType === 'car_type' ? Math.max(0, Number(s.baseFare ?? 0) - CAR_TYPE_BASE_FARE) : 0,
    kmAddOn: ruleType === 'car_type' ? Math.max(0, Number(s.perKm ?? 0) - CAR_TYPE_BASE_PER_KM) : 0,
    timeAddOn: ruleType === 'car_type' ? Math.max(0, Number(s.perMinute ?? 0) - CAR_TYPE_BASE_PER_MINUTE) : 0,
    baseFare: Number(s.baseFare ?? 0),
    perKm: Number(s.perKm ?? 0),
    perMinute: Number(s.perMinute ?? 0),
    commissionPercent: Number(s.commissionPercent ?? 0),
    currency: s.currency || 'ETB',
    isActive: !!s.isActive,
    sortOrder: Number(s.sortOrder ?? 0),
  });
}

function to12Hour(hhmm) {
  if (!hhmm) return '—';
  const [hRaw, mRaw] = hhmm.split(':').map((n) => parseInt(n, 10));
  if (Number.isNaN(hRaw) || Number.isNaN(mRaw)) return hhmm;
  const suffix = hRaw >= 12 ? 'PM' : 'AM';
  const h = hRaw % 12 === 0 ? 12 : hRaw % 12;
  return `${h}:${String(mRaw).padStart(2, '0')} ${suffix}`;
}
function toGregorianLabel(start, end) {
  if (!start || !end) return '—';
  return `${to12Hour(start)} – ${to12Hour(end)} (${start}–${end})`;
}

// YumTime (verified exports): fromGregorianDate, toEthiopianTime, formatEthiopian.
const yumtimeApi = ref(null);
async function loadYumtime() {
  if (yumtimeApi.value) return yumtimeApi.value;
  try {
    const mod = await import('yumtime');
    // Verified exports: fromGregorianDate, toEthiopianTime, formatEthiopian, toEthiopian, etc.
    yumtimeApi.value = mod;
  } catch (e) {
    yumtimeApi.value = null;
  }
  return yumtimeApi.value;
}

function periodLabel(period) {
  const map = { day: 'ቀን / day', night: 'ሌሊት / night', evening: 'ምሽት / evening', morning: 'ጠዋት / morning' };
  return map[period] || period || '';
}

function formatEthClock(hhmm, yt) {
  if (!hhmm || !yt || typeof yt.toEthiopianTime !== 'function') return null;
  const [h, m] = hhmm.split(':').map((n) => parseInt(n, 10));
  if (Number.isNaN(h) || Number.isNaN(m)) return null;
  const eth = yt.toEthiopianTime(h, m); // {hour, minute, period}
  const mm = String(eth.minute ?? 0).padStart(2, '0');
  return `${eth.hour}:${mm} ${periodLabel(eth.period)}`;
}

const yumtimeReady = ref(false);
function ethiopianTimeLabel(start, end) {
  // Prefer YumTime conversion (verified). Fallback to spec labels.
  const yt = yumtimeApi.value;
  if (yt && start && end) {
    const s = formatEthClock(start, yt);
    const e = formatEthClock(end, yt);
    if (s && e) return `${s} – ${e}`;
  }
  const map = {
    '06:00|14:00': '12:00 ቀን – 8:00 ቀን (12 ንግሆ – 2 ምሸት)',
    '14:00|16:00': '8:00 ቀን – 10:00 ቀን (2 ምሸት – 4 ምሸት)',
    '16:00|06:00': '10:00 ቀን – 12:00 ሌሊት (4 ምሸት – 12 ንግሆ)',
  };
  return map[`${start}|${end}`] || toGregorianLabel(start, end);
}

const nowEth = ref('');
const nowGregorian = ref('');
async function refreshNow() {
  const now = new Date();
  nowGregorian.value = now.toLocaleString(undefined, { hour: '2-digit', minute: '2-digit', year:'numeric', month:'short', day:'2-digit', timeZone: 'Africa/Addis_Ababa' });
  const yt = await loadYumtime();
  yumtimeReady.value = !!yt;
  try {
    if (yt && typeof yt.fromGregorianDate === 'function') {
      const ethDate = yt.fromGregorianDate(now);
      const ethTime = typeof yt.toEthiopianTime === 'function' ? yt.toEthiopianTime(now.getHours(), now.getMinutes()) : null;
      const dateLabel = typeof yt.formatEthiopian === 'function' ? yt.formatEthiopian(ethDate, 'amharic') : `${ethDate.day}/${ethDate.month}/${ethDate.year}`;
      const timeLabel = ethTime ? `${ethTime.hour}:${String(ethTime.minute ?? 0).padStart(2, '0')} ${periodLabel(ethTime.period)}` : '';
      nowEth.value = `${dateLabel}${timeLabel ? ' ' + timeLabel : ''}`;
      return;
    }
  } catch (e) { /* fallback below */ }
  nowEth.value = 'Ethiopian time unavailable';
}

async function load() {
  loading.value = true;
  try {
    const res = await fareService.listAdmin();
    schedules.value = res.data || [];
    currentCategory.value = res.meta?.currentCategory || '';
    timezone.value = res.meta?.timezone || 'Africa/Addis_Ababa';
  } catch (e) {
    toastStore.push({ title: 'Fare schedules', description: e?.response?.data?.message || e?.message || 'Failed to load schedules.', variant: 'error' });
  } finally {
    loading.value = false;
  }
}

function validatePayload() {
  if (!form.label.trim()) return 'Label is required.';
  if (form.ruleType === 'time_based') {
    if (Number(form.baseFare) < 0 || Number(form.perKm) < 0 || Number(form.perMinute) < 0) return 'Fare values must be 0 or greater.';
    if (!form.startTime || !form.endTime) return 'Start and end time are required for time-based rules.';
  } else {
    if (Number(form.baseAddOn || 0) < 0 || Number(form.kmAddOn || 0) < 0 || Number(form.timeAddOn || 0) < 0) return 'Add-on values must be 0 or greater.';
  }
  if (Number(form.commissionPercent) < 0 || Number(form.commissionPercent) > 100) return 'Commission must be between 0 and 100.';
  return '';
}

async function save() {
  const err = validatePayload();
  if (err) { toastStore.push({ title: 'Fare schedules', description: err, variant: 'error' }); return; }
  savingId.value = form.category || 'new';
  const isTime = form.ruleType === 'time_based';
  const effectiveBase = isTime ? Number(form.baseFare) : effectiveCarBaseFare.value;
  const payload = {
    scheduleKey: isTime ? (form.scheduleKey || undefined) : undefined,
    label: form.label,
    startTime: isTime ? (form.startTime || null) : null,
    endTime: isTime ? (form.endTime || null) : null,
    baseFare: effectiveBase,
    perKm: isTime ? Number(form.perKm) : effectiveCarPerKm.value,
    perMinute: isTime ? Number(form.perMinute) : effectiveCarPerMinute.value,
    minimumFare: effectiveBase,
    commissionPercent: Number(form.commissionPercent),
    currency: form.currency || 'ETB',
    isActive: !!form.isActive,
    sortOrder: Number(form.sortOrder || 0),
  };
  try {
    if (form.category) {
      await fareService.update(form.category, payload);
      toastStore.push({ title: 'Fare schedules', description: 'Schedule updated.', variant: 'success' });
    } else {
      await fareService.create(payload);
      toastStore.push({ title: 'Fare schedules', description: 'Schedule created.', variant: 'success' });
    }
    resetForm();
    await load();
  } catch (e) {
    toastStore.push({ title: 'Fare schedules', description: e?.response?.data?.message || e?.message || 'Save failed.', variant: 'error' });
  } finally { savingId.value = ''; }
}

async function toggleActive(s) {
  try {
    await fareService.update(s.category, { isActive: !s.isActive });
    await load();
  } catch (e) {
    toastStore.push({ title: 'Fare schedules', description: e?.response?.data?.message || e?.message || 'Update failed.', variant: 'error' });
  }
}

async function removeSchedule(s) {
  if (!confirm(`Delete schedule "${s.label}"?`)) return;
  try {
    await fareService.remove(s.category);
    if (form.category === s.category) resetForm();
    await load();
    toastStore.push({ title: 'Fare schedules', description: 'Schedule deleted.', variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Fare schedules', description: e?.response?.data?.message || e?.message || 'Delete failed.', variant: 'error' });
  }
}

async function runPreview() {
  preview.loading = true; preview.error = ''; preview.result = null;
  try {
    preview.result = await fareService.estimate({
      distanceKm: Number(preview.distanceKm),
      durationMin: Number(preview.durationMin),
      scheduledAt: new Date().toISOString(),
    });
  } catch (e) {
    preview.error = e?.response?.data?.message || e?.message || 'Estimate failed.';
  } finally { preview.loading = false; }
}

const previewTotal = computed(() => {
  const r = preview.result;
  if (!r) return null;
  return r;
});

watch(() => form.ruleType, (t) => {
  if (form.category) return; // don't mutate while editing existing rule
  if (t === 'car_type') { form.startTime = ''; form.endTime = ''; form.isActive = false; }
  else { if (!form.startTime) form.startTime = '06:00'; if (!form.endTime) form.endTime = '14:00'; form.isActive = true; }
});

onMounted(async () => { await load(); await refreshNow(); });
</script>

<template>
  <div class="space-y-6">
    <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
            <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Fare &amp; Commission Rules</h2>
          <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Two fare types: <span class="font-semibold">Car Type Payment</span> (for later integration) and <span class="font-semibold">Time Based Payment</span> (active now, auto-selected by Addis Ababa time).</p>
          <div class="mt-2 flex flex-wrap gap-2 text-[11px]">
            <span class="rounded-full bg-neutral-100 px-2.5 py-1 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-200">Gregorian (Addis Ababa): <span class="font-semibold">{{ nowGregorian || '—' }}</span></span>
            <span class="rounded-full bg-amber-50 px-2.5 py-1 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">Ethiopian time (YumTime): <span class="font-semibold">{{ nowEth || '—' }}</span></span>
            <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-200">Active rule: <span class="font-semibold">{{ currentCategory || '—' }}</span></span>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <button type="button" class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold dark:border-neutral-700" @click="newCarTypeRule">+ Car type rule</button>
          <button type="button" class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white" @click="newTimeRule">+ Time-based rule</button>
        </div>
      </div>
<div class="space-y-6">
        <div class="overflow-x-auto">
          <div class="mb-2 flex items-center justify-between gap-2">
            <h3 class="text-xs font-bold uppercase tracking-wide text-neutral-500">1. Car Type Payment</h3>
            <button type="button" class="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400" @click="newCarTypeRule">+ Add car type</button>
          </div>
          <table class="min-w-full text-left text-xs">
            <thead class="text-neutral-500 dark:text-neutral-400">
              <tr class="border-b border-neutral-200 dark:border-neutral-800">
                <th class="py-2 pr-3">Car type</th><th class="py-2 pr-3">Base</th><th class="py-2 pr-3">Per km</th><th class="py-2 pr-3">Per min</th><th class="py-2 pr-3">Commission</th><th class="py-2 pr-3">Status</th><th class="py-2">Actions</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in carTypeRules" :key="s.category" class="border-b border-neutral-100 align-top dark:border-neutral-800/70">
                <td class="py-2 pr-3 font-semibold text-neutral-900 dark:text-neutral-100">{{ s.label }}<div class="font-normal text-[11px] text-neutral-500">{{ s.category }}</div></td>
                <td class="py-2 pr-3 tabular-nums">{{ s.baseFare }} {{ s.currency }}</td>
                <td class="py-2 pr-3 tabular-nums">{{ s.perKm }}</td>
                <td class="py-2 pr-3 tabular-nums">{{ s.perMinute }}</td>
                <td class="py-2 pr-3 tabular-nums">{{ s.commissionPercent }}%</td>
                <td class="py-2 pr-3"><span :class="s.isActive ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300'" class="rounded-full px-2 py-0.5 text-[11px] font-semibold">{{ s.isActive ? 'Active' : 'Inactive' }}</span></td>
                <td class="py-2"><div class="flex flex-wrap gap-2"><button type="button" class="rounded border border-neutral-300 px-2 py-1 dark:border-neutral-700" @click="editSchedule(s)">Edit</button><button type="button" class="rounded border border-neutral-300 px-2 py-1 dark:border-neutral-700" @click="toggleActive(s)">{{ s.isActive ? 'Deactivate' : 'Activate' }}</button><button type="button" class="rounded border border-red-200 px-2 py-1 text-red-700 dark:border-red-900 dark:text-red-300" @click="removeSchedule(s)">Delete</button></div></td>
              </tr>
              <tr v-if="!loading && carTypeRules.length === 0"><td colspan="7" class="py-4 text-center text-neutral-500">No car type rules.</td></tr>
            </tbody>
          </table>
        </div>

        <div class="overflow-x-auto">
          <div class="mb-2 flex items-center justify-between gap-2">
            <h3 class="text-xs font-bold uppercase tracking-wide text-neutral-500">2. Time Based Payment</h3>
            <button type="button" class="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400" @click="newTimeRule">+ Add time rule</button>
          </div>
          <table class="min-w-full text-left text-xs">
            <thead class="text-neutral-500 dark:text-neutral-400">
              <tr class="border-b border-neutral-200 dark:border-neutral-800">
                <th class="py-2 pr-3">Time rule</th><th class="py-2 pr-3">Ethiopian time</th><th class="py-2 pr-3">Gregorian</th><th class="py-2 pr-3">Base</th><th class="py-2 pr-3">Per km</th><th class="py-2 pr-3">Per min</th><th class="py-2 pr-3">Commission</th><th class="py-2 pr-3">Status</th><th class="py-2">Actions</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in timeRules" :key="s.category" class="border-b border-neutral-100 align-top dark:border-neutral-800/70">
                <td class="py-2 pr-3 font-semibold text-neutral-900 dark:text-neutral-100">{{ s.label }}<div class="font-normal text-[11px] text-neutral-500">{{ s.category }}</div></td>
                <td class="py-2 pr-3 text-neutral-700 dark:text-neutral-300">{{ ethiopianTimeLabel(s.startTime, s.endTime) }}</td>
                <td class="py-2 pr-3 tabular-nums text-neutral-700 dark:text-neutral-300">{{ toGregorianLabel(s.startTime, s.endTime) }}</td>
                <td class="py-2 pr-3 tabular-nums">{{ s.baseFare }} {{ s.currency }}</td>
                <td class="py-2 pr-3 tabular-nums">{{ s.perKm }}</td>
                <td class="py-2 pr-3 tabular-nums">{{ s.perMinute }}</td>
                <td class="py-2 pr-3 tabular-nums">{{ s.commissionPercent }}%</td>
                <td class="py-2 pr-3"><span :class="s.isActive ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300'" class="rounded-full px-2 py-0.5 text-[11px] font-semibold">{{ s.isActive ? 'Active' : 'Inactive' }}</span><span v-if="currentCategory === s.category" class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">Current</span></td>
                <td class="py-2"><div class="flex flex-wrap gap-2"><button type="button" class="rounded border border-neutral-300 px-2 py-1 dark:border-neutral-700" @click="editSchedule(s)">Edit</button><button type="button" class="rounded border border-neutral-300 px-2 py-1 dark:border-neutral-700" @click="toggleActive(s)">{{ s.isActive ? 'Deactivate' : 'Activate' }}</button><button type="button" class="rounded border border-red-200 px-2 py-1 text-red-700 dark:border-red-900 dark:text-red-300" @click="removeSchedule(s)">Delete</button></div></td>
              </tr>
              <tr v-if="!loading && timeRules.length === 0"><td colspan="9" class="py-4 text-center text-neutral-500">No time-based rules.</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
      <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-start justify-between gap-3">
          <div>
            <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ isEditing ? 'Edit rule' : 'Create rule' }}</h3>
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
              {{ form.ruleType === 'time_based' ? 'Time based payment: auto-selected by Addis Ababa time.' : 'Car type payment: for later integration (not auto-selected now).' }}
            </p>
          </div>
          <span class="rounded-full px-2.5 py-1 text-[11px] font-semibold" :class="form.ruleType === 'time_based' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-200'">
            {{ form.ruleType === 'time_based' ? 'Time Based' : 'Car Type' }}
          </span>
        </div>
        <form class="mt-4 space-y-4" @submit.prevent="save">
          <div class="grid gap-4 sm:grid-cols-2">
            <div class="sm:col-span-2">
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Rule type</label>
              <select v-model="form.ruleType" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" :disabled="isEditing">
                <option value="time_based">Time Based Payment</option>
                <option value="car_type">Car Type Payment</option>
              </select>
              <p v-if="isEditing" class="mt-1 text-[11px] text-neutral-500">Type is fixed while editing. Create a new rule to change type.</p>
            </div>
            <div class="sm:col-span-2">
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Label</label>
              <input v-model="form.label" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" :placeholder="form.ruleType === 'time_based' ? 'Normal Time / Afternoon Time' : 'Yeha-Normal (Car Type)'" />
            </div>
            <div v-if="form.ruleType === 'time_based'">
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Schedule key (optional)</label>
              <input v-model="form.scheduleKey" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="normal / afternoon" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Sort order</label>
              <input v-model.number="form.sortOrder" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>

            <template v-if="form.ruleType === 'time_based'">
              <div>
                <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Start time (Gregorian, 24h)</label>
                <input v-model="form.startTime" type="time" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
              </div>
              <div>
                <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">End time (Gregorian, 24h)</label>
                <input v-model="form.endTime" type="time" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
              </div>
            </template>
            <div v-else class="sm:col-span-2 rounded-lg border border-dashed border-neutral-300 bg-neutral-50 px-3 py-2 text-[11px] text-neutral-600 dark:border-neutral-700 dark:bg-neutral-950 dark:text-neutral-400">
              Car type rules have no time window. They will be used when car-type pricing is integrated later.
            </div>

            <template v-if="form.ruleType === 'car_type'">
              <div class="sm:col-span-2 rounded-xl border border-emerald-200 bg-emerald-50/50 p-3 dark:border-emerald-900/40 dark:bg-emerald-950/20">
                <p class="mb-2 text-[11px] font-bold uppercase tracking-wide text-emerald-800 dark:text-emerald-300">
                  Car type add-ons &middot; baseline {{ CAR_TYPE_BASE_FARE }} base / {{ CAR_TYPE_BASE_PER_KM }} km / {{ CAR_TYPE_BASE_PER_MINUTE }} min
                </p>
                <div class="space-y-2.5">
                  <div class="grid items-center gap-2 sm:grid-cols-[1fr_150px_1fr]">
                    <div>
                      <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Base fare</label>
                      <div class="mt-1 rounded-lg border border-neutral-200 bg-neutral-100 px-3 py-2 text-xs font-semibold text-neutral-700 dark:border-neutral-700 dark:bg-neutral-950 dark:text-neutral-300">Fixed {{ CAR_TYPE_BASE_FARE }} {{ form.currency }}</div>
                    </div>
                    <div>
                      <label class="block text-xs font-bold text-emerald-800 dark:text-emerald-300">Add on to base ({{ form.currency }})</label>
                      <input v-model.number="form.baseAddOn" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-emerald-300 bg-white px-3 py-2 text-sm font-semibold text-emerald-900 focus:border-emerald-500 focus:outline-none dark:border-emerald-800 dark:bg-neutral-950 dark:text-emerald-200" placeholder="20" />
                    </div>
                    <div class="rounded-lg bg-emerald-100/80 px-3 py-2 text-xs font-bold text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200">
                      {{ CAR_TYPE_BASE_FARE }} + {{ Number(form.baseAddOn || 0) }} = {{ effectiveCarBaseFare }} {{ form.currency }} base
                    </div>
                  </div>
                  <div class="grid items-center gap-2 sm:grid-cols-[1fr_150px_1fr]">
                    <div>
                      <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Per km</label>
                      <div class="mt-1 rounded-lg border border-neutral-200 bg-neutral-100 px-3 py-2 text-xs font-semibold text-neutral-700 dark:border-neutral-700 dark:bg-neutral-950 dark:text-neutral-300">Fixed {{ CAR_TYPE_BASE_PER_KM }} {{ form.currency }}/km</div>
                    </div>
                    <div>
                      <label class="block text-xs font-bold text-emerald-800 dark:text-emerald-300">Add on to km ({{ form.currency }})</label>
                      <input v-model.number="form.kmAddOn" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-emerald-300 bg-white px-3 py-2 text-sm font-semibold text-emerald-900 focus:border-emerald-500 focus:outline-none dark:border-emerald-800 dark:bg-neutral-950 dark:text-emerald-200" placeholder="10" />
                    </div>
                    <div class="rounded-lg bg-emerald-100/80 px-3 py-2 text-xs font-bold text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200">
                      {{ CAR_TYPE_BASE_PER_KM }} + {{ Number(form.kmAddOn || 0) }} = {{ effectiveCarPerKm }} {{ form.currency }}/km
                    </div>
                  </div>
                  <div class="grid items-center gap-2 sm:grid-cols-[1fr_150px_1fr]">
                    <div>
                      <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Per minute</label>
                      <div class="mt-1 rounded-lg border border-neutral-200 bg-neutral-100 px-3 py-2 text-xs font-semibold text-neutral-700 dark:border-neutral-700 dark:bg-neutral-950 dark:text-neutral-300">Fixed {{ CAR_TYPE_BASE_PER_MINUTE }} {{ form.currency }}/min</div>
                    </div>
                    <div>
                      <label class="block text-xs font-bold text-emerald-800 dark:text-emerald-300">Add on to time ({{ form.currency }})</label>
                      <input v-model.number="form.timeAddOn" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-emerald-300 bg-white px-3 py-2 text-sm font-semibold text-emerald-900 focus:border-emerald-500 focus:outline-none dark:border-emerald-800 dark:bg-neutral-950 dark:text-emerald-200" placeholder="2" />
                    </div>
                    <div class="rounded-lg bg-emerald-100/80 px-3 py-2 text-xs font-bold text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200">
                      {{ CAR_TYPE_BASE_PER_MINUTE }} + {{ Number(form.timeAddOn || 0) }} = {{ effectiveCarPerMinute }} {{ form.currency }}/min
                    </div>
                  </div>
                </div>
              </div>
            </template>
            <div v-else>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Base fare ({{ form.currency }})</label>
              <input v-model.number="form.baseFare" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Per km ({{ form.currency }})</label>
              <input v-model.number="form.perKm" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Per minute ({{ form.currency }})</label>
              <input v-model.number="form.perMinute" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Commission (%)</label>
              <input v-model.number="form.commissionPercent" type="number" min="0" max="100" step="0.01" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div class="flex items-end gap-2 pb-2">
              <input id="isActive" v-model="form.isActive" type="checkbox" class="h-4 w-4" />
              <label for="isActive" class="text-xs font-bold text-neutral-900 dark:text-neutral-100">Active</label>
            </div>
          </div>
          <div class="flex gap-2">
            <button type="submit" :disabled="!!savingId" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">{{ isEditing ? 'Update rule' : 'Create rule' }}</button>
            <button v-if="isEditing" type="button" class="rounded-lg border border-neutral-300 px-5 py-2.5 text-xs font-bold dark:border-neutral-700" @click="resetForm(form.ruleType)">Cancel</button>
          </div>
          <div v-if="form.ruleType === 'time_based'" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-900 dark:border-amber-800/40 dark:bg-amber-900/20 dark:text-amber-200">
            <div class="font-semibold">Time preview (Ethiopia / Addis Ababa)</div>
            <div class="mt-1"><span class="font-semibold">Ethiopian:</span> {{ ethiopianTimeLabel(form.startTime, form.endTime) }}</div>
            <div class="mt-1"><span class="font-semibold">Gregorian:</span> {{ toGregorianLabel(form.startTime, form.endTime) }}</div>
            <div class="mt-1 text-amber-800/80 dark:text-amber-300/80">Rule selection uses Gregorian schedule in Africa/Addis_Ababa; Ethiopian time is shown for clarity.</div>
          </div>
        </form>
      </div>

      <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
        <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Fare calculator / preview</h3>
        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Uses server fare estimate (current Addis Ababa time schedule).</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Distance (km)</label>
            <input v-model.number="preview.distanceKm" type="number" min="0" step="0.1" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Duration (minutes)</label>
            <input v-model.number="preview.durationMin" type="number" min="0" step="1" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
        </div>
        <button type="button" :disabled="preview.loading" class="mt-4 rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold dark:border-neutral-700" @click="runPreview">{{ preview.loading ? 'Calculating...' : 'Calculate' }}</button>
        <p v-if="preview.error" class="mt-3 text-xs text-red-600">{{ preview.error }}</p>
        <div v-if="preview.result" class="mt-4 space-y-1 text-sm text-neutral-800 dark:text-neutral-200">
          <div class="text-xs text-neutral-500">Applied schedule: <span class="font-semibold">{{ preview.result.label }}</span>
            <span v-if="preview.result.startTime && preview.result.endTime"> · Gregorian {{ toGregorianLabel(preview.result.startTime, preview.result.endTime) }} · Ethiopian {{ ethiopianTimeLabel(preview.result.startTime, preview.result.endTime) }}</span>
          </div>
          <div class="flex justify-between"><span>Base fare</span><span class="tabular-nums">{{ preview.result.baseFare }} {{ preview.result.currency }}</span></div>
          <div class="flex justify-between"><span>Distance ({{ preview.result.distanceKm }} km × {{ preview.result.perKm }})</span><span class="tabular-nums">{{ preview.result.distanceFare }} {{ preview.result.currency }}</span></div>
          <div class="flex justify-between"><span>Time ({{ preview.result.durationMin }} min × {{ preview.result.perMinute }})</span><span class="tabular-nums">{{ preview.result.timeFare }} {{ preview.result.currency }}</span></div>
          <div class="flex justify-between border-t border-neutral-200 pt-1 font-bold dark:border-neutral-700"><span>Total fare</span><span class="tabular-nums">{{ preview.result.fareAmount }} {{ preview.result.currency }}</span></div>
          <div class="flex justify-between text-amber-700 dark:text-amber-400"><span>Commission ({{ preview.result.commissionPercent }}%)</span><span class="tabular-nums">- {{ preview.result.commissionAmount }} {{ preview.result.currency }}</span></div>
          <div class="flex justify-between font-bold text-emerald-700 dark:text-emerald-400"><span>Driver earnings</span><span class="tabular-nums">{{ preview.result.driverEarnings }} {{ preview.result.currency }}</span></div>
        </div>
      </div>
    </div>
  </div>
</template>
