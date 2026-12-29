<script setup>
import { RouterLink } from 'vue-router'
</script>

<template>
  <section class="page-head">
    <div>
      <h2>Administration</h2>
      <p class="muted">Manage the data of the ACME reference tables.</p>
    </div>
  </section>

  <div class="admin-tiles">
    <RouterLink class="admin-tile" :to="{ name: 'administration-providers' }">
      <span class="admin-tile-title">DNS Providers</span>
      <span class="muted">Manage DNS providers.</span>
      <span class="admin-tile-arrow" aria-hidden="true">→</span>
    </RouterLink>
    <RouterLink class="admin-tile" :to="{ name: 'acme-servers' }">
      <span class="admin-tile-title">ACME servers</span>
      <span class="muted">Manage ACME servers.</span>
      <span class="admin-tile-arrow" aria-hidden="true">→</span>
    </RouterLink>
    <RouterLink class="admin-tile" :to="{ name: 'acme-key-types' }">
      <span class="admin-tile-title">ACME key types</span>
      <span class="muted">Manage ACME key types.</span>
      <span class="admin-tile-arrow" aria-hidden="true">→</span>
    </RouterLink>
    <RouterLink class="admin-tile" :to="{ name: 'administration-api-keys' }">
      <span class="admin-tile-title">API keys</span>
      <span class="muted">Manage API keys.</span>
      <span class="admin-tile-arrow" aria-hidden="true">→</span>
    </RouterLink>
  </div>
</template>
