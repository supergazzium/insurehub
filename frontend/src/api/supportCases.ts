// เคสขอใบเสนอราคา (support cases) API client.
//
// The desk where internal staff shop a quotation across several insurers on
// an agent's behalf. See docs/support-case-spec.md.
import { api, buildQuery, getToken, API_BASE_URL, type Paginated, type Single } from './client'

/** Six states; the terminal outcome is split won/lost so win-rate is
 *  measurable and the policy handoff has an unambiguous trigger. */
export type SupportCaseStatus =
  | 'new'
  | 'requesting'
  | 'quotes_received'
  | 'sent_to_agent'
  | 'won'
  | 'drafting'
  | 'lost'

export type LostReason =
  | 'price_too_high'
  | 'chose_competitor'
  | 'customer_declined'
  | 'insurer_declined'
  | 'no_response'
  | 'other'

export type InsurerState = 'pending' | 'asked' | 'quoted' | 'declined' | 'no_response'

/** Why a case is in the follow-up queue. */
export type FollowUpReason =
  | 'unassigned'
  | 'insurer_silent'
  | 'quote_not_sent'
  | 'agent_silent'
  | 'action_due'

export interface FollowUpSummary {
  total: number
  unassigned: number
  insurer_silent: number
  quote_not_sent: number
  agent_silent: number
  action_due: number
}

export const FOLLOW_UP_LABELS: Record<FollowUpReason, string> = {
  unassigned: 'ยังไม่มอบหมาย',
  insurer_silent: 'บริษัทประกันยังไม่ตอบ',
  quote_not_sent: 'ยังไม่ส่งให้ตัวแทน',
  agent_silent: 'ตัวแทนยังไม่แจ้งผล',
  action_due: 'เลยกำหนดงานถัดไป',
}

export type CaseEventType =
  | 'created'
  | 'assigned'
  | 'status_changed'
  | 'note'
  | 'email_sent'
  | 'email_received'
  | 'pdf_forwarded'
  | 'converted'

export interface SupportCaseInsurerRow {
  id: string
  carrierId: string
  carrierCode: string
  carrierName: string
  state: InsurerState
  askedAt: string | null
  repliedAt: string | null
  note: string | null
}

export interface SupportCaseEventRow {
  id: string
  type: CaseEventType
  fromStatus: SupportCaseStatus | null
  toStatus: SupportCaseStatus | null
  body: string | null
  meta: Record<string, unknown> | null
  userId: string | null
  userName: string | null
  at: string | null
}

export interface SupportCaseRow {
  id: string
  caseNo: string
  customerId: string | null
  customerName: string
  customerPhone: string | null
  customerEmail: string | null
  agentId: string | null
  agentCode?: string | null
  agentName?: string | null
  ownerUserId: string | null
  ownerName?: string | null
  productNote: string
  targetPremium: number | null
  requirements: string | null
  status: SupportCaseStatus
  statusLabel: string
  /** Legal next statuses, computed server-side — drives the dropdown. */
  allowedTransitions: SupportCaseStatus[]
  lostReason: LostReason | null
  lostNote: string | null
  wonCarrierId: string | null
  wonAttachmentId: string | null
  convertedPolicyId: string | null
  nextAction: string | null
  nextActionDue: string | null
  /** ติดตามงาน — derived server-side from asked_at / status_changed_at, so a
   *  case that has gone quiet is flagged even with no due date typed. */
  needsFollowUp: boolean
  followUpReasons: FollowUpReason[]
  daysWaiting: number | null
  followUpLabel: string | null
  statusChangedAt: string | null
  createdAt: string | null
  updatedAt: string | null
  insurers?: SupportCaseInsurerRow[]
  events?: SupportCaseEventRow[]
}

export interface SupportCaseFilters {
  status?: SupportCaseStatus
  ownerUserId?: string
  overdueOnly?: boolean
  search?: string
  page?: number
  perPage?: number
}

export interface SupportCasePayload {
  customerId?: string | null
  customerName?: string
  customerPhone?: string | null
  customerEmail?: string | null
  agentId?: string | null
  ownerUserId?: string | null
  productNote?: string
  targetPremium?: number | null
  requirements?: string | null
  nextAction?: string | null
  nextActionDue?: string | null
  carrierIds?: string[]
}

