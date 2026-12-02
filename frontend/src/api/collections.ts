// การติดตามเงิน (payment collections / dunning) API client.
import { api, buildQuery } from './client'

export type CollectionKind = 'cash' | 'installment' | 'split'

export interface ScheduleLine {
  no: number
  amount: number
  paid: boolean
  dueDate: string | null
  overdue: boolean
  installmentId?: string
  amountPaid?: number
  status?: 'pending' | 'partial' | 'paid'
  periodLabel?: string
}

export interface CollectionRow {
  policyId: string
  policyNo: string | null
  applicationNo: string | null
  status: string
  kind: CollectionKind
  customerCode: string | null
  customerName: string
  customerPhone: string | null
  agentCode: string | null
  agentName: string
  totalDue: number
  paid: number
  legacySettled?: boolean
  outstanding: number
  dueToDate: number
  nextDue: { no: number; dueDate: string | null; amount: number } | null
  installmentMode: string | null
  installmentCount: number | null
  paidCount: number
  overdueCount: number
  schedule: ScheduleLine[] | null
  reminderCount: number
  lastReminderAt: string | null
  effectiveDate: string | null
}

export interface CollectionsMeta {
  count: number
  total: number
  page: number
  perPage: number
  lastPage: number
  totalOutstanding: number
  totalDueToDate: number
  overduePolicies: number
}

export function fetchCollections(
  params: { kind?: CollectionKind | 'all'; q?: string; dueOnly?: boolean; page?: number; perPage?: number } = {},
) {
  return api.get<{ data: CollectionRow[]; meta: CollectionsMeta }>(
    `collections${buildQuery(params as Record<string, unknown>)}`,
  )
}

export interface ReminderRow {
  id: string
  installmentNo: number | null
  channel: string
  note: string | null
  amountDue: number | null
  createdAt: string | null
}

export function fetchReminders(policyId: string) {
  return api.get<{ data: ReminderRow[] }>(`policies/${policyId}/reminders`)
}

export interface ReminderInput {
  installmentNo?: number | null
  channel?: string
  note?: string
  amountDue?: number | null
}

export function createReminder(policyId: string, payload: ReminderInput) {
  return api.post<{ data: { id: string } }>(`policies/${policyId}/reminders`, payload)
}

export interface PaymentRecord {
  id: string
  paymentDate: string | null
  amount: number
  method: string | null
  reference: string | null
}
export interface CollectionDetail extends CollectionRow {
  carrierName: string | null
  productName: string | null
  payments: PaymentRecord[]
  periodLabel?: string
}
export function fetchCollection(policyId: string) {
  return api.get<{ data: CollectionDetail }>(`collections/${policyId}`)
}

