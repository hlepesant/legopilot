<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api } from '../api'

const PAGE_SIZE = 20

const route = useRoute()
const router = useRouter()

const backLocation = { name: 'administration' }

const providers = ref([])
const usedById = ref({})
const usedRequested = new Set()
const togglingId = ref(null)
const deletingId = ref(null)
const loading = ref(false)
const error = ref('')
const search = ref(typeof route.query.search === 'string' ? route.query.search : '')
const sortDirection = ref('asc')
const page = ref(Math.max(1, Number.parseInt(String(route.query.page ?? ''), 10) || 1))

const filtered = computed(() => {
  const query = search.value.trim().toLowerCase()
  if (!query) return providers.value
  return providers.value.filter(
    (provider) =>
      provider.code.toLowerCase().includes(query) || provider.name.toLowerCase().includes(query),
  )
})

// Alphabetical by code; the arrow in the column header reverses the order.
const ordered = computed(() =>
  [...filtered.value].sort(
    (a, b) => a.code.localeCompare(b.code) * (sortDirection.value === 'asc' ? 1 : -1),
  ),
)

function toggleCodeSort() {
  sortDirection.value = sortDirection.value === 'asc' ? 'desc' : 'asc'
}
const pageCount = computed(() => Math.max(1, Math.ceil(ordered.value.length / PAGE_SIZE)))
const pageProviders = computed(() => {
  const start = (page.value - 1) * PAGE_SIZE
  return ordered.value.slice(start, start + PAGE_SIZE)
})
const rangeStart = computed(() => (filtered.value.length ? (page.value - 1) * PAGE_SIZE + 1 : 0))
const rangeEnd = computed(() => Math.min(page.value * PAGE_SIZE, filtered.value.length))

watch(search, () => {
  page.value = 1
})

// Delete stays disabled until the usage check confirms the provider is not
// referenced by any organization's provider configuration. Only the visible
// page is checked (the catalog has hundreds of providers).
watch(pageProviders, (visible) => fetchUsed(visible))

async function fetchUsed(visible) {
  const missing = visible.filter(
    (provider) => !(provider.id in usedById.value) && !usedRequested.has(provider.id),
  )
  if (!missing.length) return
  missing.forEach((provider) => usedRequested.add(provider.id))
  try {
    const entries = await Promise.all(
      missing.map(async (provider) => [
        provider.id,
        (await api.providers.used(provider.id)).used,
      ]),
    )
    usedById.value = { ...usedById.value, ...Object.fromEntries(entries) }
  } catch (e) {
    missing.forEach((provider) => usedRequested.delete(provider.id))
    error.value = e.message
  }
}

async function toggleStatus(provider) {
  const nextStatus = provider.status === 'enable' ? 'disable' : 'enable'
  togglingId.value = provider.id
  error.value = ''
  try {
    const updated = await api.providers.update(provider.id, { status: nextStatus })
    provider.status = updated?.status ?? nextStatus
  } catch (e) {
    error.value = e.message
  } finally {
    togglingId.value = null
  }
}

async function remove(provider) {
  if (usedById.value[provider.id] !== false) return
  if (!window.confirm(`Delete provider "${provider.name}"?`)) return

  deletingId.value = provider.id
  error.value = ''
  try {
    await api.providers.remove(provider.id)
    await load()
  } catch (e) {
    error.value = e.message
  } finally {
    deletingId.value = null
  }
}

// Keep the filter (and page) in the URL so coming back from a provider's
// parameters page restores the same search.
watch([search, page], () => {
  const query = {}
  if (search.value) query.search = search.value
  if (page.value > 1) query.page = String(page.value)
  router.replace({ query })
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    providers.value = await api.providers.list()
    page.value = Math.min(page.value, pageCount.value)
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

function goTo(target) {
  page.value = Math.min(Math.max(1, target), pageCount.value)
}

function parametersLocation(provider) {
  return {
    name: 'administration-provider-parameters',
    params: { id: provider.id },
    query: {
      ...(search.value ? { search: search.value } : {}),
      ...(page.value > 1 ? { page: page.value } : {}),
    },
  }
}

onMounted(load)
</script>

<template>
  <section class="page-head head-wide">
    <div>
      <h2>DNS Providers</h2>
      <p class="muted">{{ providers.length }} provider(s)</p>
    </div>
    <div class="filters">
      <input v-model="search" class="search" type="search" placeholder="Filter by code or name…" />
      <RouterLink class="btn btn-primary" :to="{ name: 'administration-provider-new' }">New</RouterLink>
      <RouterLink class="btn" :to="backLocation">Back to administration</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card card-wide">
    <table v-if="pageProviders.length" class="table">
      <thead>
        <tr>
          <th>
            <button type="button" class="sort-btn" @click="toggleCodeSort">
              Code
              <span aria-hidden="true">{{ sortDirection === 'asc' ? '▲' : '▼' }}</span>
            </button>
          </th>
          <th>Name</th>
          <th>Status</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="provider in pageProviders" :key="provider.id">
          <td class="mono">{{ provider.code }}</td>
          <td>{{ provider.name }}</td>
          <td><span class="badge" :class="provider.status === 'enable' ? 'badge-valid' : ''">{{ provider.status }}</span></td>
          <td class="right">
            <RouterLink class="btn btn-small" :to="parametersLocation(provider)">Info</RouterLink>
            <button
              class="btn btn-small"
              :disabled="togglingId === provider.id || deletingId === provider.id"
              :title="provider.status === 'enable' ? 'Disable this provider' : 'Enable this provider'"
              @click="toggleStatus(provider)"
            >
              {{ togglingId === provider.id ? 'Switching…' : provider.status === 'enable' ? 'Disable' : 'Enable' }}
            </button>
            <button
              class="btn btn-small btn-danger"
              :disabled="usedById[provider.id] !== false || deletingId === provider.id || togglingId === provider.id"
              :title="usedById[provider.id] ? 'Used by an organization' : undefined"
              @click="remove(provider)"
            >
              {{ deletingId === provider.id ? 'Deleting…' : 'Delete' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else-if="search" class="empty">No provider matches.</p>
    <p v-else class="empty">No provider.</p>

    <footer v-if="filtered.length > PAGE_SIZE" class="pagination">
      <span class="muted">{{ rangeStart }}–{{ rangeEnd }} of {{ filtered.length }}</span>
      <div class="pagination-pages">
        <button class="btn btn-small" :disabled="page === 1" @click="goTo(page - 1)">Previous</button>
        <button
          v-for="number in pageCount"
          :key="number"
          class="btn btn-small"
          :class="{ 'btn-primary': number === page }"
          @click="goTo(number)"
        >{{ number }}</button>
        <button class="btn btn-small" :disabled="page === pageCount" @click="goTo(page + 1)">Next</button>
      </div>
    </footer>
  </div>
</template>
