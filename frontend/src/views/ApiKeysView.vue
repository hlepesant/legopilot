<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'
import { isManager } from '../auth'
import { formatDate, organizationName } from '../format'

const route = useRoute()

const apiKeys = ref([])
const organizations = ref([])
const togglingId = ref(null)
const deletingId = ref(null)
const loading = ref(false)
const error = ref('')

// Organization context: from the /organizations/:id/tokens route
// parameter when present, otherwise from ?organization=, else all keys.
const organizationFilter = computed(() => {
  if (typeof route.params.id === 'string' && route.params.id) {
    return `/api/organizations/${route.params.id}`
  }
  return typeof route.query.organization === 'string' ? route.query.organization : ''
})

const currentOrganizationName = computed(() =>
  organizationFilter.value ? organizationName(organizationFilter.value, organizations.value) : '',
)

const backLocation = computed(() => {
  if (!organizationFilter.value) return { name: 'administration' }
  return isManager.value ? { name: 'manager' } : { name: 'organizations' }
})

const backLabel = computed(() => {
  if (!organizationFilter.value) return 'Back to administration'
  return isManager.value ? 'Back to my organization' : 'Back to organizations'
})

const newLocation = computed(() =>
  typeof route.params.id === 'string' && route.params.id
    ? { name: 'organization-tokens-new', params: { id: route.params.id } }
    : {
        name: 'administration-api-keys-new',
        query: organizationFilter.value ? { organization: organizationFilter.value } : {},
      },
)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [keyList, organizationList] = await Promise.all([
      api.apiKeys.list(organizationFilter.value ? { organization: organizationFilter.value } : undefined),
      api.organizations.list(),
    ])
    apiKeys.value = keyList
    organizations.value = organizationList
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function toggleStatus(apiKey) {
  const nextStatus = apiKey.status === 'enable' ? 'disable' : 'enable'
  togglingId.value = apiKey.id
  error.value = ''
  try {
    const updated = await api.apiKeys.update(apiKey.id, { status: nextStatus })
    apiKey.status = updated?.status ?? nextStatus
  } catch (e) {
    error.value = e.message
  } finally {
    togglingId.value = null
  }
}

async function remove(apiKey) {
  if (!window.confirm(`Delete API key "${apiKey.name}"?`)) return

  deletingId.value = apiKey.id
  error.value = ''
  try {
    await api.apiKeys.remove(apiKey.id)
    await load()
  } catch (e) {
    error.value = e.message
  } finally {
    deletingId.value = null
  }
}

watch(organizationFilter, () => load())

onMounted(load)
</script>

<template>
  <section class="page-head head-wide">
    <div>
      <h2>API tokens</h2>
      <p class="muted">
        {{ apiKeys.length }} key(s)<span v-if="organizationFilter"> for {{ currentOrganizationName }}</span>
      </p>
    </div>
    <div class="filters">
      <RouterLink v-if="route.params.id" class="btn btn-primary" :to="newLocation">New token</RouterLink>
      <RouterLink class="btn" :to="backLocation">{{ backLabel }}</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card card-wide">
    <table v-if="apiKeys.length" class="table">
      <thead>
        <tr>
          <th>Name</th>
          <th v-if="!organizationFilter">Organization</th>
          <th>Status</th>
          <th>Expires</th>
          <th>Created</th>
          <th>Last used</th>
          <th class="right">Counter</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="apiKey in apiKeys" :key="apiKey.id">
          <td>{{ apiKey.name }}</td>
          <td v-if="!organizationFilter">{{ organizationName(apiKey.organization, organizations) }}</td>
          <td><span class="badge" :class="apiKey.status === 'enable' ? 'badge-valid' : ''">{{ apiKey.status }}</span></td>
          <td class="muted">{{ formatDate(apiKey.expiresAt) }}</td>
          <td class="muted">{{ formatDate(apiKey.createdAt) }}</td>
          <td class="muted">{{ formatDate(apiKey.lastUsedAt) }}</td>
          <td class="right mono">{{ apiKey.counter ?? 0 }}</td>
          <td class="right">
            <button
              class="btn btn-small"
              :disabled="togglingId === apiKey.id || deletingId === apiKey.id"
              :title="apiKey.status === 'enable' ? 'Disable this API key' : 'Enable this API key'"
              @click="toggleStatus(apiKey)"
            >
              {{ togglingId === apiKey.id ? 'Switching…' : apiKey.status === 'enable' ? 'Disable' : 'Enable' }}
            </button>
            <button
              class="btn btn-small btn-danger"
              :disabled="deletingId === apiKey.id || togglingId === apiKey.id"
              @click="remove(apiKey)"
            >
              {{ deletingId === apiKey.id ? 'Deleting…' : 'Delete' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No API key.</p>
  </div>

</template>
