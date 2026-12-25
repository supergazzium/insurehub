// Typed client for the campaign module.
//
// Both halves live here: the agent portal (/me/campaigns) and the staff
// screens (/campaigns).
//
// Shapes mirror MeCampaignController::card() exactly — in particular the
// performance fields are NULL until the agent has joined, which is a different
// statement from "zero", so the types keep them nullable rather than
// defaulting to 0.

import { api, buildQuery, API_BASE_URL, getToken, type Paginated } from './client'

export type CampaignMetric = 'cases' | 'premium'
export type CampaignDateBasis = 'submitted' | 'coverage'

export type RedemptionStatus =
  | 'reserved'
  | 'verified'
  | 'held'
  | 'delivered'
  | 'rejected'

export interface MyCampaignRedemption {
  requestNo: string
  queueNo: number
  status: RedemptionStatus
  statusLabel: string
  pieces: number
  trackingNo: string | null
  deliveryMethod: string | null
  deliveryMethodLabel: string | null
  deliveryNote: string | null
  holdReason: string | null
  rejectReason: string | null
  deliveredAt: string | null
}

export interface MyCampaignProduct {
  id: string
  code: string
  name: string
}

export interface MyCampaignCard {
  id: string
  campaignCode: string
  name: string | null
  rewardName: string | null
  piecesPerSlot: number
  description: string | null
  startDate: string | null
  endDate: string | null
  dateBasis: CampaignDateBasis
  metric: CampaignMetric | ''
  metricUnit: string | null
  target: number
  status: string
  statusLabel: string
  /** Same instant as the settlement deadline — never two stacked windows. */
  redeemDeadline: string | null
  unlimited: boolean
  /** null when unlimited — render the ไม่จำกัด badge, not a number. */
  remainingQuota: number | null
  joined: boolean
  joinedAt: string | null
  canJoin: boolean

  // Present only once joined; null before that.
  actual: number | null
  caseCount?: number
  premiumSatang?: number
  remaining: number | null
  progressPercent: number | null
  achieved: boolean
  firstAchievedAt?: string | null
  canRedeem: boolean
  redemption: MyCampaignRedemption | null

  // Detail view only.
  products?: MyCampaignProduct[]
}

export async function fetchMyCampaigns(): Promise<MyCampaignCard[]> {
  return (await api.get<{ data: MyCampaignCard[] }>('me/campaigns')).data
}

export async function fetchMyCampaign(id: string): Promise<MyCampaignCard> {
  return (await api.get<{ data: MyCampaignCard }>(`me/campaigns/${id}`)).data
}

export async function joinMyCampaign(id: string): Promise<{ joinedAt: string | null }> {
  return api.post<{ joinedAt: string | null }>(`me/campaigns/${id}/join`, {})
}

export interface RedeemResult {
  requestId: string
  requestNo: string
  status: RedemptionStatus
  statusLabel: string
  queueNo: number
  pieces: number
  remainingQuota: number | null
}

export async function redeemMyCampaign(id: string): Promise<RedeemResult> {
  return api.post<RedeemResult>(`me/campaigns/${id}/redeem`, {})
}

// ── Display helpers ────────────────────────────────────────────────────────

/** Satang → ฿ with thousands separators. Premium targets are stored in satang. */
export function formatSatang(satang: number): string {
  return (satang / 100).toLocaleString('th-TH', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })
}

/**
 * The agent-facing progress line, e.g. "7 / 10 เคส" or "75,000.00 / 100,000.00 บาท".
 * Premium campaigns hold both figures in satang.
 */
export function formatProgress(card: MyCampaignCard): string {
  const unit = card.metricUnit ?? ''
  if (card.metric === 'premium') {
    return `${formatSatang(card.actual ?? 0)} / ${formatSatang(card.target)} ${unit}`
  }
  return `${card.actual ?? 0} / ${card.target} ${unit}`
}

/** "เหลืออีก 3 เคส" / "เหลืออีก 25,000.00 บาท". */
export function formatRemaining(card: MyCampaignCard): string | null {
  if (card.remaining === null || card.remaining <= 0) return null
  const unit = card.metricUnit ?? ''
  const amount = card.metric === 'premium' ? formatSatang(card.remaining) : String(card.remaining)
  return `เหลืออีก ${amount} ${unit}`
}

/** Target line for a card the agent has not joined yet. */
export function formatTarget(card: MyCampaignCard): string {
  const unit = card.metricUnit ?? ''
  const amount = card.metric === 'premium' ? formatSatang(card.target) : String(card.target)
  return `${amount} ${unit}`
}

