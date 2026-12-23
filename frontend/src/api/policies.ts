// Typed clients for /api/v1/policies list endpoint.
// Detail view (show / store / update) still uses the Policy type from stores/policies.ts.

import { api, buildQuery, getToken, type Paginated, type Single } from './client'
import type { Policy, PolicyStatus, NewOrRenew } from '../stores/policies'

/** Lean row returned by PolicyController::index — matches PolicyListResource. */
export interface PolicyListRow {
  id: string
  quoteNo: string | null
  applicationNo: string | null
  policyNo: string | null
  customerId: string
  productId: string
  productType?: string | null
  carrierId: string
  writingAgentId: string
  status: PolicyStatus
  /** Original Thai label from lu_policy_status (e.g. อนุมัติแล้ว). Prefer for display. */
  statusLabel: string
  /** Group label (Approved / Pending / Cancelled / etc.). */
  statusGroup: string | null
  newOrRenew: NewOrRenew
  policyYear: number
  customerYear: number | null
  refAppToId: string | null
  periodLabel: string | null
  // #16 — ระยะชำระเบี้ย/ระยะคุ้มครอง "15/90" + วันหมดคุ้มครอง (computed server-side)
  termLabel?: string | null
  coverageEndDate?: string | null
  /** ฐานการคำนวณระยะคุ้มครอง (override ของ product); null = ใช้ค่า product */
  coverageBasis?: 'age' | 'years' | 'renewable' | null
  coverageYears?: number | null
  effectiveCoverageBasis?: 'age' | 'years' | 'renewable' | null
  effectiveCoverageYears?: number | null
  /** ทวงเบี้ยรายปี — วันนัดชำระถัดไป / ปีที่เท่าไหร่ / จ่ายครบหรือยัง (computed server-side) */
  premiumAnniversary?: {
    term: number | null
    yearsElapsed: number | null
    nextDueDate: string | null
    nextDueYear: number | null
    termComplete: boolean | null
  }
  coverage: number
  annualPremium: number
  premiumMode: string
  appDate: string | null
  /** วันที่สมัคร = create_date (Access Create_date). */
  createDate: string | null
  /** วันที่อนุมัติ = approved_date. */
  approvedDate: string | null
  effectiveDate: string | null
  expiryDate: string | null
  issueDate: string | null
  cancelDate: string | null
  freelookActive: boolean
  freelookEndDate: string | null
  premiumCheck: string
  customerCode: string | null
  customerName: string
  agentCode: string | null
  agentName: string
  carrierCode: string | null
  carrierName: string | null
  productCode: string | null
  productName: string | null
  motorLicenseNo: string | null
  motorVehicleBrand: string | null
  motorVehicleModel: string | null
}

export interface PolicyListFilters {
  q?: string
  status?: PolicyStatus | ''
  customerId?: string
  customerType?: 'individual' | 'corporate' | 'foreign' | ''
  /** Insurance type filter — matches carrier.insure_type. */
  insureType?: 'life' | 'non-life' | 'tax' | ''
  writingAgentId?: string
  carrierId?: string
  productId?: string
  newOrRenew?: NewOrRenew | ''
  /** effective_date range (existing) */
  fromDate?: string
  toDate?: string
  /** created_at range (new — "Create date" per spec) */
  createdFrom?: string
  createdTo?: string
  renewable?: 1 | 0
  page?: number
  perPage?: number
}

export function fetchPolicyList(filters: PolicyListFilters = {}) {
  return api.get<Paginated<PolicyListRow>>(`policies${buildQuery({ ...filters })}`)
}

export interface RenewalPolicySummary {
  id: string
  applicationNo: string | null
  policyNo: string | null
  status: PolicyStatus
  policyYear: number
  customerYear?: number | null
  effectiveDate: string | null
  expiryDate: string | null
  periodLabel?: string
  productId?: string
}

