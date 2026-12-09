<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'

const route = useRoute()

const provider = ref(null)
const parameters = ref([])
const loading = ref(false)
const error = ref('')

const backLocation = {
  name: 'administration-providers',
  query: route.query.page ? { page: route.query.page } : {},
}

onMounted(async () => {
  loading.value = true
  error.value = ''
  try {
    const providerId = route.params.id
    const [providerData, parameterList] = await Promise.all([
      api.providers.get(providerId),
      api.providerParameters.list({ provider: `/api/providers/${providerId}` }),
    ])
    provider.value = providerData
    parameters.value = parameterList
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <section class="page-head">
    <div>
      <h2>Provider parameters</h2>
      <p class="muted">
        <template v-if="provider">{{ provider.name }} ({{ provider.code }})</template>
        <template v-else>Provider #{{ route.params.id }}</template>
      </p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to providers</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card">
    <table v-if="parameters.length" class="table">
      <thead>
        <tr>
          <th>ID</th>
          <th>Parameter</th>
          <th>Required</th>
          <th>Secret</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="parameter in parameters" :key="parameter.id">
          <td class="mono">{{ parameter.id }}</td>
          <td class="mono">{{ parameter.name }}</td>
          <td>
            <span class="badge" :class="parameter.required ? 'badge-admin' : ''">
              {{ parameter.required ? 'yes' : 'no' }}
            </span>
          </td>
          <td>
            <span class="badge" :class="parameter.secret ? 'badge-pending' : ''">
              {{ parameter.secret ? 'yes' : 'no' }}
            </span>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else-if="!error" class="empty">No parameter for this provider.</p>
  </div>
</template>
