<script setup>
import { computed, onMounted, ref, watch } from 'vue';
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

const assignableRoles = computed(() => roles.value.filter((r) => r.key !== 'super_admin'));
const visibleUsers = computed(() => users.value.filter((u) => u.role !== 'super_admin'));

function makeUsernamePreview(name) {
  const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
  const clean = (v) => String(v || '').toLowerCase().replace(/[^a-z0-9]/g, '');
  const first = clean(parts[0] || 'user');
  const last = clean(parts[parts.length - 1] || first);
  if (!last || last === first) return `Yeha-${first || 'user'}`;
  return `Yeha-${first}.${last}`;
}
const usernamePreview = computed(() => makeUsernamePreview(userForm.value.name));

const selectedRoleKey = ref('company_admin');
const showRoleForm = ref(false);
const editingRoleKey = ref(null);
const savingRole = ref(false);
const roleForm = ref({ name: '' });

const deleteDialog = ref({ open: false, role: null, loading: false });

const rbacModules = [
  'company_dashboard',
  'call_center',
  'drivers',
  'passengers',
  'employers',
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
  resetPermissionDraft();
  const selectable = roles.value.filter((r) => r.key !== 'super_admin');
  if (!selectable.some((r) => r.key === selectedRoleKey.value)) {
    selectedRoleKey.value = selectable[0]?.key || '';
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
    userForm.value = { name: '', email: '', phone: '', role: (assignableRoles.value[0]?.key || 'company_admin'), password: '', status: 'active' };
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
  userForm.value = { name: '', email: '', phone: '', role: (assignableRoles.value[0]?.key || 'company_admin'), password: '', status: 'active' };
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
  roleForm.value = { name: '' };
  showRoleForm.value = false;
}

function openCreateRole() {
  resetRoleForm();
  showRoleForm.value = true;
}

function openEditRole(role) {
  if (!role) return;
  editingRoleKey.value = role.key;
  roleForm.value = { name: role.name || '' };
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
      const updated = await settingsService.updateRole(editingRoleKey.value, { name });
      const idx = roles.value.findIndex((r) => r.key === updated.key);
      if (idx !== -1) roles.value[idx] = updated;
      toastStore.push({ title: 'Role updated', description: `${updated.name} was saved.`, variant: 'success' });
    } else {
      const created = await settingsService.createRole({
        name,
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

function closeDeleteDialog(force = false) {
  if (deleteDialog.value.loading && !force) return;
  deleteDialog.value = { open: false, role: null, loading: false };
}

async function confirmDeleteRole() {
  const role = deleteDialog.value.role;
  if (!role || deleteDialog.value.loading) return;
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
    closeDeleteDialog(true);
  } catch (e) {
    deleteDialog.value.loading = false;
    toastStore.push({ title: 'Roles', description: e?.response?.data?.message || e?.message || 'Could not delete role.', variant: 'error' });
  }
}

const selectedRole = computed(() => roles.value.find((r) => r.key === selectedRoleKey.value) || null);
const permissionDraft = ref({});
const savingPermissions = ref(false);

function normalizeDraft(permissions) {
  const clean = {};
  for (const mod of rbacModules) {
    const allowed = Array.isArray(permissions?.[mod]) ? permissions[mod] : [];
    clean[mod] = rbacActions.filter((act) => allowed.includes(act));
  }
  // Preserve any custom module keys coming from the API.
  for (const [mod, acts] of Object.entries(permissions || {})) {
    if (!rbacModules.includes(mod) && Array.isArray(acts)) {
      clean[mod] = [...new Set(acts.filter((a) => typeof a === 'string'))];
    }
  }
  return clean;
}

function resetPermissionDraft() {
  permissionDraft.value = normalizeDraft(selectedRole.value?.permissions || {});
}

const hasUnsavedPermissions = computed(() => {
  const saved = normalizeDraft(selectedRole.value?.permissions || {});
  const draft = permissionDraft.value;
  const keys = new Set([...Object.keys(saved), ...Object.keys(draft)]);
  for (const key of keys) {
    const a = saved[key] || [];
    const b = draft[key] || [];
    if (a.length !== b.length || a.some((v) => !b.includes(v))) return true;
  }
  return false;
});

const enabledPermissionCount = computed(() =>
  Object.values(permissionDraft.value).reduce((sum, acts) => sum + acts.length, 0)
);
const maxPermissionCount = rbacModules.length * rbacActions.length;

function isAllowed(module, action) {
  return (permissionDraft.value[module] || []).includes(action);
}

function setPermission(module, action, allowed) {
  if (selectedRoleKey.value === 'super_admin') return;
  const current = permissionDraft.value[module] || [];
  permissionDraft.value = {
    ...permissionDraft.value,
    [module]: allowed
      ? [...new Set([...current, action])]
      : current.filter((a) => a !== action),
  };
}

function setModulePermissions(module, allowed) {
  if (selectedRoleKey.value === 'super_admin') return;
  permissionDraft.value = {
    ...permissionDraft.value,
    [module]: allowed ? [...rbacActions] : [],
  };
}

function setAllPermissions(allowed) {
  if (selectedRoleKey.value === 'super_admin') return;
  const next = {};
  for (const mod of rbacModules) next[mod] = allowed ? [...rbacActions] : [];
  permissionDraft.value = next;
}

async function savePermissions() {
  if (!selectedRoleKey.value || selectedRoleKey.value === 'super_admin') return;
  if (!hasUnsavedPermissions.value) {
    toastStore.push({ title: 'Permissions', description: 'No changes to save.', variant: 'info' });
    return;
  }
  savingPermissions.value = true;
  try {
    const payload = {};
    for (const [mod, acts] of Object.entries(permissionDraft.value)) {
      if (acts.length) payload[mod] = acts;
    }
    const updated = await settingsService.updateRole(selectedRoleKey.value, { permissions: payload });
    const idx = roles.value.findIndex((r) => r.key === updated.key);
    if (idx !== -1) roles.value[idx] = updated;
    resetPermissionDraft();
    await authStore.syncRoles();
    toastStore.push({ title: 'Permissions saved', description: `${updated.name || selectedRoleKey.value} features updated.`, variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Permissions', description: e?.response?.data?.message || e?.message || 'Could not save permissions.', variant: 'error' });
  } finally {
    savingPermissions.value = false;
  }
}

let revertSelection = false;
watch(selectedRoleKey, (next, prev) => {
  if (revertSelection) {
    revertSelection = false;
    return;
  }
  if (prev && hasUnsavedPermissions.value && next !== prev) {
    const discard = window.confirm('You have unsaved permission changes for this role. Discard them?');
    if (!discard) {
      revertSelection = true;
      selectedRoleKey.value = prev;
      return;
    }
  }
  resetPermissionDraft();
});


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
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Username (auto)</label>
            <input :value="editingUserId ? (users.find(u => u.id === editingUserId)?.username || usernamePreview) : usernamePreview" type="text" disabled class="mt-1 w-full rounded-lg border border-neutral-200 bg-neutral-100 px-3 py-2 text-sm text-neutral-700 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-300" />
            <p class="mt-1 text-[11px] text-neutral-500 dark:text-neutral-400">Generated as <span class="font-semibold">Yeha-firstname.lastname</span>. Use this for login.</p>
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
              <option v-for="r in assignableRoles" :key="r.key" :value="r.key">{{ r.name }}</option>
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
            <tr><th class="py-2 pr-4">Name</th><th class="py-2 pr-4">Username</th><th class="py-2 pr-4">Email</th><th class="py-2 pr-4">Role</th><th class="py-2 pr-4">Status</th><th class="py-2 pr-4">Actions</th></tr>
          </thead>
          <tbody>
            <tr v-for="u in visibleUsers" :key="u.id" class="border-b border-neutral-100 dark:border-neutral-800">
              <td class="py-2 pr-4">{{ u.name }}</td>
              <td class="py-2 pr-4 font-medium text-neutral-900 dark:text-neutral-100">{{ u.username || '-' }}</td>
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
        <p v-if="!visibleUsers.length" class="py-4 text-neutral-500 text-sm">No users yet.</p>
      </div>
    </div>

    <!-- Roles & Permissions -->
    <div v-if="activeTab === 'roles'" class="space-y-6">
      <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
        <div>
          <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Roles &amp; Permission Matrix</h2>
          <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Create roles manually (e.g. Accountant, Call Center), edit role names, and control feature permissions. Super admin is managed from environment configuration.</p>
        </div>

        <div class="mt-5 grid gap-6 lg:grid-cols-[320px_minmax(0,1fr)]">
          <div class="space-y-3">
            <div class="flex items-center justify-between gap-2">
              <div class="text-[11px] font-bold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Roles</div>
              <button
                type="button"
                @click="showRoleForm && !editingRoleKey ? resetRoleForm() : openCreateRole()"
                class="rounded-lg bg-neutral-950 px-3 py-1.5 text-[11px] font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950"
              >
                {{ showRoleForm && !editingRoleKey ? 'Close' : 'Add Role' }}
              </button>
            </div>

            <div v-if="showRoleForm && !editingRoleKey" class="rounded-lg border border-neutral-200 bg-neutral-50 p-3 dark:border-neutral-800 dark:bg-neutral-950">
              <form class="space-y-3" @submit.prevent="saveRole">
                <div>
                  <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Role name <span class="text-rose-500">*</span></label>
                  <input v-model="roleForm.name" type="text" placeholder="e.g. Accountant, Call Center" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
                </div>
                <div class="flex flex-wrap gap-2">
                  <button type="submit" :disabled="savingRole" class="rounded-lg bg-neutral-950 px-3 py-2 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
                    {{ savingRole ? 'Saving...' : 'Create Role' }}
                  </button>
                  <button type="button" @click="resetRoleForm" class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-bold text-neutral-900 dark:border-neutral-700 dark:text-white">Cancel</button>
                </div>
              </form>
            </div>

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
                    {{ editingRoleKey ? 'Edit role' : 'Selected role' }}
                  </div>
                  <div v-if="!editingRoleKey" class="mt-1 text-sm font-semibold text-neutral-950 dark:text-white">
                    {{ roles.find((r) => r.key === selectedRoleKey)?.name || 'Select a role' }}
                  </div>
                </div>
                <div v-if="!editingRoleKey" class="flex flex-wrap gap-2">
                  <button type="button" :disabled="!selectedRoleKey" @click="openEditRole(roles.find((r) => r.key === selectedRoleKey))" class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 disabled:opacity-50 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800">Edit Role</button>
                  <button type="button" :disabled="!selectedRoleKey || selectedRoleKey === 'super_admin'" @click="requestDeleteRole(roles.find((r) => r.key === selectedRoleKey))" class="rounded-lg border border-rose-200 px-3 py-2 text-xs font-bold text-rose-700 hover:bg-rose-50 disabled:opacity-50 dark:border-rose-900/60 dark:text-rose-300 dark:hover:bg-rose-950/30">Delete Role</button>
                </div>
              </div>

              <form v-if="editingRoleKey" class="mt-4 space-y-4" @submit.prevent="saveRole">
                <div>
                  <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Role name <span class="text-rose-500">*</span></label>
                  <input v-model="roleForm.name" type="text" placeholder="e.g. Accountant, Call Center" class="mt-1 w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
                </div>
                <div class="flex flex-wrap gap-2">
                  <button type="submit" :disabled="savingRole" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
                    {{ savingRole ? 'Saving...' : 'Save Changes' }}
                  </button>
                  <button type="button" @click="resetRoleForm" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 dark:border-neutral-700 dark:text-white">Cancel</button>
                </div>
              </form>

              <div v-else class="mt-3 flex flex-wrap gap-3 text-[11px] text-neutral-500 dark:text-neutral-400">
                <span><span class="font-semibold text-neutral-700 dark:text-neutral-300">Key:</span> <span class="font-mono">{{ roles.find((r) => r.key === selectedRoleKey)?.key || '—' }}</span></span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex flex-wrap items-center justify-between gap-4 mb-4">
          <div>
            <div class="flex flex-wrap items-center gap-2">
              <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Role Features / Permissions</h3>
              <span
                v-if="selectedRoleKey !== 'super_admin'"
                class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                :class="hasUnsavedPermissions
                  ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'
                  : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300'"
              >
                {{ hasUnsavedPermissions ? 'Unsaved changes' : 'Saved' }}
              </span>
              <span v-else class="rounded-full bg-neutral-200 px-2 py-0.5 text-[10px] font-bold text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300">Locked</span>
            </div>
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
              {{ selectedRoleKey === 'super_admin'
                ? 'Super Admin has full access and is locked.'
                : 'Toggle features for the selected role, then click Save Permissions to apply.' }}
            </p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <select v-model="selectedRoleKey" class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs font-bold text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option v-for="r in roles" :key="r.key" :value="r.key">{{ r.name }}</option>
            </select>
          </div>
        </div>

        <!-- Permission toolbar -->
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2.5 dark:border-neutral-800 dark:bg-neutral-950">
          <div class="flex flex-wrap items-center gap-2">
            <button
              type="button"
              :disabled="selectedRoleKey === 'super_admin' || savingPermissions"
              @click="setAllPermissions(true)"
              class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-[11px] font-bold text-emerald-800 hover:bg-emerald-100 disabled:opacity-50 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300 dark:hover:bg-emerald-950/60"
            >Select all</button>
            <button
              type="button"
              :disabled="selectedRoleKey === 'super_admin' || savingPermissions"
              @click="setAllPermissions(false)"
              class="rounded-lg border border-neutral-300 bg-white px-3 py-1.5 text-[11px] font-bold text-neutral-700 hover:bg-neutral-100 disabled:opacity-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:bg-neutral-800"
            >Clear all</button>
            <span class="text-[11px] text-neutral-500 dark:text-neutral-400">
              <span class="font-semibold text-neutral-800 dark:text-neutral-200">{{ enabledPermissionCount }}</span> / {{ maxPermissionCount }} enabled
            </span>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <button
              v-if="hasUnsavedPermissions && selectedRoleKey !== 'super_admin'"
              type="button"
              :disabled="savingPermissions"
              @click="resetPermissionDraft"
              class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 disabled:opacity-50 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800"
            >Discard</button>
            <button
              type="button"
              :disabled="selectedRoleKey === 'super_admin' || savingPermissions || !hasUnsavedPermissions"
              @click="savePermissions"
              class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 hover:bg-neutral-800 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300"
            >
              <span v-if="savingPermissions" class="h-3 w-3 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
              {{ savingPermissions ? 'Saving...' : 'Save Permissions' }}
            </button>
          </div>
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
              <tr v-for="mod in rbacModules" :key="mod" class="hover:bg-emerald-50/40 dark:hover:bg-emerald-950/20">
                <td class="py-2.5 pr-4">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold capitalize text-neutral-950 dark:text-white">{{ mod.replace(/_/g, ' ') }}</span>
                    <span v-if="selectedRoleKey !== 'super_admin'" class="inline-flex gap-1">
                      <button type="button" :disabled="savingPermissions" @click="setModulePermissions(mod, true)" class="text-[10px] font-bold text-emerald-700 hover:underline disabled:opacity-50 dark:text-emerald-400">All</button>
                      <span class="text-neutral-300 dark:text-neutral-700">/</span>
                      <button type="button" :disabled="savingPermissions" @click="setModulePermissions(mod, false)" class="text-[10px] font-bold text-neutral-500 hover:underline disabled:opacity-50">None</button>
                    </span>
                  </div>
                </td>
                <td v-for="act in rbacActions" :key="act" class="px-2 py-2.5 text-center">
                  <input
                    type="checkbox"
                    :disabled="selectedRoleKey === 'super_admin' || savingPermissions"
                    :checked="isAllowed(mod, act)"
                    @change="setPermission(mod, act, $event.target.checked)"
                    class="h-4 w-4 cursor-pointer rounded border-neutral-400 accent-emerald-600 focus:ring-emerald-500 disabled:cursor-not-allowed disabled:opacity-60"
                  />
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-neutral-200 pt-4 dark:border-neutral-800">
          <span class="text-[11px] text-neutral-500 dark:text-neutral-400">
            {{ hasUnsavedPermissions ? 'You have unsaved changes. Click Save Permissions to apply.' : 'All permissions are up to date.' }}
          </span>
          <div class="flex flex-wrap gap-2">
            <button
              v-if="hasUnsavedPermissions && selectedRoleKey !== 'super_admin'"
              type="button"
              :disabled="savingPermissions"
              @click="resetPermissionDraft"
              class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 disabled:opacity-50 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800"
            >Discard</button>
            <button
              type="button"
              :disabled="selectedRoleKey === 'super_admin' || savingPermissions || !hasUnsavedPermissions"
              @click="savePermissions"
              class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 hover:bg-neutral-800 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300"
            >
              {{ savingPermissions ? 'Saving...' : 'Save Permissions' }}
            </button>
          </div>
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