export interface TransitionPayload {
  status: SupportCaseStatus
  reason?: string | null
  lostReason?: LostReason | null
  lostNote?: string | null
  wonCarrierId?: string | null
  wonAttachmentId?: string | null
}

/** The list response carries follow-up counts in `meta.followUp`. */
export type SupportCaseListResponse = Paginated<SupportCaseRow> & {
  meta?: Paginated<SupportCaseRow>['meta'] & { followUp?: FollowUpSummary }
}

export function fetchSupportCases(filters: SupportCaseFilters = {}) {
  return api.get<SupportCaseListResponse>(
    `support-cases${buildQuery(filters as Record<string, unknown>)}`,
  )
}

export function fetchSupportCase(id: string) {
  return api.get<Single<SupportCaseRow>>(`support-cases/${id}`)
}

export function createSupportCase(payload: SupportCasePayload) {
  return api.post<Single<SupportCaseRow>>('support-cases', payload)
}

export function updateSupportCase(id: string, payload: SupportCasePayload) {
  return api.patch<Single<SupportCaseRow>>(`support-cases/${id}`, payload)
}

export function assignSupportCase(id: string, ownerUserId: string | null) {
  return api.post<Single<SupportCaseRow>>(`support-cases/${id}/assign`, { ownerUserId })
}

/** The ONLY way to change status — the server validates the transition. */
export function transitionSupportCase(id: string, payload: TransitionPayload) {
  return api.post<Single<SupportCaseRow>>(`support-cases/${id}/transition`, payload)
}

export function addSupportCaseNote(id: string, body: string) {
  return api.post<Single<SupportCaseRow>>(`support-cases/${id}/notes`, { body })
}

export interface AssignableUser {
  id: string
  name: string
}

/** Internal users who may own a case. `/admin/users` is gated behind
 *  `admin.users`, which support staff don't have. */
export function fetchAssignableUsers() {
  return api.get<{ data: AssignableUser[] }>('support-cases/assignable-users')
}

// ── Display helpers ────────────────────────────────────────────────────────

export const STATUS_LABELS: Record<SupportCaseStatus, string> = {
  new: 'ใหม่',
  requesting: 'กำลังขอใบเสนอราคา',
  quotes_received: 'ได้รับใบเสนอราคา',
  sent_to_agent: 'ส่งให้ตัวแทนแล้ว',
  won: 'ลูกค้าตัดสินใจทำ',
  drafting: 'ส่งร่างกรมธรรม์แล้ว',
  lost: 'ลูกค้าปฏิเสธ',
}

export const STATUS_BADGE: Record<SupportCaseStatus, string> = {
  new: 'bg-slate-100 text-slate-600 ring-slate-200',
  requesting: 'bg-blue-50 text-blue-700 ring-blue-200',
  quotes_received: 'bg-purple-50 text-purple-700 ring-purple-200',
  sent_to_agent: 'bg-amber-50 text-amber-700 ring-amber-200',
  won: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  drafting: 'bg-indigo-50 text-indigo-700 ring-indigo-200',
  lost: 'bg-rose-50 text-rose-700 ring-rose-200',
}

export const STATUS_DOT: Record<SupportCaseStatus, string> = {
  new: 'bg-slate-400',
  requesting: 'bg-blue-500',
  quotes_received: 'bg-purple-500',
  sent_to_agent: 'bg-amber-500',
  won: 'bg-emerald-500',
  drafting: 'bg-indigo-500',
  lost: 'bg-rose-500',
}

export const LOST_REASON_LABELS: Record<LostReason, string> = {
  price_too_high: 'เบี้ยแพงเกินไป',
  chose_competitor: 'ไปทำกับที่อื่น',
  customer_declined: 'ลูกค้าเปลี่ยนใจ',
  insurer_declined: 'บริษัทประกันไม่รับ',
  no_response: 'ติดต่อไม่ได้',
  other: 'อื่นๆ',
}

export const INSURER_STATE_LABELS: Record<InsurerState, string> = {
  pending: 'ยังไม่ได้ส่ง',
  asked: 'ส่งแล้ว รอตอบ',
  quoted: 'เสนอราคาแล้ว',
  declined: 'ไม่รับ',
  no_response: 'ไม่ตอบกลับ',
}

