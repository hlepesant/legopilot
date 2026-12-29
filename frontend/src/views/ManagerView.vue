<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { currentUser } from '../auth'

const organizationId = computed(() => currentUser.value?.organization)

// Sections a manager may manage for their own organization.
const tiles = computed(() =>
  organizationId.value
    ? [
        {
          name: 'organization-accounts',
          title: 'Accounts',
          text: 'Manage ACME accounts.',
        },
        {
          name: 'organization-users',
          title: 'Users',
          text: 'Manage organization users.',
        },
        {
          name: 'organization-providers',
          title: 'Providers',
          text: 'Manage organization providers.',
        },
        {
          name: 'organization-certificate-request',
          title: 'Certificates',
          text: 'Manage certificate requests.',
        },
        {
          name: 'organization-tokens',
          title: 'Tokens',
          text: 'Manage API tokens.',
        },
      ]
    : [],
)
</script>

<template>
  <section class="page-head">
    <div>
      <h2>My organization</h2>
      <p class="muted">Manage your organization.</p>
    </div>
  </section>

  <p v-if="!organizationId" class="alert alert-warning">
    Your account is not attached to an organization.
  </p>

  <div class="admin-tiles">
    <RouterLink
      v-for="tile in tiles"
      :key="tile.name"
      class="admin-tile"
      :to="{ name: tile.name, params: { id: organizationId } }"
    >
      <span class="admin-tile-title">{{ tile.title }}</span>
      <span class="muted">{{ tile.text }}</span>
      <span class="admin-tile-arrow" aria-hidden="true">→</span>
    </RouterLink>
  </div>
</template>
