import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import AppLayout from '../layouts/AppLayout.vue'
import AuthLayout from '../layouts/AuthLayout.vue'
import PortalLayout from '../layouts/PortalLayout.vue'
import PublicLayout from '../layouts/PublicLayout.vue'
import Dashboard from '../pages/Dashboard.vue'
import ModulePlaceholder from '../pages/ModulePlaceholder.vue'

import Login from '../pages/auth/Login.vue'
import ForgotPassword from '../pages/auth/ForgotPassword.vue'
import ResetPassword from '../pages/auth/ResetPassword.vue'
import AcceptInvitation from '../pages/auth/AcceptInvitation.vue'
import PublicHome from '../pages/public/PublicHome.vue'
import AgentRegister from '../pages/public/AgentRegister.vue'
import RecruitLinkRedirect from '../pages/public/RecruitLinkRedirect.vue'
import PortalDashboard from '../pages/portal/PortalDashboard.vue'
import PortalProfile from '../pages/portal/PortalProfile.vue'
import PortalReferral from '../pages/portal/PortalReferral.vue'
import PortalSettings from '../pages/portal/PortalSettings.vue'
import PortalEarnings from '../pages/portal/PortalEarnings.vue'
import AdminMotorTariffs from '../pages/admin/AdminMotorTariffs.vue'
import AdminCommissionTiers from '../pages/admin/AdminCommissionTiers.vue'
import AdminProductTypes from '../pages/admin/AdminProductTypes.vue'
import AdminAgentCommissionDetail from '../pages/admin/AdminAgentCommissionDetail.vue'
import FreelookReport from '../pages/reports/FreelookReport.vue'
import MailingReport from '../pages/reports/MailingReport.vue'
import PaymentHistoryReport from '../pages/reports/PaymentHistoryReport.vue'
import CancellationReport from '../pages/reports/CancellationReport.vue'
import QuoteList from '../pages/quotes/QuoteList.vue'
import QuoteEdit from '../pages/quotes/QuoteEdit.vue'
import QuoteDetail from '../pages/quotes/QuoteDetail.vue'
import MfaSetup from '../pages/auth/MfaSetup.vue'
import AccessControl from '../pages/admin/AccessControl.vue'
import TenantSettings from '../pages/settings/TenantSettings.vue'
import UserAccount from '../pages/settings/UserAccount.vue'
import CarrierManagement from '../pages/carriers/CarrierManagementV2.vue'
import ProductManagement from '../pages/products/ProductManagementV2.vue'
import ContractManagement from '../pages/contracts/ContractManagement.vue'
import AgentList from '../pages/agents/AgentListV2.vue'
import AgentHierarchy from '../pages/agents/AgentHierarchy.vue'
import AgentRecruitment from '../pages/agents/AgentRecruitment.vue'
import CustomerList from '../pages/customers/CustomerListV2.vue'
import CustomerReferral from '../pages/customers/CustomerReferral.vue'
import PolicyList from '../pages/policies/PolicyListV2.vue'
import ExpiringSoon from '../pages/policies/ExpiringSoon.vue'
import RebateReconciliation from '../pages/commissions/RebateReconciliation.vue'
import ImportFailures from '../pages/settings/ImportFailures.vue'

import { MODULES } from '../types/modules'

const IMPLEMENTED_MODULES = new Set([
  'tenant-settings', 'carriers', 'products', 'contracts',
  'agents', 'customers', 'policies', 'renewal-pipeline', 'collections', 'follow-ups',
  'rebate-reconciliation', 'commission-payout', 'commission-payout-history', 'commission-receipt', 'wht-report',
  'import-failures',
  'agent-support',
  'campaigns',
  // Phase 2 (agent portal)
  'portal-dashboard', 'portal-profile', 'portal-referral', 'portal-settings', 'portal-earnings', 'portal-cases', 'portal-policies',
  // Declared explicitly below under PortalLayout. It MUST be listed here:
  // the auto-generated placeholder routes are children of AppLayout, which
  // the router guard redirects agents away from — so an agent-only module
  // left out of this set would get a route it can never reach.
  'portal-campaigns',
  // Phase 4 (admin agent oversight) — agent approvals + downline tree moved
  // into the /agents tabs; only the access-control page remains here.
  'admin-access',
  // Phase 9 (motor tariff admin)
  'admin-motor-tariffs',
  'admin-commission-tiers',
  'admin-product-types',
  'admin-agent-commission-detail',
  // Phase 5 (quotation)
  'quotes',
  // Phase 8a (operational reports)
  'report-freelook', 'report-mailing', 'report-payments', 'report-cancellations',
])

