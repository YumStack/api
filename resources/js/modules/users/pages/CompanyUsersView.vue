<script setup>
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { settingsService } from '@/modules/settings/services/settingsService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const activeTab = ref('users');

const roles = ref([]);
const users = ref([]);
const userForm = ref({ name: '', email: '', phone: '', role: 'company_admin', password: '', status: 'active' });
const editingUserId = ref(null);

const selectedRoleKey = ref('company_admin');
const showRoleForm = ref(false);
const editingRoleKey = ref(null);
const savingRole = ref(false);
const roleForm = ref({ name: '', description: '', defaultRoute: '/admin' });

const deleteDialog = ref({ open: false, role: null, loading: false });

const roleRouteOptions = [
  { value: '/admin', label: 'Company Dashboard' },
  { value: '/super-admin', label: 'Super Admin Dashboard' },
  { value: '/call-center', label: 'Call Center' },
  { value: '/finance', label: 'Finance' },
  { value: '/support', label: 'Support' },
  { value: '/drivers', label: 'Drivers' },
  { value: '/reports', label: 'Reports' },
  { value: '/settings', label: 'Settings' },
];

const rbacModules = [
  'company_dashboard',
  'call_center',
  'drivers',
  'passengers',
  'rides',
  'deliveries',
  'finance',
  'support',
  'notifications',
  'reports',
  'settings',
  'rbac',
  'audit_logs',
];

const rbacActions = [
  'view',
  'create',
  'edit',
  'delete',
  'approve',
  'reject',
  'assign',
  'export',
  'manage_settings',
];

async function loadSecurityData() {
  const [roleList] = await Promise.all([
    settingsService.listRoles(),
  ]);
  roles.value = roleList;
  if (!roles.value.some((r) => r.key === selectedRoleKey.value)) {
    selectedRoleKey.value = roles.value[0]?.key || '';
  }
}

async function loadUsers() {
  try {
    users.value = await settingsService.listUsers();
  } catch (e) {
    users.value = [];
  }
}

async function createUser() {
  try {
    if (!userForm.value.name || !userForm.value.email || (!editingUserId.value && !userForm.value.password)) {
      toastStore.push({ title: 'Users', description: 'Name, email and password are required.', variant: 'error' });
      return;
    }
    if (editingUserId.value) {
      const payload = { ...userForm.value };
      if (!payload.password) delete payload.password;
      await settingsService.updateUser(editingUserId.value, payload);
      toastStore.push({ title: 'User updated', description: userForm.value.email, variant: 'success' });
    } else {
      await settingsService.createUser({ ...userForm.value });
      toastStore.push({ title: 'User created', description: userForm.value.email, variant: 'success' });
    }
    userForm.value = { name: '', email: '', phone: '', role: roles.value[0]?.key || 'company_admin', password: '', status: 'active' };
    editingUserId.value = null;
    await loadUsers();
  } catch (e) {
    toastStore.push({ title: 'Users', description: e?.response?.data?.message || 'Could not save user.', variant: 'error' });
  }
}

function startEditUser(u) {
  editingUserId.value = u.id;
  userForm.value = { name: u.name || '', email: u.email || '', phone: u.phone || '', role: u.role || 'company_admin', password: '', status: u.status || 'active' };
}

function cancelEditUser() {
  editingUserId.value = null;
  userForm.value = { name: '', email: '', phone: '', role: roles.value[0]?.key || 'company_admin', password: '', status: 'active' };
}

async function toggleUserStatus(u) {
  try {
    const newStatus = u.status === 'suspended' ? 'active' : 'suspended';
    await settingsService.updateUser(u.id, { status: newStatus });
    toastStore.push({ title: 'User updated', description: `${u.email} is now ${newStatus}.`, variant: 'success' });
    await loadUsers();
  } catch (e) {
    toastStore.push({ title: 'Users', description: e?.response?.data?.message || 'Could not update status.', variant: 'error' });
  }
}