export const REDEMPTION_BADGE: Record<RedemptionStatus, string> = {
  reserved: 'bg-amber-50 text-amber-700',
  verified: 'bg-sky-50 text-sky-700',
  held: 'bg-orange-50 text-orange-700',
  delivered: 'bg-emerald-50 text-emerald-700',
  rejected: 'bg-rose-50 text-rose-700',
}

// ── Staff side (/campaigns) ────────────────────────────────────────────────

export interface CampaignRow {
  id: string
  campaignCode: string
  name: string | null
  rewardName: string | null
  piecesPerSlot: number
  description: string | null
  unlimited: boolean
  quota: number | null
  reservedCount: number
  remainingQuota: number | null
  startDate: string | null
  endDate: string | null
  dateBasis: CampaignDateBasis
  dateBasisLabel: string
  metric: CampaignMetric | ''
  metricLabel: string | null
  metricUnit: string | null
  targetCases: number | null
  targetPremiumSatang: number | null
  status: string
  statusLabel: string
  allowedTransitions: string[]
  isEditable: boolean
  statusChangedAt: string | null
  cutoffAt: string | null
  terminateReason: string | null
  createdByUserId: string | null
  approvedByUserId: string | null
  approvedAt: string | null
  publishedAt: string | null
  audienceCount?: number
  participantCount?: number
  productCount?: number
  products?: MyCampaignProduct[]
  createdAt: string | null
}

/** Fields the create/edit form sends. All optional — a draft may be partial. */
export interface CampaignPayload {
  name?: string | null
  rewardName?: string | null
  piecesPerSlot?: number
  description?: string | null
  unlimited?: boolean
  quota?: number | null
  startDate?: string | null
  endDate?: string | null
  dateBasis?: CampaignDateBasis
  metric?: CampaignMetric | null
  targetCases?: number | null
  targetPremiumSatang?: number | null
}

export type CampaignAction = 'submit' | 'return' | 'approve' | 'publish' | 'terminate'

export function fetchCampaigns(filters: { status?: string; search?: string; page?: number } = {}) {
  return api.get<Paginated<CampaignRow>>(`campaigns${buildQuery({ ...filters })}`)
}

export async function fetchCampaign(id: string): Promise<CampaignRow> {
  return (await api.get<{ data: CampaignRow }>(`campaigns/${id}`)).data
}

export async function createCampaign(payload: CampaignPayload): Promise<CampaignRow> {
  return (await api.post<{ data: CampaignRow }>('campaigns', payload)).data
}

export async function updateCampaign(id: string, payload: CampaignPayload): Promise<CampaignRow> {
  return (await api.patch<{ data: CampaignRow }>(`campaigns/${id}`, payload)).data
}

export async function campaignAction(
  id: string,
  action: CampaignAction,
  reason?: string,
): Promise<CampaignRow> {
  return (await api.post<{ data: CampaignRow }>(`campaigns/${id}/actions`, { action, reason })).data
}

export async function setCampaignProducts(id: string, productIds: number[]): Promise<CampaignRow> {
  return (await api.put<{ data: CampaignRow }>(`campaigns/${id}/products`, { productIds })).data
}

export interface AudienceRow {
  agentId: string
  agentCode: string
  agentName: string
  level: string | null
  addedAt: string | null
  joinedAt: string | null
  joined: boolean
}

export function fetchAudience(id: string) {
  return api.get<{ data: AudienceRow[]; summary: { visible: number; joined: number; notJoined: number } }>(
    `campaigns/${id}/audience`,
  )
}

export function addAudience(id: string, agentIds: number[]) {
  return api.post<{ added: number; skipped: number; total: number }>(`campaigns/${id}/audience`, { agentIds })
}

export function removeAudience(id: string, agentId: string) {
  return api.delete<{ removed: boolean }>(`campaigns/${id}/audience/${agentId}`)
}

export interface PerformanceRow {
  agentId: string
  agentCode: string
  agentName: string
  level: string | null
  joined: boolean
  joinedAt: string | null
  /** null for non-joiners — render "–", which is not the same as 0. */
  actual: number | null
  caseCount: number | null
  premiumSatang: number | null
  remaining: number | null
  progressPercent: number | null
  achieved: boolean
  firstAchievedAt: string | null
  redemptionStatus: RedemptionStatus | null
  queueNo: number | null
  requestNo: string | null
  rank: number | null
  /** Present only when the caller holds campaigns.contact.view. */
  phone?: string | null
}

