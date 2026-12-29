<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'
import { isManager } from '../auth'
import { formatDate } from '../format'

const route = useRoute()

const backLocation = computed(() => (isManager.value ? { name: 'manager' } : { name: 'organizations' }))
const backLabel = computed(() => (isManager.value ? 'Back to my organization' : 'Back to organizations'))

const organization = ref(null)
const organizationProviders = ref([])
const providers = ref([])
const deletingId = ref(null)
const loading = ref(false)
const error = ref('')
// null while unknown (still loading, or the status check failed)
const encryptionKeyConfigured = ref(null)

function providerFor(iri) {
  return providers.value.find((provider) => iri?.endsWith(`/providers/${provider.id}`))
}

async function loadEncryptionKeyStatus() {
  // Best effort: a failed status check must not break the page, it only
  // means no warning is shown (encryptionKeyConfigured stays null).
  try {
    encryptionKeyConfigured.value =
      (await api.system.encryptionKeyStatus()).encryptionKeyConfigured ?? null
  } catch {
    encryptionKeyConfigured.value = null
  }
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [organizationData, configurationList, providerList] = await Promise.all([
      api.organizations.get(route.params.id),
      api.organizationProviders.list({ organization: `/api/organizations/${route.params.id}` }),
      api.providers.list(),
    ])
    organization.value = organizationData
    organizationProviders.value = configurationList
    providers.value = providerList
    await loadEncryptionKeyStatus()
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function remove(configuration) {
  const provider = providerFor(configuration.provider)
  if (!window.confirm(`Delete provider "${provider?.name ?? configuration.provider}" for this organization?`)) return

  deletingId.value = configuration.id
  error.value = ''
  try {
    await api.organizationProviders.remove(configuration.id)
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
      <h2>Organization DNS Providers</h2>
      <p class="muted">
        {{ organizationProviders.length }} provider(s) for
        {{ organization?.name ?? `#${route.params.id}` }}
      </p>
    </div>
    <div class="filters">
      <button
        v-if="loading || encryptionKeyConfigured === false"
        type="button"
        class="btn btn-primary"
        disabled
        :title="encryptionKeyConfigured === false ? 'Cannot associate a provider: APP_ENCRYPTION_KEY is not defined' : undefined"
      >Associate a provider</button>
      <RouterLink
        v-else
        class="btn btn-primary"
        :to="{ name: 'organization-provider-new', params: { id: route.params.id } }"
      >Associate a provider</RouterLink>
      <RouterLink class="btn" :to="backLocation">{{ backLabel }}</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <p v-if="encryptionKeyConfigured === false" class="alert alert-warning">
    Warning: APP_ENCRYPTION_KEY is not defined. Secret provider parameter values cannot be
    encrypted or decrypted, so configuring secret parameters for this organization's providers
    will fail. Set APP_ENCRYPTION_KEY in the server environment (see .env.sample) and restart
    the API.
  </p>

  <div class="card card-wide">
    <table v-if="organizationProviders.length" class="table">
      <thead>
        <tr>
          <th>Name</th>
          <th>Provider</th>
          <th>Code</th>
          <th>Configured</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="configuration in organizationProviders" :key="configuration.id">
          <td>{{ configuration.name ?? '–' }}</td>
          <td>{{ providerFor(configuration.provider)?.name ?? configuration.provider }}</td>
          <td class="mono">{{ providerFor(configuration.provider)?.code ?? '–' }}</td>
          <td class="muted">{{ formatDate(configuration.createdAt) }}</td>
          <td class="right">
            <RouterLink
              class="btn btn-small"
              :to="{
                name: 'organization-provider-info',
                params: { id: route.params.id, associationId: configuration.id },
              }"
            >Info</RouterLink>
            <button
              class="btn btn-small btn-danger"
              :disabled="deletingId === configuration.id"
              @click="remove(configuration)"
            >
              {{ deletingId === configuration.id ? 'Deleting…' : 'Delete' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No provider for this organization.</p>
  </div>
</template>