function resetRoleForm() {
  editingRoleKey.value = null;
  roleForm.value = { name: '', description: '', defaultRoute: '/admin' };
  showRoleForm.value = false;
}

function openCreateRole() {
  resetRoleForm();
  showRoleForm.value = true;
}

function openEditRole(role) {
  if (!role) return;
  editingRoleKey.value = role.key;
  roleForm.value = {
    name: role.name || '',
    description: role.description || '',
    defaultRoute: role.defaultRoute || '/admin',
  };
  showRoleForm.value = true;
}

async function saveRole() {
  const name = roleForm.value.name?.trim();
  if (!name) {
    toastStore.push({ title: 'Roles', description: 'Role name is required.', variant: 'error' });
    return;
  }

  savingRole.value = true;
  try {
    if (editingRoleKey.value) {
      const updated = await settingsService.updateRole(editingRoleKey.value, {
        name,
        description: roleForm.value.description?.trim() || '',
        defaultRoute: roleForm.value.defaultRoute || '/admin',
      });
      const idx = roles.value.findIndex((r) => r.key === updated.key);
      if (idx !== -1) roles.value[idx] = updated;
      toastStore.push({ title: 'Role updated', description: `${updated.name} was saved.`, variant: 'success' });
    } else {
      const created = await settingsService.createRole({
        name,
        description: roleForm.value.description?.trim() || '',
        defaultRoute: roleForm.value.defaultRoute || '/admin',
        permissions: {},
      });
      roles.value.push(created);
      selectedRoleKey.value = created.key;
      toastStore.push({ title: 'Role created', description: `${created.name} is ready. Set its features below.`, variant: 'success' });
    }
    await authStore.syncRoles();
    resetRoleForm();
  } catch (e) {
    toastStore.push({ title: 'Roles', description: e?.response?.data?.message || e?.message || 'Could not save role.', variant: 'error' });
  } finally {
    savingRole.value = false;
  }
}

function requestDeleteRole(role) {
  if (!role) return;
  if (role.key === 'super_admin') {
    toastStore.push({ title: 'Roles', description: 'Super Admin role cannot be deleted.', variant: 'error' });
    return;
  }
  deleteDialog.value = { open: true, role, loading: false };
}

function closeDeleteDialog() {
  if (deleteDialog.value.loading) return;
  deleteDialog.value = { open: false, role: null, loading: false };
}

async function confirmDeleteRole() {
  const role = deleteDialog.value.role;
  if (!role) return;
  deleteDialog.value.loading = true;
  try {
    await settingsService.deleteRole(role.key);
    roles.value = roles.value.filter((r) => r.key !== role.key);
    if (selectedRoleKey.value === role.key) {
      selectedRoleKey.value = roles.value[0]?.key || '';
    }
    if (editingRoleKey.value === role.key) resetRoleForm();
    await authStore.syncRoles();
    toastStore.push({ title: 'Role deleted', description: `${role.name} was removed.`, variant: 'success' });
    closeDeleteDialog();
  } catch (e) {
    deleteDialog.value.loading = false;
    toastStore.push({ title: 'Roles', description: e?.response?.data?.message || e?.message || 'Could not delete role.', variant: 'error' });
  }
}

async function togglePerm(module, action) {
  if (!selectedRoleKey.value) return;
  try {
    const updated = await settingsService.togglePermission(selectedRoleKey.value, module, action);
    const idx = roles.value.findIndex((r) => r.key === updated.key);
    if (idx !== -1) roles.value[idx] = updated;
    await authStore.syncRoles();
    toastStore.push({ title: updated.name, description: `${module} · ${action}`, variant: 'info' });
  } catch (e) {
    toastStore.push({ title: 'Roles', description: e?.response?.data?.message || e?.message || 'Could not update permission.', variant: 'error' });
  }
}

onMounted(async () => {
  await loadSecurityData();
  await loadUsers();
});

