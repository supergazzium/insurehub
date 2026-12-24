// Derive the insurance type from a free-text product name, so the composer can
// narrow a carrier's contact groups to the ones that serve that type.
//
// Preserved verbatim from the pre-rebuild AgentSupport.vue: the ordering of
// these rules is load-bearing (CAR before motor so the substring "car" doesn't
// hijack; CI before health; group covers before individual), and it was tuned
// against the real product catalogue.
import type { InsuranceType } from '../stores/carrierContacts'

/**
 * Best-effort: derive the insurance type from a case's product name.
 * Groups can then be filtered to only those that serve this type.
 * Empty (unknown) means "no preference" — show every group for the carrier.
 */
export function inferInsuranceType(productName: string): InsuranceType | undefined {
  const p = productName.toLowerCase()

  // ── Group covers (must match BEFORE the individual life/health rules) ─
  if (/group health|กลุ่มสุขภาพ|ประกันกลุ่ม.*สุขภาพ/.test(p)) return 'group_health'
  if (/group life|กลุ่ม\s*ชีวิต|ประกันกลุ่ม.*ชีวิต|พนักงาน.*ชีวิต/.test(p)) return 'group_life'

  // ── Health / CI / PA (CI before health so "critical illness" doesn't lose) ─
  if (/critical illness|ci\b|โรคร้าย/.test(p)) return 'ci'
  if (/health|สุขภาพ|เฮลธ์/.test(p)) return 'health'
  if (/\bpa\b|อุบัติเหตุ/.test(p)) return 'pa'

  // ── Property family — CAR / IAR / construction. MUST be checked BEFORE
  // motor so the substring "car" inside CAR doesn't hijack into motor. ────
  if (/\bcar\b|\biar\b|contractor|construction|industrial|งานก่อสร้าง|วิศวกรรม|โรงงาน/.test(p)) return 'fire'

  // ── Marine / cargo (before motor so "cargo car" doesn't misroute) ─────
  if (/marine|cargo|ขนส่ง|สินค้าทางทะเล/.test(p)) return 'marine'

  // ── Motor: voluntary vs compulsory ────────────────────────────────────
  if (/พ\.?ร\.?บ\.?|cmi|compulsory motor|พรบ/.test(p)) return 'cmi'
  if (/motor|รถยนต์|รถยนต|รถ\b/.test(p)) return 'motor'

  // ── Other non-motor non-life ──────────────────────────────────────────
  if (/fire|อัคคีภัย|ทรัพย์สิน/.test(p)) return 'fire'
  if (/travel|เดินทาง/.test(p)) return 'travel'
  if (/professional|liability|วิชาชีพ/.test(p)) return 'liability'
  if (/pet|สัตว์เลี้ยง/.test(p)) return 'pet'

  // ── Life — individual (savings / endowment / annuity / term / whole) ──
  if (/life|ชีวิต|บำนาญ|ตลอดชีพ|ยูนิตลิงก์|สะสมทรัพย์|ชั่วระยะเวลา|term/.test(p)) return 'life'

  return undefined
}
