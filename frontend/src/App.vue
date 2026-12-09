<script setup>
import { RouterLink, RouterView, useRouter } from 'vue-router'
import { clearSession, currentUser, isAdmin, isAuthenticated } from './auth'

const router = useRouter()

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
      <RouterLink to="/organizations">Organizations</RouterLink>
      <RouterLink v-if="isAdmin" to="/administration">Administration</RouterLink>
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
