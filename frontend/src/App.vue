<script setup>
import { computed } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import { clearSession, currentUser, isAdmin, isAuthenticated } from './auth'

const route = useRoute()
const router = useRouter()

// Keep the Administration entry highlighted on every /administration/* page,
// not just on /administration itself.
const isAdministrationActive = computed(
  () => route.path === '/administration' || route.path.startsWith('/administration/'),
)

// Same for the Organizations entry on /organizations/* pages (e.g. /new).
const isOrganizationsActive = computed(
  () => route.path === '/organizations' || route.path.startsWith('/organizations/'),
)

function logout() {
  clearSession()
  router.push({ name: 'login' })
}
</script>

<template>
  <header class="topbar">
    <div class="brand">
      <span class="logo">L</span>
      <div>
        <h1>Lego Web Management</h1>
        <p class="subtitle">Organizations &amp; providers</p>
      </div>
    </div>

    <nav v-if="isAuthenticated" class="nav">
      <RouterLink
        to="/organizations"
        :class="{ 'router-link-active': isOrganizationsActive }"
      >Organizations</RouterLink>
      <RouterLink
        v-if="isAdmin"
        to="/administration"
        :class="{ 'router-link-active': isAdministrationActive }"
      >Administration</RouterLink>
    </nav>

    <div v-if="isAuthenticated" class="session">
      <span class="muted session-email">{{ currentUser?.email }}</span>
      <button type="button" class="btn btn-small" @click="logout">Log out</button>
    </div>
  </header>

  <main class="container">
    <RouterView />
  </main>
</template>
