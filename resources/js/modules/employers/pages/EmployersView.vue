<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import {
  Building2,
  Briefcase,
  ChevronLeft,
  ChevronRight,
  Download,
  FileText,
  Loader2,
  Pencil,
  Plus,
  Search,
  ShieldCheck,
  Trash2,
  Users,
  X,
} from 'lucide-vue-next';
import SlideDrawer from '@/components/common/SlideDrawer.vue';
import { employerService } from '@/modules/employers/services/employerService';
import { useToastStore } from '@/stores/toast';

const toastStore = useToastStore();

const loading = ref(false);
const error = ref(null);
const items = ref([]);
const meta = ref({ total: 0, page: 1, lastPage: 1, perPage: 20 });
const stats = ref({ totalEmployers: 0, activeEmployers: 0, suspendedEmployers: 0, totalEmployees: 0, activeEmployees: 0, totalDepartments: 0, expiringContracts: 0 });

const q = ref('');
const statusFilter = ref('');
const page = ref(1);
let searchTimer = null;

const selected = ref(null);
const detailTab = ref('overview'); // overview | departments | employees | audit

// Employer editor
const editorOpen = ref(false);
const saving = ref(false);
const editing = ref(null);
const formError = ref(null);
const form = reactive(emptyEmployer());

function emptyEmployer() {
  return {
    name: '', code: '', contact_name: '', contact_phone: '', contact_email: '',
    address: '', status: 'active', contract_start: '', contract_end: '',
    billing_cycle: 'monthly', credit_limit: '', monthly_trip_limit: '', notes: '',
  };
}

// Departments
const departments = ref([]);
const deptLoading = ref(false);
const deptEditorOpen = ref(false);
const deptEditing = ref(null);
const deptSaving = ref(false);
const deptForm = reactive({ name: '', code: '', manager_name: '', budget_monthly: '', is_active: true });

// Employees
const employees = ref([]);
const employeesMeta = ref({ total: 0, page: 1, lastPage: 1, perPage: 50 });
const employeesLoading = ref(false);
const empEditorOpen = ref(false);
const empEditing = ref(null);
const empSaving = ref(false);
const empQuery = ref('');
const empStatus = ref('');
const empDeptFilter = ref('');
const empForm = reactive({ department_id: '', name: '', phone: '', email: '', employee_code: '', title: '', status: 'active', monthly_trip_limit: '', notes: '', hired_at: '' });

// Audit
const auditItems = ref([]);
const auditMeta = ref({ total: 0, page: 1, lastPage: 1, perPage: 30 });
const auditLoading = ref(false);
const auditPage = ref(1);
const auditAction = ref('');

const deleteTarget = ref(null);
const deleteKind = ref('employer'); // employer | department | employee

const rangeLabel = computed(() => {
  if (meta.value.total === 0) return '0';
  const start = (meta.value.page - 1) * meta.value.perPage + 1;
  const end = Math.min(meta.value.page * meta.value.perPage, meta.value.total);
  return `${start}-${end}`;
});

function statusBadge(status) {
  const map = {
    active: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300',
    inactive: 'bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-200',
    suspended: 'bg-red-100 text-red-700 dark:bg-red-950/40 dark:text-red-300',
  };
  return map[status] || map.inactive;
}

function formatDate(v) {
  if (!v) return '-';
  return String(v).slice(0, 10);
}

function isExpiringSoon(end) {
  if (!end) return false;
  const d = new Date(end);
  const now = new Date();
  const in30 = new Date(now.getTime() + 30 * 24 * 3600 * 1000);
  return d >= new Date(now.toDateString()) && d <= in30;
}

async function loadStats() {
  try { stats.value = await employerService.stats(); } catch { /* non-blocking */ }
}

async function loadEmployers() {
  loading.value = true;
  error.value = null;
  try {
    const params = { page: page.value, per_page: 20 };
    if (q.value.trim()) params.q = q.value.trim();
    if (statusFilter.value) params.status = statusFilter.value;
    const res = await employerService.list(params);
    items.value = res.items;
    meta.value = res.meta;
    if (selected.value) {
      const fresh = items.value.find((x) => x.id === selected.value.id);
      if (fresh) selected.value = fresh;
    }
  } catch (e) {
    error.value = e?.message || 'Failed to load employers.';
  } finally {
    loading.value = false;
  }
}

function scheduleSearch() {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => { page.value = 1; loadEmployers(); }, 350);
}

function selectEmployer(emp) {
  selected.value = emp;
  detailTab.value = 'overview';
  loadDepartments();
  loadEmployees();
  loadAudit();
}

function openCreate() {
  editing.value = null;
  Object.assign(form, emptyEmployer());
  formError.value = null;
  editorOpen.value = true;
}

