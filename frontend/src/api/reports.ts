// Typed clients for /api/v1/reports/* endpoints (added in Phase 4).
// These are direct-query analytics — no writes, no validation. Errors bubble
// up as ApiError from the request wrapper.

import { api, buildQuery } from './client'

export interface ApiEnvelope<T> {
  data: T
  meta?: Record<string, unknown>
}

export interface ApiList<T> {
  data: T[]
  meta?: Record<string, unknown>
}

// ── Dashboard KPIs ───────────────────────────────────────────────────────

export interface DashboardKpis {
  totalPolicies: number
  activePolicies: number
  cancelledPolicies: number
  expiring60d: number
  inForcePremium: number
  totalCustomers: number
  totalAgents: number
}

export function fetchDashboardKpis(): Promise<ApiEnvelope<DashboardKpis>> {
  return api.get<ApiEnvelope<DashboardKpis>>('reports/dashboard-kpis')
}

// ── Expiring soon ─────────────────────────────────────────────────────────

export interface ExpiringPolicy {
  policyId: string
  applicationNo: string | null
  policyNo: string | null
  expiryDate: string
  daysRemaining: number
  annualPremium: number
  customerCode: string | null
  customerName: string
  customerEmail?: string | null
  customerPhone?: string | null
  customerType?: string | null
  agentCode: string | null
  agentName: string
  agentEmail?: string | null
  carrierId?: string | null
  carrierCode: string | null
  carrierName: string | null
  carrierEmail?: string | null
  carrierInsureType?: string | null
  productId?: string | null
  productCode: string | null
  productName: string | null
  productType?: string | null
  productMainRider?: string | null
  productCategory?: string | null
  productSubCategory?: string | null
  motorLicenseNo?: string | null
  motorVehicle?: string | null
  lastFollowup?: LastFollowup | null
  // Phase 8b — renewal action timestamps (null if never done)
  lastContactedAt?: string | null
  lastNoticeSentAt?: string | null
  renewalStartedAt?: string | null
  // Renewal quotation pipeline (Phase A) — event timestamps + derived stage.
  quoteRequestedAt?: string | null
  quoteReceivedAt?: string | null
  quotePreparedAt?: string | null
  quoteSentAt?: string | null
  renewalDeclinedAt?: string | null
  renewalStage?: RenewalStage
  policyYear?: number
  periodLabel?: string | null
  renewedPolicyId?: string | null
  renewedApplicationNo?: string | null
  renewedStatus?: string | null
}

export type FollowupChannel = 'phone' | 'line' | 'email' | 'inperson' | 'other'
export type FollowupResult = 'unreachable' | 'interested' | 'thinking' | 'not_renewing'

export interface LastFollowup {
  id: string
  at: string | null
  channel: FollowupChannel
  result: FollowupResult
  reasonCode: string | null
  reasonLabel: string | null
  note: string | null
  nextAt: string | null
  byName: string | null
}

export interface RenewalFollowup {
  id: string
  channel: FollowupChannel
  result: FollowupResult
  reasonCode: string | null
  reasonLabel: string | null
  reasonNote: string | null
  note: string | null
  nextFollowupAt: string | null
  createdAt: string | null
  byUserName: string | null
}

export interface RenewalFollowupPayload {
  channel: FollowupChannel
  result: FollowupResult
  reasonCode?: string | null
  reasonNote?: string | null
  note?: string | null
  nextFollowupAt?: string | null
}

export function fetchRenewalFollowups(policyId: string) {
  return api.get<{ data: RenewalFollowup[]; meta: { declined: boolean; reasons: Array<{ code: string; label: string }> } }>(
    `policies/${policyId}/renewal-followups`,
  )
}

export function createRenewalFollowup(policyId: string, payload: RenewalFollowupPayload) {
  return api.post<{ message: string; data: RenewalFollowup }>(`policies/${policyId}/renewal-followups`, payload)
}

export function reopenRenewal(policyId: string, note?: string) {
  return api.post<{ message: string }>(`policies/${policyId}/renewal/reopen`, { note })
}

export interface RenewalNotice {
  id: string
  policyId: string
  noticeNo: string
  annualPremium: number
  netPremium: number | null
  dutyStamp: number | null
  vat: number | null
  discount: number | null
  coverage: number | null
  premiumMode: string | null
  dueDate: string | null
  validUntil: string | null
  note: string | null
  carrierDocumentId: string | null
  documentId: string | null
  createdByName: string | null
  createdAt: string | null
}

export interface RenewalNoticePayload {
  annualPremium: number
  netPremium?: number | null
  dutyStamp?: number | null
  vat?: number | null
  discount?: number | null
  coverage?: number | null
  premiumMode?: string | null
  dueDate?: string | null
  validUntil?: string | null
  note?: string | null
}

export function fetchRenewalNotices(policyId: string) {
  return api.get<{ data: RenewalNotice[] }>(`policies/${policyId}/renewal-notices`)
}

