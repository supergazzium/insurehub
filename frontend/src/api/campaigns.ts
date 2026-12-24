// Typed client for the campaign module.
//
// Agent-portal half (/me/campaigns) is implemented here. The staff half
// (/campaigns) lands with the admin screens.
//
// Shapes mirror MeCampaignController::card() exactly — in particular the
// performance fields are NULL until the agent has joined, which is a different
// statement from "zero", so the types keep them nullable rather than
// defaulting to 0.

import { api } from './client'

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
