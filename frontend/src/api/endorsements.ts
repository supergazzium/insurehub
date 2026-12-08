// Phase 9 — endorsements (event log per policy).
import { api } from './client'

export type EndorsementType =
  | 'endorsement.date_change'
  | 'endorsement.coverage_change'
  | 'endorsement.cancel_reissue'
  | 'endorsement.other'
  | 'endorsement.premium_change'
  | 'endorsement.premium_coverage_change'
  | string

export const ENDORSEMENT_TYPES = [
  'endorsement.premium_coverage_change', // ปรับเบี้ย + ความคุ้มครอง (รวม)
  'endorsement.date_change',             // เปลี่ยนวันที่คุ้มครอง
] as const

export interface Endorsement {
  id: string
  seq: number | null
  type: EndorsementType
  occurredAt: string | null
  byUserId: string | null
  byUserName: string | null
  payload: Record<string, unknown> | null
  voidedAt: string | null
  voidedByName: string | null
  voidReason: string | null
}

/** Payload shape for a premium-change (ปรับเบี้ย) endorsement event. `direction`
 *  is present on new rows; legacy folded rows omit it (the sign of
 *  `additionalTotal` carries the direction there). before/after premium are
 *  equal on new ปรับเบี้ย rows (premium isn't changed). */
export interface PremiumEndorsementPayload {
  reason: string
  effectiveDate: string
  direction?: 'increase' | 'decrease'
  before: { annualPremium?: number; mainPremium?: number | null; coverage?: number; expiryDate?: string | null }
  after: { annualPremium?: number; mainPremium?: number | null; coverage?: number; expiryDate?: string | null }
  additionalPremium: number
  additionalDutyStamp: number
  additionalVat: number
  additionalTotal: number
  policyStatusAtEndorsement: string
}

export function fetchEndorsements(policyId: string) {
  return api.get<{ data: Endorsement[]; meta: { nextSeq: number } }>(`policies/${policyId}/endorsements`)
}

export function createEndorsement(policyId: string, payload: {
  type: string
  reason: string
  effectiveDate?: string
  detail?: string | null
  changes?: Record<string, unknown>
}) {
  return api.post<{ message: string; data: Endorsement }>(`policies/${policyId}/endorsements`, payload)
}

export function updateEndorsement(policyId: string, eventId: string, payload: {
  reason: string
  effectiveDate?: string | null
  detail?: string | null
}) {
  return api.patch<{ message: string; data: Endorsement }>(`policies/${policyId}/endorsements/${eventId}`, payload)
}

export function voidEndorsement(policyId: string, eventId: string, reason: string) {
  return api.post<{ message: string; data: Endorsement }>(`policies/${policyId}/endorsements/${eventId}/void`, { reason })
}

/** สลักหลังเบี้ยเพิ่ม (v1) — records the premium increase, updates the policy,
 *  and captures the additional (pro-rata) premium for the remaining period. */
/** ปรับเบี้ย — direction increase (เก็บเพิ่ม) / decrease (คืนเบี้ย). Amounts are
 *  positive magnitudes; the backend applies the sign from `direction`. No
 *  annual-premium figure — the policy premium is not changed. */
export interface PremiumEndorsementBody {
  reason: string
  effectiveDate: string
  direction: 'increase' | 'decrease'
  additionalPremium: number
  additionalDutyStamp?: number | null
  additionalVat?: number | null
}
export function createPremiumEndorsement(policyId: string, payload: PremiumEndorsementBody) {
  return api.post<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/premium`, payload,
  )
}
export function updatePremiumEndorsement(policyId: string, eventId: string, payload: PremiumEndorsementBody) {
  return api.patch<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/premium/${eventId}`, payload,
  )
}

/** เปลี่ยนความคุ้มครอง — writes the policy coverage; history shows เดิม → ใหม่. */
export interface CoverageEndorsementBody {
  reason: string
  effectiveDate: string
  newCoverage: number
}
export function createCoverageEndorsement(policyId: string, payload: CoverageEndorsementBody) {
  return api.post<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/coverage`, payload,
  )
}
export function updateCoverageEndorsement(policyId: string, eventId: string, payload: CoverageEndorsementBody) {
  return api.patch<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/coverage/${eventId}`, payload,
  )
}

/** ปรับเบี้ย + ความคุ้มครอง (รวม) — captures the additional premium AND updates
 *  coverage in one endorsement. `newCoverage` optional: omit (or = current) for
 *  a pure premium adjustment; set it to also move coverage เดิม → ใหม่. */
export interface PremiumCoverageEndorsementBody {
  reason: string
  effectiveDate: string
  direction: 'increase' | 'decrease'
  additionalPremium: number
  additionalDutyStamp?: number | null
  additionalVat?: number | null
  newCoverage?: number | null
}
export function createPremiumCoverageEndorsement(policyId: string, payload: PremiumCoverageEndorsementBody) {
  return api.post<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/premium-coverage`, payload,
  )
}
export function updatePremiumCoverageEndorsement(policyId: string, eventId: string, payload: PremiumCoverageEndorsementBody) {
  return api.patch<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/premium-coverage/${eventId}`, payload,
  )
}

/** เปลี่ยนวันที่คุ้มครอง — writes the policy expiry date; history shows เดิม → ใหม่. */
export interface DateEndorsementBody {
  reason: string
  effectiveDate: string
  newExpiryDate: string
}
export function createDateEndorsement(policyId: string, payload: DateEndorsementBody) {
  return api.post<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/date`, payload,
  )
}
export function updateDateEndorsement(policyId: string, eventId: string, payload: DateEndorsementBody) {
  return api.patch<{ message: string; data: Endorsement }>(
    `policies/${policyId}/endorsements/date/${eventId}`, payload,
  )
}
