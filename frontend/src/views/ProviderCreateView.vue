<script setup>
import { reactive, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { api, ApiError } from '../api'

const router = useRouter()

const form = reactive({ code: '', name: '' })
const parameters = ref([{ name: '', secret: false, required: true }])
const violations = ref({})
const saving = ref(false)
const error = ref('')

function addParameter() {
  parameters.value.push({ name: '', secret: false, required: true })
}

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''

  const namedParameters = parameters.value
    .map((parameter) => ({ ...parameter, name: parameter.name.trim() }))
    .filter((parameter) => parameter.name)
  if (new Set(namedParameters.map((parameter) => parameter.name)).size !== namedParameters.length) {
    error.value = 'Parameter names must be unique.'
    saving.value = false
    return
  }

  let providerCreated = false
  try {
    const provider = await api.providers.create({ code: form.code, name: form.name })
    providerCreated = true
    for (const parameter of namedParameters) {
      await api.providerParameters.create({
        provider: `/api/providers/${provider.id}`,
        name: parameter.name,
        secret: parameter.secret,
        required: parameter.required,
      })
    }
    await router.push({ name: 'administration-providers' })
  } catch (e) {
    if (providerCreated) {
      error.value = `Provider created, but a parameter could not be created: ${e.message}`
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
      <h2>New provider</h2>
      <p class="muted">Add a new DNS provider to the catalog.</p>
    </div>
    <RouterLink class="btn" :to="{ name: 'administration-providers' }">Back to providers</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form class="card form" @submit.prevent="submit">
    <div class="grid">
      <div class="field">
        <label for="provider-code">Code</label>
        <input id="provider-code" v-model="form.code" type="text" required autofocus />
        <p v-if="violations.code" class="field-error">{{ violations.code }}</p>
      </div>
      <div class="field">
        <label for="provider-name">Name</label>
        <input id="provider-name" v-model="form.name" type="text" required />
        <p v-if="violations.name" class="field-error">{{ violations.name }}</p>
      </div>
    </div>
    <h3>Parameters</h3>
    <div class="parameter-rows">
      <div v-for="(parameter, index) in parameters" :key="index" class="parameter-row">
        <div class="field">
          <label :for="`provider-parameter-name-${index}`">Name</label>
          <input
            :id="`provider-parameter-name-${index}`"
            v-model="parameter.name"
            type="text"
            placeholder="e.g. API_TOKEN"
          />
        </div>
        <label class="parameter-check">
          <input v-model="parameter.secret" type="checkbox" />
          is_secret
        </label>
        <label class="parameter-check">
          <input v-model="parameter.required" type="checkbox" />
          required
        </label>
        <button type="button" class="btn btn-small" title="Add another parameter" @click="addParameter">+</button>
      </div>
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="saving">
        {{ saving ? 'Creating…' : 'Create provider' }}
      </button>
      <RouterLink class="btn" :to="{ name: 'administration-providers' }">Cancel</RouterLink>
    </div>
  </form>
</template>
