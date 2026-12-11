<script setup>
import { onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'

const route = useRoute()
const router = useRouter()

const form = reactive({ name: '' })
const violations = ref({})
const loading = ref(false)
const saving = ref(false)
const error = ref('')

onMounted(async () => {
  loading.value = true
  error.value = ''
  try {
    const organization = await api.organizations.get(route.params.id)
    form.name = organization.name
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  try {
    await api.organizations.update(route.params.id, { name: form.name })
    await router.push({ name: 'organizations' })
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
      <h2>Edit organization</h2>
      <p class="muted">Organization #{{ route.params.id }}</p>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form class="card form" @submit.prevent="submit">
    <div class="field">
      <label for="organization-name">Name</label>
      <input
        id="organization-name"
        v-model="form.name"
        type="text"
        required
        maxlength="255"
        placeholder="e.g. Lepesant"
        autofocus
      />
      <p v-if="violations.name" class="field-error">{{ violations.name }}</p>
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="loading || saving">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
      <RouterLink class="btn" to="/organizations">Cancel</RouterLink>
    </div>
  </form>
</template>