function openEdit(emp) {
  editing.value = emp;
  Object.assign(form, {
    name: emp.name ?? '', code: emp.code ?? '', contact_name: emp.contactName ?? '',
    contact_phone: emp.contactPhone ?? '', contact_email: emp.contactEmail ?? '',
    address: emp.address ?? '', status: emp.status ?? 'active',
    contract_start: emp.contractStart ?? '', contract_end: emp.contractEnd ?? '',
    billing_cycle: emp.billingCycle ?? 'monthly',
    credit_limit: emp.creditLimit ?? '', monthly_trip_limit: emp.monthlyTripLimit ?? '',
    notes: emp.notes ?? '',
  });
  formError.value = null;
  editorOpen.value = true;
}

async function saveEmployer() {
  if (!form.name.trim()) { formError.value = 'Employer name is required.'; return; }
  saving.value = true;
  formError.value = null;
  const payload = { ...form };
  ['code','contact_name','contact_phone','contact_email','address','notes','contract_start','contract_end'].forEach((k) => { if (payload[k] === '') payload[k] = null; });
  if (payload.credit_limit === '') payload.credit_limit = null;
  if (payload.monthly_trip_limit === '') payload.monthly_trip_limit = null;
  try {
    if (editing.value) {
      const updated = await employerService.update(editing.value.id, payload);
      toastStore.push({ title: 'Employer updated', variant: 'success' });
      if (selected.value?.id === updated.id) selected.value = updated;
    } else {
      const created = await employerService.create(payload);
      toastStore.push({ title: 'Employer created', variant: 'success' });
      selected.value = created;
    }
    editorOpen.value = false;
    await Promise.all([loadEmployers(), loadStats()]);
    if (selected.value) { await loadDepartments(); await loadEmployees(); await loadAudit(); }
  } catch (e) {
    formError.value = e?.errors ? Object.values(e.errors)[0]?.[0] || e.message : (e?.message || 'Save failed.');
  } finally {
    saving.value = false;
  }
}

function confirmDelete(kind, target) { deleteKind.value = kind; deleteTarget.value = target; }
function cancelDelete() { if (saving.value) return; deleteTarget.value = null; }

async function performDelete() {
  if (!deleteTarget.value) return;
  saving.value = true;
  try {
    if (deleteKind.value === 'employer') {
      await employerService.remove(deleteTarget.value.id);
      toastStore.push({ title: 'Employer deleted', variant: 'success' });
      if (selected.value?.id === deleteTarget.value.id) { selected.value = null; departments.value = []; employees.value = []; auditItems.value = []; }
      await Promise.all([loadEmployers(), loadStats()]);
    } else if (deleteKind.value === 'department') {
      await employerService.removeDepartment(selected.value.id, deleteTarget.value.id);
      toastStore.push({ title: 'Department deleted', variant: 'success' });
      await Promise.all([loadDepartments(), loadEmployers(), loadStats()]);
    } else if (deleteKind.value === 'employee') {
      await employerService.removeEmployee(selected.value.id, deleteTarget.value.id);
      toastStore.push({ title: 'Employee deleted', variant: 'success' });
      await Promise.all([loadEmployees(), loadEmployers(), loadStats()]);
    }
    deleteTarget.value = null;
  } catch (e) {
    toastStore.push({ title: e?.message || 'Delete failed', variant: 'error' });
  } finally {
    saving.value = false;
  }
}

async function loadDepartments() {
  if (!selected.value) return;
  deptLoading.value = true;
  try { departments.value = await employerService.departments(selected.value.id); }
  catch { departments.value = []; }
  finally { deptLoading.value = false; }
}

function openDeptCreate() {
  deptEditing.value = null;
  Object.assign(deptForm, { name: '', code: '', manager_name: '', budget_monthly: '', is_active: true });
  deptEditorOpen.value = true;
}
function openDeptEdit(dep) {
  deptEditing.value = dep;
  Object.assign(deptForm, { name: dep.name ?? '', code: dep.code ?? '', manager_name: dep.managerName ?? '', budget_monthly: dep.budgetMonthly ?? '', is_active: !!dep.isActive });
  deptEditorOpen.value = true;
}
async function saveDepartment() {
  if (!selected.value || !deptForm.name.trim()) return;
  deptSaving.value = true;
  const payload = { ...deptForm };
  if (payload.code === '') payload.code = null;
  if (payload.manager_name === '') payload.manager_name = null;
  if (payload.budget_monthly === '') payload.budget_monthly = null;
  try {
    if (deptEditing.value) {
      await employerService.updateDepartment(selected.value.id, deptEditing.value.id, payload);
      toastStore.push({ title: 'Department updated', variant: 'success' });
    } else {
      await employerService.createDepartment(selected.value.id, payload);
      toastStore.push({ title: 'Department created', variant: 'success' });
    }
    deptEditorOpen.value = false;
    await Promise.all([loadDepartments(), loadEmployers(), loadStats()]);
  } catch (e) {
    toastStore.push({ title: e?.message || 'Save failed', variant: 'error' });
  } finally { deptSaving.value = false; }
}

