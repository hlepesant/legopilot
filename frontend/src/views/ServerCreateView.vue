<script setup>
import { ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { api } from '../api'

const router = useRouter()

const shortcode = ref('')
const loading = ref(false)
const error = ref('')

async function submit() {
  error.value = ''
  loading.value = true
  try {
    await api.acmeServers.create({ shortcode: shortcode.value })
    await router.push({ name: 'acme-servers' })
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
      <h2>New ACME server</h2>
      <p class="muted">Add a new ACME server.</p>
    </div>
    <RouterLink class="btn" :to="{ name: 'acme-servers' }">Back to ACME servers</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <div class="card">
    <form class="form" @submit.prevent="submit">
      <div class="field">
        <label for="shortcode">Shortcode</label>
        <input id="shortcode" v-model="shortcode" type="text" required />
      </div>
      <div class="actions">
        <button class="btn btn-primary" type="submit" :disabled="loading">Create</button>
        <RouterLink class="btn" :to="{ name: 'acme-servers' }">Cancel</RouterLink>
      </div>
    </form>
  </div>
</template>
