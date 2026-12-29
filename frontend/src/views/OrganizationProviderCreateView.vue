<script setup>
import { onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'

const route = useRoute()
const router = useRouter()

const organization = ref(null)
const providers = ref([])
const providerParameters = ref([])
const parameterValues = reactive({})
const parametersLoading = ref(false)
const form = reactive({
  organization: `/api/organizations/${route.params.id}`,
  provider: '',
  name: '',
})
const violations = ref({})
const saving = ref(false)
const error = ref('')

const backLocation = {
  name: 'organization-providers',
  params: { id: route.params.id },
}

// Display the chosen provider's parameters as soon as it is selected.
watch(
  () => form.provider,
  async (providerIri) => {
    providerParameters.value = []
    Object.keys(parameterValues).forEach((key) => delete parameterValues[key])
    if (!providerIri) return

    parametersLoading.value = true
    error.value = ''
    try {
      providerParameters.value = await api.providerParameters.list({ provider: providerIri })
    } catch (e) {
      error.value = e.message
    } finally {
      parametersLoading.value = false
    }
  },
)

onMounted(async () => {
  try {
    const [organizationData, providerList] = await Promise.all([
      api.organizations.get(route.params.id),
      api.providers.list({ status: 'enable' }),
    ])
    organization.value = organizationData
    providers.value = providerList
  } catch (e) {
    error.value = e.message
  }
})

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  let associationCreated = false
  try {
    const association = await api.organizationProviders.create({
      organization: form.organization,
      provider: form.provider,
      name: form.name.trim(),
    })
    associationCreated = true
    // One row per provider parameter, even when its value was left empty.
    for (const parameter of providerParameters.value) {
      await api.organizationProviderParameters.create({
        organizationProvider: `/api/organization_providers/${association.id}`,
        providerParameter: `/api/provider_parameters/${parameter.id}`,
        value: parameterValues[parameter.id] ?? null,
      })
    }
    await router.push(backLocation)
  } catch (e) {
    if (associationCreated) {
      error.value = `Association created, but a parameter value could not be created: ${e.message}`
    } else if (e instanceof ApiError) {
      violations.value = Object.fromEntries(e.violations.map((v) => [v.propertyPath, v.message]))
      if (!e.violations.length) error.value = e.message
    } else {
      error.value = String(e)
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="page-head">
    <div>
      <h2>Associate a provider</h2>
      <p class="muted">Organization: {{ organization?.name ?? `#${route.params.id}` }}</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to providers</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form class="card form" @submit.prevent="submit">
    <input type="hidden" v-model="form.organization" />
    <div class="field">
      <label for="organization-provider-name">Name</label>
      <input
        id="organization-provider-name"
        v-model="form.name"
        type="text"
        required
        maxlength="255"
        placeholder="e.g. Main Route53 account"
        autofocus
      />
      <p v-if="violations.name" class="field-error">{{ violations.name }}</p>
    </div>
    <div class="field">
      <label for="organization-provider">Provider</label>
      <select id="organization-provider" v-model="form.provider" required>
        <option value="" disabled>Select a provider…</option>
        <option v-for="provider in providers" :key="provider.id" :value="`/api/providers/${provider.id}`">
          {{ provider.name }} ({{ provider.code }})
        </option>
      </select>
      <p v-if="violations.provider" class="field-error">{{ violations.provider }}</p>
      <p v-if="violations.organization" class="field-error">{{ violations.organization }}</p>
    </div>

    <template v-if="form.provider">
      <h3>Parameters</h3>
      <p v-if="parametersLoading" class="muted">Loading parameters…</p>
      <div v-else-if="providerParameters.length" class="parameter-rows">
        <div v-for="parameter in providerParameters" :key="parameter.id" class="field">
          <label :for="`provider-parameter-${parameter.id}`">
            {{ parameter.name }}
            <span v-if="parameter.secret" class="badge badge-pending">secret</span>
            <span v-if="parameter.required" class="badge badge-admin">required</span>
          </label>
          <input
            :id="`provider-parameter-${parameter.id}`"
            v-model="parameterValues[parameter.id]"
            :type="parameter.secret ? 'password' : 'text'"
            :required="parameter.required"
            :placeholder="parameter.required ? 'Required' : 'Optional'"
            autocomplete="off"
          />
        </div>
      </div>
      <p v-else class="muted">No parameter for this provider.</p>
    </template>

    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="saving || !form.provider || !form.name.trim()">
        {{ saving ? 'Associating…' : 'Associate provider' }}
      </button>
      <RouterLink class="btn" :to="backLocation">Cancel</RouterLink>
    </div>
  </form>
</template>
