// เคสขอใบเสนอราคา (support cases) API client.
//
// The desk where internal staff shop a quotation across several insurers on
// an agent's behalf. See docs/support-case-spec.md.
import { api, buildQuery, type Paginated, type Single } from './client'

/** Six states; the terminal outcome is split won/lost so win-rate is
 *  measurable and the policy handoff has an unambiguous trigger. */
export type SupportCaseStatus =
  | 'new'
  | 'requesting'
  | 'quotes_received'
  | 'sent_to_agent'
  | 'won'
  | 'lost'

export type LostReason =
  | 'price_too_high'
  | 'chose_competitor'
  | 'customer_declined'
  | 'insurer_declined'
  | 'no_response'
  | 'other'

export type InsurerState = 'pending' | 'asked' | 'quoted' | 'declined' | 'no_response'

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

export function fetchSupportCases(filters: SupportCaseFilters = {}) {
  return api.get<Paginated<SupportCaseRow>>(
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
  lost: 'ลูกค้าปฏิเสธ',
}

export const STATUS_BADGE: Record<SupportCaseStatus, string> = {
  new: 'bg-slate-100 text-slate-600 ring-slate-200',
  requesting: 'bg-blue-50 text-blue-700 ring-blue-200',
  quotes_received: 'bg-purple-50 text-purple-700 ring-purple-200',
  sent_to_agent: 'bg-amber-50 text-amber-700 ring-amber-200',
  won: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  lost: 'bg-rose-50 text-rose-700 ring-rose-200',
}

export const STATUS_DOT: Record<SupportCaseStatus, string> = {
  new: 'bg-slate-400',
  requesting: 'bg-blue-500',
  quotes_received: 'bg-purple-500',
  sent_to_agent: 'bg-amber-500',
  won: 'bg-emerald-500',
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
