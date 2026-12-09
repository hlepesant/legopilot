<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '../api'

const servers = ref([])
const loading = ref(false)
const error = ref('')

const backLocation = { name: 'administration' }

onMounted(async () => {
  loading.value = true
  error.value = ''
  try {
    servers.value = await api.acmeServers.list()
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
});
</script>

<template>
  <section class="page-head">
    <div>
      <h2>ACME servers</h2>
      <p class="muted">{{ servers.length }} server(s)</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to administration</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card">
    <table v-if="servers.length" class="table">
      <thead>
        <tr>
          <th>ID</th>
          <th>Shortcode</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="server in servers" :key="server.id">
          <td class="mono">{{ server.id }}</td>
          <td class="mono">{{ server.shortcode }}</td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No server.</p>
  </div>
</template>