export interface RenewalDraftMeta {
  mustConfirm: string[]
  cleared: string[]
  quoteUsed: boolean
  quote: { annualPremium: number; coverage: number | null; premiumMode: string | null; documentId: string; preparedAt: string | null } | null
  needsPremiumFormula: boolean
  // Tier-2 #7 — true when the renewal's writing agent was reassigned to the
  // customer's caretaker (differs from the source policy's writing agent). The
  // wizard surfaces this so the reassignment (which changes who earns the
  // renewal commission) is never silent.
  agentFromCaretaker: boolean
  suggestedYears: { policyYear: number; customerYear: number }
  source: RenewalPolicySummary
}

export interface RenewalBlockedError {
  code: 'already_renewed' | 'source_not_renewable' | 'source_not_found' | 'self_renewal' | 'renewal_cycle'
  message: string
  existingRenewal?: RenewalPolicySummary
}

export function fetchRenewalDraft(sourceId: string, exceptId?: string | null) {
  const qs = exceptId ? `?exceptId=${encodeURIComponent(exceptId)}` : ''
  return api.get<Single<Policy> & { meta: RenewalDraftMeta }>(`policies/${sourceId}/renewal-draft${qs}`)
}

/** Fetch one policy with its full detail shape (riders/beneficiaries/etc). */
export function fetchPolicy(id: string) {
  return api.get<Single<Policy>>(`policies/${id}`)
}

// Agent-portal read-only policy fetch — backend returns 404 for any policy the
// agent doesn't write (writing_agent_id). Same Policy shape as fetchPolicy.
export function fetchMyAgentPolicy(id: string) {
  return api.get<Single<Policy>>(`me/agent/policies/${id}`)
}

// ── C-11 Draft endpoints ─────────────────────────────────────────────────
// Back the wizard's auto-save + resume-from-draft flow. The permissive
// payload (any subset of PolicyRequest fields) is intentional — backend
// enforces state-machine gates on the transition endpoints below, not
// on the shape of the draft itself. See B3-wizard-ia.md §7.

/** POST /policies/draft — creates a status='draft' row. Does NOT mint
 *  quote_no or application_no. Emits draftCreated PolicyEvent. */
export function createDraftPolicy(payload: Record<string, unknown>) {
  return api.post<Single<Policy>>('policies/draft', payload)
}

/** PATCH /policies/{id}/draft — updates a draft in place. 409 with
 *  `code:not_draft` if the row has already been promoted. */
export function updateDraftPolicy(id: string, payload: Record<string, unknown>) {
  return api.patch<Single<Policy>>(`policies/${id}/draft`, payload)
}

/** PATCH /policies/{id} — general update for a NON-draft policy (issued /
 *  active / quotation / …). The wizard uses this when editing a policy that
 *  has moved past draft, since /draft rejects non-draft rows. */
export function updatePolicy(id: string, payload: Record<string, unknown>) {
  return api.patch<Single<Policy>>(`policies/${id}`, payload)
}

/** POST /policies/{id}/promote-to-quotation — mints quote_no and flips
 *  status to `quotation`. Backend rejects any source state other than
 *  draft with `code:invalid_transition`. */
export function promotePolicyToQuotation(id: string) {
  return api.post<Single<Policy>>(`policies/${id}/promote-to-quotation`)
}

/** POST /policies/{id}/promote-to-submitted — mints application_no and
 *  flips to `submitted`. Accepts source state = draft (short path) or
 *  quotation (two-step path). */
export function promotePolicyToSubmitted(id: string, opts: { renewalTermsConfirmed?: boolean } = {}) {
  return api.post<Single<Policy>>(`policies/${id}/promote-to-submitted`, opts)
}

export function requestPolicyDelete(id: string, reason: string) {
  return api.deleteJson<{ data: Policy; meta?: { pendingChange?: unknown } }>(`policies/${id}`, { reason })
}

/** Phase 6/9b — sectioned PATCH. Section = dates|premium|payment|notes|identifiers|motor|commission. */
export type PolicySection = 'dates' | 'premium' | 'payment' | 'notes' | 'identifiers' | 'motor' | 'commission'

export function patchPolicySection(id: string, section: PolicySection, payload: Record<string, unknown>) {
  return api.patch<Single<Policy>>(`policies/${id}/section/${section}`, payload)
}