const moduleRoutes: RouteRecordRaw[] = MODULES.filter((m) => !IMPLEMENTED_MODULES.has(m.key)).map((m) => ({
  path: m.routePath,
  name: m.routeName,
  component: ModulePlaceholder,
  meta: { moduleKey: m.key },
}))

const routes: RouteRecordRaw[] = [
  // Bare `/` is not a page — it either sends authenticated users to the
  // dashboard or unauthenticated users to login (the beforeEach guard picks).
  { path: '/', redirect: { name: 'dashboard' } },
  // Public marketing routes (public shell — nav + footer).
  {
    path: '/home',
    component: PublicLayout,
    children: [
      { path: '', name: 'public-home', component: PublicHome },
    ],
  },
  {
    path: '/register-agent',
    component: PublicLayout,
    children: [
      { path: '', name: 'register-agent', component: AgentRegister },
    ],
  },
  // Short recruitment URL — /r/<token> → /register-agent?ref=<token>
  {
    path: '/r/:token',
    component: PublicLayout,
    children: [
      { path: '', name: 'recruit-link', component: RecruitLinkRedirect },
    ],
  },
  // Public auth routes (no app shell)
  {
    path: '/',
    component: AuthLayout,
    children: [
      { path: 'login', name: 'login', component: Login },
      { path: 'agent/login', name: 'agent-login', component: () => import('../pages/auth/AgentLogin.vue') },
      { path: 'forgot-password', name: 'forgot-password', component: ForgotPassword },
      { path: 'reset-password', name: 'reset-password', component: ResetPassword },
      { path: 'invite/:token?', name: 'accept-invitation', component: AcceptInvitation },
    ],
  },
  // Legacy /register redirect — the standalone tenant-signup page was
  // removed; agent self-registration lives at /register-agent.
  { path: '/register', redirect: { name: 'register-agent' } },
  // App-shell routes (authenticated)
  {
    path: '/',
    component: AppLayout,
    children: [
      // Explicit path so the URL after login is /dashboard, and so this
      // route doesn't collide at `/` with the AuthLayout above (Vue Router
      // matches the first record whose path fits, which was breaking the
      // post-login render on `/`).
      { path: 'dashboard', name: 'dashboard', component: Dashboard },
      // Old /auth prototype has been folded into /admin/access. Redirect
      // preserves any bookmarks / hardcoded links.
      { path: 'auth', redirect: { name: 'admin-access' } },
      { path: 'auth/mfa', name: 'auth-mfa', component: MfaSetup, meta: { moduleKey: 'admin-access' } },
      { path: 'settings', name: 'tenant-settings', component: TenantSettings, meta: { moduleKey: 'tenant-settings' } },
      { path: 'account', name: 'user-account', component: UserAccount },
      { path: 'carriers', name: 'carriers', component: CarrierManagement, meta: { moduleKey: 'carriers' } },
      { path: 'carriers/:id/edit', name: 'carrier-edit', component: () => import('../pages/carriers/CarrierDetailPage.vue'), meta: { moduleKey: 'carriers' } },
      { path: 'products', name: 'products', component: ProductManagement, meta: { moduleKey: 'products' } },
      { path: 'products/new', name: 'product-new', component: () => import('../pages/products/ProductCreatePage.vue'), meta: { moduleKey: 'products' } },
      { path: 'products/:id/edit', name: 'product-edit', component: () => import('../pages/products/ProductDetailPage.vue'), meta: { moduleKey: 'products' } },
      // Bug 10a — /products/:id had no route → blank page. Redirect to the
      // edit view, mirroring the agents/:id/edit redirect below.
      { path: 'products/:id', redirect: (to) => ({ name: 'product-edit', params: { id: to.params.id } }) },
      { path: 'contracts', name: 'contracts', component: ContractManagement, meta: { moduleKey: 'contracts' } },
      { path: 'agents', name: 'agents', component: AgentList, meta: { moduleKey: 'agents' } },
      { path: 'agents/hierarchy', name: 'agents-hierarchy', component: AgentHierarchy, meta: { moduleKey: 'agents' } },
      { path: 'agents/recruitment', name: 'agents-recruitment', component: AgentRecruitment, meta: { moduleKey: 'agents' } },
            { path: 'agents/approvals', name: 'agents-approvals', component: () => import('../pages/agents/AgentApprovals.vue'), meta: { moduleKey: 'agents' } },
      { path: 'agents/promotions', redirect: { name: 'agents-approvals' } },
      { path: 'agents/level-progress', name: 'agents-level-progress', component: () => import('../pages/agents/LevelProgressBoard.vue'), meta: { moduleKey: 'agents' } },
      { path: 'agents/manage', redirect: { name: 'agents' } },
      { path: 'agents/new', name: 'agent-new', component: () => import('../pages/agents/AgentFormPage.vue'), meta: { moduleKey: 'agents' } },
      // Editing moved inline into the per-agent detail page — both legacy edit
      // routes now redirect there.
      { path: 'agents/:id/edit-info', redirect: (to) => ({ name: 'agent-detail', params: { id: to.params.id } }) },
      { path: 'agents/:id/edit', name: 'agent-edit', redirect: (to) => ({ name: 'agent-detail', params: { id: to.params.id } }) },
      { path: 'agents/:id', name: 'agent-detail', component: () => import('../pages/agents/AgentViewPage.vue'), meta: { moduleKey: 'agents' } },
      { path: 'customers', name: 'customers', component: CustomerList, meta: { moduleKey: 'customers' } },
      { path: 'customers/referrals', name: 'customers-referrals', component: CustomerReferral, meta: { moduleKey: 'customers' } },
      // Full-page customer create + view/edit (replaced the modal + drawer).
      { path: 'customers/new', name: 'customer-new', component: () => import('../pages/customers/CustomerCreatePage.vue'), meta: { moduleKey: 'customers' } },
      { path: 'customers/:id/edit', name: 'customer-edit', component: () => import('../pages/customers/CustomerEditPage.vue'), meta: { moduleKey: 'customers' } },
      { path: 'policies', name: 'policies', component: PolicyList, meta: { moduleKey: 'policies' } },
      { path: 'policies/expiring', name: 'policies-expiring', component: ExpiringSoon, meta: { moduleKey: 'renewal-pipeline' } },
      { path: 'policies/collections', name: 'policies-collections', component: () => import('../pages/policies/Collections.vue'), meta: { moduleKey: 'collections' } },
      { path: 'policies/collections/:id', name: 'policies-collection-detail', component: () => import('../pages/policies/CollectionDetail.vue'), meta: { moduleKey: 'collections' } },
      { path: 'policies/follow-ups', name: 'policies-follow-ups', component: () => import('../pages/policies/FollowUps.vue'), meta: { moduleKey: 'follow-ups' } },
      { path: 'policies/verifications/:id', name: 'policy-verification', component: () => import('../pages/policies/VerificationDetail.vue'), meta: { moduleKey: 'follow-ups' } },
      { path: 'policies/:id/renewal', name: 'policy-renewal', component: () => import('../pages/policies/RenewalDetail.vue'), meta: { moduleKey: 'renewal-pipeline' } },
      { path: 'commissions/rebates', name: 'commission-rebates', component: RebateReconciliation, meta: { moduleKey: 'rebate-reconciliation' } },
      { path: 'commissions/payouts', name: 'commission-payouts', component: () => import('../pages/commissions/CommissionPayouts.vue'), meta: { moduleKey: 'commission-payout' } },
      // History MUST precede :id so "history" is not captured as a batch id.
      { path: 'commissions/payouts/history', name: 'commission-payout-history', component: () => import('../pages/commissions/PayoutHistory.vue'), meta: { moduleKey: 'commission-payout-history' } },
      { path: 'commissions/payouts/:id', name: 'commission-payout-detail', component: () => import('../pages/commissions/CommissionPayoutDetail.vue'), meta: { moduleKey: 'commission-payout' } },
      { path: 'commissions/receipts', name: 'commission-receipts', component: () => import('../pages/commissions/CommissionReceipts.vue'), meta: { moduleKey: 'commission-receipt' } },
      { path: 'accounting/wht', name: 'wht-report', component: () => import('../pages/accounting/WhtReport.vue'), meta: { moduleKey: 'wht-report' } },
      { path: 'settings/import-failures', name: 'settings-import-failures', component: ImportFailures, meta: { moduleKey: 'import-failures' } },
      // Support cases — the rebuilt, DB-backed queue (Phase 3 of
      // docs/support-case-spec.md). `new` MUST precede `:id` so it isn't
      // captured as a case id.
      { path: 'support', name: 'support-cases', component: () => import('../pages/support/SupportCaseList.vue'), meta: { moduleKey: 'agent-support' } },
      { path: 'support/new', name: 'support-case-new', component: () => import('../pages/support/SupportCaseCreate.vue'), meta: { moduleKey: 'agent-support' } },
      { path: 'support/:id', name: 'support-case-detail', component: () => import('../pages/support/SupportCaseDetail.vue'), meta: { moduleKey: 'agent-support' } },
      // Campaigns — module shell (step 2). Engine not built yet; the list page
      // renders a build-status notice rather than fake data.
      // Campaigns. `new` MUST precede `:id` so it isn't captured as an id.
      { path: 'campaigns', name: 'campaigns', component: () => import('../pages/campaigns/CampaignList.vue'), meta: { moduleKey: 'campaigns' } },
      { path: 'campaigns/new', name: 'campaign-new', component: () => import('../pages/campaigns/CampaignForm.vue'), meta: { moduleKey: 'campaigns' } },
      { path: 'campaigns/:id/edit', name: 'campaign-edit', component: () => import('../pages/campaigns/CampaignForm.vue'), meta: { moduleKey: 'campaigns' } },
      { path: 'campaigns/:id', name: 'campaign-detail', component: () => import('../pages/campaigns/CampaignDetail.vue'), meta: { moduleKey: 'campaigns' } },
      // /ops duplicated the real, API-backed /agents/approvals using mock
      // data whose approve/reject only mutated a local array. Redirect so any
      // bookmark lands on the page that actually works (spec §7).
      { path: 'ops', name: 'agent-operation-support', redirect: { name: 'agents-approvals' } },
      // Portal routes moved to their own PortalLayout branch below (own shell).
      // Admin approval + oversight (Phase 4). Role gate lives on backend.
      // Agent approvals moved into the /agents tabs (รออนุมัติ). Redirect the
      // old admin path so bookmarks keep working.
      { path: 'admin/agent-approvals', name: 'admin-agent-approvals', redirect: { name: 'agents-approvals' } },
      { path: 'admin/access', name: 'admin-access', component: AccessControl, meta: { moduleKey: 'admin-access' } },
      // Legacy /admin/roles URL keeps working.
      { path: 'admin/roles', redirect: { name: 'admin-access', query: { tab: 'roles' } } },
      // Downline tree moved into the /agents tabs (searchable, intuitive).
      { path: 'admin/downline-tree', name: 'admin-downline-tree', redirect: { name: 'agents-hierarchy' } },
      { path: 'admin/motor-tariffs', name: 'admin-motor-tariffs', component: AdminMotorTariffs, meta: { moduleKey: 'admin-motor-tariffs' } },
      { path: 'admin/commission-tiers', name: 'admin-commission-tiers', component: AdminCommissionTiers, meta: { moduleKey: 'admin-commission-tiers' } },
      { path: 'admin/product-types', name: 'admin-product-types', component: AdminProductTypes, meta: { moduleKey: 'admin-product-types' } },
      { path: 'admin/agents/:code/commission-detail', name: 'admin-agent-commission-detail', component: AdminAgentCommissionDetail, meta: { moduleKey: 'admin-agent-commission-detail' }, props: true },
      // Phase 8a — operational reports
      { path: 'reports/freelook', name: 'report-freelook', component: FreelookReport, meta: { moduleKey: 'report-freelook' } },
      { path: 'reports/mailing', name: 'report-mailing', component: MailingReport, meta: { moduleKey: 'report-mailing' } },
      { path: 'reports/payments', name: 'report-payments', component: PaymentHistoryReport, meta: { moduleKey: 'report-payments' } },
      { path: 'reports/cancellations', name: 'report-cancellations', component: CancellationReport, meta: { moduleKey: 'report-cancellations' } },
      // Phase 5 — Quotation module.
      { path: 'quotes', name: 'quotes', component: QuoteList, meta: { moduleKey: 'quotes' } },
      { path: 'quotes/new', name: 'quote-new', component: QuoteEdit },
      { path: 'quotes/:id/edit', name: 'quote-edit', component: QuoteEdit },
      { path: 'quotes/:id', name: 'quote-detail', component: QuoteDetail },
      // Phase 6 — Policy sectioned edit
      // C-14/C-18 — 5-section Application Wizard (replaces the modal).
      // `new` creates a fresh draft; `edit-draft/:id` resumes an existing
      // draft with hydrated form state. Same PolicyApplicationWizard.vue
      // handles both — it reads the id from the route on mount.
      { path: 'policies/new', name: 'policy-new', component: () => import('../pages/policies/PolicyApplicationWizard.vue'), meta: { moduleKey: 'policies' } },
      { path: 'policies/:id/edit-draft', name: 'policy-edit-draft', component: () => import('../pages/policies/PolicyApplicationWizard.vue'), meta: { moduleKey: 'policies' }, props: true },
      // A bare /policies/:id has no detail view of its own — the wizard at
      // /:id/edit-draft is both the view and edit screen. Redirect so a
      // bookmarked/shared bare link resolves instead of rendering blank.
      { path: 'policies/:id/payments', name: 'policy-payments', component: () => import('../pages/policies/PolicyPaymentHub.vue'), meta: { moduleKey: 'policies' } },
      // Placed after the specific policies/:id/* routes so it only catches
      // the id-only path.
      { path: 'policies/:id', redirect: (to) => ({ name: 'policy-edit-draft', params: { id: to.params.id } }) },
      ...moduleRoutes,
    ],
  },
  // Agent portal — separate shell (no back-office sidebar). Only the router
  // guard's role check reaches here; back-office users get redirected away.
  {
    path: '/',
    component: PortalLayout,
    children: [
      { path: 'portal', name: 'portal-dashboard', component: PortalDashboard, meta: { moduleKey: 'portal-dashboard' } },
      { path: 'portal/profile', name: 'portal-profile', component: PortalProfile, meta: { moduleKey: 'portal-profile' } },
      { path: 'portal/referral', name: 'portal-referral', component: PortalReferral, meta: { moduleKey: 'portal-referral' } },
      { path: 'portal/settings', name: 'portal-settings', component: PortalSettings, meta: { moduleKey: 'portal-settings' } },
      { path: 'portal/earnings', name: 'portal-earnings', component: PortalEarnings, meta: { moduleKey: 'portal-earnings' } },
      // Agent-portal quotation desk (Phase 6 of docs/support-case-spec.md).
      { path: 'portal/cases', name: 'portal-cases', component: () => import('../pages/portal/PortalCases.vue'), meta: { moduleKey: 'portal-cases' } },
      { path: 'portal/policies', name: 'portal-policies', component: () => import('../pages/portal/PortalPolicies.vue'), meta: { moduleKey: 'portal-policies' } },
      { path: 'portal/policies/:id', name: 'portal-policy-view', component: () => import('../pages/portal/PortalPolicyView.vue'), meta: { moduleKey: 'portal-cases' } },
      // Agent-portal campaign cards — module shell (step 2).
      { path: 'portal/campaigns', name: 'portal-campaigns', component: () => import('../pages/portal/PortalCampaigns.vue'), meta: { moduleKey: 'portal-campaigns' } },
    ],
  },
]

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
  scrollBehavior() {
    return { top: 0 }
  },
})

