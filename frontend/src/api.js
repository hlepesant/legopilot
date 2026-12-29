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
    used: (id) => request(`/organizations/${id}/used`),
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
    update: (id, data) => request(`/providers/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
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
    // Queues the real revocation (`lego certificates revoke`) in the worker.
    revoke: (id) => request(`/certificates/${id}/revoke`, { method: 'POST' }),
    // ZIP archive of every stored file (crt / issuer-crt / key / json):
    // binary response, cannot go through request(), which parses JSON.
    downloadArchive: async (id) => {
      const token = authToken()
      const response = await fetch(`${API_BASE}/certificates/${id}/download-archive`, {
        headers: {
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
      })

      if (!response.ok) {
        if (response.status === 401) {
          clearSession()
          window.location.assign('/login')
        }
        throw new ApiError(response.status, await response.json().catch(() => null))
      }

      const disposition = response.headers.get('Content-Disposition') ?? ''
      const encoded = disposition.match(/filename\*=UTF-8''([^;]+)/)
      const plain = disposition.match(/filename=(?:"([^"]+)"|([^;]+))/)
      const filename = encoded
        ? decodeURIComponent(encoded[1])
        : plain?.[1] ?? plain?.[2]?.trim() ?? `certificate-${id}.zip`

      return { blob: await response.blob(), filename }
    },
    // Stored file content (crt / issuer-crt / key) from the database,
    // for display in a popup: cannot go through request(), which parses JSON.
    content: async (id, file) => {
      const token = authToken()
      const response = await fetch(`${API_BASE}/certificates/${id}/download/${file}`, {
        headers: {
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
      })

      if (!response.ok) {
        if (response.status === 401) {
          clearSession()
          window.location.assign('/login')
        }
        throw new ApiError(response.status, await response.json().catch(() => null))
      }

      const disposition = response.headers.get('Content-Disposition') ?? ''
      const encoded = disposition.match(/filename\*=UTF-8''([^;]+)/)
      const plain = disposition.match(/filename=(?:"([^"]+)"|([^;]+))/)
      const filename = encoded
        ? decodeURIComponent(encoded[1])
        : plain?.[1] ?? plain?.[2]?.trim() ?? `certificate-${id}-${file}`

      return { text: await response.text(), filename }
    },
  },
  certificateRequests: {
    list: (params) => request(`/certificate_requests${query(params)}`),
    get: (id) => request(`/certificate_requests/${id}`),
    create: (data) => request('/certificate_requests', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/certificate_requests/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/certificate_requests/${id}`, { method: 'DELETE' }),
    // Queues the renewal (`lego run --renew-force`) in the worker.
    renew: (id) => request(`/certificate_requests/${id}/renew`, { method: 'POST' }),
  },
  acmeAccounts: {
    list: (params) => request(`/acme_accounts${query(params)}`),
    get: (id) => request(`/acme_accounts/${id}`),
    pendingInQueue: () => request('/pending_acme_accounts'),
    create: (data) => request('/acme_accounts', { method: 'POST', body: JSON.stringify(data) }),
    remove: (id) => request(`/acme_accounts/${id}`, { method: 'DELETE' }),
    // Queues a `lego accounts keyrollover` in the worker (same key type).
    rolloverKey: (id) => request(`/acme_accounts/${id}/rollover-key`, { method: 'POST' }),
    // Queues a `lego accounts recover` in the worker (unregistered accounts).
    recover: (id) => request(`/acme_accounts/${id}/recover`, { method: 'POST' }),
    // Queues an account import (existing private key) in the worker.
    import: (data) => request('/acme_accounts/import', { method: 'POST', body: JSON.stringify(data) }),
    used: (id) => request(`/acme_accounts/${id}/used`),
    // Binary (ZIP) response: cannot go through request(), which parses JSON.
    download: async (id) => {
      const token = authToken()
      const response = await fetch(`${API_BASE}/acme_accounts/${id}/download`, {
        headers: {
          Accept: 'application/zip',
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
      })

      if (!response.ok) {
        if (response.status === 401) {
          clearSession()
          window.location.assign('/login')
        }
        throw new ApiError(response.status, await response.json().catch(() => null))
      }

      const disposition = response.headers.get('Content-Disposition') ?? ''
      const encoded = disposition.match(/filename\*=UTF-8''([^;]+)/)
      const plain = disposition.match(/filename="([^"]+)"/)
      const filename = encoded
        ? decodeURIComponent(encoded[1])
        : plain?.[1] ?? `acme-account-${id}.zip`

      return { blob: await response.blob(), filename }
    },
  },
  acmeServers: {
    list: (params) => request(`/acme_servers${query(params)}`),
    create: (data) => request('/acme_servers', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/acme_servers/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/acme_servers/${id}`, { method: 'DELETE' }),
    used: (id) => request(`/acme_servers/${id}/used`),
  },
  system: {
    encryptionKeyStatus: () => request('/encryption_key_status'),
  },
  apiKeys: {
    list: (params) => request(`/api_keys${query(params)}`),
    get: (id) => request(`/api_keys/${id}`),
    create: (data) => request('/api_keys', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/api_keys/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/api_keys/${id}`, { method: 'DELETE' }),
  },
  apiKeyCertificateRequests: {
    list: (params) => request(`/api_key_certificate_requests${query(params)}`),
    create: (data) => request('/api_key_certificate_requests', { method: 'POST', body: JSON.stringify(data) }),
    remove: (id) => request(`/api_key_certificate_requests/${id}`, { method: 'DELETE' }),
  },
  acmeKeyTypes: {
    list: (params) => request(`/acme_key_types${query(params)}`),
    create: (data) => request('/acme_key_types', { method: 'POST', body: JSON.stringify(data) }),
    update: (id, data) => request(`/acme_key_types/${id}`, { method: 'PATCH', body: JSON.stringify(data) }),
    remove: (id) => request(`/acme_key_types/${id}`, { method: 'DELETE' }),
    used: (id) => request(`/acme_key_types/${id}/used`),
  },
}