/** Phase 6b — riders + beneficiaries + docs. */
export interface RiderInput {
  name: string
  premium: number
  slot?: number | null
  productId?: number | null
  comRateInh?: number | null
  comRateAg?: number | null
  comAmtInh?: number | null
  comAmtAg?: number | null
  notes?: string | null
}
export interface BeneficiaryInput {
  name: string
  relation?: string | null
  share: number
  slot?: number | null
}

export function syncPolicyRiders(id: string, riders: RiderInput[]) {
  return api.put<Single<Policy>>(`policies/${id}/riders`, { riders })
}
export function syncPolicyBeneficiaries(id: string, beneficiaries: BeneficiaryInput[]) {
  return api.put<Single<Policy>>(`policies/${id}/beneficiaries`, { beneficiaries })
}

/** One stored policy document — matches PolicyDocumentResource. */
export interface PolicyDocumentRow {
  id: string
  policyId: string
  type: string
  fileName: string
  uploadedAt: string | null
  uploadedByUserId: string | null
}

/** List a policy's documents (newest first), optionally filtered by type. */
export function fetchPolicyDocuments(policyId: string, type?: string) {
  const qs = type ? `?type=${encodeURIComponent(type)}` : ''
  return api.get<{ data: PolicyDocumentRow[] }>(`policies/${policyId}/documents${qs}`)
}

export interface RenewalQuoteFigures {
  annualPremium: number
  coverage?: number | null
  premiumMode?: string | null
  renewalNoticeId?: string | null
}

export async function uploadPolicyDocument(id: string, type: string, file: File, quote?: RenewalQuoteFigures) {
  const form = new FormData()
  form.append('type', type)
  form.append('file', file)
  if (quote) {
    form.append('quoteAnnualPremium', String(quote.annualPremium))
    if (quote.coverage) form.append('quoteCoverage', String(quote.coverage))
    if (quote.premiumMode) form.append('quotePremiumMode', quote.premiumMode)
    if (quote.renewalNoticeId) form.append('renewalNoticeId', quote.renewalNoticeId)
  }
  return api.post<{ data: { id: string; type: string; fileName: string; uploadedAt: string } }>(
    `policies/${id}/documents/upload`, form,
  )
}
export function deletePolicyDocument(policyId: string, docId: string) {
  return api.delete<{ message: string }>(`policies/${policyId}/documents/${docId}`)
}
/** Build the URL for a stored policy document. Backend streams the file
 *  inline with the correct Content-Type after tenant/session checks. */
export function policyDocumentDownloadUrl(policyId: string, docId: string): string {
  const base = (import.meta.env.VITE_API_BASE_URL as string | undefined)
    ?? 'http://127.0.0.1:8000/api/v1'
  return `${base.replace(/\/+$/, '')}/policies/${policyId}/documents/${docId}/download`
}

/** Download (or open) a stored policy document. The API authenticates with a
 *  Sanctum Bearer token in the Authorization header — a plain <a href> link
 *  can't send that, so we fetch the file with the token, then trigger a real
 *  download from the resulting blob. `mode` picks save-to-disk vs open-in-tab. */