export const INSURER_STATE_BADGE: Record<InsurerState, string> = {
  pending: 'bg-slate-100 text-slate-600',
  asked: 'bg-blue-50 text-blue-700',
  quoted: 'bg-emerald-50 text-emerald-700',
  declined: 'bg-rose-50 text-rose-700',
  no_response: 'bg-amber-50 text-amber-700',
}

export const EVENT_LABELS: Record<CaseEventType, string> = {
  created: 'สร้างเคส',
  assigned: 'มอบหมายผู้รับผิดชอบ',
  status_changed: 'เปลี่ยนสถานะ',
  note: 'บันทึก',
  email_sent: 'ส่งอีเมล',
  email_received: 'ได้รับอีเมล',
  pdf_forwarded: 'ส่งต่อใบเสนอราคา',
  converted: 'สร้างกรมธรรม์',
}

export const EVENT_ICONS: Record<CaseEventType, string> = {
  created: 'pi pi-plus-circle',
  assigned: 'pi pi-user',
  status_changed: 'pi pi-arrow-right',
  note: 'pi pi-comment',
  email_sent: 'pi pi-send',
  email_received: 'pi pi-inbox',
  pdf_forwarded: 'pi pi-file-pdf',
  converted: 'pi pi-check-circle',
}

// ── Case mail (Phase 4) ────────────────────────────────────────────────────

/** A Zoho attachment handle returned by POST /mail/attachments. */
export interface ZohoAttachmentRef {
  storeName: string
  attachmentName: string
  attachmentPath: string
}

export interface CaseMailAttachment {
  id: string
  name: string
  sizeBytes: number | null
  mimeType: string | null
  direction: 'inbound' | 'outbound' | 'upload'
  /** Only downloaded inbound files can be read or forwarded. */
  available: boolean
}

export interface CaseMailMessage {
  id: string
  direction: 'inbound' | 'outbound' | 'upload'
  fromAddress: string
  fromName: string | null
  toAddresses: string
  subject: string
  content: string
  status: string
  error: string | null
  sentAt: string | null
  receivedAt: string | null
  attachments: CaseMailAttachment[]
}

export interface CaseMailThread {
  id: string
  threadId: string
  subject: string
  carrierId: string | null
  carrierCode: string | null
  carrierName: string | null
  firstMessageAt: string | null
  lastMessageAt: string | null
  messages: CaseMailMessage[]
}

export function fetchCaseMail(caseId: string) {
  return api.get<{ data: CaseMailThread[] }>(`support-cases/${caseId}/mail`)
}

export interface RequestQuotePayload {
  to: string
  cc?: string | null
  subject: string
  body: string
  attachments?: ZohoAttachmentRef[]
}

/** Email ONE insurer asking for a quotation. */
export function requestQuote(caseId: string, insurerId: string, payload: RequestQuotePayload) {
  return api.post<Single<SupportCaseRow>>(
    `support-cases/${caseId}/insurers/${insurerId}/request-quote`,
    payload,
  )
}

export interface ForwardQuotePayload {
  to: string
  cc?: string | null
  subject: string
  body: string
  /** mail_attachments ids — forwarded byte-for-byte, never regenerated. */
  attachmentIds: string[]
}

export function forwardQuote(caseId: string, payload: ForwardQuotePayload) {
  return api.post<Single<SupportCaseRow>>(`support-cases/${caseId}/forward-quote`, payload)
}

/**
 * Open or download a stored insurer PDF.
 *
 * Fetched as a blob rather than linked directly: the endpoint needs the
 * bearer token, which a plain <a href> would not send. Mirrors
 * downloadPolicyDocument in api/policies.ts.
 */
