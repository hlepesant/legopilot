<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api, ApiError } from '../api'
import { isManager, isMember } from '../auth'
import { formatDate } from '../format'

const route = useRoute()

const backLocation = computed(() => (isManager.value ? { name: 'manager' } : { name: 'organizations' }))
const backLabel = computed(() => (isManager.value ? 'Back to my organization' : 'Back to organizations'))

const KEY_TYPES = ['ec256', 'ec384', 'rsa2048', 'rsa3072', 'rsa4096', 'rsa8192']
const REQUEST_STATUSES = ['pending', 'processing', 'valid', 'error']
const CERTIFICATE_STATUSES = ['valid', 'expired', 'revoked']

const requests = ref([])
const certificates = ref([])
const organizations = ref([])
const providers = ref([])
const organizationProviders = ref([])
const accounts = ref([])
const servers = ref([])
const loading = ref(false)
const error = ref('')

const requestSearch = ref('')
const certificateStatusFilter = ref('')

// Organization context: from the /organizations/:id/certificate_request
// route parameter when present, otherwise from ?organization=.
const organizationFilter = computed(() => {
  if (typeof route.params.id === 'string' && route.params.id) {
    return `/api/organizations/${route.params.id}`
  }
  return typeof route.query.organization === 'string' ? route.query.organization : ''
})

// --- forms --------------------------------------------------------------

function emptyRequestForm() {
  return {
    id: null,
    organization: '',
    organizationProvider: '',
    account: '',
    domain: '',
    sans: '',
    keyType: 'ec256',
    status: 'pending',
  }
}

function emptyCertificateForm() {
  return { id: null, certificateRequest: '', status: 'valid', storagePath: '', issuedAt: '', expiresAt: '' }
}

const requestForm = reactive(emptyRequestForm())
const requestViolations = ref({})
const requestSaving = ref(false)
const newProvider = ref('')

const certificateForm = reactive(emptyCertificateForm())
const certificateViolations = ref({})
const certificateSaving = ref(false)

const editingRequest = computed(() => requestForm.id !== null)
const editingCertificate = computed(() => certificateForm.id !== null)

const organizationProviderOptions = computed(() =>
  organizationProviders.value.filter((configuration) => configuration.organization === requestForm.organization),
)

const accountOptions = computed(() =>
  accounts.value.filter((account) => account.organization === requestForm.organization),
)

const availableRequests = computed(() => {
  const linked = new Set(
    certificates.value.map((certificate) => certificate.certificateRequest?.id).filter(Boolean),
  )
  const current = certificateForm.id
    ? certificates.value.find((certificate) => certificate.id === certificateForm.id)?.certificateRequest?.id
    : null
  return requests.value.filter((request) => !linked.has(request.id) || request.id === current)
})

const filteredRequests = computed(() => {
  const query = requestSearch.value.trim().toLowerCase()
  return requests.value.filter((request) => {
    if (organizationFilter.value && request.organization !== organizationFilter.value) return false
    if (!query) return true
    return (
      request.domain.toLowerCase().includes(query) ||
      (request.sans ?? []).some((san) => san.toLowerCase().includes(query))
    )
  })
})

const filteredCertificates = computed(() =>
  certificates.value.filter((certificate) => {
    if (certificateStatusFilter.value && certificate.status !== certificateStatusFilter.value) return false
    if (organizationFilter.value && certificate.certificateRequest?.organization !== organizationFilter.value) return false
    return true
  }),
)

// --- helpers ------------------------------------------------------------

function organizationName(iri) {
  const organization = organizations.value.find((o) => iri?.endsWith(`/organizations/${o.id}`))
  return organization ? organization.name : iri || '–'
}

function providerName(configurationIri) {
  const configuration = organizationProviders.value.find((c) =>
    configurationIri?.endsWith(`/organization_providers/${c.id}`),
  )
  if (!configuration) return configurationIri || '–'
  const provider = providers.value.find((p) => configuration.provider.endsWith(`/providers/${p.id}`))
  return provider ? provider.name : configuration.provider
}

