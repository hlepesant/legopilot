<script setup>
import { onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'
import { isAdmin } from '../auth'

const route = useRoute()
const router = useRouter()

const form = reactive({ username: '', email: '', password: '', role: 'member', organization: '' })
const violations = ref({})
const loading = ref(false)
const saving = ref(false)
const error = ref('')

const backLocation = {
  name: 'organization-users',
  params: { id: route.params.id },
}

onMounted(async () => {
  loading.value = true
  error.value = ''
  try {
    const user = await api.users.get(route.params.userId)
    form.username = user.username
    form.email = user.email
    form.role = user.role
    form.organization = user.organization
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
    const payload = {
      username: form.username,
      email: form.email,
      role: form.role,
      organization: form.organization,
    }
    if (form.password) {
      payload.password = form.password
    }

    await api.users.update(route.params.userId, payload)
    await router.push(backLocation)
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
      <h2>Edit user</h2>
      <p class="muted">User #{{ route.params.userId }}</p>
    </div>
    <RouterLink class="btn" :to="backLocation">Back to users</RouterLink>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form class="card form" @submit.prevent="submit">
    <div class="grid">
      <div class="field">
        <label for="user-username">Username</label>
        <input id="user-username" v-model="form.username" type="text" required maxlength="255" autofocus />
        <p v-if="violations.username" class="field-error">{{ violations.username }}</p>
      </div>
      <div class="field">
        <label for="user-email">Email</label>
        <input id="user-email" v-model="form.email" type="email" required maxlength="255" />
        <p v-if="violations.email" class="field-error">{{ violations.email }}</p>
      </div>
      <div class="field">
        <label for="user-password">Password</label>
        <input
          id="user-password"
          v-model="form.password"
          type="password"
          minlength="8"
          autocomplete="new-password"
          placeholder="Leave empty to keep unchanged"
        />
        <p v-if="violations.password" class="field-error">{{ violations.password }}</p>
      </div>
      <div class="field">
        <label for="user-role">Role</label>
        <select id="user-role" v-model="form.role">
          <option value="member">member</option>
          <option value="manager">manager</option>
          <option value="admin" :disabled="!isAdmin">admin</option>
        </select>
        <p v-if="violations.role" class="field-error">{{ violations.role }}</p>
      </div>
      <input type="hidden" v-model="form.organization" />
    </div>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="loading || saving || !form.organization">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
      <RouterLink class="btn" :to="backLocation">Cancel</RouterLink>
    </div>
  </form>
</template>
