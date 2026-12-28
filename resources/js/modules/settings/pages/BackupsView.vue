<template>
  <div class="space-y-6">
    <div class="flex justify-between items-center">
      <h1 class="text-2xl font-bold text-gray-900">Database & Google Drive Backups</h1>
      <button
        @click="triggerBackup"
        :disabled="loading"
        class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-md font-medium text-sm flex items-center gap-2"
      >
        <span v-if="loading">Processing...</span>
        <span v-else>Manual Backup Now</span>
      </button>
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
            <option value="daily">Daily (2:00 AM)</option>
          </select>
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700">Retention Count (Max Keep):</label>
          <input type="number" v-model="settings.retention_count" min="1" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-2 border">
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700">Google Drive Folder ID (Optional):</label>
          <input type="text" v-model="settings.backup_folder_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-2 border" placeholder="Enter folder ID">
        </div>

        <button type="submit" class="bg-green-600 text-white px-4 py-2 rounded-md font-medium text-sm">
          Save Configuration
        </button>
      </form>
    </div>

    <!-- Google OAuth Status -->
    <div class="bg-white p-6 rounded-lg shadow-sm border border-gray-200 flex justify-between items-center">
      <div>
        <h2 class="text-lg font-semibold text-gray-800">Google Drive Connection</h2>
        <p class="text-sm text-gray-500">Required to store remote cloud backups.</p>
      </div>
      <a href="/google-drive/auth" target="_blank" class="bg-gray-800 text-white px-4 py-2 rounded-md text-sm font-medium">
        Connect / Reconnect Google Drive
      </a>
    </div>

    <!-- History Table -->
    <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
      <div class="px-6 py-4 border-b border-gray-200">
        <h2 class="text-lg font-semibold text-gray-800">Backup History</h2>
      </div>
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
          <tr v-for="item in history" :key="item.id">
            <td class="px-6 py-4 text-sm font-mono text-gray-700">{{ item.filename }}</td>
            <td class="px-6 py-4 text-sm text-gray-500">{{ (item.size_bytes / 1024 / 1024).toFixed(2) }} MB</td>
            <td class="px-6 py-4 text-sm">
              <span :class="item.status === 'success' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'" class="px-2 py-1 rounded-full text-xs font-semibold">
                {{ item.status }}
              </span>
            </td>
            <td class="px-6 py-4 text-sm text-gray-500">{{ new Date(item.created_at).toLocaleString() }}</td>
            <td class="px-6 py-4">
              <button
                @click="downloadBackup(item.id, item.filename)"
                class="text-blue-600 text-sm hover:underline"
                title="Download"
              >
                Download
              </button>
              <button
                @click="deleteBackup(item.id)"
                class="text-red-600 text-sm hover:underline ml-2"
                title="Delete"
              >
                Delete
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Restore History Table -->
    <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden mt-6">
      <div class="px-6 py-4 border-b border-gray-200">
        <h2 class="text-lg font-semibold text-gray-800">Restore History</h2>
      </div>
      <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
          <tr>
            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Backup Filename</th>
            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Result</th>
            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Date</th>
            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Actions</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-200">
          <tr v-for="item in restoreHistory" :key="item.id">
            <td class="px-6 py-4 text-sm font-mono text-gray-700">{{ item.filename }}</td>
            <td class="px-6 py-4 text-sm">
              <span :class="item.status === 'success' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'" class="px-2 py-1 rounded-full text-xs font-semibold">
                {{ item.status }}
              </span>
            </td>
            <td class="px-6 py-4 text-sm text-gray-500">{{ new Date(item.restored_at).toLocaleString() }}</td>
            <td class="px-6 py-4">
              <button
                @click="restoreBackup(item.id)"
                v-if="item.status === 'success'"
                class="text-yellow-600 text-sm hover:underline"
                title="Restore"
              >
                Restore
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'

const history = ref([])
const restoreHistory = ref([])
const settings = ref({
  is_enabled: true,
  frequency: 'hourly',
  retention_count: 3,
  backup_folder_id: ''
})
const loading = ref(false)
const availableBackups = ref([])

const fetchData = async () => {
  try {
    const res = await fetch('/api/v1/admin/backups')
    const data = await res.json()
    history.value = data.history.data || []
    restoreHistory.value = data.restore_history.data || []
    if (data.settings) {
      settings.value = data.settings
    }
  } catch (err) {
    console.error(err)
  }
}

const saveSettings = async () => {
  try {
    await fetch('/api/v1/admin/backups/settings', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(settings.value)
    })
    alert('Settings saved successfully!')
  } catch (err) {
    alert('Failed to save settings')
  }
}

const triggerBackup = async () => {
  loading.value = true
  try {
    const res = await fetch('/api/v1/admin/backups/trigger', { method: 'POST' })
    const data = await res.json
    if (res.ok) {
      alert('Backup completed successfully!')
      fetchData()
    } else {
      alert('Backup failed: ' + data.error)
    }
  } catch (err) {
    alert('Error triggering backup')
  } finally {
    loading.value = false
  }
}

const downloadBackup = async (id, filename) => {
  window.location.href = `/api/v1/admin/backups/download/${id}?filename=${encodeURIComponent(filename)}`
}

const deleteBackup = async (id) => {
  if (!confirm('Are you sure you want to permanently delete this backup?')) return
  try {
    const res = await fetch(`/api/v1/admin/backups/delete/${id}`, { method: 'DELETE' })
    const data = await res.json()
    if (res.ok) {
      alert('Backup deleted successfully!')
      fetchData()
    } else {
      alert('Delete failed: ' + data.error)
    }
  } catch (err) {
    alert('Error deleting backup')
  }
}

const restoreBackup = async (id) => {
  if (!confirm('This will restore the database from backup. Confirm this action?')) return
  try {
    const res = await fetch(`/api/v1/admin/backups/restore/${id}`, { method: 'POST' })
    const data = await res.json()
    if (res.ok) {
      alert(data.message)
      fetchData()
    } else {
      alert('Restore failed: ' + data.error)
    }
  } catch (err) {
    alert('Error restoring backup')
  }
}

onMounted(fetchData)
</script>