async function loadEmployees() {
  if (!selected.value) return;
  employeesLoading.value = true;
  try {
    const params = { per_page: 50 };
    if (empQuery.value.trim()) params.q = empQuery.value.trim();
    if (empStatus.value) params.status = empStatus.value;
    if (empDeptFilter.value) params.department_id = empDeptFilter.value;
    const res = await employerService.employees(selected.value.id, params);
    employees.value = res.items;
    employeesMeta.value = res.meta;
  } catch { employees.value = []; }
  finally { employeesLoading.value = false; }
}

function openEmpCreate() {
  empEditing.value = null;
  Object.assign(empForm, { department_id: '', name: '', phone: '', email: '', employee_code: '', title: '', status: 'active', monthly_trip_limit: '', notes: '', hired_at: '' });
  empEditorOpen.value = true;
}
function openEmpEdit(emp) {
  empEditing.value = emp;
  Object.assign(empForm, {
    department_id: emp.departmentId ?? '', name: emp.name ?? '', phone: emp.phone ?? '', email: emp.email ?? '',
    employee_code: emp.employeeCode ?? '', title: emp.title ?? '', status: emp.status ?? 'active',
    monthly_trip_limit: emp.monthlyTripLimit ?? '', notes: emp.notes ?? '', hired_at: emp.hiredAt ?? '',
  });
  empEditorOpen.value = true;
}
async function saveEmployee() {
  if (!selected.value || !empForm.name.trim()) return;
  empSaving.value = true;
  const payload = { ...empForm };
  ['department_id','phone','email','employee_code','title','notes','hired_at'].forEach((k) => { if (payload[k] === '') payload[k] = null; });
  if (payload.monthly_trip_limit === '') payload.monthly_trip_limit = null;
  try {
    if (empEditing.value) {
      await employerService.updateEmployee(selected.value.id, empEditing.value.id, payload);
      toastStore.push({ title: 'Employee updated', variant: 'success' });
    } else {
      await employerService.createEmployee(selected.value.id, payload);
      toastStore.push({ title: 'Employee added', variant: 'success' });
    }
    empEditorOpen.value = false;
    await Promise.all([loadEmployees(), loadEmployers(), loadStats()]);
  } catch (e) {
    toastStore.push({ title: e?.message || 'Save failed', variant: 'error' });
  } finally { empSaving.value = false; }
}

async function loadAudit() {
  auditLoading.value = true;
  try {
    const params = { page: auditPage.value, per_page: 20 };
    if (selected.value) params.employer_id = selected.value.id;
    if (auditAction.value) params.action = auditAction.value;
    const res = await employerService.auditLogs(params);
    auditItems.value = res.items;
    auditMeta.value = res.meta;
  } catch { auditItems.value = []; }
  finally { auditLoading.value = false; }
}

