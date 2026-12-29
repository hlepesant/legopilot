import { createRouter, createWebHistory } from 'vue-router'
import { currentUser, defaultRoute, isAdmin, isAuthenticated, isManager, isMember } from './auth'
import AccountCreateView from './views/AccountCreateView.vue'
import AccountImportView from './views/AccountImportView.vue'
import ApiKeyCreateView from './views/ApiKeyCreateView.vue'
import ApiKeysView from './views/ApiKeysView.vue'
import AccountsView from './views/AccountsView.vue'
import AdministrationView from './views/AdministrationView.vue'
import CertificateRequestCreateView from './views/CertificateRequestCreateView.vue'
import CertificateRequestShowView from './views/CertificateRequestShowView.vue'
import CertificateRequestsView from './views/CertificateRequestsView.vue'
import KeyTypeCreateView from './views/KeyTypeCreateView.vue'
import KeyTypesView from './views/KeyTypesView.vue'
import LoginView from './views/LoginView.vue'
import ManagerView from './views/ManagerView.vue'
import OrganizationCreateView from './views/OrganizationCreateView.vue'
import OrganizationEditView from './views/OrganizationEditView.vue'
import OrganizationProviderCreateView from './views/OrganizationProviderCreateView.vue'
import OrganizationProviderInfoView from './views/OrganizationProviderInfoView.vue'
import OrganizationProvidersView from './views/OrganizationProvidersView.vue'
import OrganizationsView from './views/OrganizationsView.vue'
import ProviderCreateView from './views/ProviderCreateView.vue'
import ProviderParametersView from './views/ProviderParametersView.vue'
import ProvidersView from './views/ProvidersView.vue'
import ServerCreateView from './views/ServerCreateView.vue'
import ServersView from './views/ServersView.vue'
import UserCreateView from './views/UserCreateView.vue'
import UserEditView from './views/UserEditView.vue'
import UsersView from './views/UsersView.vue'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', name: 'login', component: LoginView },
    { path: '/', redirect: () => defaultRoute() },
    { path: '/manager', name: 'manager', component: ManagerView },
    { path: '/organizations', name: 'organizations', component: OrganizationsView },
    {
      path: '/organizations/new',
      name: 'organization-new',
      component: OrganizationCreateView,
      meta: { requiresAdmin: true },
    },
    {
      path: '/organizations/:id/edit',
      name: 'organization-edit',
      component: OrganizationEditView,
    },
    {
      path: '/organizations/:id/users',
      name: 'organization-users',
      component: UsersView,
    },
    {
      path: '/organizations/:id/users/:userId/edit',
      name: 'organization-user-edit',
      component: UserEditView,
    },
    {
      path: '/organizations/:id/providers',
      name: 'organization-providers',
      component: OrganizationProvidersView,
    },
    {
      path: '/organizations/:id/providers/new',
      name: 'organization-provider-new',
      component: OrganizationProviderCreateView,
    },
    {
      path: '/organizations/:id/providers/:associationId/info',
      name: 'organization-provider-info',
      component: OrganizationProviderInfoView,
    },
    {
      path: '/organizations/:id/accounts',
      name: 'organization-accounts',
      component: AccountsView,
    },
    {
      path: '/organizations/:id/accounts/new',
      name: 'organization-account-new',
      component: AccountCreateView,
    },
    {
      path: '/organizations/:id/accounts/import',
      name: 'organization-account-import',
      component: AccountImportView,
    },
    { path: '/users', name: 'users', component: UsersView },
    { path: '/users/new', name: 'user-new', component: UserCreateView },
    { path: '/certificates', name: 'certificates', component: CertificateRequestsView },
    {
      path: '/organizations/:id/certificate_request',
      name: 'organization-certificate-request',
      component: CertificateRequestsView,
    },
    {
      path: '/organizations/:id/certificate_request/new',
      name: 'organization-certificate-request-new',
      component: CertificateRequestCreateView,
    },
    {
      path: '/organizations/:id/certificate_request/:requestId/show',
      name: 'organization-certificate-request-show',
      component: CertificateRequestShowView,
    },
    { path: '/accounts', name: 'acme-accounts', component: AccountsView },
    { path: '/accounts/new', name: 'acme-accounts-new', component: AccountCreateView },
    { path: '/administration/providers', name: 'administration-providers', component: ProvidersView, meta: { requiresAdmin: true } },
    { path: '/administration/providers/new', name: 'administration-provider-new', component: ProviderCreateView, meta: { requiresAdmin: true } },
    {
      path: '/administration/providers/:id/parameters',
      name: 'administration-provider-parameters',
      component: ProviderParametersView,
      meta: { requiresAdmin: true },
    },
    { path: '/administration', name: 'administration', component: AdministrationView, meta: { requiresAdmin: true } },
    { path: '/administration/servers', name: 'acme-servers', component: ServersView, meta: { requiresAdmin: true } },
    { path: '/administration/servers/new', name: 'acme-servers-new', component: ServerCreateView, meta: { requiresAdmin: true } },
    { path: '/administration/key-types', name: 'acme-key-types', component: KeyTypesView, meta: { requiresAdmin: true } },
    {
      path: '/organizations/:id/tokens',
      name: 'organization-tokens',
      component: ApiKeysView,
    },
    {
      path: '/organizations/:id/tokens/new',
      name: 'organization-tokens-new',
      component: ApiKeyCreateView,
    },
    { path: '/administration/api-keys', name: 'administration-api-keys', component: ApiKeysView, meta: { requiresAdmin: true } },
    { path: '/administration/api-keys/new', name: 'administration-api-keys-new', component: ApiKeyCreateView, meta: { requiresAdmin: true } },
    { path: '/administration/key-types/new', name: 'acme-key-types-new', component: KeyTypeCreateView, meta: { requiresAdmin: true } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

// Organization-scoped sections a manager may manage for their own organization.
const MANAGER_ROUTES = new Set([
  'manager',
  'organization-users',
  'organization-user-edit',
  'organization-providers',
  'organization-provider-new',
  'organization-provider-info',
  'organization-accounts',
  'organization-account-new',
  'organization-account-import',
  'organization-certificate-request',
  'organization-certificate-request-new',
  'organization-certificate-request-show',
  'organization-tokens',
  'organization-tokens-new',
])

// The only section a member may access: their organization's certificates.
const MEMBER_ROUTES = new Set([
  'organization-certificate-request',
  'organization-certificate-request-new',
  'organization-certificate-request-show',
])

function isOwnOrganization(to) {
  return String(currentUser.value?.organization ?? '') === String(to.params.id ?? '')
}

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
  if (to.name === 'manager' && !isManager.value) {
    return defaultRoute()
  }
  if (isManager.value) {
    // The global "new user" page is reached from an organization's users page
    // with ?organization=/api/organizations/<id>: allow it for their own only.
    const userNewOwnOrganization =
      to.name === 'user-new' &&
      to.query.organization === `/api/organizations/${currentUser.value?.organization}`
    if (
      (!MANAGER_ROUTES.has(to.name) && !userNewOwnOrganization) ||
      (to.params.id !== undefined && !isOwnOrganization(to))
    ) {
      return defaultRoute()
    }
  }
  if (isMember.value) {
    if (!MEMBER_ROUTES.has(to.name) || !isOwnOrganization(to)) {
      return defaultRoute()
    }
  }
})

export default router
