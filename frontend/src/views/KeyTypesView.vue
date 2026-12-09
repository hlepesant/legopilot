<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '../api'

const keyTypes = ref([])
const loading = ref(false)
const error = ref('')

const backLocation = { name: 'administration' }

onMounted(async () => {
  loading.value = true
  error.value = ''
  try {
    keyTypes.value = await api.acmeKeyTypes.list()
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
      <h2>ACME key types</h2>
      <p class="muted">{{ keyTypes.length }} key type(s)</p>
    </div>
    <RouterLink class="btn" :to="{ name: 'acme-key-types-new' }">New</RouterLink>
    <RouterLink class="btn" :to="backLocation">Back to administration</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card">
    <table v-if="keyTypes.length" class="table">
      <thead>
        <tr>
          <th>ID</th>
          <th>Type</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="keyType in keyTypes" :key="keyType.id">
          <td class="mono">{{ keyType.id }}</td>
          <td class="mono">{{ keyType.type }}</td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No key type.</p>
  </div>
</template>
