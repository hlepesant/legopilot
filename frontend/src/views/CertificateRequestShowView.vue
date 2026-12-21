<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api } from '../api'
import { formatDate } from '../format'

const route = useRoute()

const certificateRequest = ref(null)
const certificates = ref([])
const filePopup = ref(null)
const filePopupLoading = ref(false)
const filePopupError = ref('')
const showCurlPopup = ref(false)
const apiBase = window.location.origin
const revokingId = ref(null)
const deletingId = ref(null)
const downloadingArchiveId = ref(null)
const renewing = ref(false)
const organization = ref(null)
const provider = ref(null)
const account = ref(null)
const servers = ref([])
const loading = ref(false)
const error = ref('')

const backLocation = {
  name: 'organization-certificate-request',
  params: { id: route.params.id },
}

const dnsProviderLabel = computed(() =>
  provider.value ? `${provider.value.name} (${provider.value.code})` : '–',
)

function idFromIri(iri) {
  return iri?.split('/').pop() ?? null
}

function serverCode(iri) {
  const server = servers.value.find((s) => iri?.endsWith(`/acme_servers/${s.id}`))
  return server ? server.shortcode : null
}

function accountLabel(value) {
  if (!value) return '–'
  const code = serverCode(value.server)
  return code ? `${value.email} (${code})` : value.email
}

async function loadCertificates() {
  certificates.value = await api.certificates.list({
    certificateRequest: `/api/certificate_requests/${route.params.requestId}`,
  })
}

async function revoke(certificate) {
  if (revokingId.value !== null) return
  if (
    !window.confirm(
      'Revoke this certificate? It will be revoked at the certification authority and cannot be undone.',
    )
  ) {
    return
  }
  revokingId.value = certificate.id
  error.value = ''
  try {
    await api.certificates.revoke(certificate.id)
    // The revocation runs asynchronously in the Celery worker: poll the
    // status until it flips to 'revoked' (or give up after ~30 s).
    for (let attempt = 0; attempt < 15; attempt++) {
      await new Promise((resolve) => setTimeout(resolve, 2000))
      await loadCertificates()
      if (certificates.value.find((c) => c.id === certificate.id)?.status === 'revoked') {
        break
      }
    }
    if (certificates.value.find((c) => c.id === certificate.id)?.status !== 'revoked') {
      error.value =
        'Revocation queued; the status has not been updated yet. Refresh the page shortly to check.'
    }
  } catch (e) {
    error.value = e.message
  } finally {
    revokingId.value = null
  }
}

async function renewLatest() {
  if (renewing.value) return
  if (
    !window.confirm(
      'Renew this certificate? A new certificate will be issued for the same domains; the current one stays available until the renewal succeeds.',
    )
  ) {
    return
  }
  renewing.value = true
  error.value = ''
  const initialIds = new Set(certificates.value.map((c) => c.id))
  try {
    await api.certificateRequests.renew(route.params.requestId)
    // The renewal runs asynchronously in the Celery worker (DNS-01 can
    // take a while): poll request + certificates until a new row shows
    // up or the worker leaves the processing state, up to ~3 minutes.
    let renewed = false
    for (let attempt = 0; attempt < 60; attempt++) {
      await new Promise((resolve) => setTimeout(resolve, 3000))
      await loadCertificates()
      certificateRequest.value = await api.certificateRequests.get(route.params.requestId)
      if (certificates.value.some((c) => !initialIds.has(c.id))) {
        renewed = true
        break
      }
      if (certificateRequest.value.status !== 'processing') {
        break
      }
    }
    if (!renewed) {
      error.value =
        certificateRequest.value.status === 'processing'
          ? 'Renewal queued; no new certificate yet. Refresh the page shortly to check.'
          : 'Renewal failed; the previous certificate is unchanged.'
    }
  } catch (e) {
    error.value = e.message
  } finally {
    renewing.value = false
  }
}