export async function downloadPolicyDocument(
  policyId: string,
  docId: string,
  fileName?: string,
  mode: 'download' | 'open' = 'download',
): Promise<void> {
  const res = await fetch(policyDocumentDownloadUrl(policyId, docId), {
    headers: { Authorization: `Bearer ${getToken() ?? ''}`, Accept: '*/*' },
  })
  if (!res.ok) {
    throw new Error(`ดาวน์โหลดไม่สำเร็จ (HTTP ${res.status})`)
  }
  const blob = await res.blob()
  const url = URL.createObjectURL(blob)
  if (mode === 'open') {
    window.open(url, '_blank', 'noopener')
  } else {
    const a = document.createElement('a')
    a.href = url
    a.download = fileName || `document-${docId}.pdf`
    a.rel = 'noopener'
    document.body.appendChild(a)
    a.click()
    a.remove()
  }
  // Defer revoke so the browser can start the download / render the tab.
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

/** Phase 9c — recompute all commission accrual for a policy at current rates. */
export function recomputeCommission(policyId: string) {
  return api.post<{ message: string; reversed: number; created: number; keyVersion: string }>(
    `policies/${policyId}/commission/recompute`,
  )
}

// ── Policy payments ────────────────────────────────────────────────────────
export type PaymentPayee = 'insurehub' | 'carrier'
// 'endorsement' marks a สลักหลัง (เพิ่ม/ลดเบี้ย) payment — a separate track from
// the base premium's commission_deducted / discount adjustments.
export type PaymentAdjustmentKind = 'commission_deducted' | 'discount' | 'endorsement'
export type PaymentSummaryStatus = 'unpaid' | 'partial' | 'paid' | 'overpaid' | 'legacy_settled' | 'unknown'

export interface PolicyPaymentRow {
  id: string
  policyId: string
  paymentDate: string
  amount: number
  netAmount: number | null
  dutyAmount: number | null
  vatAmount: number | null
  adjustmentAmount?: number
  adjustmentKind?: PaymentAdjustmentKind | null
  creditAmount?: number
  method: string
  payee?: PaymentPayee
  payMode?: string
  reference: string
  note?: string
  recordedByUserId: string | null
  recordedByName?: string | null
  recordedAt?: string | null
  proof?: { documentId: string; fileName: string } | null
  voidedAt?: string | null
  voidedByName?: string | null
  voidReason?: string | null
  installmentNo?: number | null
  periodLabel?: string | null
  /** True = ยอดรอเก็บ/รอคืน (สลักหลัง) — money not yet collected/refunded. */
  pending?: boolean
  settledAt?: string | null
  settledByName?: string | null
}

export interface SettlePaymentPayload {
  settledDate: string
  method?: string | null
  payee?: 'insurehub' | 'carrier' | null
  reference?: string | null
  note?: string | null
  proofDocumentId?: number | null
}

export interface PaymentSummary {
  due: number
  paid: number
  outstanding: number
  cashReceived: number
  toInsureHub: number
  toCarrier: number
  paymentCount: number
  legacySettled: boolean
  status: PaymentSummaryStatus
  policyStatus: string
  payable: boolean
  blockedReason: string | null
  canRecord: boolean
  canVoid: boolean
  installmentCount: number
}
/** One งวด row in a payment batch. `method` uses the modal values. The tax
 *  parts are the decomposition of THIS row's actual amount. */
export interface PaymentRowInput {
  paymentDate: string
  amount: number
  method: 'transfer' | 'credit_card' | 'cash' | 'cheque' | 'directDebit'
  note?: string
  reference?: string
  proofDocumentId?: number
  taxFormula?: number
  netAmount?: number
  dutyAmount?: number
  vatAmount?: number
  installmentId?: number
}
export interface CreatePaymentsPayload {
  payMode: string
  payee: PaymentPayee
  adjustmentAmount?: number
  payments: PaymentRowInput[]
  confirmDuplicate?: boolean
  confirmOverpay?: boolean
}
export function fetchPolicyPayments(policyId: string, opts: { withVoided?: boolean } = {}) {
  const qs = opts.withVoided ? '?withVoided=1' : ''
  return api.get<{ data: PolicyPaymentRow[]; meta?: PaymentSummary }>(`policies/${policyId}/payments${qs}`)
}
export function createPolicyPayments(policyId: string, payload: CreatePaymentsPayload) {
  return api.post<{ data: PolicyPaymentRow[]; meta?: PaymentSummary }>(`policies/${policyId}/payments`, payload)
}
export function voidPolicyPayment(policyId: string, paymentId: string, reason: string) {
  return api.post<{ data: PolicyPaymentRow; meta?: PaymentSummary }>(`policies/${policyId}/payments/${paymentId}/void`, { reason })
}
/** Confirm a PENDING (ยอดรอเก็บ/รอคืน) payment — records the real
 *  collection/refund with date/channel/reference/evidence. */
export function settlePolicyPayment(policyId: string, paymentId: string, payload: SettlePaymentPayload) {
  return api.post<{ data: PolicyPaymentRow; meta?: PaymentSummary }>(`policies/${policyId}/payments/${paymentId}/settle`, payload)
}
/** Attach/replace the slip (and optionally reference/note) on an existing
 *  payment without voiding + re-creating it. Amount/date are never changed. */
export function updatePaymentProof(
  policyId: string,
  paymentId: string,
  payload: { proofDocumentId?: number | null; reference?: string | null; note?: string | null },
) {
  return api.patch<{ data: PolicyPaymentRow; meta?: PaymentSummary }>(`policies/${policyId}/payments/${paymentId}/proof`, payload)
}
export interface PolicyInstallmentRow {
  id: string
  policyId: string
  installmentNo: number
  installmentTotal: number
  label: string
  periodLabel?: string
  dueDate: string | null
  amountDue: number
  amountPaid: number
  outstanding: number
  status: 'pending' | 'partial' | 'paid'
  paidDate: string | null
}
export function fetchPolicyInstallments(policyId: string) {
  return api.get<{ data: PolicyInstallmentRow[] }>(`policies/${policyId}/installments`)
}

/** C-8 — Issue Policy modal payload. All strings ISO. `force=true`
 *  bypasses the soft-duplicate policyNo check. */
export interface IssuePolicyPayload {
  policyNo: string
  issueDate: string
  periodPaidEnd?: string | null
  policyEnd?: string | null
  mailingAddByPolicy?: string | null
  mailingDate?: string | null
  mailingNote?: string | null
}

/** Response body for a soft-duplicate policyNo 409. Frontend surfaces the
 *  `existing` block as a "already used by … — proceed anyway?" banner. */
export interface DuplicatePolicyNoError {
  code: 'duplicate_policy_no'
  message: string
  existing: {
    id: string
    quoteNo: string | null
    applicationNo: string | null
    status: string
  }
}

/** POST /policies/{id}/issue. See B5-issue-modal.md.
 *  Guard: policy.status must be `approved` server-side (409 otherwise).
 *  Soft-duplicate on policyNo returns 409 with DuplicatePolicyNoError;
 *  pass { force: true } after operator confirmation to bypass. */
export function issuePolicy(id: string, payload: IssuePolicyPayload, opts?: { force?: boolean }) {
  const qs = opts?.force ? '?force=1' : ''
  return api.post<Single<Policy>>(`policies/${id}/issue${qs}`, payload)
}

// ── Policy events (append-only timeline) ───────────────────────────────────
// GET /policies/{id}/events — the full event history, newest-first, used by
// the renewal detail page's timeline. `payload` is event-type-specific JSON.
export interface PolicyEventRow {
  id: string
  policyId: string
  type: string
  at: string
  byUserId: string | null
  payload: Record<string, unknown> | null
}
export function fetchPolicyEvents(policyId: string) {
  return api.get<{ data: PolicyEventRow[] }>(`policies/${policyId}/events`)
}

/** POST /policies/{id}/events — record a lifecycle transition. The backend
 *  validates the (from → to) transition against its matrix, writes a
 *  policy_events history row, and applies the status change atomically (so a
 *  failed save leaves the status untouched). Returns the refreshed policy, or
 *  a pending-change envelope when 2-tier verify is on. */
export function postPolicyEvent(policyId: string, type: string, payload: Record<string, unknown> = {}) {
  return api.post<{ data: Policy; meta?: { pendingChange?: unknown } }>(
    `policies/${policyId}/events`,
    { type, ...(Object.keys(payload).length ? { payload } : {}) },
  )
}

/**
 * Admin status override — set the policy to ANY status directly, bypassing the
 * single-step transition matrix. Records a detailsUpdated audit event with the
 * from/to override in its payload.
 */
export function overridePolicyStatus(policyId: string, status: string, note?: string) {
  return api.post<{ data: Policy; meta?: { pendingChange?: unknown } }>(
    `policies/${policyId}/status`,
    { status, ...(note ? { note } : {}) },
  )
}
