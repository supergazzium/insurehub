/**
 * useQuotation — the quotation data model.
 *
 * Only the TYPES survive. The DeepSeek extraction half was removed with the
 * old support page (Phase 7 of docs/support-case-spec.md): insurers write the
 * quotation PDF themselves, so there is nothing to extract or render.
 * `useQuotationPdf` / `useRenewalNoticePdf` still use these shapes to lay out
 * the renewal notice, which is why the file remains.
 */


export interface QuotationExtraction {
  proposal_summary: string
  is_quotation_ready: boolean
  policy_number: string | null
  coverage_amount: number
  annual_premium: number
  premium_mode: 'monthly' | 'quarterly' | 'semiannual' | 'annual' | 'single'
  coverage_period_years: number
  payment_period_years: number
  effective_date_thai: string | null
  waiting_period_days: number
  riders: string[]
  conditions: string[]
  exclusions: string[]
  documents_required: string[]
  next_steps: string
}

export interface QuotationContext {
  caseId: string
  carrierName: string
  carrierCode: string
  clientName: string
  clientIdCard?: string
  clientAge?: number
  clientOccupation?: string
  productName: string
}

/** หนึ่งรายการในตารางใบเสนอราคา (FlowAccount style). subItems = รายชื่อผู้เอาประกัน ฯลฯ */
export interface QuotationLineItem {
  description: string
  subItems?: string[]
  quantity: number
  unitPrice: number
  amount: number
}

export interface Quotation extends QuotationContext, QuotationExtraction {
  quotationNumber: string
  generatedAt: string
  agentName: string
  agencyName: string
  agencyPhone: string
  agencyEmail: string
  validUntil: string

  // ── FlowAccount-style document fields (optional; fall back gracefully) ──
  /** ที่อยู่เต็มของบริษัทผู้ขาย (หลายบรรทัด \n ได้) */
  agencyAddress?: string | null
  agencyTaxId?: string | null
  agencyMobile?: string | null
  agencyWebsite?: string | null
  /** ชื่อผู้ขาย (sales rep) แสดงในหัว "ผู้ขาย" */
  sellerName?: string | null
  /** ชื่องาน เช่น "ประกันเดินทางรายปี แผนผู้บริหาร 5 ท่าน" */
  jobTitle?: string | null
  /** ข้อมูลลูกค้าสำหรับหัวเอกสาร */
  clientAddress?: string | null
  clientTaxId?: string | null
  /** VAT rate เป็น % (ประกันส่วนใหญ่ 0) */
  vatRate?: number
  /** รายการในตาราง; ถ้าไม่ส่งมา จะสังเคราะห์ 1 รายการจาก coverage/premium */
  lineItems?: QuotationLineItem[]
}
