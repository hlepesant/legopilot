<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'

const PAGE_SIZE = 20

const route = useRoute()

const backLocation = { name: 'administration' }

const providers = ref([])
const loading = ref(false)
const error = ref('')
const page = ref(Math.max(1, Number.parseInt(String(route.query.page ?? ''), 10) || 1))

// Catalog order (by id), deliberately not alphabetical.
const ordered = computed(() => [...providers.value].sort((a, b) => a.id - b.id))
const pageCount = computed(() => Math.max(1, Math.ceil(ordered.value.length / PAGE_SIZE)))
const pageProviders = computed(() => {
  const start = (page.value - 1) * PAGE_SIZE
  return ordered.value.slice(start, start + PAGE_SIZE)
})
const rangeStart = computed(() => (providers.value.length ? (page.value - 1) * PAGE_SIZE + 1 : 0))
const rangeEnd = computed(() => Math.min(page.value * PAGE_SIZE, providers.value.length))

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
    query: page.value > 1 ? { page: page.value } : {},
  }
}

onMounted(load)
</script>

<template>
  <section class="page-head">
    <div>
      <h2>Providers</h2>
      <p class="muted">{{ providers.length }} provider(s)</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to administration</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card">
    <table v-if="pageProviders.length" class="table">
      <thead>
        <tr>
          <th>ID</th>
          <th>Code</th>
          <th>Name</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="provider in pageProviders" :key="provider.id">
          <td class="mono">{{ provider.id }}</td>
          <td class="mono">{{ provider.code }}</td>
          <td>{{ provider.name }}</td>
          <td class="right">
            <RouterLink class="btn btn-small" :to="parametersLocation(provider)">Info</RouterLink>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No provider.</p>

    <footer v-if="providers.length > PAGE_SIZE" class="pagination">
      <span class="muted">{{ rangeStart }}–{{ rangeEnd }} of {{ providers.length }}</span>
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
