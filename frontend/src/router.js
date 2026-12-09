import { createRouter, createWebHistory } from 'vue-router'
import { defaultRoute, isAdmin, isAuthenticated } from './auth'
import AdministrationView from './views/AdministrationView.vue'
import CertificateRequestsView from './views/CertificateRequestsView.vue'
import KeyTypeCreateView from './views/KeyTypeCreateView.vue'
import KeyTypesView from './views/KeyTypesView.vue'
import LoginView from './views/LoginView.vue'
import OrganizationCreateView from './views/OrganizationCreateView.vue'
import OrganizationsView from './views/OrganizationsView.vue'
import ProviderParametersView from './views/ProviderParametersView.vue'
import ProvidersView from './views/ProvidersView.vue'
import ServersView from './views/ServersView.vue'
import UserCreateView from './views/UserCreateView.vue'
import UsersView from './views/UsersView.vue'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', name: 'login', component: LoginView },
    { path: '/', redirect: () => defaultRoute() },
    { path: '/organizations', name: 'organizations', component: OrganizationsView },
    {
      path: '/organizations/new',
      name: 'organization-new',
      component: OrganizationCreateView,
      meta: { requiresAdmin: true },
    },
    { path: '/users', name: 'users', component: UsersView },
    { path: '/users/new', name: 'user-new', component: UserCreateView },
    { path: '/certificates', name: 'certificates', component: CertificateRequestsView },
    { path: '/administration/providers', name: 'administration-providers', component: ProvidersView, meta: { requiresAdmin: true } },
    {
      path: '/administration/providers/:id/parameters',
      name: 'administration-provider-parameters',
      component: ProviderParametersView,
      meta: { requiresAdmin: true },
    },
    { path: '/administration', name: 'administration', component: AdministrationView, meta: { requiresAdmin: true } },
    { path: '/administration/servers', name: 'acme-servers', component: ServersView, meta: { requiresAdmin: true } },
    { path: '/administration/key-types', name: 'acme-key-types', component: KeyTypesView, meta: { requiresAdmin: true } },
    { path: '/administration/key-types/new', name: 'acme-key-types-new', component: KeyTypeCreateView, meta: { requiresAdmin: true } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

router.beforeEach((to) => {
  if (to.name !== 'login' && !isAuthenticated.value) {
    return { name: 'login', query: to.fullPath !== '/' ? { redirect: to.fullPath } : {} }
  }
  if (to.name === 'login' && isAuthenticated.value) {
    return defaultRoute()
  }
  if (to.meta.requiresAdmin && !isAdmin.value) {
    return defaultRoute()
  }
})

export default router
