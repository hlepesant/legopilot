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

  <div class="card">
    <ul class="admin-menu">
      <li>
        <RouterLink class="btn" :to="{ name: 'administration-providers' }">DNS Providers</RouterLink>
      </li>
      <li>
        <RouterLink class="btn" :to="{ name: 'acme-servers' }">ACME servers</RouterLink>
      </li>
      <li>
        <RouterLink class="btn" :to="{ name: 'acme-key-types' }">ACME key types</RouterLink>
      </li>
      <li>
        <RouterLink class="btn" :to="{ name: 'administration-api-keys' }">API keys</RouterLink>
      </li>
    </ul>
  </div>
</template>
