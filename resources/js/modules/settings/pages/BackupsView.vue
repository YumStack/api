<template>
  <div class="space-y-6">
    <div class="flex flex-wrap justify-between items-center gap-3">
      <h1 class="text-2xl font-bold text-gray-900">Database &amp; Google Drive Backups</h1>
      <button
        @click="triggerBackup"
        :disabled="loading"
        class="bg-blue-600 hover:bg-blue-700 disabled:opacity-60 text-white px-4 py-2 rounded-md font-medium text-sm flex items-center gap-2"
      >
        <span v-if="loading">Creating backup...</span>
        <span v-else>Manual Backup Now</span>
      </button>
    </div>

    <div
      v-if="notice"
      :class="notice.type === 'error' ? 'bg-red-50 text-red-800 border-red-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
      class="rounded-lg border px-4 py-3 text-sm"
    >
      {{ notice.text }}
    </div>

    <!-- Google OAuth Status -->
    <div class="bg-white p-6 rounded-lg shadow-sm border border-gray-200 flex flex-wrap justify-between items-center gap-4">
      <div class="flex-1 min-w-[240px]">
        <h2 class="text-lg font-semibold text-gray-800">Google Drive Connection</h2>
        <p class="text-sm mt-1" :class="google.connected ? 'text-emerald-700' : 'text-red-600'">
          <span v-if="google.connected">
            Connected{{ google.account ? ` as ${google.account}` : '' }}. Backups upload to Google Drive automatically.
          </span>
          <span v-else-if="!google.configured">
            Google Drive OAuth is not configured on the server (GOOGLE_DRIVE_CLIENT_ID / GOOGLE_DRIVE_CLIENT_SECRET).
          </span>
          <span v-else-if="google.missing_tables?.length">
            Backup database tables are missing ({{ google.missing_tables.join(', ') }}). Run "php artisan migrate --force" on the server.
          </span>
          <span v-else-if="google.token_saved && !google.connected">
            Google authorization expired or cannot refresh. Reconnect Google Drive.
          </span>
          <span v-else>Not connected. Connect Google Drive before running backups.</span>
        </p>
      </div>
      <a
        :href="google.auth_url || '/google-drive/auth'"
        target="_blank"
        rel="noopener"
        class="bg-gray-800 text-white px-4 py-2 rounded-md text-sm font-medium"
      >
        {{ google.connected ? 'Reconnect Google Drive' : 'Connect Google Drive' }}
      </a>
    </div>

    <!-- Settings Card -->
    <div class="bg-white p-6 rounded-lg shadow-sm border border-gray-200">
      <h2 class="text-lg font-semibold text-gray-800 mb-4">Backup Settings</h2>
      <form @submit.prevent="saveSettings" class="space-y-4">
        <div class="flex items-center gap-4">
          <label class="font-medium text-gray-700">Automatic Backup:</label>
          <input type="checkbox" v-model="settings.is_enabled" class="h-4 w-4 text-blue-600 rounded">
          <span class="text-sm text-gray-500">{{ settings.is_enabled ? 'Enabled' : 'Disabled' }}</span>
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700">Backup Frequency:</label>
          <select v-model="settings.frequency" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-2 border">
            <option value="everyTwoMinutes">Every 2 Minutes (Testing)</option>
            <option value="everyMinute">Every 1 Minute (Testing)</option>
            <option value="hourly">Hourly</option>
            <option value="daily">One Day / Once a Day (2:00 AM)</option>
            <option value="weekly">Weekly (Sunday 2:00 AM)</option>
          </select>
          <p class="text-xs text-gray-500 mt-1">
            Automatic backups run only when Automatic Backup is enabled.
          </p>
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700">SQL Backup Compression:</label>
          <select v-model="settings.compression" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-2 border">
            <option value="gz">High Compression (.sql.gz, gzip level 9) - Recommended</option>
            <option value="sql">Uncompressed SQL (.sql, larger file)</option>
          </select>
          <p class="text-xs text-gray-500 mt-1">
            High compression reduces Google Drive upload size by up to 85-90%. Restore downloads are decompressed automatically; downloads can be imported directly into phpMyAdmin.
          </p>
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700">Retention Count (Max Keep):</label>
          <input type="number" v-model.number="settings.retention_count" min="1" max="50" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-2 border">
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700">Google Drive Folder ID (Optional):</label>
          <input type="text" v-model="settings.backup_folder_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-2 border" placeholder="Leave blank for Drive root">
        </div>

        <button type="submit" :disabled="saving" class="bg-green-600 disabled:opacity-60 text-white px-4 py-2 rounded-md font-medium text-sm">
          {{ saving ? 'Saving...' : 'Save Configuration' }}
        </button>
      </form>
    </div>

    <!-- History Table -->
    <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
      <div class="px-6 py-4 border-b border-gray-200">
        <h2 class="text-lg font-semibold text-gray-800">Backup History</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-50">
            <tr>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Filename</th>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Size</th>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Date</th>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-200">
            <tr v-if="!history.length">
              <td colspan="5" class="px-6 py-6 text-sm text-gray-500 text-center">No backups yet. Click "Manual Backup Now" to create your first backup.</td>
            </tr>
            <tr v-for="item in history" :key="item.id">
              <td class="px-6 py-4 text-sm font-mono text-gray-700">
                {{ item.filename }}
                <div v-if="item.error_message" class="text-xs text-red-600 font-sans mt-1">{{ item.error_message }}</div>
              </td>
              <td class="px-6 py-4 text-sm text-gray-500">{{ (Number(item.size_bytes || 0) / 1024 / 1024).toFixed(2) }} MB</td>
              <td class="px-6 py-4 text-sm">
                <span :class="item.status === 'success' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'" class="px-2 py-1 rounded-full text-xs font-semibold">
                  {{ item.status }}
                </span>
              </td>
              <td class="px-6 py-4 text-sm text-gray-500">{{ formatDate(item.created_at) }}</td>
              <td class="px-6 py-4 whitespace-nowrap">
                <button
                  v-if="item.status === 'success'"
                  @click="restoreBackup(item.id, item.filename)"
                  :disabled="restoringId === item.id"
                  class="text-yellow-700 text-sm hover:underline mr-3 disabled:opacity-50"
                  title="Restore this backup"
                >
                  {{ restoringId === item.id ? 'Restoring...' : 'Restore' }}
                </button>
                <button
                  v-if="item.status === 'success'"
                  @click="downloadBackup(item.id)"
                  class="text-blue-600 text-sm hover:underline mr-3"
                  title="Download"
                >
                  Download
                </button>
                <button
                  @click="deleteBackup(item.id)"
                  class="text-red-600 text-sm hover:underline"
                  title="Delete"
                >
                  Delete
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Restore History Table -->
    <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden mt-6">
      <div class="px-6 py-4 border-b border-gray-200">
        <h2 class="text-lg font-semibold text-gray-800">Restore History</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-50">
            <tr>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Backup Filename</th>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Result</th>
              <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Date</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-200">
            <tr v-if="!restoreHistory.length">
              <td colspan="3" class="px-6 py-6 text-sm text-gray-500 text-center">No restores recorded.</td>
            </tr>
            <tr v-for="item in restoreHistory" :key="item.id">
              <td class="px-6 py-4 text-sm font-mono text-gray-700">{{ item.filename }}</td>
              <td class="px-6 py-4 text-sm">
                <span :class="item.status === 'success' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'" class="px-2 py-1 rounded-full text-xs font-semibold">
                  {{ item.status }}
                </span>
                <div v-if="item.error_message" class="text-xs text-red-600 mt-1">{{ item.error_message }}</div>
              </td>
              <td class="px-6 py-4 text-sm text-gray-500">{{ formatDate(item.restored_at || item.created_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { httpClient } from '@/services/api'
import { useToastStore } from '@/stores/toast'

const toast = useToastStore()

const history = ref([])
const restoreHistory = ref([])
const google = ref({
  connected: false,
  configured: true,
  account: null,
  auth_url: '/google-drive/auth',
  missing_tables: [],
  token_saved: false
})
const settings = ref({
  is_enabled: true,
  frequency: 'hourly',
  retention_count: 3,
  compression: 'gz',
  backup_folder_id: ''
})
const loading = ref(false)
const saving = ref(false)
const restoringId = ref(null)
const notice = ref(null)

function formatDate(value) {
  if (!value) return ''
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? String(value) : d.toLocaleString()
}

function errorMessage(err) {
  return err?.response?.data?.error || err?.response?.data?.message || err?.message || 'Request failed'
}

const fetchData = async () => {
  try {
    const { data } = await httpClient.get('/admin/backups')
    history.value = data.history?.data || []
    restoreHistory.value = data.restore_history?.data || []
    if (data.settings) {
      settings.value = {
        ...settings.value,
        ...data.settings,
        compression: data.settings.compression || 'gz',
        backup_folder_id: data.settings.backup_folder_id || ''
      }
    }
    if (data.google) google.value = data.google
  } catch (err) {
    notice.value = { type: 'error', text: 'Could not load backup data: ' + errorMessage(err) }
  }
}

const saveSettings = async () => {
  saving.value = true
  notice.value = null
  try {
    const { data } = await httpClient.put('/admin/backups/settings', settings.value)
    settings.value = { ...settings.value, ...data.data }
    toast.success('Settings saved successfully!')
    notice.value = { type: 'success', text: 'Backup settings saved.' }
  } catch (err) {
    notice.value = { type: 'error', text: 'Could not save settings: ' + errorMessage(err) }
  } finally {
    saving.value = false
  }
}

const triggerBackup = async () => {
  loading.value = true
  notice.value = null
  try {
    const { data } = await httpClient.post('/admin/backups/trigger')
    notice.value = { type: 'success', text: data.message || 'Backup completed successfully!' }
    toast.success('Backup completed!', data.data?.filename || '')
    await fetchData()
  } catch (err) {
    const msg = errorMessage(err)
    notice.value = { type: 'error', text: 'Backup failed: ' + msg }
    toast.error('Backup failed', msg)
  } finally {
    loading.value = false
  }
}

const downloadBackup = async (id) => {
  try {
    const response = await httpClient.get(`/admin/backups/download/${id}`, { responseType: 'blob' })
    const disposition = response.headers['content-disposition'] || ''
    const match = disposition.match(/filename="?([^";]+)"?/i)
    const filename = match ? match[1] : `yeha_ride_backup_${id}.${settings.value.compression === 'sql' ? 'sql' : 'sql.gz'}`
    const url = URL.createObjectURL(new Blob([response.data]))
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (err) {
    notice.value = { type: 'error', text: 'Download failed: ' + errorMessage(err) }
  }
}

const deleteBackup = async (id) => {
  if (!confirm('Are you sure you want to permanently delete this backup?')) return
  try {
    const { data } = await httpClient.delete(`/admin/backups/delete/${id}`)
    toast.success(data.message || 'Backup deleted')
    await fetchData()
  } catch (err) {
    notice.value = { type: 'error', text: 'Delete failed: ' + errorMessage(err) }
  }
}

const restoreBackup = async (id, filename) => {
  if (!confirm(`Restore database from ${filename}? A safety backup will be created first.`)) return
  restoringId.value = id
  notice.value = null
  try {
    const { data } = await httpClient.post(`/admin/backups/restore/${id}`)
    notice.value = { type: 'success', text: data.message || 'Database restored successfully.' }
    toast.success('Restore completed')
    await fetchData()
  } catch (err) {
    const msg = errorMessage(err)
    notice.value = { type: 'error', text: 'Restore failed: ' + msg }
    toast.error('Restore failed', msg)
  } finally {
    restoringId.value = null
  }
}

onMounted(async () => {
  const googleResult = new URLSearchParams(window.location.search).get('google')
  await fetchData()
  if (googleResult === 'connected') {
    await fetchData()
    notice.value = google.value.connected
      ? { type: 'success', text: 'Google Drive connected successfully. You can now run backups.' }
      : { type: 'error', text: 'Sign-in completed, but Google Drive is not ready yet. Check the connection status and server setup above.' }
    window.history.replaceState({}, '', '/settings/backups')
  } else if (googleResult === 'reconnect') {
    notice.value = { type: 'error', text: 'Google did not return a refresh token. Remove sebrisat.com from your Google account permissions and reconnect.' }
    window.history.replaceState({}, '', '/settings/backups')
  }
})
</script>
