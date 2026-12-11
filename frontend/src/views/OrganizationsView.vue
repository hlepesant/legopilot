<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '../api'
import { isAdmin } from '../auth'
import { formatDate } from '../format'

const organizations = ref([])
const loading = ref(false)
const error = ref('')
const search = ref('')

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

async function remove(organization) {
  if (!window.confirm(`Delete organization "${organization.name}"? It will be hidden from the list.`)) return

  error.value = ''
  try {
    await api.organizations.remove(organization.id)
    await load()
  } catch (e) {
    error.value = e.message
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
            <button class="btn btn-small btn-danger" @click="remove(organization)">Delete</button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No organization matches.</p>
  </div>
</template>
