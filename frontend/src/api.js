import { authToken, clearSession } from './auth'

const API_BASE = import.meta.env.VITE_API_BASE || '/api'

export class ApiError extends Error {
  constructor(status, data) {
    super(data?.detail || data?.message || `HTTP ${status}`)
    this.name = 'ApiError'
    this.status = status
    this.data = data
    this.violations = data?.violations ?? []
  }
}

async function request(path, options = {}) {
  const token = authToken()
  const response = await fetch(`${API_BASE}${path}`, {
    ...options,
    headers: {
      Accept: 'application/json',
      ...(options.body ? { 'Content-Type': 'application/json' } : {}),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...options.headers,
    },
  })

  if (response.status === 204) {
    return null
  }

  const data = await response.json().catch(() => null)

  if (!response.ok) {
    if (response.status === 401 && path !== '/login') {
      clearSession()
      window.location.assign('/login')
    }
    throw new ApiError(response.status, data)
  }

  return data
}

function query(params) {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params ?? {})) {
    if (value !== '' && value !== null && value !== undefined) {
      search.append(key, value)
    }
  }
  const qs = search.toString()
  return qs ? `?${qs}` : ''
}

export const api = {
  auth: {
    login: (email, password) =>
      request('/login', { method: 'POST', body: JSON.stringify({ email, password }) }),
    me: () => request('/me'),
  },
  organizations: {
    list: (params) => request(`/organizations${query(params)}`),
    get: (id) => request(`/organizations/${id}`),
    create: (data) => request('/organizations', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/organizations/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/organizations/${id}`, { method: 'DELETE' }),
  },
  users: {
    list: (params) => request(`/users${query(params)}`),
    get: (id) => request(`/users/${id}`),
    create: (data) => request('/users', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/users/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/users/${id}`, { method: 'DELETE' }),
  },
  providers: {
    list: (params) => request(`/providers${query(params)}`),
    get: (id) => request(`/providers/${id}`),
    create: (data) => request('/providers', { method: 'POST', body: JSON.stringify(data) }),
    remove: (id) => request(`/providers/${id}`, { method: 'DELETE' }),
    used: (id) => request(`/providers/${id}/used`),
  },
  providerParameters: {
    list: (params) => request(`/provider_parameters${query(params)}`),
    create: (data) => request('/provider_parameters', { method: 'POST', body: JSON.stringify(data) }),
  },
  organizationProviderParameters: {
    list: (params) => request(`/organization_provider_parameters${query(params)}`),
    create: (data) => request('/organization_provider_parameters', { method: 'POST', body: JSON.stringify(data) }),
  },
  organizationProviders: {
    list: (params) => request(`/organization_providers${query(params)}`),
    get: (id) => request(`/organization_providers/${id}`),
    create: (data) => request('/organization_providers', { method: 'POST', body: JSON.stringify(data) }),
    remove: (id) => request(`/organization_providers/${id}`, { method: 'DELETE' }),
  },
  certificates: {
    list: (params) => request(`/certificates${query(params)}`),
    create: (data) => request('/certificates', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/certificates/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/certificates/${id}`, { method: 'DELETE' }),
  },
  certificateRequests: {
    list: (params) => request(`/certificate_requests${query(params)}`),
    create: (data) => request('/certificate_requests', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/certificate_requests/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/certificate_requests/${id}`, { method: 'DELETE' }),
  },
  acmeAccounts: {
    list: (params) => request(`/acme_accounts${query(params)}`),
    pendingInQueue: () => request('/pending_acme_accounts'),
    create: (data) => request('/acme_accounts', { method: 'POST', body: JSON.stringify(data) }),
    remove: (id) => request(`/acme_accounts/${id}`, { method: 'DELETE' }),
    used: (id) => request(`/acme_accounts/${id}/used`),
  },
  acmeServers: {
    list: (params) => request(`/acme_servers${query(params)}`),
    create: (data) => request('/acme_servers', { method: 'POST', body: JSON.stringify(data) }),
    remove: (id) => request(`/acme_servers/${id}`, { method: 'DELETE' }),
    used: (id) => request(`/acme_servers/${id}/used`),
  },
  acmeKeyTypes: {
    list: (params) => request(`/acme_key_types${query(params)}`),
    create: (data) => request('/acme_key_types', { method: 'POST', body: JSON.stringify(data) }),
    remove: (id) => request(`/acme_key_types/${id}`, { method: 'DELETE' }),
    used: (id) => request(`/acme_key_types/${id}/used`),
  },
}
