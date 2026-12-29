<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'
import { currentUser, isAdmin, isManager } from '../auth'

const route = useRoute()
const router = useRouter()

const organizations = ref([])
const form = reactive({ username: '', email: '', password: '', role: 'member', organization: '' })
const violations = ref({})
const saving = ref(false)
const error = ref('')

// Organization context from the ?organization= query parameter,
// e.g. set by the "Users" action on the organizations page.
const organizationFilter = computed(() =>
  typeof route.query.organization === 'string' ? route.query.organization : '',
)

const cancelLocation = computed(() =>
  isManager.value
    ? { name: 'organization-users', params: { id: currentUser.value.organization } }
    : { name: 'users' },
)

onMounted(async () => {
  try {
    organizations.value = await api.organizations.list()
  } catch (e) {
    error.value = e.message
  }
  form.organization =
    organizationFilter.value ||
    (organizations.value[0] ? `/api/organizations/${organizations.value[0].id}` : '')
})

async function submit() {
  saving.value = true
  violations.value = {}
  error.value = ''
  try {
    await api.users.create({
      username: form.username,
      email: form.email,
      password: form.password,
      role: form.role,
      organization: form.organization,
    })
    await router.push(
      isManager.value
        ? { name: 'organization-users', params: { id: currentUser.value.organization } }
        : { name: 'users' },
    )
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
      <h2>New user</h2>
      <p class="muted">The user is attached to the organization in context.</p>
    </div>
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
          required
          minlength="8"
          autocomplete="new-password"
          placeholder="At least 8 characters"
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
    <p v-if="!organizations.length" class="muted">
      Create an organization first: a user must belong to one.
    </p>
    <div class="actions">
      <button type="submit" class="btn btn-primary" :disabled="saving || !form.organization">
        {{ saving ? 'Creating…' : 'Create user' }}
      </button>
      <RouterLink class="btn" :to="cancelLocation">Cancel</RouterLink>
    </div>
  </form>
</template>
