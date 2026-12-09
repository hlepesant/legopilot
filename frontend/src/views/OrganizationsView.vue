<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api, ApiError } from '../api'
import { isAdmin } from '../auth'
import { formatDate } from '../format'

const organizations = ref([])
const loading = ref(false)
const error = ref('')
const search = ref('')

const form = reactive({ id: null, name: '' })
const violations = ref({})
const saving = ref(false)

const editing = computed(() => form.id !== null)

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
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

function edit(organization) {
  form.id = organization.id
  form.name = organization.name
  violations.value = {}
}

function reset() {
  form.id = null
  form.name = ''
  violations.value = {}
}

function handleError(e) {
  if (e instanceof ApiError) {
    violations.value = Object.fromEntries(e.violations.map((v) => [v.propertyPath, v.message]))
    if (!e.violations.length) error.value = e.message
  } else {
    error.value = String(e)
  }
}

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  try {
    await api.organizations.update(form.id, { name: form.name })
    reset()
    await load()
  } catch (e) {
    handleError(e)
  } finally {
    saving.value = false
  }
}

async function remove(organization) {
  if (!window.confirm(`Delete organization "${organization.name}"? It will be hidden from the list.`)) return

  error.value = ''
  try {
    await api.organizations.remove(organization.id)
    if (form.id === organization.id) reset()
    await load()
  } catch (e) {
    handleError(e)
  }
}

onMounted(load)
</script>

<template>
  <section class="page-head">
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

  <form v-if="editing" class="card form" @submit.prevent="submit">
    <h3>Edit organization #{{ form.id }}</h3>
    <div class="field">
      <label for="org-name">Name</label>
      <input id="org-name" v-model="form.name" type="text" required maxlength="255" placeholder="e.g. Lepesant" />
      <p v-if="violations.name" class="field-error">{{ violations.name }}</p>
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="saving">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
      <button type="button" class="btn" @click="reset">Cancel</button>
    </div>
  </form>

  <div class="card">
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
            <button class="btn btn-small" @click="edit(organization)">Edit</button>
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'users', query: { organization: `/api/organizations/${organization.id}` } }"
            >Users</RouterLink>
            <RouterLink
              class="btn btn-small"
              :to="{ name: 'certificates', query: { organization: `/api/organizations/${organization.id}` } }"
            >Certificates</RouterLink>
            <button class="btn btn-small btn-danger" @click="remove(organization)">Delete</button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No organization matches.</p>
  </div>
</template>
