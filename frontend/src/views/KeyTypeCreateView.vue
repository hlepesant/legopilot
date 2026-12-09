<script setup>
import { ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { api } from '../api'

const router = useRouter()

const type = ref('')
const loading = ref(false)
const error = ref('')

async function submit() {
  error.value = ''
  loading.value = true
  try {
    await api.acmeKeyTypes.create({ type: type.value })
    await router.push({ name: 'acme-key-types' })
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <section class="page-head">
    <div>
      <h2>New ACME key type</h2>
      <p class="muted">Add a new ACME key type.</p>
    </div>
    <RouterLink class="btn" :to="{ name: 'acme-key-types' }">Back to ACME key types</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card">
    <form class="form" @submit.prevent="submit">
      <div class="field">
        <label for="type">Type</label>
        <input id="type" v-model="type" type="text" required />
      </div>
      <div class="actions">
        <button class="btn btn-primary" type="submit" :disabled="loading">Create</button>
        <RouterLink class="btn" :to="{ name: 'acme-key-types' }">Cancel</RouterLink>
      </div>
    </form>
  </div>
</template>
