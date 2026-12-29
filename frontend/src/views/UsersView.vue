<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api, ApiError } from '../api'
import { isAdmin, isManager } from '../auth'
import { formatDate, organizationName } from '../format'

const route = useRoute()

const backLocation = computed(() => (isManager.value ? { name: 'manager' } : { name: 'organizations' }))
const backLabel = computed(() => (isManager.value ? 'Back to my organization' : 'Back to organizations'))

const users = ref([])
const organizations = ref([])
const loading = ref(false)
const error = ref('')
const search = ref('')
const roleFilter = ref('')

// Organization context: from the /organizations/:id/users route parameter
// when present, otherwise from the ?organization= query parameter.
const organizationFilter = computed(() => {
  if (typeof route.params.id === 'string' && route.params.id) {
    return `/api/organizations/${route.params.id}`
  }
  return typeof route.query.organization === 'string' ? route.query.organization : ''
})

const newUserLocation = computed(() => ({
  name: 'user-new',
  query: organizationFilter.value ? { organization: organizationFilter.value } : {},
}))

const form = reactive({ id: null, username: '', email: '', password: '', role: 'member', organization: '' })
const violations = ref({})
const saving = ref(false)

const editing = computed(() => form.id !== null)

const filtered = computed(() => {
  const query = search.value.trim().toLowerCase()
  return users.value.filter((user) => {
    if (organizationFilter.value && user.organization !== organizationFilter.value) return false
    if (roleFilter.value && user.role !== roleFilter.value) return false
    if (!query) return true
    return (
      user.username.toLowerCase().includes(query) ||
      (user.email ?? '').toLowerCase().includes(query)
    )
  })
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [userList, organizationList] = await Promise.all([
      api.users.list(),
      api.organizations.list(),
    ])
    users.value = userList
    organizations.value = organizationList
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

function edit(user) {
  Object.assign(form, {
    id: user.id,
    username: user.username,
    email: user.email,
    password: '',
    role: user.role,
    organization: user.organization,
  })
  violations.value = {}
}

function reset() {
  Object.assign(form, { id: null, username: '', email: '', password: '', role: 'member', organization: '' })
  violations.value = {}
}

function handleError(e) {
  if (e instanceof ApiError) {
    violations.value = Object.fromEntries(e.violations.map((v) => [v.propertyPath, v.message]))
    if (!e.violations.length) error.value = e.message
  } else {
    error.value = String(e)
  }
}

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

    await api.users.update(form.id, payload)
    reset()
    await load()
  } catch (e) {
    handleError(e)
  } finally {
    saving.value = false
  }
}

async function setStatus(user, status) {
  error.value = ''
  try {
    if (status === 'disabled' && user.role === 'admin') {
      error.value = 'An administrator cannot be disabled.'
      return
    }
    await api.users.update(user.id, { status })
    await load()
  } catch (e) {
    handleError(e)
  }
}

async function remove(user) {
  if (!window.confirm(`Delete user "${user.username}" permanently?`)) return

  error.value = ''
  try {
    await api.users.remove(user.id)
    if (form.id === user.id) reset()
    await load()
  } catch (e) {
    handleError(e)
  }
}

onMounted(load)
</script>

<template>
  <section class="page-head head-wide">
    <div>
      <h2>Users</h2>
      <p class="muted">{{ users.length }} user(s)</p>
    </div>
    <div class="filters">
      <select v-model="roleFilter" class="search">
        <option value="">All roles</option>
        <option value="admin">admin</option>
        <option value="manager">manager</option>
        <option value="member">member</option>
      </select>
      <input v-model="search" class="search" type="search" placeholder="Filter by username or email…" />
      <RouterLink class="btn btn-primary" :to="newUserLocation">New user</RouterLink>
      <RouterLink class="btn" :to="backLocation">{{ backLabel }}</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <form v-if="editing" class="card form" @submit.prevent="submit">
    <h3>Edit user #{{ form.id }}</h3>
    <div class="grid">
      <div class="field">
        <label for="user-username">Username</label>
        <input id="user-username" v-model="form.username" type="text" required maxlength="255" />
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
      <button type="submit" class="btn btn-primary" :disabled="saving">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
      <button type="button" class="btn" @click="reset">Cancel</button>
    </div>
  </form>

  <div class="card card-wide">
    <table v-if="filtered.length" class="table">
      <thead>
        <tr>
          <th>ID</th>
          <th>Username</th>
          <th>Email</th>
          <th>Role</th>
          <th>Organization</th>
          <th>Created</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="user in filtered" :key="user.id" :class="{ 'row-disabled': user.status === 'disabled' }">
          <td class="mono">{{ user.id }}</td>
          <td>
            {{ user.username }}
            <span v-if="user.status === 'disabled'" class="badge">disabled</span>
          </td>
          <td>{{ user.email }}</td>
          <td><span class="badge" :class="`badge-${user.role}`">{{ user.role }}</span></td>
          <td>{{ organizationName(user.organization, organizations) }}</td>
          <td class="muted">{{ formatDate(user.createdAt) }}</td>
          <td class="right">
            <template v-if="user.status === 'disabled'">
              <button class="btn btn-small" @click="setStatus(user, 'active')">Enable</button>
              <button class="btn btn-small btn-danger" @click="remove(user)">Delete</button>
            </template>
            <template v-else>
              <RouterLink
                v-if="route.params.id"
                class="btn btn-small"
                :to="{ name: 'organization-user-edit', params: { id: route.params.id, userId: user.id } }"
              >Edit</RouterLink>
              <button v-else class="btn btn-small" @click="edit(user)">Edit</button>
              <button v-if="user.role !== 'admin'" class="btn btn-small" @click="setStatus(user, 'disabled')">Disable</button>
            </template>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="loading" class="empty">Loading…</p>
    <p v-else class="empty">No user matches.</p>
  </div>
</template>