export function createRenewalNotice(policyId: string, payload: RenewalNoticePayload) {
  return api.post<{ message: string; data: RenewalNotice }>(`policies/${policyId}/renewal-notices`, payload)
}

/** Ordered renewal-pipeline stages, derived server-side from policy events. */
export type RenewalStage =
  | 'not_started'
  | 'contacted'
  | 'quote_requested'
  | 'quote_received'
  | 'quote_prepared'
  | 'quote_sent'
  | 'renewed'
  | 'declined'
  | 'expired'

// Phase 8b — renewal actions
export interface RenewalContactedPayload {
  channel?: 'phone' | 'line' | 'email' | 'inperson' | 'other'
  note?: string
}
export interface QuoteHint {
  customerId: string | null
  productId: string | null
  carrierId: string | null
  writingAgentId: string | null
  refAppToId: string
  newOrRenew: 'renew'
}

export function markRenewalContacted(policyId: string, payload: RenewalContactedPayload = {}) {
  return api.post<{ message: string; event: { id: string; type: string; occurredAt: string; payload: unknown } }>(
    `policies/${policyId}/renewal/contacted`, payload,
  )
}

export function markRenewalStarted(policyId: string) {
  return api.post<{ message: string; quoteHint: QuoteHint }>(
    `policies/${policyId}/renewal/started`,
  )
}

export function sendRenewalNotice(policyId: string) {
  return api.post<{ message: string; sentTo: string; sentToAgent: boolean }>(
    `policies/${policyId}/renewal/send-notice`,
  )
}

// Renewal quotation pipeline — Phase B: request a next-term quotation.
export type QuoteRequestRecipient = 'carrier' | 'agent'
// 'system' = the app sends the email; 'manual' = the operator sent it via their
// own mail app and is just logging that it's done.
export type QuoteRequestMode = 'system' | 'manual'
export interface RequestRenewalQuotePayload {
  recipient: QuoteRequestRecipient
  subject?: string
  message?: string
  mode?: QuoteRequestMode
}
export function requestRenewalQuote(policyId: string, payload: RequestRenewalQuotePayload) {
  return api.post<{ message: string; sentTo: string | null; recipient: QuoteRequestRecipient; mode: QuoteRequestMode }>(
    `policies/${policyId}/renewal/request-quote`, payload,
  )
}

// Phase E — send the generated InsureHub quote to the customer.
export function sendRenewalQuote(policyId: string, message?: string, to?: string) {
  return api.post<{ message: string; sentTo: string }>(
    `policies/${policyId}/renewal/send-quote`, { message, to },
  )
}

// Phase E — mark the renewal declined/lost, with an optional reason.
export function declineRenewal(policyId: string, reason?: string) {
  return api.post<{ message: string }>(
    `policies/${policyId}/renewal/decline`, { reason },
  )
}

// Manual stage marker — advance a policy to a stage without performing the
// real side-effect (no email/upload). The "I did this outside the system" path.
export type ManualStage =
  | 'contacted' | 'quote_requested' | 'quote_received'
  | 'quote_prepared' | 'quote_sent' | 'declined'
export function markRenewalStage(policyId: string, stage: ManualStage, note?: string) {
  return api.post<{ message: string; stage: ManualStage }>(
    `policies/${policyId}/renewal/mark-stage`, { stage, note },
  )
}

export interface ExpiringSoonMeta {
  days: number
  from: string
  to: string
  currentPage: number
  perPage: number
  total: number
  lastPage: number
}

export interface ExpiringSoonSummary {
  totalInWindow: number
  urgentCount: number
  followupDueCount?: number
}

export interface ExpiringSoonQuery {
  from?: string
  to?: string
  days?: number
  q?: string
  carrierId?: string
  productId?: string
  writingAgentId?: string
  productType?: string
  productCategory?: string
  productSubCategory?: string
  followupDue?: boolean
  insureType?: string
  renewalStage?: RenewalStage
  /** 4-step checklist filter (notice/contact/quote/renew/declined) — unifies
   *  the queue with the detail page. Maps to a bucket of fine-grained stages. */
  checklistStep?: string
  hideRenewed?: boolean
  page?: number
  perPage?: number
  sortBy?: 'expiryDate' | 'annualPremium' | 'customerName'
  sortDir?: 'asc' | 'desc'
}

export function fetchExpiringSoon(
  params: ExpiringSoonQuery = {},
): Promise<ApiList<ExpiringPolicy> & { meta: ExpiringSoonMeta; summary: ExpiringSoonSummary }> {
  return api.get<ApiList<ExpiringPolicy> & { meta: ExpiringSoonMeta; summary: ExpiringSoonSummary }>(
    `reports/expiring-soon${buildQuery(params as Record<string, unknown>)}`,
  )
}

// ── Active policies ───────────────────────────────────────────────────────

export interface ActivePolicyRow {
  policyId: string
  applicationNo: string | null
  policyNo: string | null
  customerCode: string | null
  customerName: string
  agentCode: string | null
  productCode: string | null
  productName: string | null
  effectiveDate: string | null
  expiryDate: string | null
  annualPremium: number
  coverage: number
}

