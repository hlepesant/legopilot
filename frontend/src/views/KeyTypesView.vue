<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '../api'

const keyTypes = ref([])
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
    keyTypes.value = await api.acmeKeyTypes.list()
    // Delete stays disabled until the usage check confirms the key type is
    // not used by any ACME account.
    usedById.value = {}
    const usedEntries = await Promise.all(
      keyTypes.value.map(async (keyType) => [
        keyType.id,
        (await api.acmeKeyTypes.used(keyType.id)).used,
      ]),
    )
    usedById.value = Object.fromEntries(usedEntries)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function toggleStatus(keyType) {
  const nextStatus = keyType.status === 'enable' ? 'disable' : 'enable'
  togglingId.value = keyType.id
  error.value = ''
  try {
    const updated = await api.acmeKeyTypes.update(keyType.id, { status: nextStatus })
    keyType.status = updated?.status ?? nextStatus
  } catch (e) {
    error.value = e.message
  } finally {
    togglingId.value = null
  }
}

async function remove(keyType) {
  if (usedById.value[keyType.id] !== false) return
  if (!window.confirm(`Delete key type "${keyType.type}"?`)) return

  deletingId.value = keyType.id
  error.value = ''
  try {
    await api.acmeKeyTypes.remove(keyType.id)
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
      <h2>ACME key types</h2>
      <p class="muted">{{ keyTypes.length }} key type(s)</p>
    </div>
    <div class="actions">
      <RouterLink class="btn btn-primary" :to="{ name: 'acme-key-types-new' }">New</RouterLink>
      <RouterLink class="btn" :to="backLocation">Back to administration</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card card-wide">
    <table v-if="keyTypes.length" class="table">
      <thead>
        <tr>
          <th>Type</th>
          <th>Status</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="keyType in keyTypes" :key="keyType.id">
          <td class="mono">{{ keyType.type }}</td>
          <td><span class="badge" :class="keyType.status === 'enable' ? 'badge-valid' : ''">{{ keyType.status }}</span></td>
          <td class="right">
            <button
              class="btn btn-small"
              :disabled="togglingId === keyType.id || deletingId === keyType.id"
              :title="keyType.status === 'enable' ? 'Disable this key type' : 'Enable this key type'"
              @click="toggleStatus(keyType)"
            >
              {{ togglingId === keyType.id ? 'Switching…' : keyType.status === 'enable' ? 'Disable' : 'Enable' }}
            </button>
            <button
              class="btn btn-small btn-danger"
              :disabled="usedById[keyType.id] !== false || deletingId === keyType.id || togglingId === keyType.id"
              :title="usedById[keyType.id] ? 'Used in an ACME account' : undefined"
              @click="remove(keyType)"
            >
              {{ deletingId === keyType.id ? 'Deleting…' : 'Delete' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No key type.</p>
  </div>
</template>