export interface PerformanceSummary {
  visible: number
  joined: number
  notJoined: number
  achieved: number
  redeemed: number
  target: number
  metric: CampaignMetric | ''
  contactVisible: boolean
}

export type PerformanceGroup = 'all' | 'joined' | 'not_joined' | 'near' | 'achieved' | 'redeemed'

export function fetchPerformance(id: string, params: { group?: PerformanceGroup; search?: string } = {}) {
  return api.get<{ data: PerformanceRow[]; summary: PerformanceSummary; updatedAt: string }>(
    `campaigns/${id}/performance${buildQuery({ ...params })}`,
  )
}

export interface CampaignJobRow {
  id: string
  policyId: string
  jobNo: string | null
  policyStatus: string | null
  agentCode: string | null
  eligible: boolean
  reason: string | null
  grossSatang: number
  basisDate: string | null
  dateBasis: string | null
  evaluatedAt: string | null
}

export function fetchCampaignJobs(id: string, params: { agentId?: string; eligible?: boolean } = {}) {
  return api.get<{ data: CampaignJobRow[]; meta: { total: number } }>(
    `campaigns/${id}/jobs${buildQuery({ ...params })}`,
  )
}

export function recalculateCampaign(id: string) {
  return api.post<{ jobs: number; agents: number }>(`campaigns/${id}/recalculate`, {})
}

export interface RewardRow {
  id: string
  requestNo: string
  queueNo: number
  agentCode: string | null
  agentName: string
  status: RedemptionStatus
  statusLabel: string
  allowedTransitions: RedemptionStatus[]
  pieces: number
  actualAtRequest: number
  targetAtRequest: number
  requestedAt: string | null
  verifiedAt: string | null
  deliveredAt: string | null
  holdReason: string | null
  rejectReason: string | null
  trackingNo: string | null
  deliveryMethod: string | null
  deliveryMethodLabel: string | null
  deliveryNote: string | null
  hasProof: boolean
  proofFileName: string | null
  proofUploadedAt: string | null
}

export const DELIVERY_METHODS: { value: string; label: string; tracking: boolean }[] = [
  { value: 'courier', label: 'ส่งพัสดุ', tracking: true },
  { value: 'in_person', label: 'รับด้วยตนเอง', tracking: false },
  { value: 'transfer', label: 'โอนเงิน', tracking: false },
  { value: 'other', label: 'อื่นๆ', tracking: false },
]

export const DELIVERY_NOTE_MAX = 500

