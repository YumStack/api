<script setup>
import { onMounted, ref } from 'vue';
import { ShieldCheck, RefreshCw } from 'lucide-vue-next';
import { httpClient } from '@/services/api';

const loading = ref(false);
const items = ref([]);
const meta = ref({ total: 0, page: 1, lastPage: 1, perPage: 50 });
const action = ref('');
const q = ref('');

async function load(page = 1) {
  loading.value = true;
  try {
    const params = { page, per_page: 50 };
    const { data } = await httpClient.get('/audit-logs', { params });
    let list = Array.isArray(data?.data) ? data.data : (Array.isArray(data) ? data : []);
    // client-side filtering (generic endpoint currently returns list)
    if (action.value) list = list.filter((x) => String(x.action || '') === action.value);
    if (q.value.trim()) {
      const term = q.value.trim().toLowerCase();
      list = list.filter((x) => [x.action, x.resource, x.details, x.actorName, x.actorRole].some((v) => String(v || '').toLowerCase().includes(term)));
    }
    items.value = list;
    meta.value = { total: list.length, page: 1, lastPage: 1, perPage: 50 };
  } finally {
    loading.value = false;
  }
}

function formatDate(v) {
  if (!v) return '-';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return String(v);
  return d.toLocaleString();
}

onMounted(() => load());
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <div class="flex items-center gap-2">
          <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-neutral-950 text-amber-400 dark:bg-amber-400 dark:text-neutral-950">
            <ShieldCheck class="h-4 w-4" />
          </span>
          <div>
            <h2 class="font-display text-lg font-bold text-neutral-950 dark:text-white">Audit Logs</h2>
            <p class="text-xs font-medium text-neutral-700 dark:text-neutral-300">System-wide activity trail for accountability and compliance.</p>
          </div>
        </div>
      </div>
      <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-300 bg-white px-3 py-2 text-xs font-semibold dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" @click="load()">
        <RefreshCw class="h-3.5 w-3.5" /> Refresh
      </button>
    </div>

    <div class="flex flex-wrap items-center gap-2 rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
      <input v-model="q" type="text" placeholder="Search action, resource, actor, details..." class="w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white sm:w-80" @keyup.enter="load()" />
      <select v-model="action" class="rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs font-semibold dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" @change="load()">
        <option value="">All actions</option>
        <option value="user.created">User created</option>
        <option value="user.updated">User updated</option>
        <option value="places.imported">Places imported</option>
        <option value="employer.created">Employer created</option>
        <option value="employer.updated">Employer updated</option>
        <option value="employer.deleted">Employer deleted</option>
        <option value="department.created">Department created</option>
        <option value="department.updated">Department updated</option>
        <option value="department.deleted">Department deleted</option>
        <option value="employee.created">Employee created</option>
        <option value="employee.updated">Employee updated</option>
        <option value="employee.deleted">Employee deleted</option>
      </select>
      <button type="button" class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" @click="load()">Apply</button>
      <span class="ml-auto text-xs font-semibold tabular-nums text-neutral-600 dark:text-neutral-300">{{ meta.total }} events</span>
    </div>

    <div class="rounded-xl border border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
      <div v-if="loading" class="p-6 text-sm text-neutral-600 dark:text-neutral-300">Loading audit logs...</div>
      <div v-else-if="items.length === 0" class="p-10 text-center text-sm text-neutral-600 dark:text-neutral-300">No audit events found.</div>
      <div v-else class="divide-y divide-neutral-200 dark:divide-neutral-800">
        <div v-for="log in items" :key="log.id" class="flex flex-wrap items-start justify-between gap-3 px-5 py-4">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-neutral-950 dark:text-white">{{ log.details || log.summary || log.action }}</p>
            <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">
              <span class="font-medium">{{ log.action }}</span>
              <span v-if="log.resource" class="mx-1 text-neutral-400">·</span>
              <span v-if="log.resource">{{ log.resource }}</span>
            </p>
            <p class="mt-1 text-[11px] text-neutral-500 dark:text-neutral-400">
              <span v-if="log.actorName">By {{ log.actorName }}</span>
              <span v-else>System/unknown actor</span>
              <span v-if="log.actorRole"> ({{ log.actorRole }})</span>
              <span v-if="log.ipAddress"> · IP {{ log.ipAddress }}</span>
            </p>
          </div>
          <div class="shrink-0 text-right text-[11px] tabular-nums text-neutral-500 dark:text-neutral-400">
            <div>{{ formatDate(log.createdAt) }}</div>
            <div class="mt-1">#{{ String(log.id).slice(0, 8) }}</div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
