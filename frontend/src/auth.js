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
export const isManager = computed(() => user.value?.role === 'manager')
export const isMember = computed(() => user.value?.role === 'member')
export const authToken = () => token.value

/**
 * Landing page after login, by role:
 * - admin: the organizations list (all organizations, plus Administration)
 * - manager: their organization management page
 * - member: the certificates of their organization
 */
export function defaultRoute() {
  if (isAdmin.value) {
    return '/organizations'
  }
  if (isManager.value) {
    return '/manager'
  }
  const organizationId = user.value?.organization
  return organizationId ? `/organizations/${organizationId}/certificate_request` : '/organizations'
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