watch(() => tenantStore.activeCompanyId, () => {
  void loadSecurityData();
  void loadUsers();
});
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center gap-1 rounded-xl border border-neutral-200 bg-white p-1.5 dark:border-neutral-800 dark:bg-neutral-900">
      <button
        v-for="tab in [
          { key: 'users', label: 'Company Users' },
          { key: 'roles', label: 'Roles & Permission Matrix' },
        ]"
        :key="tab.key"
        type="button"
        @click="activeTab = tab.key"
        class="rounded-lg px-3.5 py-2 text-xs font-bold transition-colors whitespace-nowrap"
        :class="activeTab === tab.key ? 'bg-neutral-950 text-amber-300 dark:bg-amber-400 dark:text-neutral-950' : 'text-neutral-800 hover:bg-neutral-100 dark:text-neutral-200 dark:hover:bg-neutral-800'"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- Users -->
    <div v-if="activeTab === 'users'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="mb-4">
        <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Company Users</h2>
        <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Create and manage dashboard users and assign roles.</p>
      </div>

      <form class="space-y-4 max-w-3xl mb-6" @submit.prevent="createUser">
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Name</label>
            <input v-model="userForm.name" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Email</label>
            <input v-model="userForm.email" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Phone</label>
            <input v-model="userForm.phone" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Role</label>
            <select v-model="userForm.role" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option v-for="r in roles" :key="r.key" :value="r.key">{{ r.name }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Password {{ editingUserId ? '(leave blank to keep)' : '' }}</label>
            <input v-model="userForm.password" type="password" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Status</label>
            <select v-model="userForm.status" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="active">Active</option>
              <option value="suspended">Suspended</option>
            </select>
          </div>
        </div>
        <div class="flex gap-2">
          <button type="submit" class="rounded-lg bg-neutral-950 px-4 py-2 text-sm font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950">{{ editingUserId ? 'Update User' : 'Create User' }}</button>
          <button v-if="editingUserId" type="button" @click="cancelEditUser" class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-bold dark:border-neutral-700">Cancel</button>
        </div>
      </form>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="border-b border-neutral-200 dark:border-neutral-800">
            <tr><th class="py-2 pr-4">Name</th><th class="py-2 pr-4">Email</th><th class="py-2 pr-4">Role</th><th class="py-2 pr-4">Status</th><th class="py-2 pr-4">Actions</th></tr>
          </thead>
          <tbody>
            <tr v-for="u in users" :key="u.id" class="border-b border-neutral-100 dark:border-neutral-800">
              <td class="py-2 pr-4">{{ u.name }}</td>
              <td class="py-2 pr-4">{{ u.email }}</td>
              <td class="py-2 pr-4">{{ roles.find((r) => r.key === u.role)?.name || u.role }}</td>
              <td class="py-2 pr-4">
                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold" :class="u.status === 'suspended' ? 'bg-rose-100 text-rose-700 dark:bg-rose-950/40 dark:text-rose-300' : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300'">
                  {{ u.status || 'active' }}
                </span>
              </td>
              <td class="py-2 pr-4 flex gap-2">
                <button type="button" @click="startEditUser(u)" class="text-amber-600 hover:underline">Edit</button>
                <button type="button" @click="toggleUserStatus(u)" class="text-blue-600 hover:underline">{{ u.status === 'suspended' ? 'Activate' : 'Suspend' }}</button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="!users.length" class="py-4 text-neutral-500 text-sm">No users yet.</p>
      </div>
    </div>

    <!-- Roles & Permissions -->
    <div v-if="activeTab === 'roles'" class="space-y-6">
      <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Roles &amp; Permission Matrix</h2>
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Create roles manually (e.g. Accountant, Super Admin, Call Center), edit role names, and control feature permissions.</p>
          </div>
          <button
            type="button"
            @click="showRoleForm ? resetRoleForm() : openCreateRole()"
            class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950"
          >
            {{ showRoleForm && !editingRoleKey ? 'Close' : 'Add Role' }}
          </button>
        </div>

        <div class="mt-5 grid gap-6 lg:grid-cols-[320px_minmax(0,1fr)]">
          <div class="space-y-2">
            <div class="text-[11px] font-bold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Roles</div>
            <div class="space-y-2">
              <button
                v-for="r in roles"
                :key="r.key"
                type="button"
                @click="selectedRoleKey = r.key"
                class="w-full rounded-lg border px-3 py-2.5 text-left transition-colors"
                :class="selectedRoleKey === r.key ? 'border-amber-400 bg-amber-50 dark:border-amber-500/60 dark:bg-amber-500/10' : 'border-neutral-200 bg-neutral-50 hover:bg-neutral-100 dark:border-neutral-800 dark:bg-neutral-950 dark:hover:bg-neutral-800'"
              >
                <div class="flex items-center justify-between gap-2">
                  <span class="text-sm font-semibold text-neutral-950 dark:text-white">{{ r.name }}</span>
                  <span v-if="r.isSystem" class="rounded-full bg-neutral-200 px-2 py-0.5 text-[10px] font-semibold text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300">System</span>
                </div>
                <div class="mt-0.5 font-mono text-[10px] text-neutral-500 dark:text-neutral-400">{{ r.key }}</div>
              </button>
              <p v-if="!roles.length" class="rounded-lg border border-dashed border-neutral-300 px-3 py-4 text-xs text-neutral-500 dark:border-neutral-700 dark:text-neutral-400">No roles found.</p>
            </div>
          </div>

          <div class="space-y-4">
            <div class="rounded-lg border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950">
              <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <div class="text-[11px] font-bold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
                    {{ editingRoleKey ? 'Edit role' : (showRoleForm ? 'New role' : 'Selected role') }}
                  </div>
                  <div v-if="!showRoleForm" class="mt-1 text-sm font-semibold text-neutral-950 dark:text-white">
                    {{ roles.find((r) => r.key === selectedRoleKey)?.name || 'Select a role' }}
                  </div>
                  <div v-if="!showRoleForm && roles.find((r) => r.key === selectedRoleKey)?.description" class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">
                    {{ roles.find((r) => r.key === selectedRoleKey)?.description }}
                  </div>
                </div>
                <div v-if="!showRoleForm" class="flex flex-wrap gap-2">
                  <button type="button" :disabled="!selectedRoleKey" @click="openEditRole(roles.find((r) => r.key === selectedRoleKey))" class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 disabled:opacity-50 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800">Edit Role</button>
                  <button type="button" :disabled="!selectedRoleKey || selectedRoleKey === 'super_admin'" @click="requestDeleteRole(roles.find((r) => r.key === selectedRoleKey))" class="rounded-lg border border-rose-200 px-3 py-2 text-xs font-bold text-rose-700 hover:bg-rose-50 disabled:opacity-50 dark:border-rose-900/60 dark:text-rose-300 dark:hover:bg-rose-950/30">Delete Role</button>
                </div>
              </div>

              <form v-if="showRoleForm" class="mt-4 space-y-4" @submit.prevent="saveRole">
                <div class="grid gap-4 sm:grid-cols-2">
                  <div>
                    <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Role name <span class="text-rose-500">*</span></label>
                    <input v-model="roleForm.name" type="text" placeholder="e.g. Accountant, Call Center" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
                  </div>
                  <div>
                    <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Default landing page</label>
                    <select v-model="roleForm.defaultRoute" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
                      <option v-for="opt in roleRouteOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                    </select>
                  </div>
                  <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Description</label>
                    <input v-model="roleForm.description" type="text" placeholder="What this role can do" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
                  </div>
                </div>
                <div class="flex flex-wrap gap-2">
                  <button type="submit" :disabled="savingRole" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
                    {{ savingRole ? 'Saving...' : (editingRoleKey ? 'Save Changes' : 'Create Role') }}
                  </button>
                  <button type="button" @click="resetRoleForm" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 dark:border-neutral-700 dark:text-white">Cancel</button>
                </div>
                <p v-if="!editingRoleKey" class="text-[11px] text-neutral-500 dark:text-neutral-400">After creating the role, use the feature matrix below to grant permissions.</p>
              </form>

              <div v-else class="mt-3 flex flex-wrap gap-3 text-[11px] text-neutral-500 dark:text-neutral-400">
                <span><span class="font-semibold text-neutral-700 dark:text-neutral-300">Key:</span> <span class="font-mono">{{ roles.find((r) => r.key === selectedRoleKey)?.key || '—' }}</span></span>
                <span><span class="font-semibold text-neutral-700 dark:text-neutral-300">Default route:</span> <span class="font-mono">{{ roles.find((r) => r.key === selectedRoleKey)?.defaultRoute || '—' }}</span></span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex flex-wrap items-center justify-between gap-4 mb-4">
          <div>
            <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Role Features / Permissions</h3>
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
              {{ selectedRoleKey === 'super_admin' ? 'Super Admin has full access and is locked.' : 'Toggle features for the selected role. Changes save automatically.' }}
            </p>
          </div>
          <select v-model="selectedRoleKey" class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs font-bold text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
            <option v-for="r in roles" :key="r.key" :value="r.key">{{ r.name }}</option>
          </select>
        </div>

        <div class="overflow-x-auto overscroll-x-contain">
          <table class="w-full border-collapse text-left text-xs">
            <thead>
              <tr class="border-b border-neutral-200 text-neutral-800 dark:border-neutral-800 dark:text-neutral-100">
                <th class="py-2.5 pr-4 font-bold">Module / Feature</th>
                <th v-for="act in rbacActions" :key="act" class="px-2 py-2.5 text-center font-bold capitalize">{{ act.replace('_', ' ') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
              <tr v-for="mod in rbacModules" :key="mod">
                <td class="py-2.5 pr-4 font-semibold capitalize text-neutral-950 dark:text-white">{{ mod.replace(/_/g, ' ') }}</td>
                <td v-for="act in rbacActions" :key="act" class="px-2 py-2.5 text-center">
                  <input
                    type="checkbox"
                    :disabled="selectedRoleKey === 'super_admin'"
                    :checked="Boolean(roles.find((r) => r.key === selectedRoleKey)?.permissions?.[mod]?.includes(act))"
                    @change="togglePerm(mod, act)"
                    class="rounded border-neutral-400 text-amber-600 focus:ring-amber-500"
                  />
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Delete role confirmation dialog -->
    <div v-if="deleteDialog.open" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
      <div class="absolute inset-0 bg-black/50" @click="closeDeleteDialog"></div>
      <div class="relative w-full max-w-md rounded-2xl border border-neutral-200 bg-white p-6 shadow-2xl dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-start gap-3">
          <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-rose-100 text-rose-700 dark:bg-rose-950/50 dark:text-rose-300">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/></svg>
          </div>
          <div>
            <h3 class="text-base font-bold text-neutral-950 dark:text-white">Delete role?</h3>
            <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-300">
              You are about to delete <span class="font-semibold text-neutral-950 dark:text-white">{{ deleteDialog.role?.name }}</span>
              <span class="font-mono text-xs text-neutral-500"> ({{ deleteDialog.role?.key }})</span>.
              This action cannot be undone.
            </p>
            <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">Users assigned to this role must be reassigned before deletion.</p>
          </div>
        </div>
        <div class="mt-6 flex justify-end gap-2">
          <button type="button" :disabled="deleteDialog.loading" @click="closeDeleteDialog" class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-semibold text-neutral-900 hover:bg-neutral-100 disabled:opacity-50 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800">Cancel</button>
          <button type="button" :disabled="deleteDialog.loading" @click="confirmDeleteRole" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-60">
            {{ deleteDialog.loading ? 'Deleting...' : 'Delete Role' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