export function fetchActivePolicies(params: { page?: number; perPage?: number } = {}) {
  return api.get<ApiList<ActivePolicyRow>>(`reports/active-policies${buildQuery(params)}`)
}

// ── Agent commission ledger ───────────────────────────────────────────────

export type LedgerParty = 'inh' | 'ag'

export interface CommissionLedgerRow {
  source: 'main' | 'rider'
  policyId: string
  applicationNo: string | null
  appDate: string | null
  agentCode: string | null
  party: LedgerParty
  commissionRate: number | null
  commissionAmount: number | null
  basePremium: number | null
}

export interface CommissionLedgerFilters {
  agentCode?: string
  party?: LedgerParty | ''
  fromDate?: string
  toDate?: string
  perPage?: number
}

export function fetchCommissionLedger(filters: CommissionLedgerFilters = {}) {
  return api.get<ApiList<CommissionLedgerRow> & { meta: { total: number; filter: Record<string, string | null> } }>(
    `reports/agent-commission-ledger${buildQuery({ ...filters })}`,
  )
}

// ── Agent performance ─────────────────────────────────────────────────────

export interface AgentPerformanceRow {
  month: string
  agentCode: string | null
  agentName: string
  appsWritten: number
  appsApproved: number
  premiumTotal: number
  commissionAgTotal: number
}

export function fetchAgentPerformance(fromMonth?: string, toMonth?: string) {
  return api.get<ApiList<AgentPerformanceRow>>(
    `reports/agent-performance${buildQuery({ fromMonth, toMonth })}`,
  )
}

// ── Product performance ───────────────────────────────────────────────────

export interface ProductPerformanceRow {
  productCode: string
  productName: string
  carrierCode: string | null
  productType: string | null
  policiesSold: number
  avgPremium: number
  cancelledCount: number
  cancellationRate: number
  totalPremium: number
}

export function fetchProductPerformance() {
  return api.get<ApiList<ProductPerformanceRow>>('reports/product-performance')
}

// ── New vs Renew by month ────────────────────────────────────────────────

export interface NewVsRenewRow {
  month: string
  kind: 'new' | 'renew' | 'other'
  policies: number
  premiumTotal: number
}

export function fetchNewVsRenewByMonth() {
  return api.get<ApiList<NewVsRenewRow>>('reports/new-vs-renew-by-month')
}

// ── Cancellation ledger ──────────────────────────────────────────────────

export interface CancellationRow {
  policyId: string
  applicationNo: string | null
  policyNo: string | null
  cancelStatus: string
  cancelDate: string | null
  annualPremium: number
  refundPremium: number | null
  refundTotalPremium: number | null
  netRefundAmount: number | null
  customerName: string
  agentCode: string | null
}

export function fetchCancellationLedger(params: { page?: number; perPage?: number } = {}) {
  return api.get<ApiList<CancellationRow>>(`reports/cancellation-ledger${buildQuery(params)}`)
}

// ── Rebate reconciliation ────────────────────────────────────────────────

export interface RebateLeg {
  calculated: number | null
  actual: number | null
  delta: number | null
}

export interface RebateReconciliationRow {
  rebateId: string
  policyId: string
  applicationNo: string | null
  rebateStatus: string | null
  earnDate: string | null
  agentCode: string | null
  inh: RebateLeg
  ov: RebateLeg
  ag: RebateLeg
}

export function fetchRebateReconciliation(params: { page?: number; perPage?: number } = {}) {
  return api.get<ApiList<RebateReconciliationRow>>(`reports/rebate-reconciliation${buildQuery(params)}`)
}

/**
 * PATCH a single rebate row — used by the inline editor on /commissions/rebates.
 */
export interface RebateUpdatePayload {
  calculatedAmount?: number | null
  actualAmount?: number | null
  calculatedOv?: number | null
  actualOv?: number | null
  calculatedAgentAmount?: number | null
  actualAgentAmount?: number | null
  rebateStatus?: string | null
  ovStatus?: string | null
  agentRebateStatus?: string | null
  validateAmount?: string | null
  validateOv?: string | null
  agentCheckStatus?: string | null
  earnDate?: string | null
  ovDate?: string | null
  agentReceiveDate?: string | null
}

export interface RebateRowResponse {
  id: string
  policyId: string
  rebateStatus: string | null
  earnDate: string | null
  ovStatus: string | null
  ovDate: string | null
  calculatedAmount: number | null
  actualAmount: number | null
  calculatedOv: number | null
  actualOv: number | null
  validateAmount: string | null
  validateOv: string | null
  agentRebateStatus: string | null
  agentReceiveDate: string | null
  calculatedAgentAmount: number | null
  actualAgentAmount: number | null
  agentCheckStatus: string | null
}

export function updateRebate(id: string, patch: RebateUpdatePayload) {
  return api.patch<{ data: RebateRowResponse }>(`policy-rebates/${id}`, patch)
}