function exportEmployeesCsv() {
  const rows = employees.value;
  if (!rows.length) return;
  const header = ['Name','Phone','Email','Employee Code','Title','Department','Status','Monthly Trip Limit','Hired At'];
  const escape = (v) => `"${String(v ?? '').replaceAll('"', '""')}"`;
  const body = rows.map((r) => [r.name, r.phone, r.email, r.employeeCode, r.title, r.departmentName, r.status, r.monthlyTripLimit, r.hiredAt].map(escape).join(','));
  const csv = [header.join(','), ...body].join('\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `${(selected.value?.name || 'employer')}-employees.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

watch(statusFilter, () => { page.value = 1; loadEmployers(); });
watch(detailTab, (tab) => {
  if (tab === 'departments') loadDepartments();
  if (tab === 'employees') loadEmployees();
  if (tab === 'audit') loadAudit();
});

onMounted(async () => {
  await Promise.all([loadEmployers(), loadStats()]);
});
</script>
<template>
  <div class="space-y-4">
    <!-- Header -->
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="min-w-0">
        <div class="flex items-center gap-2">
          <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-neutral-950 text-amber-400 dark:bg-amber-400 dark:text-neutral-950">
            <Building2 class="h-4 w-4" />
          </span>
          <div>
            <h2 class="font-display text-lg font-bold text-neutral-950 dark:text-white">Employers</h2>
            <p class="text-xs font-medium text-neutral-700 dark:text-neutral-300">Corporate accounts, departments, employees, contracts, and audit trail.</p>
          </div>
        </div>
      </div>
      <button type="button" @click="openCreate" class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950">
        <Plus class="h-3.5 w-3.5" /><span>Add employer</span>
      </button>
    </div>

    <!-- Stats -->
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4 xl:grid-cols-7">
      <div class="rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Employers</p>
        <p class="mt-1 text-xl font-bold tabular-nums text-neutral-950 dark:text-white">{{ stats.totalEmployers }}</p>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Active</p>
        <p class="mt-1 text-xl font-bold tabular-nums text-emerald-700 dark:text-emerald-300">{{ stats.activeEmployers }}</p>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Suspended</p>
        <p class="mt-1 text-xl font-bold tabular-nums text-red-700 dark:text-red-300">{{ stats.suspendedEmployers }}</p>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Employees</p>
        <p class="mt-1 text-xl font-bold tabular-nums text-neutral-950 dark:text-white">{{ stats.totalEmployees }}</p>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Active employees</p>
        <p class="mt-1 text-xl font-bold tabular-nums text-neutral-950 dark:text-white">{{ stats.activeEmployees }}</p>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Departments</p>
        <p class="mt-1 text-xl font-bold tabular-nums text-neutral-950 dark:text-white">{{ stats.totalDepartments }}</p>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Expiring (30d)</p>
        <p class="mt-1 text-xl font-bold tabular-nums text-amber-700 dark:text-amber-300">{{ stats.expiringContracts }}</p>
      </div>
    </div>

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-12">
      <!-- Employers list -->
      <div class="xl:col-span-5 rounded-xl border border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
        <div class="border-b border-neutral-200 p-3 dark:border-neutral-800">
          <div class="flex flex-wrap items-center gap-2">
            <div class="relative min-w-0 flex-1">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-600 dark:text-neutral-300" />
              <input v-model="q" type="text" placeholder="Search employer, code, contact..." class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2 pl-9 pr-3 text-sm text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" @input="scheduleSearch" />
            </div>
            <select v-model="statusFilter" class="rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="">All statuses</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
              <option value="suspended">Suspended</option>
            </select>
          </div>
        </div>

        <div v-if="loading" class="p-4 space-y-3">
          <div v-for="i in 5" :key="i" class="h-14 animate-pulse rounded-lg bg-neutral-100 dark:bg-neutral-800"></div>
        </div>
        <div v-else-if="error" class="p-6 text-center">
          <p class="text-sm text-red-600 dark:text-red-400">{{ error }}</p>
          <button type="button" class="mt-3 rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold dark:border-neutral-700" @click="loadEmployers">Retry</button>
        </div>
        <div v-else-if="items.length === 0" class="p-10 text-center">
          <Building2 class="mx-auto h-8 w-8 text-neutral-400" />
          <p class="mt-2 text-sm font-bold text-neutral-950 dark:text-white">No employers found</p>
          <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">Create an employer to start managing corporate accounts.</p>
        </div>
        <div v-else class="divide-y divide-neutral-200 dark:divide-neutral-800">
          <button
            v-for="emp in items"
            :key="emp.id"
            type="button"
            class="flex w-full items-start justify-between gap-3 px-4 py-3 text-left transition-colors hover:bg-neutral-50 dark:hover:bg-neutral-800/60"
            :class="selected?.id === emp.id ? 'bg-amber-50/70 dark:bg-amber-950/20' : ''"
            @click="selectEmployer(emp)"
          >
            <div class="min-w-0">
              <div class="flex items-center gap-2">
                <p class="truncate text-sm font-bold text-neutral-950 dark:text-white">{{ emp.name }}</p>
                <span v-if="isExpiringSoon(emp.contractEnd)" class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">Expiring</span>
              </div>
              <p class="mt-0.5 truncate text-xs text-neutral-600 dark:text-neutral-300">
                {{ emp.code || 'No code' }} · {{ emp.contactName || 'No contact' }}
              </p>
              <div class="mt-1 flex flex-wrap gap-2 text-[11px] text-neutral-500 dark:text-neutral-400">
                <span class="inline-flex items-center gap-1"><Users class="h-3 w-3" />{{ emp.employeesCount }} employees</span>
                <span class="inline-flex items-center gap-1"><Briefcase class="h-3 w-3" />{{ emp.departmentsCount }} depts</span>
              </div>
            </div>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold capitalize" :class="statusBadge(emp.status)">{{ emp.status }}</span>
          </button>
        </div>

        <div v-if="!loading && items.length > 0" class="flex items-center justify-between border-t border-neutral-200 px-4 py-3 text-xs dark:border-neutral-800">
          <span class="tabular-nums text-neutral-700 dark:text-neutral-300">{{ rangeLabel }} / {{ meta.total }}</span>
          <div class="flex items-center gap-1">
            <button type="button" :disabled="meta.page <= 1" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 disabled:opacity-40 dark:border-neutral-700" @click="page = meta.page - 1; loadEmployers()"><ChevronLeft class="h-4 w-4" /></button>
            <span class="px-2 tabular-nums text-neutral-700 dark:text-neutral-300">{{ meta.page }} / {{ meta.lastPage }}</span>
            <button type="button" :disabled="meta.page >= meta.lastPage" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 disabled:opacity-40 dark:border-neutral-700" @click="page = meta.page + 1; loadEmployers()"><ChevronRight class="h-4 w-4" /></button>
          </div>
        </div>
      </div>

      <!-- Detail panel -->
      <div class="xl:col-span-7 rounded-xl border border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
        <div v-if="!selected" class="flex min-h-[420px] flex-col items-center justify-center p-10 text-center">
          <Building2 class="h-10 w-10 text-neutral-300 dark:text-neutral-700" />
          <p class="mt-3 text-sm font-bold text-neutral-950 dark:text-white">Select an employer</p>
          <p class="mt-1 max-w-sm text-xs text-neutral-600 dark:text-neutral-300">Choose an employer from the list to manage departments, employees, contract details, and audit history.</p>
        </div>

        <template v-else>
          <div class="border-b border-neutral-200 p-4 dark:border-neutral-800">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                  <h3 class="text-lg font-bold text-neutral-950 dark:text-white">{{ selected.name }}</h3>
                  <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold capitalize" :class="statusBadge(selected.status)">{{ selected.status }}</span>
                  <span v-if="isExpiringSoon(selected.contractEnd)" class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">Contract expiring soon</span>
                </div>
                <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">
                  {{ selected.code || 'No code' }} · {{ selected.contactName || 'No contact person' }} · {{ selected.contactPhone || 'No phone' }}
                </p>
              </div>
              <div class="flex items-center gap-2">
                <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800" @click="openEdit(selected)">
                  <Pencil class="h-3.5 w-3.5" /> Edit
                </button>
                <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-50 dark:border-red-900 dark:text-red-300 dark:hover:bg-red-950/30" @click="confirmDelete('employer', selected)">
                  <Trash2 class="h-3.5 w-3.5" /> Delete
                </button>
              </div>
            </div>

            <div class="mt-4 flex flex-wrap gap-2">
              <button v-for="tab in [{k:'overview',label:'Overview',icon:FileText},{k:'departments',label:'Departments',icon:Briefcase},{k:'employees',label:'Employees',icon:Users},{k:'audit',label:'Audit',icon:ShieldCheck}]" :key="tab.k" type="button"
                class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-semibold transition-colors"
                :class="detailTab === tab.k ? 'bg-neutral-950 text-amber-300 dark:bg-amber-400 dark:text-neutral-950' : 'text-neutral-700 hover:bg-neutral-100 dark:text-neutral-200 dark:hover:bg-neutral-800'"
                @click="detailTab = tab.k">
                <component :is="tab.icon" class="h-3.5 w-3.5" /> {{ tab.label }}
              </button>
            </div>
          </div>

          <div class="p-4">
            <!-- Overview -->
            <div v-if="detailTab === 'overview'" class="grid grid-cols-1 gap-4 md:grid-cols-2">
              <div class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
                <p class="text-xs font-bold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Contact & company</p>
                <dl class="mt-3 space-y-2 text-sm">
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Contact person</dt><dd class="font-medium text-neutral-950 dark:text-white">{{ selected.contactName || '-' }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Phone</dt><dd class="font-medium text-neutral-950 dark:text-white">{{ selected.contactPhone || '-' }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Email</dt><dd class="font-medium text-neutral-950 dark:text-white">{{ selected.contactEmail || '-' }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Address</dt><dd class="text-right font-medium text-neutral-950 dark:text-white">{{ selected.address || '-' }}</dd></div>
                </dl>
              </div>
              <div class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
                <p class="text-xs font-bold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Contract & billing (ERP)</p>
                <dl class="mt-3 space-y-2 text-sm">
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Contract start</dt><dd class="font-medium text-neutral-950 dark:text-white">{{ formatDate(selected.contractStart) }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Contract end</dt><dd class="font-medium" :class="isExpiringSoon(selected.contractEnd) ? 'text-amber-700 dark:text-amber-300' : 'text-neutral-950 dark:text-white'">{{ formatDate(selected.contractEnd) }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Billing cycle</dt><dd class="font-medium capitalize text-neutral-950 dark:text-white">{{ (selected.billingCycle || '-').replace('_',' ') }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Credit limit</dt><dd class="font-medium tabular-nums text-neutral-950 dark:text-white">{{ selected.creditLimit ?? '-' }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-neutral-500 dark:text-neutral-400">Monthly trip limit</dt><dd class="font-medium tabular-nums text-neutral-950 dark:text-white">{{ selected.monthlyTripLimit ?? '-' }}</dd></div>
                </dl>
              </div>
              <div class="md:col-span-2 rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
                <p class="text-xs font-bold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Notes</p>
                <p class="mt-2 whitespace-pre-wrap text-sm text-neutral-800 dark:text-neutral-200">{{ selected.notes || 'No notes.' }}</p>
              </div>
            </div>

            <!-- Departments -->
            <div v-else-if="detailTab === 'departments'" class="space-y-3">
              <div class="flex items-center justify-between gap-3">
                <p class="text-sm font-semibold text-neutral-900 dark:text-white">Departments</p>
                <button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950" @click="openDeptCreate"><Plus class="h-3.5 w-3.5" /> Add department</button>
              </div>
              <div v-if="deptLoading" class="text-sm text-neutral-600 dark:text-neutral-300">Loading departments...</div>
              <div v-else-if="departments.length === 0" class="rounded-lg border border-dashed border-neutral-300 p-8 text-center text-sm text-neutral-600 dark:border-neutral-700 dark:text-neutral-300">No departments yet.</div>
              <div v-else class="overflow-x-auto rounded-lg border border-neutral-200 dark:border-neutral-800">
                <table class="w-full text-left text-sm">
                  <thead class="bg-neutral-50 text-xs text-neutral-700 dark:bg-neutral-950 dark:text-neutral-200">
                    <tr>
                      <th class="px-4 py-3 font-semibold">Name</th>
                      <th class="px-4 py-3 font-semibold">Manager</th>
                      <th class="px-4 py-3 font-semibold">Budget</th>
                      <th class="px-4 py-3 font-semibold">Employees</th>
                      <th class="px-4 py-3 font-semibold">Status</th>
                      <th class="px-4 py-3 text-right font-semibold">Actions</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                    <tr v-for="dep in departments" :key="dep.id">
                      <td class="px-4 py-3 font-medium text-neutral-950 dark:text-white">{{ dep.name }} <span v-if="dep.code" class="ml-1 text-xs text-neutral-500">({{ dep.code }})</span></td>
                      <td class="px-4 py-3 text-neutral-700 dark:text-neutral-300">{{ dep.managerName || '-' }}</td>
                      <td class="px-4 py-3 tabular-nums text-neutral-700 dark:text-neutral-300">{{ dep.budgetMonthly ?? '-' }}</td>
                      <td class="px-4 py-3 tabular-nums text-neutral-700 dark:text-neutral-300">{{ dep.employeesCount }}</td>
                      <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-[10px] font-semibold" :class="dep.isActive ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300' : 'bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-200'">{{ dep.isActive ? 'Active' : 'Inactive' }}</span></td>
                      <td class="px-4 py-3">
                        <div class="flex justify-end gap-1">
                          <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 hover:bg-neutral-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="openDeptEdit(dep)"><Pencil class="h-3.5 w-3.5" /></button>
                          <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-red-200 text-red-600 hover:bg-red-50 dark:border-red-900 dark:text-red-400" @click="confirmDelete('department', dep)"><Trash2 class="h-3.5 w-3.5" /></button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>

            <!-- Employees -->
            <div v-else-if="detailTab === 'employees'" class="space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                  <div class="relative">
                    <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-500" />
                    <input v-model="empQuery" type="text" placeholder="Search employees..." class="w-56 rounded-lg border border-neutral-300 bg-white py-2 pl-9 pr-3 text-xs dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" @keyup.enter="loadEmployees" />
                  </div>
                  <select v-model="empDeptFilter" class="rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" @change="loadEmployees">
                    <option value="">All departments</option>
                    <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                  </select>
                  <select v-model="empStatus" class="rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" @change="loadEmployees">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                    <option value="suspended">Suspended</option>
                  </select>
                  <button type="button" class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" @click="loadEmployees">Filter</button>
                </div>
                <div class="flex items-center gap-2">
                  <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" @click="exportEmployeesCsv">
                    <Download class="h-3.5 w-3.5" /> Export CSV
                  </button>
                  <button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950" @click="openEmpCreate">
                    <Plus class="h-3.5 w-3.5" /> Add employee
                  </button>
                </div>
              </div>

              <div v-if="employeesLoading" class="text-sm text-neutral-600 dark:text-neutral-300">Loading employees...</div>
              <div v-else-if="employees.length === 0" class="rounded-lg border border-dashed border-neutral-300 p-8 text-center text-sm text-neutral-600 dark:border-neutral-700 dark:text-neutral-300">No employees found.</div>
              <div v-else class="overflow-x-auto rounded-lg border border-neutral-200 dark:border-neutral-800">
                <table class="w-full text-left text-sm">
                  <thead class="bg-neutral-50 text-xs text-neutral-700 dark:bg-neutral-950 dark:text-neutral-200">
                    <tr>
                      <th class="px-4 py-3 font-semibold">Employee</th>
                      <th class="px-4 py-3 font-semibold">Department</th>
                      <th class="px-4 py-3 font-semibold">Contact</th>
                      <th class="px-4 py-3 font-semibold">Limit</th>
                      <th class="px-4 py-3 font-semibold">Status</th>
                      <th class="px-4 py-3 text-right font-semibold">Actions</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                    <tr v-for="emp in employees" :key="emp.id">
                      <td class="px-4 py-3">
                        <div class="font-medium text-neutral-950 dark:text-white">{{ emp.name }}</div>
                        <div class="text-xs text-neutral-500 dark:text-neutral-400">{{ emp.title || 'No title' }}<span v-if="emp.employeeCode"> · {{ emp.employeeCode }}</span></div>
                      </td>
                      <td class="px-4 py-3 text-neutral-700 dark:text-neutral-300">{{ emp.departmentName || '-' }}</td>
                      <td class="px-4 py-3 text-xs text-neutral-700 dark:text-neutral-300">
                        <div>{{ emp.phone || '-' }}</div>
                        <div class="text-neutral-500 dark:text-neutral-400">{{ emp.email || '' }}</div>
                      </td>
                      <td class="px-4 py-3 tabular-nums text-neutral-700 dark:text-neutral-300">{{ emp.monthlyTripLimit ?? '-' }}</td>
                      <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-[10px] font-semibold capitalize" :class="statusBadge(emp.status)">{{ emp.status }}</span></td>
                      <td class="px-4 py-3">
                        <div class="flex justify-end gap-1">
                          <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 hover:bg-neutral-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="openEmpEdit(emp)"><Pencil class="h-3.5 w-3.5" /></button>
                          <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-red-200 text-red-600 hover:bg-red-50 dark:border-red-900 dark:text-red-400" @click="confirmDelete('employee', emp)"><Trash2 class="h-3.5 w-3.5" /></button>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>

            <!-- Audit -->
            <div v-else-if="detailTab === 'audit'" class="space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm font-semibold text-neutral-900 dark:text-white">Audit trail</p>
                <div class="flex items-center gap-2">
                  <select v-model="auditAction" class="rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" @change="auditPage = 1; loadAudit()">
                    <option value="">All actions</option>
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
                  <button type="button" class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" @click="loadAudit()">Refresh</button>
                </div>
              </div>

              <div v-if="auditLoading" class="text-sm text-neutral-600 dark:text-neutral-300">Loading audit logs...</div>
              <div v-else-if="auditItems.length === 0" class="rounded-lg border border-dashed border-neutral-300 p-8 text-center text-sm text-neutral-600 dark:border-neutral-700 dark:text-neutral-300">No audit events yet.</div>
              <div v-else class="space-y-2">
                <div v-for="log in auditItems" :key="log.id" class="rounded-lg border border-neutral-200 px-4 py-3 dark:border-neutral-800">
                  <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                      <p class="text-sm font-medium text-neutral-950 dark:text-white">{{ log.summary }}</p>
                      <p class="mt-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
                        {{ log.action }} · {{ log.entityType }} <span v-if="log.entityId">#{{ log.entityId }}</span>
                        <span v-if="log.actorName"> · by {{ log.actorName }}</span>
                        <span v-if="log.ip"> · {{ log.ip }}</span>
                      </p>
                    </div>
                    <span class="text-[11px] tabular-nums text-neutral-500 dark:text-neutral-400">{{ formatDate(log.createdAt) }}</span>
                  </div>
                </div>
                <div class="flex items-center justify-between pt-1 text-xs">
                  <span class="tabular-nums text-neutral-600 dark:text-neutral-300">Page {{ auditMeta.page }} / {{ auditMeta.lastPage }} ({{ auditMeta.total }})</span>
                  <div class="flex gap-1">
                    <button type="button" :disabled="auditMeta.page <= 1" class="rounded-lg border border-neutral-200 px-2 py-1 disabled:opacity-40 dark:border-neutral-700" @click="auditPage = auditMeta.page - 1; loadAudit()">Prev</button>
                    <button type="button" :disabled="auditMeta.page >= auditMeta.lastPage" class="rounded-lg border border-neutral-200 px-2 py-1 disabled:opacity-40 dark:border-neutral-700" @click="auditPage = auditMeta.page + 1; loadAudit()">Next</button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </template>
      </div>
    </div>
    <!-- Employer editor -->
    <SlideDrawer :open="editorOpen" :title="editing ? 'Edit employer' : 'Add employer'" :subtitle="editing ? editing.name : 'Create a corporate employer account'" @close="editorOpen = false">
      <form class="space-y-4" @submit.prevent="saveEmployer">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div class="sm:col-span-2">
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Employer name *</label>
            <input v-model="form.name" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Code</label>
            <input v-model="form.code" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Status</label>
            <select v-model="form.status" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
              <option value="suspended">Suspended</option>
            </select>
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Contact person</label>
            <input v-model="form.contact_name" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Contact phone</label>
            <input v-model="form.contact_phone" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Contact email</label>
            <input v-model="form.contact_email" type="email" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Billing cycle</label>
            <select v-model="form.billing_cycle" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="monthly">Monthly</option>
              <option value="weekly">Weekly</option>
              <option value="per_trip">Per trip</option>
            </select>
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Contract start</label>
            <input v-model="form.contract_start" type="date" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Contract end</label>
            <input v-model="form.contract_end" type="date" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Credit limit</label>
            <input v-model="form.credit_limit" type="number" min="0" step="0.01" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Monthly trip limit</label>
            <input v-model="form.monthly_trip_limit" type="number" min="0" step="1" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div class="sm:col-span-2">
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Address</label>
            <input v-model="form.address" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div class="sm:col-span-2">
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Notes</label>
            <textarea v-model="form.notes" rows="3" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"></textarea>
          </div>
        </div>

        <p v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700 dark:bg-red-950/40 dark:text-red-300">{{ formError }}</p>

        <div class="flex justify-end gap-2 pt-1">
          <button type="button" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" @click="editorOpen = false">Cancel</button>
          <button type="submit" :disabled="saving" class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
            <Loader2 v-if="saving" class="h-3.5 w-3.5 animate-spin" />
            <span>Save employer</span>
          </button>
        </div>
      </form>
    </SlideDrawer>

    <!-- Department editor -->
    <SlideDrawer :open="deptEditorOpen" :title="deptEditing ? 'Edit department' : 'Add department'" :subtitle="selected?.name || ''" @close="deptEditorOpen = false">
      <form class="space-y-4" @submit.prevent="saveDepartment">
        <div>
          <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Department name *</label>
          <input v-model="deptForm.name" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
        </div>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Code</label>
            <input v-model="deptForm.code" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Manager</label>
            <input v-model="deptForm.manager_name" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
        </div>
        <div>
          <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Monthly budget</label>
          <input v-model="deptForm.budget_monthly" type="number" min="0" step="0.01" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
        </div>
        <label class="flex items-center justify-between gap-3 rounded-lg border border-neutral-200 px-3 py-2.5 dark:border-neutral-800">
          <span class="text-xs font-semibold text-neutral-800 dark:text-neutral-100">Active department</span>
          <input v-model="deptForm.is_active" type="checkbox" class="h-4 w-4 accent-amber-500" />
        </label>
        <div class="flex justify-end gap-2 pt-1">
          <button type="button" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" @click="deptEditorOpen = false">Cancel</button>
          <button type="submit" :disabled="deptSaving" class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
            <Loader2 v-if="deptSaving" class="h-3.5 w-3.5 animate-spin" />
            <span>Save department</span>
          </button>
        </div>
      </form>
    </SlideDrawer>

    <!-- Employee editor -->
    <SlideDrawer :open="empEditorOpen" :title="empEditing ? 'Edit employee' : 'Add employee'" :subtitle="selected?.name || ''" @close="empEditorOpen = false">
      <form class="space-y-4" @submit.prevent="saveEmployee">
        <div>
          <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Full name *</label>
          <input v-model="empForm.name" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
        </div>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Department</label>
            <select v-model="empForm.department_id" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="">No department</option>
              <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
            </select>
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Status</label>
            <select v-model="empForm.status" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
              <option value="suspended">Suspended</option>
            </select>
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Employee code</label>
            <input v-model="empForm.employee_code" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Title / role</label>
            <input v-model="empForm.title" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Phone</label>
            <input v-model="empForm.phone" type="text" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Email</label>
            <input v-model="empForm.email" type="email" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Monthly trip limit</label>
            <input v-model="empForm.monthly_trip_limit" type="number" min="0" step="1" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Hired at</label>
            <input v-model="empForm.hired_at" type="date" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
        </div>
        <div>
          <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">Notes</label>
          <textarea v-model="empForm.notes" rows="3" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"></textarea>
        </div>
        <div class="flex justify-end gap-2 pt-1">
          <button type="button" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" @click="empEditorOpen = false">Cancel</button>
          <button type="submit" :disabled="empSaving" class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
            <Loader2 v-if="empSaving" class="h-3.5 w-3.5 animate-spin" />
            <span>Save employee</span>
          </button>
        </div>
      </form>
    </SlideDrawer>

    <!-- Delete confirmation -->
    <Teleport to="body">
      <div v-if="deleteTarget" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" @click.self="cancelDelete">
        <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl dark:bg-neutral-900">
          <div class="flex items-start gap-4">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-red-100 dark:bg-red-950/40">
              <Trash2 class="h-5 w-5 text-red-600 dark:text-red-400" />
            </div>
            <div>
              <h3 class="text-base font-bold text-neutral-950 dark:text-white">Confirm delete</h3>
              <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-300">
                Delete this {{ deleteKind }}?
                <span class="font-semibold text-neutral-950 dark:text-white">{{ deleteTarget.name }}</span>
              </p>
              <p v-if="deleteKind === 'employer'" class="mt-2 text-xs text-amber-700 dark:text-amber-300">Departments and employees linked to this employer will be removed. Audit logs will be retained for compliance.</p>
            </div>
          </div>
          <div class="mt-6 flex justify-end gap-2">
            <button type="button" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold dark:border-neutral-700 dark:text-neutral-200" :disabled="saving" @click="cancelDelete">Cancel</button>
            <button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-red-600 px-4 py-2 text-xs font-semibold text-white hover:bg-red-700 disabled:opacity-60" :disabled="saving" @click="performDelete">
              <Loader2 v-if="saving" class="h-3.5 w-3.5 animate-spin" />
              <span>Delete</span>
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