// Public routes that don't require a session.
const PUBLIC_ROUTE_NAMES = new Set([
  'public-home',
  'register-agent',
  'recruit-link',
  'login',
  'agent-login',
  'forgot-password',
  'reset-password',
  'accept-invitation',
])

// Lazily import the auth store inside the guard. Importing at module top-level
// triggers `useAuthStore()` before Pinia has been installed on the app.
router.beforeEach(async (to) => {
  const { useAuthStore } = await import('../stores/auth')
  const auth = useAuthStore()
  const isPublic = typeof to.name === 'string' && PUBLIC_ROUTE_NAMES.has(to.name)
  const isAgent = auth.isAuthenticated && auth.user?.role === 'agent'

  if (!auth.isAuthenticated && !isPublic) {
    // #2 — send unauthenticated users to the login page that matches where
    // they were headed: a /portal/* route → agent login, else staff login.
    const wantsPortal = typeof to.name === 'string' && to.name.startsWith('portal-')
    return { name: wantsPortal ? 'agent-login' : 'login', query: { redirect: to.fullPath } }
  }
  if (auth.isAuthenticated && isPublic) {
    return { name: isAgent ? 'portal-dashboard' : 'dashboard' }
  }
  // Agents land on their portal instead of the admin dashboard.
  if (isAgent && to.name === 'dashboard') {
    return { name: 'portal-dashboard' }
  }
  // Agents cannot visit back-office routes — anything not portal-* or
  // account/support gets kicked back to the portal home.
  if (isAgent && typeof to.name === 'string') {
    const isPortalRoute = to.name.startsWith('portal-')
    const allowedShared = new Set(['user-account', 'auth-mfa'])
    if (!isPortalRoute && !allowedShared.has(to.name) && !isPublic) {
      return { name: 'portal-dashboard' }
    }
  }
})

export default router
