<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'
import { isManager } from '../auth'
import { formatDate, organizationName } from '../format'

const route = useRoute()

const backLocation = computed(() => (isManager.value ? { name: 'manager' } : { name: 'organizations' }))
const backLabel = computed(() => (isManager.value ? 'Back to my organization' : 'Back to organizations'))

const accounts = ref([])
const organizations = ref([])
const keyTypes = ref([])
const servers = ref([])
const usedById = ref({})
const unregisteringId = ref(null)
const deletingId = ref(null)
const downloadingId = ref(null)
const rollingId = ref(null)
const search = ref('')
const loading = ref(false)
const error = ref('')
const queueError = ref('')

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
  queueError.value = ''
  try {
    const [accountList, organizationList, keyTypeList, serverList] = await Promise.all([
      api.acmeAccounts.list(organizationFilter.value ? { organization: organizationFilter.value } : undefined),
      api.organizations.list(),
      api.acmeKeyTypes.list(),
      api.acmeServers.list(),
    ])
    organizations.value = organizationList
    keyTypes.value = keyTypeList
    servers.value = serverList

    // The creation form only queues the account data now: peek the waiting
    // queue messages and merge them (status 'pending', no database id yet)
    // after the persisted accounts. A failure here must not hide the table
    // contents, hence the separate warning.
    let pendingList = []
    try {
      pendingList = await api.acmeAccounts.pendingInQueue()
    } catch (e) {
      queueError.value = `Queued accounts unavailable: ${e.message}`
    }
    const pendingFiltered = organizationFilter.value
      ? pendingList.filter((account) => account.organization === organizationFilter.value)
      : pendingList
    accounts.value = [
      ...accountList.map((account) => ({ ...account, _key: `db-${account.id}` })),
      ...pendingFiltered.map((account, index) => ({ ...account, _key: `queue-${index}` })),
    ]

    // Delete stays disabled until the usage check confirms the account is
    // not referenced by any certificate request. Queued accounts have no
    // id yet, so they are excluded from the check (and from deletion).
    usedById.value = {}
    const usedEntries = await Promise.all(
      accounts.value
        .filter((account) => account.id !== null)
        .map(async (account) => [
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

async function download(account) {
  if (account.id === null || account.status !== 'ready') return

  downloadingId.value = account.id
  error.value = ''
  try {
    const { blob, filename } = await api.acmeAccounts.download(account.id)
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (e) {
    error.value = e.message
  } finally {
    downloadingId.value = null
  }
}

async function rolloverKey(account) {
  if (rollingId.value !== null) return
  if (
    !window.confirm(
      `Roll over the private key of ACME account "${account.email}"? A new ${keyTypeLabel(account.keyType)} key will be generated and registered at the certification authority; the old key will be replaced.`,
    )
  ) {
    return
  }

  rollingId.value = account.id
  error.value = ''
  try {
    await api.acmeAccounts.rolloverKey(account.id)
    // The rollover runs asynchronously in the Celery worker: PHP marks
    // the account `pending` while it runs, then `ready` (new key stored)
    // or `error`. Poll until the status settles, up to ~60 s.
    for (let attempt = 0; attempt < 30; attempt++) {
      await load()
      const current = accounts.value.find((a) => a.id === account.id)
      if (!current || current.status !== 'pending') {
        break
      }
      await new Promise((resolve) => setTimeout(resolve, 2000))
    }
    if (accounts.value.find((a) => a.id === account.id)?.status === 'pending') {
      error.value =
        'Key rollover queued; the status has not been updated yet. Refresh the page shortly to check.'
    }
  } catch (e) {
    error.value = e.message
  } finally {
    rollingId.value = null
  }
}

async function removePermanently(account) {
  if (usedById.value[account.id] !== false) return
  if (
    !window.confirm(
      `Permanently delete ACME account "${account.email}"? Its stored data and local lego files will be removed.`,
    )
  ) {
    return
  }

  deletingId.value = account.id
  error.value = ''
  try {
    await api.acmeAccounts.remove(account.id)
    // File + row deletion runs asynchronously in the Celery worker:
    // poll until the row disappears, up to ~60 s.
    for (let attempt = 0; attempt < 30; attempt++) {
      await load()
      if (!accounts.value.some((a) => a.id === account.id)) {
        break
      }
      await new Promise((resolve) => setTimeout(resolve, 2000))
    }
  } catch (e) {
    error.value = e.message
  } finally {
    deletingId.value = null
  }
}

async function unregister(account) {
  if (usedById.value[account.id] !== false) return
  if (
    !window.confirm(
      `Unregister ACME account "${account.email}"? It will be deactivated at the certification authority and marked as unregistered.`,
    )
  ) {
    return
  }

  unregisteringId.value = account.id
  error.value = ''
  try {
    await api.acmeAccounts.remove(account.id)
    // The unregistration runs asynchronously in the Celery worker
    // (`lego accounts unregister`): poll until the status flips to
    // unregistered (success) or error, up to ~60 s.
    for (let attempt = 0; attempt < 30; attempt++) {
      await load()
      const current = accounts.value.find((a) => a.id === account.id)
      if (!current || current.status === 'unregistered' || current.status === 'error') {
        break
      }
      await new Promise((resolve) => setTimeout(resolve, 2000))
    }
  } catch (e) {
    error.value = e.message
  } finally {
    unregisteringId.value = null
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
      <button class="btn" type="button" :disabled="loading" title="Refresh" aria-label="Refresh" @click="load">
        <span class="refresh-icon" :class="{ spinning: loading }" aria-hidden="true">↻</span>
      </button>
      <RouterLink
        v-if="route.params.id"
        class="btn"
        :to="{ name: 'organization-account-import', params: { id: route.params.id } }"
      >Import account</RouterLink>
      <RouterLink class="btn btn-primary" :to="newAccountLocation">New account</RouterLink>
      <RouterLink class="btn" :to="backLocation">{{ backLabel }}</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>
  <p v-if="queueError" class="alert alert-error">{{ queueError }}</p>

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
        <tr v-for="account in filteredAccounts" :key="account._key">
          <td>{{ account.email }}</td>
          <td class="mono">{{ serverLabel(account.server) }}</td>
          <td class="mono">{{ keyTypeLabel(account.keyType) }}</td>
          <td>
            <span class="badge" :class="account.acceptTos ? 'badge-admin' : ''">
              {{ account.acceptTos ? 'yes' : 'no' }}
            </span>
          </td>
          <td>
            <span
              class="badge"
              :class="`badge-${account.status}`"
              :title="account.status === 'error' ? (account.error || 'Unknown error') : undefined"
            >{{ account.status }}</span>
            <span v-if="account.pendingInQueue" class="muted">(queue)</span>
            <span v-else-if="account.pendingImport" class="muted">(import)</span>
          </td>
          <td class="muted">{{ formatDate(account.createdAt) }}</td>
          <td class="right">
            <button
              v-if="account.status === 'ready' && account.id !== null"
              class="btn btn-small"
              :disabled="rollingId !== null || unregisteringId === account.id"
              :title="`Roll over the private key of ${account.email} (same key type)`"
              @click="rolloverKey(account)"
            >
              {{ rollingId === account.id ? 'Rolling over…' : 'Rollover key' }}
            </button>
            <button
              v-if="account.status === 'ready' && account.id !== null"
              class="btn btn-small"
              :disabled="downloadingId === account.id || unregisteringId === account.id || rollingId === account.id"
              :title="`Download account.json and key for ${account.email}`"
              @click="download(account)"
            >
              {{ downloadingId === account.id ? 'Downloading…' : 'Download' }}
            </button>
            <button
              v-if="account.status === 'unregistered'"
              class="btn btn-small btn-danger"
              :disabled="account.id === null || usedById[account.id] !== false || deletingId === account.id"
              :title="usedById[account.id] ? 'Used in a certificate request' : undefined"
              @click="removePermanently(account)"
            >
              {{ deletingId === account.id ? 'Deleting…' : 'Delete' }}
            </button>
            <button
              v-else
              class="btn btn-small btn-danger"
              :disabled="account.id === null || usedById[account.id] !== false || unregisteringId === account.id || downloadingId === account.id || rollingId === account.id || deletingId === account.id"
              :title="account.pendingInQueue ? 'Pending in queue — not yet in the database' : usedById[account.id] ? 'Used in a certificate request' : undefined"
              @click="unregister(account)"
            >
              {{ unregisteringId === account.id ? 'Unregistering…' : 'Unregister' }}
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