/** Attach a delivery photo/receipt. Multipart, so it bypasses api.post. */
export async function uploadRewardProof(
  campaignId: string,
  redemptionId: string,
  file: File,
): Promise<{ hasProof: boolean; proofFileName: string | null }> {
  const form = new FormData()
  form.append('proof', file)
  const res = await fetch(`${API_BASE_URL}/campaigns/${campaignId}/rewards/${redemptionId}/proof`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${getToken() ?? ''}`, Accept: 'application/json' },
    body: form,
  })
  if (!res.ok) {
    const body = await res.json().catch(() => null)
    const errs = body?.errors as Record<string, string[]> | undefined
    const first = errs ? Object.values(errs)[0]?.[0] : undefined
    throw new Error(first ?? body?.message ?? 'อัปโหลดหลักฐานไม่สำเร็จ')
  }
  return res.json()
}

/** Download the delivery evidence with the bearer token attached. */
export async function downloadRewardProof(
  campaignId: string,
  redemptionId: string,
  fileName: string,
): Promise<void> {
  const res = await fetch(`${API_BASE_URL}/campaigns/${campaignId}/rewards/${redemptionId}/proof`, {
    headers: { Authorization: `Bearer ${getToken() ?? ''}` },
  })
  if (!res.ok) throw new Error('ดาวน์โหลดหลักฐานไม่สำเร็จ')
  const blob = await res.blob()
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = fileName || 'proof'
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}

export function fetchRewards(id: string) {
  return api.get<{
    data: RewardRow[]
    summary: { total: number; quota: number | null; unlimited: boolean; remainingQuota: number | null }
  }>(`campaigns/${id}/rewards`)
}

export type RewardAction = 'verify' | 'hold' | 'deliver' | 'reject' | 'release'

export function rewardAction(
  campaignId: string,
  redemptionId: string,
  action: RewardAction,
  body: { reason?: string; trackingNo?: string; deliveryMethod?: string; deliveryNote?: string } = {},
) {
  return api.post<{ id: string; status: RedemptionStatus; statusLabel: string }>(
    `campaigns/${campaignId}/rewards/${redemptionId}/actions`,
    { action, ...body },
  )
}

export function settleCampaign(id: string) {
  return api.post<{ verified: number; held: number; skipped: number }>(`campaigns/${id}/settle`, {})
}

export interface CampaignEventRow {
  id: string
  type: string
  fromStatus: string | null
  toStatus: string | null
  body: string | null
  meta: Record<string, unknown> | null
  userName: string | null
  createdAt: string | null
}

export function fetchCampaignEvents(id: string) {
  return api.get<{ data: CampaignEventRow[] }>(`campaigns/${id}/events`)
}

/** Thai labels for the campaign_jobs.reason codes. */
export const JOB_REASON_LABELS: Record<string, string> = {
  product_not_in_campaign: 'ผลิตภัณฑ์ไม่ร่วมรายการ',
  rider_only_match: 'ตรงเฉพาะสัญญาเพิ่มเติม (ไม่นับ)',
  installment_not_eligible: 'เป็นงานผ่อนชำระ (ไม่นับ)',
  not_approved: 'ยังไม่อนุมัติ',
  not_paid: 'ยังชำระไม่ครบ',
  filed_before_join: 'แจ้งงานก่อนกดเข้าร่วม',
  outside_campaign_window: 'อยู่นอกช่วงแคมเปญ',
  excluded_policy_status: 'สถานะกรมธรรม์ไม่เข้าเกณฑ์',
  no_premium_figure: 'ไม่มียอดเบี้ย',
}

export const CAMPAIGN_STATUS_BADGE: Record<string, string> = {
  draft: 'bg-slate-100 text-slate-600',
  pending_approval: 'bg-amber-50 text-amber-700',
  approved: 'bg-sky-50 text-sky-700',
  scheduled: 'bg-indigo-50 text-indigo-700',
  active: 'bg-emerald-50 text-emerald-700',
  settling: 'bg-orange-50 text-orange-700',
  finalized: 'bg-teal-50 text-teal-700',
  closed: 'bg-slate-100 text-slate-500',
  terminated: 'bg-rose-50 text-rose-700',
}

// ── Call log (ประวัติการติดตาม) ─────────────────────────────────────────────

export type CallOutcome = 'answered' | 'no_answer' | 'call_back'

export const CALL_OUTCOMES: { value: CallOutcome; label: string }[] = [
  { value: 'answered', label: 'รับสาย' },
  { value: 'no_answer', label: 'ไม่รับ' },
  { value: 'call_back', label: 'โทรกลับ' },
]

/** Spec §03: a โทรกลับ must carry a future datetime; the others must not. */
export function callOutcomeNeedsTime(outcome: CallOutcome): boolean {
  return outcome === 'call_back'
}

export const CALL_NOTE_MAX = 500

export interface CallLogRow {
  id: string
  agentId: string
  agentCode: string | null
  agentName: string
  outcome: CallOutcome
  outcomeLabel: string
  note: string | null
  nextCallAt: string | null
  /** The agent's total when the call happened — not their total now. */
  actualAtCall: number | null
  targetAtCall: number | null
  callerName: string | null
  createdAt: string | null
}

export function fetchCalls(id: string, params: { agentId?: string; dueOnly?: boolean } = {}) {
  return api.get<{ data: CallLogRow[]; summary: { total: number; dueCallbacks: number } }>(
    `campaigns/${id}/calls${buildQuery({ ...params })}`,
  )
}

export function logCall(
  id: string,
  body: { agentId: string; outcome: CallOutcome; note?: string; nextCallAt?: string },
) {
  return api.post<{ id: string; outcome: CallOutcome; outcomeLabel: string; nextCallAt: string | null }>(
    `campaigns/${id}/calls`,
    body,
  )
}

// ── Accounting export ──────────────────────────────────────────────────────

/**
 * Download the confirmed-rewards CSV. Goes through fetch rather than a plain
 * link so the bearer token is sent and a 403 surfaces as an error instead of
 * silently saving an HTML error page.
 */
export async function downloadAccountingExport(id: string, campaignCode: string): Promise<void> {
  const res = await fetch(`${API_BASE_URL}/campaigns/${id}/accounting/export`, {
    headers: { Authorization: `Bearer ${getToken() ?? ''}`, Accept: 'text/csv' },
  })
  if (!res.ok) {
    throw new Error(res.status === 403 ? 'ไม่มีสิทธิ์ส่งออกข้อมูลรางวัล' : 'ส่งออกไม่สำเร็จ')
  }
  const blob = await res.blob()
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `campaign-rewards-${campaignCode}.csv`
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}
