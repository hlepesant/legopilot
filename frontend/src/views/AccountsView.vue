<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'
import { formatDate, organizationName } from '../format'

const route = useRoute()

const accounts = ref([])
const organizations = ref([])
const keyTypes = ref([])
const servers = ref([])
const usedById = ref({})
const deletingId = ref(null)
const search = ref('')
const loading = ref(false)
const error = ref('')

// Organization context: from the /organizations/:id/accounts route
// parameter when present, otherwise from ?organization=.
const organizationFilter = computed(() => {
  if (typeof route.params.id === 'string' && route.params.id) {
    return `/api/organizations/${route.params.id}`
  }
  return typeof route.query.organization === 'string' ? route.query.organization : ''
})

const currentOrganizationName = computed(() =>
  organizationFilter.value ? organizationName(organizationFilter.value, organizations.value) : '',
)

const newAccountLocation = computed(() =>
  route.params.id
    ? { name: 'organization-account-new', params: { id: route.params.id } }
    : {
        name: 'acme-accounts-new',
        query: organizationFilter.value ? { organization: organizationFilter.value } : {},
      },
)

const filteredAccounts = computed(() => {
  const query = search.value.trim().toLowerCase()
  if (!query) return accounts.value
  return accounts.value.filter((account) => (account.email ?? '').toLowerCase().includes(query))
})

function keyTypeLabel(iri) {
  const keyType = keyTypes.value.find((k) => iri?.endsWith(`/acme_key_types/${k.id}`))
  return keyType ? keyType.type : iri || '–'
}

function serverLabel(iri) {
  const server = servers.value.find((s) => iri?.endsWith(`/acme_servers/${s.id}`))
  return server ? server.shortcode : iri || '–'
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [accountList, organizationList, keyTypeList, serverList] = await Promise.all([
      api.acmeAccounts.list(organizationFilter.value ? { organization: organizationFilter.value } : undefined),
      api.organizations.list(),
      api.acmeKeyTypes.list(),
      api.acmeServers.list(),
    ])
    accounts.value = accountList
    organizations.value = organizationList
    keyTypes.value = keyTypeList
    servers.value = serverList
    // Delete stays disabled until the usage check confirms the account is
    // not referenced by any certificate request.
    usedById.value = {}
    const usedEntries = await Promise.all(
      accounts.value.map(async (account) => [
        account.id,
        (await api.acmeAccounts.used(account.id)).used,
      ]),
    )
    usedById.value = Object.fromEntries(usedEntries)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function remove(account) {
  if (usedById.value[account.id] !== false) return
  if (!window.confirm(`Delete ACME account "${account.email}"?`)) return

  deletingId.value = account.id
  error.value = ''
  try {
    await api.acmeAccounts.remove(account.id)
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
      <h2>ACME accounts</h2>
      <p class="muted">
        {{ accounts.length }} account(s)<span v-if="organizationFilter"> for {{ currentOrganizationName }}</span>
      </p>
    </div>
    <div class="filters">
      <input v-model="search" class="search" type="search" placeholder="Filter by email…" />
      <RouterLink class="btn btn-primary" :to="newAccountLocation">New account</RouterLink>
      <RouterLink class="btn" :to="{ name: 'organizations' }">Back to organizations</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card card-wide">
    <table v-if="filteredAccounts.length" class="table">
      <thead>
        <tr>
          <th>Email</th>
          <th>Server</th>
          <th>Key type</th>
          <th>Accept TOS</th>
          <th>Status</th>
          <th>Created</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="account in filteredAccounts" :key="account.id">
          <td>{{ account.email }}</td>
          <td class="mono">{{ serverLabel(account.server) }}</td>
          <td class="mono">{{ keyTypeLabel(account.keyType) }}</td>
          <td>
            <span class="badge" :class="account.acceptTos ? 'badge-admin' : ''">
              {{ account.acceptTos ? 'yes' : 'no' }}
            </span>
          </td>
          <td><span class="badge" :class="`badge-${account.status}`">{{ account.status }}</span></td>
          <td class="muted">{{ formatDate(account.createdAt) }}</td>
          <td class="right">
            <button
              class="btn btn-small btn-danger"
              :disabled="usedById[account.id] !== false || deletingId === account.id"
              :title="usedById[account.id] ? 'Used in a certificate request' : undefined"
              @click="remove(account)"
            >
              {{ deletingId === account.id ? 'Deleting…' : 'Delete' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else-if="search" class="empty">No account matches.</p>
    <p v-else-if="organizationFilter" class="empty">No ACME account for this organization.</p>
    <p v-else class="empty">No ACME account.</p>
  </div>
</template>
