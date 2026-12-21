<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'

const route = useRoute()
const router = useRouter()

const organizations = ref([])
const certificateRequests = ref([])
const form = reactive({
  organization: '',
  name: '',
  status: 'enable',
  expiresAt: '',
})
const selectedRequests = ref([])
const violations = ref({})
const saving = ref(false)
const error = ref('')
const createdToken = ref('')
const createdKeyId = ref(null)

const organizationRequests = computed(() =>
  certificateRequests.value.filter((request) => request.organization === form.organization),
)

onMounted(async () => {
  try {
    const [organizationList, requestList] = await Promise.all([
      api.organizations.list(),
      api.certificateRequests.list(),
    ])
    organizations.value = organizationList
    certificateRequests.value = requestList
    const queriedOrganization =
      typeof route.params.id === 'string' && route.params.id
        ? `/api/organizations/${route.params.id}`
        : typeof route.query.organization === 'string'
          ? route.query.organization
          : ''
    form.organization =
      organizations.value.some((o) => `/api/organizations/${o.id}` === queriedOrganization)
        ? queriedOrganization
        : organizations.value[0]
          ? `/api/organizations/${organizations.value[0].id}`
          : ''
  } catch (e) {
    error.value = e.message
  }
})

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  try {
    const created = await api.apiKeys.create({
      organization: form.organization,
      name: form.name,
      status: form.status,
      expiresAt: form.expiresAt ? new Date(form.expiresAt).toISOString() : null,
    })
    // Display the plain token immediately: it is never shown again.
    createdToken.value = created.token
    createdKeyId.value = created.id

    const linkErrors = []
    for (const requestIri of selectedRequests.value) {
      try {
        await api.apiKeyCertificateRequests.create({
          apiKey: `/api/api_keys/${created.id}`,
          certificateRequest: requestIri,
        })
      } catch (e) {
        linkErrors.push(e.message)
      }
    }
    if (linkErrors.length) {
      error.value = `API key created, but some certificate requests could not be linked: ${linkErrors.join('; ')}`
    }
  } catch (e) {
    if (e instanceof ApiError) {
      violations.value = Object.fromEntries(e.violations.map((v) => [v.propertyPath, v.message]))
      if (!e.violations.length) error.value = e.message
    } else {
      error.value = String(e)
    }
  } finally {
    saving.value = false
  }
}

const backLocation = computed(() =>
  typeof route.params.id === 'string' && route.params.id
    ? { name: 'organization-tokens', params: { id: route.params.id } }
    : {
        name: 'administration-api-keys',
        query: typeof route.query.organization === 'string' ? { organization: route.query.organization } : {},
      },
)

async function done() {
  await router.push(backLocation.value)
}
</script>

<template>
  <section class="page-head">
    <div>
      <h2>New API key</h2>
      <p class="muted">The plain token is shown once, at creation.</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to API keys</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div v-if="createdToken" class="card">
    <div class="form">
      <h3>API key created — copy the token now</h3>
      <p class="muted">It will not be shown again. Only its hash is stored.</p>
      <input class="mono" type="text" readonly :value="createdToken" @click="$event.target.select()" />
      <div class="actions">
        <button class="btn btn-primary" type="button" @click="done">Done</button>
      </div>
    </div>
  </div>

  <form v-else class="card form" @submit.prevent="submit">
    <div class="grid">
      <input v-if="route.params.id" type="hidden" v-model="form.organization" />
      <div v-else class="field">
        <label for="apikey-organization">Organization</label>
        <select id="apikey-organization" v-model="form.organization" required>
          <option value="" disabled>Select an organization…</option>
          <option
            v-for="organization in organizations"
            :key="organization.id"
            :value="`/api/organizations/${organization.id}`"
          >
            {{ organization.name }}
          </option>
        </select>
        <p v-if="violations.organization" class="field-error">{{ violations.organization }}</p>
      </div>
      <div class="field">
        <label for="apikey-name">Name</label>
        <input id="apikey-name" v-model="form.name" type="text" required placeholder="e.g. Monitoring download" />
        <p v-if="violations.name" class="field-error">{{ violations.name }}</p>
      </div>
      <div class="field">
        <label for="apikey-status">Status</label>
        <select id="apikey-status" v-model="form.status">
          <option value="enable">enable</option>
          <option value="disable">disable</option>
        </select>
        <p v-if="violations.status" class="field-error">{{ violations.status }}</p>
      </div>
      <div class="field">
        <label for="apikey-expires">Expires at (optional)</label>
        <input id="apikey-expires" v-model="form.expiresAt" type="datetime-local" />
        <p v-if="violations.expiresAt" class="field-error">{{ violations.expiresAt }}</p>
      </div>
    </div>

    <div class="field">
      <label>Certificate requests to allow</label>
      <div v-for="request in organizationRequests" :key="request.id" class="field">
        <label class="mono">
          <input v-model="selectedRequests" type="checkbox" :value="`/api/certificate_requests/${request.id}`" />
          {{ request.domain }} <span class="muted">({{ request.status }})</span>
        </label>
      </div>
      <p v-if="!organizationRequests.length" class="muted">No certificate request for this organization.</p>
    </div>

    <div class="actions">
      <button class="btn btn-primary" type="submit" :disabled="saving || !form.organization">
        {{ saving ? 'Creating…' : 'Create API key' }}
      </button>
      <RouterLink class="btn" :to="backLocation">Cancel</RouterLink>
    </div>
  </form>
</template>
