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
  organization: `/api/organizations/${route.params.id}`,
  email: '',
  server: '',
  keyType: '',
  privateKey: '',
})
const violations = ref({})
const saving = ref(false)
const error = ref('')

const selectedServerRequiresEab = computed(() =>
  servers.value.some((server) => `/api/acme_servers/${server.id}` === form.server && server.eab),
)

// EAB servers use lego's default account email: pre-fill it (read-only),
// like on the account creation form. The worker uses it as the account
// identifier (key file location, `accounts recover --email`).
watch(selectedServerRequiresEab, (requiresEab) => {
  form.email = requiresEab ? 'noemail@example.com' : ''
})

const organizationName = computed(() => {
  const organization = organizations.value.find((o) => `/api/organizations/${o.id}` === form.organization)
  return organization ? organization.name : `#${route.params.id}`
})

const backLocation = computed(() => ({
  name: 'organization-accounts',
  params: { id: route.params.id },
}))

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
    await api.acmeAccounts.import({
      organization: form.organization,
      email: form.email,
      server: form.server,
      keyType: form.keyType,
      privateKey: form.privateKey,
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
      <h2>Import ACME account</h2>
      <p class="muted">Organization: {{ organizationName }}</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to accounts</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form class="card form" @submit.prevent="submit">
    <input type="hidden" v-model="form.organization" />
    <div class="grid">
      <div class="field">
        <label for="import-email">Email</label>
        <input
          id="import-email"
          v-model="form.email"
          type="email"
          :required="!selectedServerRequiresEab"
          :readonly="selectedServerRequiresEab"
          maxlength="255"
          autofocus
        />
        <p v-if="selectedServerRequiresEab" class="muted">
          This server requires EAB: the email is the server's default account email.
        </p>
        <p v-if="violations.email" class="field-error">{{ violations.email }}</p>
      </div>
      <div class="field">
        <label for="import-server">Server</label>
        <select id="import-server" v-model="form.server" required>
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
        <label for="import-key-type">Key type</label>
        <select id="import-key-type" v-model="form.keyType" required>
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
    </div>

    <div class="field">
      <label for="import-private-key">Private key (PEM)</label>
      <textarea
        id="import-private-key"
        v-model="form.privateKey"
        class="mono"
        rows="10"
        required
        spellcheck="false"
        placeholder="-----BEGIN PRIVATE KEY-----"
      />
      <p v-if="violations.privateKey" class="field-error">{{ violations.privateKey }}</p>
    </div>

    <p v-if="!servers.length || !keyTypes.length" class="muted">
      An enabled server and an enabled key type are required to import an ACME account.
    </p>
    <div class="actions">
      <button
        class="btn btn-primary"
        type="submit"
        :disabled="saving || !form.organization || !form.server || !form.keyType || !form.privateKey.trim()"
      >
        {{ saving ? 'Importing…' : 'Import account' }}
      </button>
      <RouterLink class="btn" :to="backLocation">Cancel</RouterLink>
    </div>
  </form>
</template>
