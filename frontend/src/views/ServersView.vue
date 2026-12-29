<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '../api'

const servers = ref([])
const usedById = ref({})
const togglingId = ref(null)
const deletingId = ref(null)
const loading = ref(false)
const error = ref('')

const backLocation = { name: 'administration' }

async function load() {
  loading.value = true
  error.value = ''
  try {
    servers.value = await api.acmeServers.list()
    // Delete stays disabled until the usage check confirms the server is
    // not used by any ACME account.
    usedById.value = {}
    const usedEntries = await Promise.all(
      servers.value.map(async (server) => [
        server.id,
        (await api.acmeServers.used(server.id)).used,
      ]),
    )
    usedById.value = Object.fromEntries(usedEntries)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function toggleStatus(server) {
  const nextStatus = server.status === 'enable' ? 'disable' : 'enable'
  togglingId.value = server.id
  error.value = ''
  try {
    const updated = await api.acmeServers.update(server.id, { status: nextStatus })
    server.status = updated?.status ?? nextStatus
  } catch (e) {
    error.value = e.message
  } finally {
    togglingId.value = null
  }
}

async function remove(server) {
  if (usedById.value[server.id] !== false) return
  if (!window.confirm(`Delete server "${server.shortcode}"?`)) return

  deletingId.value = server.id
  error.value = ''
  try {
    await api.acmeServers.remove(server.id)
    await load()
  } catch (e) {
    error.value = e.message
  } finally {
    deletingId.value = null
  }
}

onMounted(load)
</script>

<template>
  <section class="page-head head-wide">
    <div>
      <h2>ACME servers</h2>
      <p class="muted">{{ servers.length }} server(s)</p>
    </div>
    <div class="actions">
      <RouterLink class="btn btn-primary" :to="{ name: 'acme-servers-new' }">New</RouterLink>
      <RouterLink class="btn" :to="backLocation">Back to administration</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card card-wide">
    <table v-if="servers.length" class="table">
      <thead>
        <tr>
          <th>Shortcode</th>
          <th>Status</th>
          <th>EAB</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="server in servers" :key="server.id">
          <td class="mono">{{ server.shortcode }}</td>
          <td><span class="badge" :class="server.status === 'enable' ? 'badge-valid' : ''">{{ server.status }}</span></td>
          <td><span class="badge" :class="server.eab ? 'badge-admin' : ''">{{ server.eab ? 'required' : 'no' }}</span></td>
          <td class="right">
            <button
              class="btn btn-small"
              :disabled="togglingId === server.id || deletingId === server.id"
              :title="server.status === 'enable' ? 'Disable this server' : 'Enable this server'"
              @click="toggleStatus(server)"
            >
              {{ togglingId === server.id ? 'Switching…' : server.status === 'enable' ? 'Disable' : 'Enable' }}
            </button>
            <button
              class="btn btn-small btn-danger"
              :disabled="usedById[server.id] !== false || deletingId === server.id || togglingId === server.id"
              :title="usedById[server.id] ? 'Used in an ACME account' : undefined"
              @click="remove(server)"
            >
              {{ deletingId === server.id ? 'Deleting…' : 'Delete' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No server.</p>
  </div>
</template>