function accountLabel(accountIri) {
  const account = accounts.value.find((a) => accountIri?.endsWith(`/acme_accounts/${a.id}`))
  if (!account) return accountIri || '–'
  const server = servers.value.find((s) => account.server?.endsWith(`/acme_servers/${s.id}`))
  return server ? `${account.email} (${server.shortcode})` : account.email
}

function requestLabel(request) {
  return `${request.domain} (${organizationName(request.organization)})`
}

function showLocation(request) {
  return {
    name: 'organization-certificate-request-show',
    params: { id: request.organization?.split('/').pop(), requestId: request.id },
  }
}

function toDateTimeLocal(value) {
  if (!value) return ''
  const date = new Date(value)
  const pad = (n) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

function fromDateTimeLocal(value) {
  return value ? new Date(value).toISOString() : null
}

function handleError(e, violations) {
  if (e instanceof ApiError) {
    violations.value = Object.fromEntries(e.violations.map((v) => [v.propertyPath, v.message]))
    if (!e.violations.length) error.value = e.message
  } else {
    error.value = String(e)
  }
}

// --- loading ------------------------------------------------------------

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [requestList, certificateList, organizationList, providerList, organizationProviderList, accountList, serverList] =
      await Promise.all([
        api.certificateRequests.list(),
        api.certificates.list(),
        api.organizations.list(),
        api.providers.list(),
        api.organizationProviders.list(),
        api.acmeAccounts.list(),
        api.acmeServers.list(),
      ])
    requests.value = requestList
    certificates.value = certificateList
    organizations.value = organizationList
    providers.value = providerList
    organizationProviders.value = organizationProviderList
    accounts.value = accountList
    servers.value = serverList
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

// --- requests -----------------------------------------------------------

function resetRequestForm() {
  Object.assign(requestForm, emptyRequestForm())
  requestForm.organization =
    organizationFilter.value || (organizations.value[0] ? `/api/organizations/${organizations.value[0].id}` : '')
  requestViolations.value = {}
  newProvider.value = ''
}

function editRequest(request) {
  Object.assign(requestForm, {
    id: request.id,
    organization: request.organization,
    organizationProvider: request.organizationProvider,
    account: request.account ?? '',
    domain: request.domain,
    sans: (request.sans ?? []).join(', '),
    keyType: request.keyType,
    status: request.status,
  })
  requestViolations.value = {}
}

async function configureProvider() {
  if (!newProvider.value || !requestForm.organization) return
  error.value = ''
  try {
    const created = await api.organizationProviders.create({
      organization: requestForm.organization,
      provider: newProvider.value,
      name: providers.value.find((p) => newProvider.value.endsWith(`/providers/${p.id}`))?.name ?? 'Configuration',
    })
    organizationProviders.value = await api.organizationProviders.list()
    requestForm.organizationProvider = `/api/organization_providers/${created.id}`
    newProvider.value = ''
  } catch (e) {
    handleError(e, requestViolations)
  }
}

async function submitRequest() {
  requestSaving.value = true
  requestViolations.value = {}
  error.value = ''
  try {
    const payload = {
      organization: requestForm.organization,
      organizationProvider: requestForm.organizationProvider,
      account: requestForm.account || null,
      domain: requestForm.domain,
      sans: requestForm.sans.split(',').map((san) => san.trim()).filter(Boolean),
      keyType: requestForm.keyType,
      status: requestForm.status,
    }

    if (editingRequest.value) {
      await api.certificateRequests.update(requestForm.id, payload)
    } else {
      await api.certificateRequests.create(payload)
    }
    await load()
    resetRequestForm()
  } catch (e) {
    handleError(e, requestViolations)
  } finally {
    requestSaving.value = false
  }
}

async function removeRequest(request) {
  if (!window.confirm(`Delete request "${request.domain}" and its certificates? Valid certificates will be revoked first.`)) return

  error.value = ''
  try {
    await api.certificateRequests.remove(request.id)
    if (requestForm.id === request.id) resetRequestForm()
    if (certificateForm.certificateRequest === `/api/certificate_requests/${request.id}`) resetCertificateForm()
    await load()
  } catch (e) {
    handleError(e, requestViolations)
  }
}

// --- certificates -------------------------------------------------------

function resetCertificateForm() {
  Object.assign(certificateForm, emptyCertificateForm())
  certificateViolations.value = {}
}

function editCertificate(certificate) {
  Object.assign(certificateForm, {
    id: certificate.id,
    certificateRequest: certificate.certificateRequest
      ? `/api/certificate_requests/${certificate.certificateRequest.id}`
      : '',
    status: certificate.status,
    storagePath: certificate.storagePath ?? '',
    issuedAt: toDateTimeLocal(certificate.issuedAt),
    expiresAt: toDateTimeLocal(certificate.expiresAt),
  })
  certificateViolations.value = {}
}

async function submitCertificate() {
  certificateSaving.value = true
  certificateViolations.value = {}
  error.value = ''
  try {
    const payload = {
      certificateRequest: certificateForm.certificateRequest,
      status: certificateForm.status,
      storagePath: certificateForm.storagePath || null,
      issuedAt: fromDateTimeLocal(certificateForm.issuedAt),
      expiresAt: fromDateTimeLocal(certificateForm.expiresAt),
    }

    if (editingCertificate.value) {
      await api.certificates.update(certificateForm.id, payload)
    } else {
      await api.certificates.create(payload)
    }
    await load()
    resetCertificateForm()
  } catch (e) {
    handleError(e, certificateViolations)
  } finally {
    certificateSaving.value = false
  }
}

async function removeCertificate(certificate) {
  if (!window.confirm(`Delete certificate for "${certificate.certificateRequest?.domain ?? certificate.id}"?`)) return

  error.value = ''
  try {
    await api.certificates.remove(certificate.id)
    if (certificateForm.id === certificate.id) resetCertificateForm()
    await load()
  } catch (e) {
    handleError(e, certificateViolations)
  }
}

watch(organizationFilter, (value) => {
  if (!editingRequest.value) {
    requestForm.organization =
      value || (organizations.value[0] ? `/api/organizations/${organizations.value[0].id}` : '')
  }
})

onMounted(async () => {
  await load()
  resetRequestForm()
  resetCertificateForm()
})
</script>

<template>
  <section class="page-head head-wide">
    <div>
      <h2>Certificates</h2>
      <p class="muted">{{ certificates.length }} certificate(s) for {{ requests.length }} request(s)</p>
    </div>
    <div class="filters">
      <button class="btn" type="button" :disabled="loading" title="Refresh" aria-label="Refresh" @click="load">
        <span class="refresh-icon" :class="{ spinning: loading }" aria-hidden="true">↻</span>
      </button>
      <RouterLink
        v-if="route.params.id"
        class="btn btn-primary"
        :to="{ name: 'organization-certificate-request-new', params: { id: route.params.id } }"
      >New certificate request</RouterLink>
      <RouterLink v-if="!isMember" class="btn" :to="backLocation">{{ backLabel }}</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <!-- Requests -->
  <!-- On an organization page, creation goes through the dedicated new page;
       the inline form only remains there for editing an existing request. -->
  <form v-if="!route.params.id || editingRequest" class="card form" @submit.prevent="submitRequest">
    <h3>{{ editingRequest ? `Edit request #${requestForm.id}` : 'New certificate request' }}</h3>
    <div class="grid">
      <div v-if="editingRequest" class="field">
        <label for="request-organization">Organization</label>
        <select
          id="request-organization"
          v-model="requestForm.organization"
          required
          @change="requestForm.organizationProvider = ''; requestForm.account = ''"
        >
          <option value="" disabled>Select an organization…</option>
          <option
            v-for="organization in organizations"
            :key="organization.id"
            :value="`/api/organizations/${organization.id}`"
          >
            {{ organization.name }}
          </option>
        </select>
        <p v-if="requestViolations.organization" class="field-error">{{ requestViolations.organization }}</p>
      </div>
      <input v-else type="hidden" v-model="requestForm.organization" />

      <div class="field">
        <label for="request-provider">DNS provider</label>
        <select
          v-if="organizationProviderOptions.length"
          id="request-provider"
          v-model="requestForm.organizationProvider"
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
              :disabled="!newProvider || !requestForm.organization"
              @click="configureProvider"
            >Add</button>
          </div>
        </div>
        <p v-if="requestViolations.organizationProvider" class="field-error">
          {{ requestViolations.organizationProvider }}
        </p>
      </div>

      <div class="field">
        <label for="request-account">ACME account</label>
        <select id="request-account" v-model="requestForm.account" required>
          <option value="" disabled>Select an ACME account…</option>
          <option v-for="account in accountOptions" :key="account.id" :value="`/api/acme_accounts/${account.id}`">
            {{ account.email }}
          </option>
        </select>
        <p v-if="!accountOptions.length" class="muted">No ACME account for this organization.</p>
        <p v-if="requestViolations.account" class="field-error">{{ requestViolations.account }}</p>
      </div>

      <div class="field">
        <label for="request-domain">Domain</label>
        <input id="request-domain" v-model="requestForm.domain" type="text" required placeholder="example.com" />
        <p v-if="requestViolations.domain" class="field-error">{{ requestViolations.domain }}</p>
      </div>
      <div class="field">
        <label for="request-sans">SANs (comma separated)</label>
        <input id="request-sans" v-model="requestForm.sans" type="text" placeholder="www.example.com, *.example.com" />
        <p v-if="requestViolations.sans" class="field-error">{{ requestViolations.sans }}</p>
      </div>
      <div class="field">
        <label for="request-key-type">Key type</label>
        <select id="request-key-type" v-model="requestForm.keyType">
          <option v-for="keyType in KEY_TYPES" :key="keyType" :value="keyType">{{ keyType }}</option>
        </select>
        <p v-if="requestViolations.keyType" class="field-error">{{ requestViolations.keyType }}</p>
      </div>
      <div v-if="editingRequest" class="field">
        <label for="request-status">Status</label>
        <select id="request-status" v-model="requestForm.status">
          <option v-for="status in REQUEST_STATUSES" :key="status" :value="status">{{ status }}</option>
        </select>
        <p v-if="requestViolations.status" class="field-error">{{ requestViolations.status }}</p>
      </div>
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="requestSaving || !requestForm.organization || !requestForm.account">
        {{ requestSaving ? 'Saving…' : editingRequest ? 'Save request' : 'Create request' }}
      </button>
      <button v-if="editingRequest" type="button" class="btn" @click="resetRequestForm">Cancel</button>
    </div>
  </form>

  <div class="card card-wide">
    <div class="card-head">
      <h3>Certificate requests</h3>
      <input v-model="requestSearch" class="search" type="search" placeholder="Filter by domain, SAN or email…" />
    </div>
    <table v-if="filteredRequests.length" class="table">
      <thead>
        <tr>
          <th>Domain</th>
          <th>Organization</th>
          <th>DNS provider</th>
          <th>ACME account</th>
          <th>Status</th>
          <th>Created</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="request in filteredRequests" :key="request.id">
          <td>
            <div>{{ request.domain }}</div>
            <div v-if="request.sans.length" class="muted small">{{ request.sans.join(', ') }}</div>
          </td>
          <td>{{ organizationName(request.organization) }}</td>
          <td>{{ providerName(request.organizationProvider) }}</td>
          <td>{{ accountLabel(request.account) }}</td>
          <td><span class="badge" :class="`badge-${request.status}`">{{ request.status }}</span></td>
          <td class="muted">{{ formatDate(request.createdAt) }}</td>
          <td class="right">
            <RouterLink
              v-if="route.params.id"
              class="btn btn-small"
              :to="showLocation(request)"
            >Show</RouterLink>
            <button v-else class="btn btn-small" @click="editRequest(request)">Edit</button>
            <button class="btn btn-small btn-danger" @click="removeRequest(request)">Delete</button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No request matches.</p>
  </div>

  <!-- Certificates: created by the ACME worker, edited here -->
  <form v-if="editingCertificate" class="card form" @submit.prevent="submitCertificate">
    <h3>Edit certificate #{{ certificateForm.id }}</h3>
    <div class="grid">
      <div class="field">
        <label for="certificate-request">Certificate request</label>
        <select id="certificate-request" v-model="certificateForm.certificateRequest" required>
          <option value="" disabled>Select a request…</option>
          <option
            v-for="request in availableRequests"
            :key="request.id"
            :value="`/api/certificate_requests/${request.id}`"
          >
            {{ requestLabel(request) }}
          </option>
        </select>
        <p v-if="certificateViolations.certificateRequest" class="field-error">
          {{ certificateViolations.certificateRequest }}
        </p>
      </div>
      <div class="field">
        <label for="certificate-status">Status</label>
        <select id="certificate-status" v-model="certificateForm.status">
          <option v-for="status in CERTIFICATE_STATUSES" :key="status" :value="status">{{ status }}</option>
        </select>
        <p v-if="certificateViolations.status" class="field-error">{{ certificateViolations.status }}</p>
      </div>
      <div class="field">
        <label for="certificate-storage">Storage path</label>
        <input id="certificate-storage" v-model="certificateForm.storagePath" type="text" placeholder="/certs/example.com" />
        <p v-if="certificateViolations.storagePath" class="field-error">{{ certificateViolations.storagePath }}</p>
      </div>
      <div class="field">
        <label for="certificate-issued">Issued at</label>
        <input id="certificate-issued" v-model="certificateForm.issuedAt" type="datetime-local" />
        <p v-if="certificateViolations.issuedAt" class="field-error">{{ certificateViolations.issuedAt }}</p>
      </div>
      <div class="field">
        <label for="certificate-expires">Expires at</label>
        <input id="certificate-expires" v-model="certificateForm.expiresAt" type="datetime-local" />
        <p v-if="certificateViolations.expiresAt" class="field-error">{{ certificateViolations.expiresAt }}</p>
      </div>
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="certificateSaving || !certificateForm.certificateRequest">
        {{ certificateSaving ? 'Saving…' : editingCertificate ? 'Save certificate' : 'Create certificate' }}
      </button>
      <button v-if="editingCertificate" type="button" class="btn" @click="resetCertificateForm">Cancel</button>
    </div>
  </form>

  <!-- Hidden on organization pages; still shown on the plain /certificates page. -->
  <div v-if="!route.params.id" class="card card-wide">
    <div class="card-head">
      <h3>Issued certificates</h3>
      <select v-model="certificateStatusFilter" class="search">
        <option value="">All statuses</option>
        <option v-for="status in CERTIFICATE_STATUSES" :key="status" :value="status">{{ status }}</option>
      </select>
    </div>
    <table v-if="filteredCertificates.length" class="table">
      <thead>
        <tr>
          <th>Domain</th>
          <th>Status</th>
          <th>Storage path</th>
          <th>Expires</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="certificate in filteredCertificates" :key="certificate.id">
          <td>
            <div>{{ certificate.certificateRequest?.domain }}</div>
            <div v-if="certificate.certificateRequest?.sans?.length" class="muted small">
              {{ certificate.certificateRequest.sans.join(', ') }}
            </div>
          </td>
          <td><span class="badge" :class="`badge-${certificate.status}`">{{ certificate.status }}</span></td>
          <td class="muted">{{ certificate.storagePath || '–' }}</td>
          <td class="muted">{{ formatDate(certificate.expiresAt) }}</td>
          <td class="right">
            <button class="btn btn-small" @click="editCertificate(certificate)">Edit</button>
            <button class="btn btn-small btn-danger" @click="removeCertificate(certificate)">Delete</button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else class="empty">No certificate matches.</p>
  </div>
</template>
