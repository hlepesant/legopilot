<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'

const route = useRoute()
const router = useRouter()

const organizations = ref([])
const servers = ref([])
const keyTypes = ref([])
const form = reactive({
  email: '',
  organization: '',
  server: '',
  keyType: '',
  acceptTos: true,
  eabKid: '',
  eabHmac: '',
})

const selectedServerRequiresEab = computed(() =>
  servers.value.some((server) => `/api/acme_servers/${server.id}` === form.server && server.eab),
)

// EAB servers register with lego's default account email: pre-fill it
// (read-only) so the request also reads naturally while it is pending.
watch(selectedServerRequiresEab, (requiresEab) => {
  form.email = requiresEab ? 'noemail@example.com' : ''
})
const violations = ref({})
const saving = ref(false)
const error = ref('')

// Organization context: from the /organizations/:id/accounts/new route
// parameter when present, otherwise from ?organization=.
const organizationFilter = computed(() => {
  if (typeof route.params.id === 'string' && route.params.id) {
    return `/api/organizations/${route.params.id}`
  }
  return typeof route.query.organization === 'string' ? route.query.organization : ''
})

const backLocation = computed(() =>
  route.params.id
    ? { name: 'organization-accounts', params: { id: route.params.id } }
    : {
        name: 'acme-accounts',
        query: organizationFilter.value ? { organization: organizationFilter.value } : {},
      },
)

onMounted(async () => {
  try {
    const [organizationList, serverList, keyTypeList] = await Promise.all([
      api.organizations.list(),
      api.acmeServers.list({ status: 'enable' }),
      api.acmeKeyTypes.list({ status: 'enable' }),
    ])
    organizations.value = organizationList
    servers.value = serverList
    keyTypes.value = keyTypeList
  } catch (e) {
    error.value = e.message
  }
  form.organization =
    organizationFilter.value ||
    (organizations.value[0] ? `/api/organizations/${organizations.value[0].id}` : '')
  const defaultServer =
    servers.value.find((server) => server.shortcode === 'letsencrypt') ?? servers.value[0]
  form.server = defaultServer ? `/api/acme_servers/${defaultServer.id}` : ''
  const defaultKeyType =
    keyTypes.value.find((keyType) => keyType.type === 'EC384') ?? keyTypes.value[0]
  form.keyType = defaultKeyType ? `/api/acme_key_types/${defaultKeyType.id}` : ''
})

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  try {
    await api.acmeAccounts.create({
      // With EAB, registration runs without an email (some CAs reject
      // one); the worker reads it back from the created account.json.
      // The pre-filled default is only for display (form + pending list).
      email: form.email,
      organization: form.organization,
      server: form.server,
      keyType: form.keyType,
      acceptTos: form.acceptTos,
      ...(selectedServerRequiresEab.value
        ? { eabKid: form.eabKid, eabHmac: form.eabHmac }
        : {}),
    })
    await router.push(backLocation.value)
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
</script>

<template>
  <section class="page-head">
    <div>
      <h2>New ACME account</h2>
      <p class="muted">Add a new ACME account.</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to ACME accounts</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form class="card form" @submit.prevent="submit">
    <div class="grid">
      <div class="field">
        <label for="account-email">Email</label>
        <input
          id="account-email"
          v-model="form.email"
          type="email"
          :required="!selectedServerRequiresEab"
          :readonly="selectedServerRequiresEab"
          :placeholder="selectedServerRequiresEab ? 'Recovered from the created account' : undefined"
          maxlength="255"
          autofocus
        />
        <p v-if="selectedServerRequiresEab" class="muted">
          This server requires EAB: the email is recovered from the account created on the server.
        </p>
        <p v-if="violations.email" class="field-error">{{ violations.email }}</p>
      </div>
      <input type="hidden" v-model="form.organization" />
      <div class="field">
        <label for="account-server">Server</label>
        <select id="account-server" v-model="form.server" required>
          <option value="" disabled>Select a server…</option>
          <option
            v-for="server in servers"
            :key="server.id"
            :value="`/api/acme_servers/${server.id}`"
          >
            {{ server.shortcode }}
          </option>
        </select>
        <p v-if="violations.server" class="field-error">{{ violations.server }}</p>
      </div>
      <div class="field">
        <label for="account-key-type">Key type</label>
        <select id="account-key-type" v-model="form.keyType" required>
          <option value="" disabled>Select a key type…</option>
          <option
            v-for="keyType in keyTypes"
            :key="keyType.id"
            :value="`/api/acme_key_types/${keyType.id}`"
          >
            {{ keyType.type }}
          </option>
        </select>
        <p v-if="violations.keyType" class="field-error">{{ violations.keyType }}</p>
      </div>
      <div class="field">
        <label for="account-accept-tos">Accept TOS</label>
        <input id="account-accept-tos" v-model="form.acceptTos" type="checkbox" />
        <p v-if="violations.acceptTos" class="field-error">{{ violations.acceptTos }}</p>
      </div>
    </div>
    <div v-if="selectedServerRequiresEab" class="grid">
      <div class="field">
        <label for="account-eab-kid">EAB key identifier</label>
        <input id="account-eab-kid" v-model="form.eabKid" type="text" required maxlength="255" />
        <p v-if="violations.eabKid" class="field-error">{{ violations.eabKid }}</p>
      </div>
      <div class="field">
        <label for="account-eab-hmac">EAB HMAC key</label>
        <input id="account-eab-hmac" v-model="form.eabHmac" type="password" required maxlength="1024" autocomplete="off" />
        <p v-if="violations.eabHmac" class="field-error">{{ violations.eabHmac }}</p>
      </div>
    </div>
    <p v-if="!organizations.length || !servers.length || !keyTypes.length" class="muted">
      An organization, a server and a key type are required to create an ACME account.
    </p>
    <div class="actions">
      <button
        type="submit"
        class="btn btn-primary"
        :disabled="saving || !form.organization || !form.server || !form.keyType"
      >
        {{ saving ? 'Creating…' : 'Create account' }}
      </button>
      <RouterLink class="btn" :to="backLocation">Cancel</RouterLink>
    </div>
  </form>
</template>
