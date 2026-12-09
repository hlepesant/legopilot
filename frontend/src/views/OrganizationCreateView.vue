<script setup>
import { reactive, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { api, ApiError } from '../api'

const router = useRouter()

const form = reactive({ name: '' })
const violations = ref({})
const saving = ref(false)
const error = ref('')

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  try {
    await api.organizations.create({ name: form.name })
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
      <h2>New organization</h2>
      <p class="muted">Only administrators can create organizations.</p>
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
      <button type="submit" class="btn btn-primary" :disabled="saving">
        {{ saving ? 'Creating…' : 'Create organization' }}
      </button>
      <RouterLink class="btn" to="/organizations">Cancel</RouterLink>
    </div>
  </form>
</template>
