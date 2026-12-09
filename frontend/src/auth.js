import { computed, ref } from 'vue'

const TOKEN_KEY = 'lego.token'
const USER_KEY = 'lego.user'

function readUser() {
  try {
    return JSON.parse(localStorage.getItem(USER_KEY) || 'null')
  } catch {
    return null
  }
}

const token = ref(localStorage.getItem(TOKEN_KEY) || '')
const user = ref(readUser())

export const isAuthenticated = computed(() => Boolean(token.value))
export const currentUser = computed(() => user.value)
export const isAdmin = computed(() => user.value?.role === 'admin')
export const authToken = () => token.value

/**
 * Landing page after login: administrators manage organizations,
 * members land on the certificate requests of their organization.
 */
export function defaultRoute() {
  if (isAdmin.value) {
    return '/organizations'
  }
  const organizationId = user.value?.organization
  return organizationId
    ? `/certificates?organization=/api/organizations/${organizationId}`
    : '/certificates'
}

export function setSession(newToken, newUser) {
  token.value = newToken
  user.value = newUser
  localStorage.setItem(TOKEN_KEY, newToken)
  localStorage.setItem(USER_KEY, JSON.stringify(newUser))
}

export function clearSession() {
  token.value = ''
  user.value = null
  localStorage.removeItem(TOKEN_KEY)
  localStorage.removeItem(USER_KEY)
}
