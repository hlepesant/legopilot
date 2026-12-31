<script setup>
import { computed } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import {
  clearSession,
  currentUser,
  defaultRoute,
  isAdmin,
  isAuthenticated,
  isManager,
  isMember,
} from './auth'
import { isDark, toggleTheme } from './theme'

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

// The manager entry stays highlighted on their organization pages too.
const isManagerActive = computed(
  () => route.path === '/manager' || (isManager.value && route.path.startsWith('/organizations/')),
)

const isCertificatesActive = computed(() =>
  route.path.includes('certificate_request'),
)

function logout() {
  clearSession()
  router.push({ name: 'login' })
}
</script>

<template>
  <div class="app-shell">
    <aside v-if="route.name !== 'login'" class="app-sidebar">
      <div class="brand sidebar-brand">
        <img class="sidebar-logo" src="/logos/LetsgoPilot.png" alt="Let'sgo Pilot logo" width="120" height="120" />
        <div>
          <h1>Let'sgo Pilot</h1>
          <p class="subtitle">Organizations &amp; providers</p>
        </div>
      </div>

      <nav v-if="isAuthenticated" class="nav sidebar-nav" aria-label="Main">
        <RouterLink
          v-if="isAdmin"
          to="/organizations"
          :class="{ 'router-link-active': isOrganizationsActive }"
        >Organizations</RouterLink>
        <RouterLink
          v-if="isManager"
          to="/manager"
          :class="{ 'router-link-active': isManagerActive }"
        >My organization</RouterLink>
        <RouterLink
          v-if="isMember"
          :to="defaultRoute()"
          :class="{ 'router-link-active': isCertificatesActive }"
        >Certificates</RouterLink>
        <RouterLink
          v-if="isAdmin"
          to="/administration"
          :class="{ 'router-link-active': isAdministrationActive }"
        >Administration</RouterLink>
      </nav>
    </aside>

    <div class="app-main-wrapper">
      <header class="topbar">
        <h1 v-if="route.name === 'login'" class="topbar-title">Let'sgo Pilot</h1>
        <div class="topbar-actions">
          <button
            type="button"
            class="theme-switch"
            role="switch"
            :aria-checked="isDark"
            aria-label="Dark theme"
            title="Toggle dark theme"
            @click="toggleTheme"
          >
            <span class="theme-switch-track" aria-hidden="true">
              <span class="theme-switch-thumb" />
            </span>
            <span>Dark</span>
          </button>

          <div v-if="isAuthenticated" class="session">
            <span class="muted session-email">{{ currentUser?.email }}</span>
            <button type="button" class="btn btn-small" @click="logout">Log out</button>
          </div>
        </div>
      </header>

      <main class="container">
        <RouterView />
      </main>
    </div>
  </div>
</template>
