<script setup>
import { reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { defaultRoute, setSession } from '../auth'

const route = useRoute()
const router = useRouter()

const form = reactive({ email: '', password: '' })
const error = ref('')
const loading = ref(false)

async function submit() {
  loading.value = true
  error.value = ''
  try {
    const { token } = await api.auth.login(form.email, form.password)
    setSession(token, null)
    const user = await api.auth.me()
    setSession(token, user)
    const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : defaultRoute()
    await router.push(redirect)
  } catch (e) {
    error.value = e.status === 401 ? 'Invalid email or password.' : e.message
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="login-wrap">
    <form class="card form login-card" @submit.prevent="submit">
      <img class="login-logo" src="/logos/LegoPilot_logo03.png" alt="Lego Pilot" width="140" height="140" />
      <div>
        <h2>Sign in</h2>
        <p class="muted">Use your account from the users table.</p>
      </div>

      <p v-if="error" class="alert alert-error">{{ error }}</p>

      <div class="field">
        <label for="login-email">Email</label>
        <input id="login-email" v-model="form.email" type="email" required autocomplete="username" autofocus />
      </div>
      <div class="field">
        <label for="login-password">Password</label>
        <input
          id="login-password"
          v-model="form.password"
          type="password"
          required
          autocomplete="current-password"
        />
      </div>

      <button type="submit" class="btn btn-primary" :disabled="loading">
        {{ loading ? 'Signing in…' : 'Sign in' }}
      </button>
    </form>
  </div>
</template>