async function downloadArchive(certificate) {
  if (downloadingArchiveId.value !== null) return
  downloadingArchiveId.value = certificate.id
  error.value = ''
  try {
    const { blob, filename } = await api.certificates.downloadArchive(certificate.id)
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (e) {
    error.value = e.message
  } finally {
    downloadingArchiveId.value = null
  }
}

async function removeCertificate(certificate) {
  if (deletingId.value !== null) return
  if (
    !window.confirm(
      'Delete this revoked certificate? Its stored contents will be permanently removed.',
    )
  ) {
    return
  }
  deletingId.value = certificate.id
  error.value = ''
  try {
    await api.certificates.remove(certificate.id)
    await loadCertificates()
  } catch (e) {
    error.value = e.message
  } finally {
    deletingId.value = null
  }
}

async function showFile(certificate, file) {
  if (filePopupLoading.value) return
  filePopup.value = { title: file, content: '' }
  filePopupLoading.value = true
  filePopupError.value = ''
  try {
    const { text, filename } = await api.certificates.content(certificate.id, file)
    if (filePopup.value) {
      filePopup.value = { title: filename, content: text }
    }
  } catch (e) {
    filePopupError.value = e.message
  } finally {
    filePopupLoading.value = false
  }
}

function closeFilePopup() {
  filePopup.value = null
  filePopupError.value = ''
}

function onKeydown(event) {
  if (event.key === 'Escape') {
    closeFilePopup()
    showCurlPopup.value = false
  }
}

onMounted(async () => {
  window.addEventListener('keydown', onKeydown)
  loading.value = true
  error.value = ''
  try {
    const requestData = await api.certificateRequests.get(route.params.requestId)
    certificateRequest.value = requestData

    const [organizationData, organizationProviderData, serverList] =
      await Promise.all([
        api.organizations.get(route.params.id),
        requestData.organizationProvider
          ? api.organizationProviders.get(idFromIri(requestData.organizationProvider))
          : Promise.resolve(null),
        api.acmeServers.list(),
      ])

    organization.value = organizationData
    servers.value = serverList
    await loadCertificates()

    provider.value = organizationProviderData
      ? await api.providers.get(idFromIri(organizationProviderData.provider))
      : null
    account.value = requestData.account
      ? await api.acmeAccounts.get(idFromIri(requestData.account))
      : null
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})

onUnmounted(() => {
  window.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <section class="page-head head-wide">
    <div>
      <h2>{{ certificateRequest?.domain ?? 'Certificate request' }}</h2>
      <p class="muted">
        Organization: {{ organization?.name ?? `#${route.params.id}` }}
      </p>
    </div>
    <div class="filters">
      <button
        class="btn btn-primary"
        type="button"
        :disabled="!certificates.length || renewing || certificateRequest?.status === 'processing'"
        title="Issue a new certificate for this request (the current ones are kept)"
        @click="renewLatest"
      >{{ renewing ? 'Renewing…' : 'Renew' }}</button>
      <RouterLink class="btn" :to="backLocation">Back to certificate requests</RouterLink>
    </div>
  </section>

  <p v-if="error" class="alert alert-error">{{ error }}</p>

  <template v-if="certificateRequest">
    <div class="card card-wide">
      <div class="card-head">
        <h3>Certificate request</h3>
      </div>
      <table class="table">
        <tbody>
          <tr>
            <td>SANs</td>
            <td class="mono">{{ certificateRequest.sans?.length ? certificateRequest.sans.join(', ') : '–' }}</td>
          </tr>
          <tr>
            <td>DNS provider</td>
            <td>{{ dnsProviderLabel }}</td>
          </tr>
          <tr>
            <td>ACME account</td>
            <td>{{ accountLabel(account) }}</td>
          </tr>
          <tr>
            <td>Key type</td>
            <td class="mono">{{ certificateRequest.keyType }}</td>
          </tr>
          <tr>
            <td>Status</td>
            <td><span class="badge" :class="`badge-${certificateRequest.status}`">{{ certificateRequest.status }}</span></td>
          </tr>
          <tr>
            <td>Created</td>
            <td class="muted">{{ formatDate(certificateRequest.createdAt) }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="card card-wide">
      <div class="card-head">
        <h3>Certificates</h3>
      </div>
      <table v-if="certificates.length" class="table">
        <thead>
          <tr>
            <th>Status</th>
            <th>Issued at</th>
            <th>Expires at</th>
            <th class="right">Files</th>
            <th class="right">Action</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="certificate in certificates" :key="certificate.id">
            <td><span class="badge" :class="`badge-${certificate.status}`">{{ certificate.status }}</span></td>
            <td class="muted">{{ formatDate(certificate.issuedAt) }}</td>
            <td class="muted">{{ formatDate(certificate.expiresAt) }}</td>
            <td class="right">
              <template v-if="certificate.status !== 'revoked'">
                <button
                  class="btn btn-small mono"
                  type="button"
                  :disabled="!certificate.crtContent"
                  title="Display the .crt file content"
                  @click="showFile(certificate, 'crt')"
                >crt</button>
                <button
                  class="btn btn-small mono"
                  type="button"
                  :disabled="!certificate.issuerCrtContent"
                  title="Display the .issuer.crt file content"
                  @click="showFile(certificate, 'issuer-crt')"
                >issuer_crt</button>
                <button
                  class="btn btn-small mono"
                  type="button"
                  title="Display the .key file content"
                  @click="showFile(certificate, 'key')"
                >key</button>
              </template>
            </td>
            <td class="right">
              <button
                v-if="certificate.status !== 'revoked'"
                class="btn btn-small"
                type="button"
                :disabled="downloadingArchiveId === certificate.id || !certificate.crtContent"
                title="Download an archive of all the certificate files (.crt, .issuer.crt, .key, .json)"
                @click="downloadArchive(certificate)"
              >{{ downloadingArchiveId === certificate.id ? 'Downloading…' : 'Download' }}</button>
              <button
                v-if="certificate.status === 'valid'"
                class="btn btn-small mono"
                type="button"
                title="Display the cURL command to download this certificate"
                @click="showCurlPopup = true"
              >cURL</button>
              <button
                v-if="certificate.status === 'revoked'"
                class="btn btn-small btn-danger"
                type="button"
                :disabled="deletingId !== null"
                title="Delete this revoked certificate"
                @click="removeCertificate(certificate)"
              >{{ deletingId === certificate.id ? 'Deleting…' : 'Delete' }}</button>
              <button
                v-else
                class="btn btn-small btn-danger"
                type="button"
                :disabled="certificate.status !== 'valid' || revokingId !== null"
                :title="certificate.status === 'valid' ? 'Revoke this certificate at the certification authority' : undefined"
                @click="revoke(certificate)"
              >{{ revokingId === certificate.id ? 'Revoking…' : 'Revoke' }}</button>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="empty">No certificate issued yet for this request.</p>
    </div>
  </template>
  <p v-else-if="loading" class="empty">Loading…</p>

  <div v-if="filePopup" class="modal-overlay" @click.self="closeFilePopup">
    <div class="modal" role="dialog" aria-modal="true" :aria-label="filePopup.title">
      <div class="modal-head">
        <h3 class="mono">{{ filePopup.title }}</h3>
        <button class="btn btn-small" type="button" autofocus @click="closeFilePopup">Close</button>
      </div>
      <p v-if="filePopupLoading" class="empty">Loading…</p>
      <p v-else-if="filePopupError" class="alert alert-error">{{ filePopupError }}</p>
      <pre v-else class="file-content mono">{{ filePopup.content }}</pre>
    </div>
  </div>

  <div v-if="showCurlPopup" class="modal-overlay" @click.self="showCurlPopup = false">
    <div class="modal" role="dialog" aria-modal="true" aria-label="cURL example">
      <div class="modal-head">
        <h3>Download a certificate with cURL</h3>
        <button class="btn btn-small" type="button" autofocus @click="showCurlPopup = false">Close</button>
      </div>
      <pre class="file-content mono"># Latest valid certificate of request {{ route.params.requestId }}, as a ZIP archive
# (replace &lt;your-api-token&gt; with a token of this organization):
curl -H "X-API-Key: &lt;your-api-token&gt;" \
  "{{ apiBase }}/api/certificate-downloads/{{ route.params.requestId }}" \
  -o certificate.zip

# …or a single file (?file=crt|issuer-crt|key|json):
curl -H "X-API-Key: &lt;your-api-token&gt;" \
  "{{ apiBase }}/api/certificate-downloads/{{ route.params.requestId }}?file=key" \
  -o certificate.key</pre>
    </div>
  </div>
</template>
