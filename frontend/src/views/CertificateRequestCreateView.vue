<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'

// Key types accepted by a certificate request (lowercase values of
// acme_certificate_requests.key_type); the dropdown additionally only
// proposes the ones enabled in the acme_key_types catalog.
const KEY_TYPES = ['ec256', 'ec384', 'rsa2048', 'rsa3072', 'rsa4096', 'rsa8192']

const route = useRoute()
const router = useRouter()

const organizations = ref([])
const providers = ref([])
const organizationProviders = ref([])
const accounts = ref([])
const servers = ref([])
const enabledKeyTypes = ref([])
const form = reactive({
  organization: `/api/organizations/${route.params.id}`,
  organizationProvider: '',
  account: '',
  domain: '',
  sans: '',
  keyType: '',
  status: 'pending',
})
const violations = ref({})
const saving = ref(false)
const error = ref('')
const newProvider = ref('')

const organizationProviderOptions = computed(() =>
  organizationProviders.value.filter((configuration) => configuration.organization === form.organization),
)

const keyTypeOptions = computed(() =>
  KEY_TYPES.filter((keyType) => enabledKeyTypes.value.includes(keyType)),
)

const organizationName = computed(() => {
  const organization = organizations.value.find((o) => `/api/organizations/${o.id}` === form.organization)
  return organization ? organization.name : `#${route.params.id}`
})

const backLocation = computed(() => ({
  name: 'organization-certificate-request',
  params: { id: route.params.id },
}))

function providerName(configurationIri) {
  const configuration = organizationProviders.value.find((c) => configurationIri.endsWith(`/organization_providers/${c.id}`))
  if (!configuration) return configurationIri || '–'
  const provider = providers.value.find((p) => configuration.provider.endsWith(`/providers/${p.id}`))
  return provider ? provider.name : configuration.provider
}

function serverCode(iri) {
  const server = servers.value.find((s) => iri?.endsWith(`/acme_servers/${s.id}`))
  return server ? server.shortcode : null
}

function accountLabel(account) {
  const code = serverCode(account.server)
  return code ? `${account.email} (${code})` : account.email
}

function handleError(e) {
  if (e instanceof ApiError) {
    violations.value = Object.fromEntries(e.violations.map((v) => [v.propertyPath, v.message]))
    if (!e.violations.length) error.value = e.message
  } else {
    error.value = String(e)
  }
}

onMounted(async () => {
  try {
    const [organizationList, providerList, organizationProviderList, accountList, serverList, keyTypeList] = await Promise.all([
      api.organizations.list(),
      api.providers.list(),
      api.organizationProviders.list(),
      api.acmeAccounts.list({ organization: form.organization }),
      api.acmeServers.list(),
      api.acmeKeyTypes.list({ status: 'enable' }),
    ])
    organizations.value = organizationList
    providers.value = providerList
    organizationProviders.value = organizationProviderList
    accounts.value = accountList
    servers.value = serverList
    enabledKeyTypes.value = keyTypeList.map((keyType) => keyType.type.toLowerCase())
    if (!keyTypeOptions.value.includes(form.keyType)) {
      form.keyType = keyTypeOptions.value.includes('ec256') ? 'ec256' : (keyTypeOptions.value[0] ?? '')
    }
  } catch (e) {
    error.value = e.message
  }
})

async function configureProvider() {
  if (!newProvider.value || !form.organization) return
  error.value = ''
  try {
    const created = await api.organizationProviders.create({
      organization: form.organization,
      provider: newProvider.value,
      name: providers.value.find((p) => newProvider.value.endsWith(`/providers/${p.id}`))?.name ?? 'Configuration',
    })
    organizationProviders.value = await api.organizationProviders.list()
    form.organizationProvider = `/api/organization_providers/${created.id}`
    newProvider.value = ''
  } catch (e) {
    handleError(e)
  }
}

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  try {
    await api.certificateRequests.create({
      organization: form.organization,
      organizationProvider: form.organizationProvider,
      account: form.account,
      domain: form.domain,
      sans: form.sans.split(',').map((san) => san.trim()).filter(Boolean),
      keyType: form.keyType,
      status: form.status,
    })
    await router.push(backLocation.value)
  } catch (e) {
    handleError(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="page-head">
    <div>
      <h2>New certificate request</h2>
      <p class="muted">Organization: {{ organizationName }}</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to certificate requests</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form class="card form" @submit.prevent="submit">
    <input type="hidden" v-model="form.organization" />
    <div class="parameter-rows">
      <div class="field">
        <label for="request-provider">DNS provider</label>
        <select
          v-if="organizationProviderOptions.length"
          id="request-provider"
          v-model="form.organizationProvider"
          required
        >
          <option value="" disabled>Select a provider…</option>
          <option
            v-for="configuration in organizationProviderOptions"
            :key="configuration.id"
            :value="`/api/organization_providers/${configuration.id}`"
          >
            {{ providerName(`/api/organization_providers/${configuration.id}`) }}
          </option>
        </select>
        <div v-else class="inline-add">
          <p class="muted">No DNS provider configured for this organization.</p>
          <div class="inline-add-row">
            <select v-model="newProvider" class="search">
              <option value="" disabled>Select a provider to add…</option>
              <option v-for="provider in providers" :key="provider.id" :value="`/api/providers/${provider.id}`">
                {{ provider.name }}
              </option>
            </select>
            <button
              type="button"
              class="btn btn-small"
              :disabled="!newProvider || !form.organization"
              @click="configureProvider"
            >Add</button>
          </div>
        </div>
        <p v-if="violations.organizationProvider" class="field-error">
          {{ violations.organizationProvider }}
        </p>
      </div>

      <div class="field">
        <label for="request-account">ACME account</label>
        <select id="request-account" v-model="form.account" required>
          <option value="" disabled>Select an ACME account…</option>
          <option v-for="account in accounts" :key="account.id" :value="`/api/acme_accounts/${account.id}`">
            {{ accountLabel(account) }}
          </option>
        </select>
        <p v-if="!accounts.length" class="muted">No ACME account for this organization.</p>
        <p v-if="violations.account" class="field-error">{{ violations.account }}</p>
      </div>

      <div class="field">
        <label for="request-domain">Domain</label>
        <input id="request-domain" v-model="form.domain" type="text" required placeholder="example.com" />
        <p v-if="violations.domain" class="field-error">{{ violations.domain }}</p>
      </div>
      <div class="field">
        <label for="request-sans">SANs (comma separated)</label>
        <input id="request-sans" v-model="form.sans" type="text" placeholder="www.example.com, *.example.com" />
        <p v-if="violations.sans" class="field-error">{{ violations.sans }}</p>
      </div>
      <div class="field">
        <label for="request-key-type">Key type</label>
        <select id="request-key-type" v-model="form.keyType" required>
          <option value="" disabled>Select a key type…</option>
          <option v-for="keyType in keyTypeOptions" :key="keyType" :value="keyType">{{ keyType }}</option>
        </select>
        <p v-if="!keyTypeOptions.length" class="muted">No key type enabled.</p>
        <p v-if="violations.keyType" class="field-error">{{ violations.keyType }}</p>
      </div>
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="saving || !form.organization || !form.account || !form.keyType">
        {{ saving ? 'Creating…' : 'Create request' }}
      </button>
      <RouterLink class="btn" :to="backLocation">Cancel</RouterLink>
    </div>
  </form>
</template>
