<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '../api'
import { isAdmin } from '../auth'
import { formatDate } from '../format'

const organizations = ref([])
const usedById = ref({})
const deletingId = ref(null)
const loading = ref(false)
const error = ref('')
const search = ref('')

const BLOCKER_LABELS = [
  ['users', 'users'],
  ['accounts', 'ACME accounts'],
  ['providers', 'providers'],
  ['certificates', 'certificates'],
]

function deleteBlockers(organization) {
  const usage = usedById.value[organization.id]
  if (!usage) return []
  return BLOCKER_LABELS.filter(([key]) => usage[key]).map(([, label]) => label)
}

function deleteTitle(organization) {
  const blockers = deleteBlockers(organization)
  return blockers.length ? `Cannot delete: organization has ${blockers.join(', ')}` : undefined
}

const filtered = computed(() => {
  const query = search.value.trim().toLowerCase()
  if (!query) return organizations.value
  return organizations.value.filter((organization) => organization.name.toLowerCase().includes(query))
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    organizations.value = await api.organizations.list()
    // Delete stays disabled until the usage check confirms the organization
    // has no associated users, accounts, providers or certificates.
    usedById.value = {}
    const usedEntries = await Promise.all(
      organizations.value.map(async (organization) => [
        organization.id,
        await api.organizations.used(organization.id),
      ]),
    )
    usedById.value = Object.fromEntries(usedEntries)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function remove(organization) {
  if (usedById.value[organization.id]?.used !== false) return
  if (!window.confirm(`Delete organization "${organization.name}"? It will be hidden from the list.`)) return

  deletingId.value = organization.id
  error.value = ''
  try {
    await api.organizations.remove(organization.id)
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
      <h2>Organizations</h2>
      <p class="muted">{{ organizations.length }} organization(s)</p>
    </div>
    <div class="filters">
      <input v-model="search" class="search" type="search" placeholder="Filter by name…" />
      <RouterLink v-if="isAdmin" class="btn btn-primary" to="/organizations/new">New organization</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card card-wide">
    <table v-if="filtered.length" class="table">
      <thead>
        <tr>
          <th>ID</th>
          <th>Name</th>
          <th>Created</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="organization in filtered" :key="organization.id">
          <td class="mono">{{ organization.id }}</td>
          <td>{{ organization.name }}</td>
          <td class="muted">{{ formatDate(organization.createdAt) }}</td>
          <td class="right">
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'organization-edit', params: { id: organization.id } }"
            >Edit</RouterLink>
            &nbsp;
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'organization-users', params: { id: organization.id } }"
            >Users</RouterLink>
            &nbsp; | &nbsp;
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'organization-accounts', params: { id: organization.id } }"
            >Accounts</RouterLink>
            &nbsp;
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'organization-providers', params: { id: organization.id } }"
            >Providers</RouterLink>
            &nbsp;
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'organization-certificate-request', params: { id: organization.id } }"
            >Certificates</RouterLink>
            &nbsp; | &nbsp;
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'organization-tokens', params: { id: organization.id } }"
            >Token</RouterLink>
            &nbsp; | &nbsp;
            <button
              class="btn btn-small btn-danger"
              :disabled="usedById[organization.id]?.used !== false || deletingId === organization.id"
              :title="deleteTitle(organization)"
              @click="remove(organization)"
            >
              {{ deletingId === organization.id ? 'Deleting…' : 'Delete' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No organization matches.</p>
  </div>
</template>
