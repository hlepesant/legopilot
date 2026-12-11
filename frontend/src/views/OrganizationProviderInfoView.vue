<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'

const route = useRoute()

const association = ref(null)
const organization = ref(null)
const provider = ref(null)
const providerParameters = ref([])
const organizationProviderParameters = ref([])
const loading = ref(false)
const error = ref('')

const backLocation = {
  name: 'organization-providers',
  params: { id: route.params.id },
}

const rows = computed(() =>
  providerParameters.value.map((parameter) => {
    const organizationParameter = organizationProviderParameters.value.find(
      (value) => value.providerParameter === `/api/provider_parameters/${parameter.id}`,
    )
    return {
      parameter,
      // Secret values are never exposed by the API: mask them when set.
      displayValue: parameter.secret
        ? organizationParameter
          ? '••••••••'
          : '–'
        : organizationParameter?.value || '–',
    }
  }),
)

onMounted(async () => {
  loading.value = true
  error.value = ''
  try {
    const associationData = await api.organizationProviders.get(route.params.associationId)
    association.value = associationData

    const [organizationData, providerData, catalogParameters, organizationParameters] =
      await Promise.all([
        api.organizations.get(route.params.id),
        api.providers.get(associationData.provider.split('/').pop()),
        api.providerParameters.list({ provider: associationData.provider }),
        api.organizationProviderParameters.list({
          organizationProvider: `/api/organization_providers/${route.params.associationId}`,
        }),
      ])
    organization.value = organizationData
    provider.value = providerData
    providerParameters.value = catalogParameters
    organizationProviderParameters.value = organizationParameters
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <section class="page-head head-wide">
    <div>
      <h2>{{ provider?.name ?? 'Provider information' }}</h2>
      <p v-if="provider" class="muted mono">code: {{ provider.code }}</p>
      <p class="muted">
        Organization: {{ organization?.name ?? `#${route.params.id}` }}
        <template v-if="association?.name"> · {{ association.name }}</template>
      </p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to providers</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card card-wide">
    <table v-if="rows.length" class="table">
      <thead>
        <tr>
          <th>Parameter</th>
          <th>Value</th>
          <th>Required</th>
          <th>Secret</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.parameter.id">
          <td class="mono">{{ row.parameter.name }}</td>
          <td :class="row.parameter.secret ? '' : 'mono'">{{ row.displayValue }}</td>
          <td>
            <span class="badge" :class="row.parameter.required ? 'badge-admin' : ''">
              {{ row.parameter.required ? 'yes' : 'no' }}
            </span>
          </td>
          <td>
            <span class="badge" :class="row.parameter.secret ? 'badge-pending' : ''">
              {{ row.parameter.secret ? 'yes' : 'no' }}
            </span>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No parameter for this provider.</p>
  </div>
</template>