export async function downloadCaseAttachment(
  caseId: string,
  attachmentId: string,
  fileName: string,
  mode: 'download' | 'open' = 'open',
): Promise<void> {
  const res = await fetch(
    `${API_BASE_URL}/support-cases/${caseId}/attachments/${attachmentId}`,
    { headers: { Authorization: `Bearer ${getToken() ?? ''}`, Accept: '*/*' } },
  )
  if (!res.ok) {
    throw new Error(`เปิดไฟล์ไม่สำเร็จ (HTTP ${res.status})`)
  }
  const url = URL.createObjectURL(await res.blob())
  if (mode === 'open') {
    window.open(url, '_blank', 'noopener')
  } else {
    const a = document.createElement('a')
    a.href = url
    a.download = fileName || `attachment-${attachmentId}`
    a.rel = 'noopener'
    document.body.appendChild(a)
    a.click()
    a.remove()
  }
  // Defer revoke so the browser can start the download / render the tab.
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

/** Upload a file to Zoho and get back the handles a send needs. */
export function uploadMailAttachment(file: File) {
  const form = new FormData()
  form.append('file', file)
  return api.post<ZohoAttachmentRef>('mail/attachments', form)
}

// ── Policy handoff (Phase 5) ───────────────────────────────────────────────

export interface PolicyDraftPrefill {
  caseId: string
  caseNo: string
  /** Null for a cold lead that never got a customer row. */
  customerId: string | null
  customerName: string
  customerPhone: string | null
  customerEmail: string | null
  /** True when the wizard must create or pick a customer first. */
  needsCustomer: boolean
  writingAgentId: string | null
  agentCode: string | null
  carrierId: string | null
  carrierCode: string | null
  productNote: string
  annualPremium: number | null
  newOrRenew: 'new'
  status: 'draft'
  quotationFile: { id: string; name: string } | null
}

/** Prefill values for the policy wizard. Nothing is persisted server-side. */
/** Hand a won case to the policy wizard — moves it to 'drafting' so another
 *  internal user is expected to finish the policy. */
export function sendToDraft(caseId: string) {
  return api.post<Single<SupportCaseRow>>(`support-cases/${caseId}/send-to-draft`, {})
}

export function fetchPolicyDraft(caseId: string) {
  return api.get<{ data: PolicyDraftPrefill }>(`support-cases/${caseId}/policy-draft`)
}

/** Record which policy the wizard created, so the case can't convert twice. */
export function linkPolicy(caseId: string, policyId: string) {
  return api.post<Single<SupportCaseRow>>(`support-cases/${caseId}/link-policy`, { policyId })
}

// ── Agent portal (Phase 6) ─────────────────────────────────────────────────

export interface PortalCaseAttachment {
  id: string
  name: string
  sizeBytes: number | null
  mimeType: string | null
}

export function fetchMyCases(params: { page?: number; perPage?: number } = {}) {
  return api.get<Paginated<SupportCaseRow>>(
    `me/support-cases${buildQuery(params as Record<string, unknown>)}`,
  )
}

export function fetchMyCase(id: string) {
  return api.get<Single<SupportCaseRow>>(`me/support-cases/${id}`)
}

export interface MyCasePayload {
  /** Links the case to an existing customer of this agent, when picked. */
  customerId?: string | null
  customerName: string
  customerPhone?: string | null
  customerEmail?: string | null
  productNote: string
  targetPremium?: number | null
  requirements?: string | null
}

export function createMyCase(payload: MyCasePayload) {
  return api.post<Single<SupportCaseRow>>('me/support-cases', payload)
}

export interface ReportOutcomePayload {
  outcome: 'won' | 'lost'
  lostReason?: LostReason | null
  note?: string | null
  wonCarrierId?: string | null
}

/** The one state change an agent may drive — step 7 of the flow. */
export function reportOutcome(id: string, payload: ReportOutcomePayload) {
  return api.post<Single<SupportCaseRow>>(`me/support-cases/${id}/outcome`, payload)
}

/** Agent uploads a document (image/PDF) for their own ขอราคา case. */
export function uploadMyCaseDocument(caseId: string, file: File) {
  const form = new FormData()
  form.append('file', file)
  return api.post<{ data: { id: string; name: string; sizeBytes: number | null; mimeType: string | null } }>(
    `me/support-cases/${caseId}/documents`, form,
  )
}

export function fetchMyCaseAttachments(id: string) {
  return api.get<{ data: PortalCaseAttachment[] }>(`me/support-cases/${id}/attachments`)
}

/** Download a quotation PDF the staff sent, so the agent can pass it on
 *  via LINE/WhatsApp themselves. Blob-fetched for the bearer token. */
export async function downloadMyCaseAttachment(
  caseId: string,
  attachmentId: string,
  fileName: string,
): Promise<void> {
  const res = await fetch(
    `${API_BASE_URL}/me/support-cases/${caseId}/attachments/${attachmentId}`,
    { headers: { Authorization: `Bearer ${getToken() ?? ''}`, Accept: '*/*' } },
  )
  if (!res.ok) throw new Error(`เปิดไฟล์ไม่สำเร็จ (HTTP ${res.status})`)
  const url = URL.createObjectURL(await res.blob())
  const a = document.createElement('a')
  a.href = url
  a.download = fileName || `quotation-${attachmentId}.pdf`
  a.rel = 'noopener'
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

// ── Customer picker (portal) ───────────────────────────────────────────────

/** Minimal customer shape the case-form picker renders. */
export interface PickerCustomer {
  id: string
  customerCode: string | null
  firstName: string | null
  lastName: string | null
  juristicName: string | null
  phone: string | null
  email: string | null
}

/** Search the AGENT'S OWN customers. The staff /customers index computes
 *  tiers and policy counts, which is far too heavy for a type-ahead. */
export function searchMyCustomers(q: string) {
  return api.get<{ data: PickerCustomer[] }>(`me/customers${buildQuery({ q: q || undefined })}`)
}

/** Add a customer from the portal — name + contact only. */
export function createMyCustomer(payload: {
  firstName: string
  lastName?: string | null
  phone?: string | null
  email?: string | null
}) {
  return api.post<{ data: PickerCustomer }>('me/customers', payload)
}

/** Label for a picker row, falling back through juristic name then code. */
export function customerLabel(c: PickerCustomer): string {
  const person = `${c.firstName ?? ''} ${c.lastName ?? ''}`.trim()
  return person || c.juristicName || c.customerCode || '—'
}

// ── Multi-carrier send ─────────────────────────────────────────────────────

export interface QuoteSend {
  insurerId: string
  to: string
  cc?: string | null
  subject: string
  body: string
}

export interface BatchSendResult {
  data: SupportCaseRow
  meta: {
    sent: Array<{ insurerId: string; carrierCode: string | null }>
    failed: Array<{ insurerId: string; carrierCode?: string | null; error: string }>
  }
}

/**
 * Ask SEVERAL insurers in one action. Each gets its own recipient list and its
 * own thread, so replies still route back to the right carrier. Failures are
 * isolated per insurer — `meta.failed` reports which didn't go out.
 */
export function requestQuotes(
  caseId: string,
  sends: QuoteSend[],
  attachments?: ZohoAttachmentRef[],
  /** ISO datetime — schedule instead of sending now. */
  sendAt?: string | null,
) {
  return api.post<BatchSendResult>(`support-cases/${caseId}/request-quotes`, {
    sends,
    attachments: attachments?.length ? attachments : undefined,
    sendAt: sendAt || undefined,
  })
}

// ── Case files (re-attach) ─────────────────────────────────────────────────

export interface CaseFile {
  id: string
  name: string
  sizeBytes: number | null
  mimeType: string | null
  direction: 'inbound' | 'outbound' | 'upload'
  /** Which insurer the document came from / was sent to (null if not tied to
   *  a carrier thread). */
  carrierCode?: string | null
  carrierName?: string | null
  /** Received date for inbound, sent date for outbound. */
  dateAt?: string | null
  /** The quotation the customer chose when the case was won. */
  isWon?: boolean
  /** The internal user's multi-file "สำคัญ" flag. */
  isSelected?: boolean
}

/** Files already stored on the case, so the composer can re-attach one. */
export function fetchCaseFiles(caseId: string) {
  return api.get<{ data: CaseFile[] }>(`support-cases/${caseId}/files`)
}

/** Push a stored file back to Zoho and get fresh send handles. */
/** Upload a case document directly (image/PDF, no email). Internal staff. */
export function uploadCaseDocument(caseId: string, file: File) {
  const form = new FormData()
  form.append('file', file)
  return api.post<{ data: { id: string; name: string; sizeBytes: number | null; mimeType: string | null } }>(
    `support-cases/${caseId}/documents`, form,
  )
}

/** Toggle the "สำคัญ" flag on one case file (internal). */
export function toggleCaseFileSelected(caseId: string, attachmentId: string, selected: boolean) {
  return api.patch<{ data: { id: string; isSelected: boolean } }>(
    `support-cases/${caseId}/files/${attachmentId}/select`, { selected },
  )
}

export function reattachCaseFile(caseId: string, attachmentId: string) {
  return api.post<{ data: ZohoAttachmentRef }>(
    `support-cases/${caseId}/files/${attachmentId}/reattach`,
  )
}
