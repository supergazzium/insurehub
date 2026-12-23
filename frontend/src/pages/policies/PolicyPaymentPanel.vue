<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { paymentMethodLabel } from '../../utils/paymentTypes'
import {
  downloadPolicyDocument, fetchPolicyPayments, voidPolicyPayment, settlePolicyPayment,
  uploadPolicyDocument, fetchPolicyInstallments, createPolicyPayments, updatePaymentProof,
  type PaymentSummary, type PolicyPaymentRow, type PolicyInstallmentRow,
} from '../../api/policies'
import { ApiError } from '../../api/client'
import { fmtDate, fmtDateTime } from '../../util/dateFormat'
import PolicyPeriodBadge from '../../components/PolicyPeriodBadge.vue'
import DateInput from '../../components/DateInput.vue'
import PolicyPaymentModal, { type ExpectedPremium } from './PolicyPaymentModal.vue'
import InstallmentPlanDialog from './InstallmentPlanDialog.vue'
import { lastPaymentChannel, rememberPaymentChannel } from '../../utils/lastPaymentChannel'
import { commissionNetOf } from '../../utils/premiumBreakdown'
import { fetchReminders, type ReminderRow } from '../../api/collections'

const props = defineProps<{
  policyId: string | null
  disabled?: boolean
  expected: ExpectedPremium
  carrierLabel: string
  installmentCount?: number
  frequencyLabel?: string
  mainPremium?: number
  compulsoryPremium?: number
  installmentMode?: string | null
  premiumMode?: string | null
  typeOfPaid?: string | null
  allowedModes?: string[] | null
  showReminders?: boolean             // hub shows the reminder timeline too
  ensureDraft: () => Promise<void>
}>()

const emit = defineEmits<{ (e: 'changed'): void }>()

const rows = ref<PolicyPaymentRow[]>([])
const summary = ref<PaymentSummary | null>(null)
const schedule = ref<PolicyInstallmentRow[]>([])  // inline งวด table (ops request)
const reminders = ref<ReminderRow[]>([])  // reminder timeline (hub only, Phase 3)
const loading = ref(false)
const loadError = ref<string | null>(null)
const flash = ref<{ kind: 'ok' | 'error'; text: string } | null>(null)
const showModal = ref(false)
const showPlanDialog = ref(false)

// A plan can't be re-shaped once money has been applied to a งวด (mirrors the
// backend sync() paid-guard — the dialog locks on this).
const scheduleApplied = computed(() => schedule.value.some((i) => i.amountPaid > 0))

// One-line plan summary for the panel header (only when an installment plan exists).
const FREQ_LABEL: Record<string, string> = {
  monthly: 'รายเดือน', quarterly: 'ราย 3 เดือน', semiannual: 'ราย 6 เดือน', annual: 'รายปี', single: 'จ่ายครั้งเดียว',
}
const MODE_PLAN_LABEL: Record<string, string> = {
  A: 'ไม่คิดดอก/ค่าธรรมเนียม', B: 'คิดค่าธรรมเนียม', C: 'คิดดอกเบี้ย+ค่าธรรมเนียม',
}
const planSummary = computed<string | null>(() => {
  const n = schedule.value.length
  if (n <= 1) return null
  const payee = props.typeOfPaid === 'split' ? 'แบ่งชำระ จ่ายตรงบริษัทประกัน' : 'ผ่อนกับ InsureHub'
  const freq = FREQ_LABEL[props.premiumMode ?? ''] ?? ''
  const mode = MODE_PLAN_LABEL[(props.installmentMode ?? '').toUpperCase()] ?? ''
  return [payee, `${n} งวด${freq ? ' (' + freq + ')' : ''}`, mode].filter(Boolean).join(' · ')
})

async function openPlanDialog(): Promise<void> {
  if (!props.policyId) {
    try { await props.ensureDraft() } catch { return }
    await nextTick()
  }
  if (!props.policyId) return
  showPlanDialog.value = true
}
async function onPlanSaved(): Promise<void> {
  showPlanDialog.value = false
  notify('ok', 'บันทึกแผนการชำระเงินเรียบร้อยแล้ว')
  await load()
  emit('changed')
}

const voidTarget = ref<PolicyPaymentRow | null>(null)
const voidReason = ref('')
const voidSaving = ref(false)
const voidError = ref<string | null>(null)

const MODE_LABELS: Record<string, string> = {
  full: 'จ่ายเต็ม',
  less_commission: 'จ่ายหักคอมมิสชั่น',
  with_discount: 'จ่ายมีส่วนลด',
  split: 'แบ่งชำระ',
  installment: 'ผ่อน',
}
const STATUS_CHIPS: Record<string, { label: string; cls: string }> = {
  paid: { label: 'ชำระครบแล้ว', cls: 'bg-emerald-50 text-emerald-700 ring-emerald-200' },
  partial: { label: 'ชำระบางส่วน', cls: 'bg-amber-50 text-amber-700 ring-amber-200' },
  unpaid: { label: 'ยังไม่ชำระ', cls: 'bg-slate-100 text-slate-600 ring-slate-200' },
  overpaid: { label: 'ชำระเกินยอด', cls: 'bg-sky-50 text-sky-700 ring-sky-200' },
  legacy_settled: { label: 'ระบบเดิม · ถือว่าชำระครบ', cls: 'bg-emerald-50 text-emerald-700 ring-emerald-200' },
  unknown: { label: 'ยังไม่มียอดเบี้ย', cls: 'bg-slate-100 text-slate-500 ring-slate-200' },
}

function fmt(n: number | null | undefined): string {
  return new Intl.NumberFormat('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n || 0)
}
const chip = computed(() => STATUS_CHIPS[summary.value?.status ?? 'unknown'] ?? STATUS_CHIPS.unknown)

const blockedText = computed<string | null>(() => {
  if (props.disabled) return 'เลือกลูกค้าก่อน จึงจะบันทึกการชำระเงินได้'
  if (summary.value && !summary.value.payable) return summary.value.blockedReason
  if (summary.value && !summary.value.canRecord) return 'บัญชีของคุณไม่มีสิทธิ์บันทึกการชำระเงิน'
  return null
})

const canVoid = computed(() => !!summary.value?.canVoid)
const canRecord = computed(() => !!summary.value?.canRecord)
const liveCount = computed(() => rows.value.filter((r) => !r.voidedAt).length)

async function load(): Promise<void> {
  if (!props.policyId) {
    rows.value = []
    summary.value = null
    return
  }
  loading.value = true
  loadError.value = null
  try {
    const res = await fetchPolicyPayments(props.policyId, { withVoided: true })
    rows.value = res.data
    summary.value = res.meta ?? null
    try {
      const sch = await fetchPolicyInstallments(props.policyId)
      schedule.value = sch.data
    } catch { schedule.value = [] }
    if (props.showReminders) {
      try {
        const rm = await fetchReminders(props.policyId)
        reminders.value = rm.data
      } catch { reminders.value = [] }
    }
  } catch {
    loadError.value = 'โหลดประวัติการชำระเงินไม่สำเร็จ กรุณาลองใหม่'
  } finally {
    loading.value = false
  }
}
watch(() => props.policyId, () => { void load() }, { immediate: true })

function reminderChannelLabel(c: string): string {
  return ({ phone: 'โทรศัพท์', line: 'LINE', email: 'อีเมล', sms: 'SMS', inperson: 'พบตัว', other: 'อื่นๆ' } as Record<string, string>)[c] ?? c
}

function notify(kind: 'ok' | 'error', text: string): void {
  flash.value = { kind, text }
  window.setTimeout(() => { flash.value = null }, 4000)
}

async function openModal(): Promise<void> {
  if (blockedText.value) return
  if (!props.policyId) {
    try { await props.ensureDraft() } catch { return }
    await nextTick()
  }
  if (!props.policyId) return
  showModal.value = true
}

async function onSaved(): Promise<void> {
  notify('ok', 'บันทึกการชำระเงินเรียบร้อยแล้ว')
  await load()
  emit('changed')
}

// ── Inline quick-pay one งวด (no modal) ──────────────────────────────────
const quickPay = ref<{ no: number; installmentId?: string; amount: number; date: string; method: 'transfer' | 'credit_card' | 'cash' | 'cheque' | 'directDebit'; proofDocumentId: number | null; proofName: string } | null>(null)
const quickSaving = ref(false)
const quickError = ref<string | null>(null)

async function onQuickFile(e: Event): Promise<void> {
  const file = (e.target as HTMLInputElement).files?.[0]
  if (!file || !props.policyId || !quickPay.value) return
  quickSaving.value = true
  try {
    const res = await uploadPolicyDocument(props.policyId, 'receipt', file)
    quickPay.value.proofDocumentId = Number(res.data.id)
    quickPay.value.proofName = res.data.fileName
  } catch (err) {
    quickError.value = err instanceof ApiError ? err.message : 'อัปโหลดสลิปไม่สำเร็จ'
  } finally {
    quickSaving.value = false
  }
}

function todayIso(): string {
  const d = new Date()
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
}
function openQuickPay(no: number): void {
  const line = schedule.value.find((x) => x.installmentNo === no)
  if (!line) return
  quickPay.value = {
    no,
    installmentId: line.id,
    amount: Math.max(0, Math.round((line.amountDue - (line.amountPaid || 0)) * 100) / 100),
    date: todayIso(),
    method: lastPaymentChannel(),
    proofDocumentId: null,
    proofName: '',
  }
  quickError.value = null
}
async function saveQuickPay(): Promise<void> {
  const q = quickPay.value
  if (!q || !props.policyId || quickSaving.value) return
  quickSaving.value = true
  quickError.value = null
  try {
    const payee = props.installmentMode === 'split' ? 'carrier' : 'insurehub'
    // Commission is rate × net premium — never the gross. Send the net for this
    // งวด so the quick-pay button and the full dialog produce the SAME commission:
    // a life งวด passes through (amount is already net); a non-life งวด is stripped
    // of its VAT + อากร. Without this the backend fell back to the gross amount and
    // over-credited commission on VAT-carrying policies. (bug 2)
    const net = commissionNetOf(Number(q.amount), { dutyStamp: props.expected.dutyStamp, vat: props.expected.vat })
    await createPolicyPayments(props.policyId, {
      payMode: 'full',
      payee,
      payments: [{
        paymentDate: q.date,
        amount: Number(q.amount),
        method: q.method,
        netAmount: net,
        ...(q.proofDocumentId ? { proofDocumentId: q.proofDocumentId } : {}),
        ...(q.installmentId ? { installmentId: Number(q.installmentId) } : {}),
      }],
    })
    rememberPaymentChannel(q.method)
    quickPay.value = null
    await load()
    emit('changed')
    notify('ok', 'บันทึกชำระงวดเรียบร้อยแล้ว')
  } catch (e: unknown) {
    quickError.value = e instanceof ApiError ? e.message : 'บันทึกไม่สำเร็จ'
  } finally {
    quickSaving.value = false
  }
}

function startVoid(row: PolicyPaymentRow): void {
  voidTarget.value = row
  voidReason.value = ''
  voidError.value = null
}

function apiMessage(e: unknown): string {
  if (!(e instanceof ApiError)) return 'ทำรายการไม่สำเร็จ กรุณาลองใหม่อีกครั้ง'
  const errors = (e.body as unknown as { errors?: Record<string, string[]> } | null)?.errors
  const first = errors ? Object.values(errors)[0]?.[0] : undefined
  return first ?? e.message
}

async function submitVoid(): Promise<void> {
  if (!props.policyId || !voidTarget.value || voidSaving.value) return
  const reason = voidReason.value.trim()
  if (reason.length < 3) {
    voidError.value = 'กรุณาระบุเหตุผลที่ยกเลิก อย่างน้อย 3 ตัวอักษร'
    return
  }
  voidSaving.value = true
  voidError.value = null
  try {
    await voidPolicyPayment(props.policyId, voidTarget.value.id, reason)
    voidTarget.value = null
    notify('ok', 'ยกเลิกรายการชำระเงินแล้ว ยอดและค่าคอมถูกปรับให้อัตโนมัติ')
    await load()
    emit('changed')
  } catch (e) {
    voidError.value = apiMessage(e)
  } finally {
    voidSaving.value = false
  }
}

// ── Edit slip on an existing (already-received) payment — no void+redo ──
const proofEdit = ref<{ row: PolicyPaymentRow; proofDocumentId: number | null; proofName: string } | null>(null)
const proofSaving = ref(false)
const proofError = ref<string | null>(null)
function startEditProof(row: PolicyPaymentRow): void {
  proofEdit.value = {
    row,
    proofDocumentId: row.proof ? Number(row.proof.documentId) : null,
    proofName: row.proof?.fileName ?? '',
  }
  proofError.value = null
}
async function onProofEditFile(e: Event): Promise<void> {
  const file = (e.target as HTMLInputElement).files?.[0]
  if (!file || !props.policyId || !proofEdit.value) return
  proofSaving.value = true
  try {
    const res = await uploadPolicyDocument(props.policyId, 'receipt', file)
    proofEdit.value.proofDocumentId = Number(res.data.id)
    proofEdit.value.proofName = res.data.fileName
  } catch (err) {
    proofError.value = err instanceof ApiError ? err.message : 'อัปโหลดสลิปไม่สำเร็จ'
  } finally {
    proofSaving.value = false
  }
}
async function submitEditProof(): Promise<void> {
  if (!props.policyId || !proofEdit.value || proofSaving.value) return
  proofSaving.value = true
  proofError.value = null
  try {
    await updatePaymentProof(props.policyId, proofEdit.value.row.id, {
      proofDocumentId: proofEdit.value.proofDocumentId,
    })
    proofEdit.value = null
    await load()
    emit('changed')
    notify('ok', 'อัปเดตสลิปเรียบร้อยแล้ว')
  } catch (e) {
    proofError.value = e instanceof ApiError ? e.message : 'บันทึกไม่สำเร็จ'
  } finally {
    proofSaving.value = false
  }
}

async function openSlip(row: PolicyPaymentRow): Promise<void> {
  if (!props.policyId || !row.proof) return
  try {
    await downloadPolicyDocument(props.policyId, row.proof.documentId, row.proof.fileName, 'open')
  } catch {
    notify('error', 'เปิดไฟล์สลิปไม่สำเร็จ')
  }
}

// ── Settle a PENDING (ยอดรอเก็บ/รอคืน) payment — สลักหลัง rows ────────────────
const settleTarget = ref<PolicyPaymentRow | null>(null)
const settleSaving = ref(false)
const settleError = ref<string | null>(null)
const settleForm = ref({ date: '', method: 'transfer', reference: '', note: '', proofDocumentId: null as number | null, proofName: '' as string })
function startSettle(row: PolicyPaymentRow): void {
  settleTarget.value = row
  settleError.value = null
  settleForm.value = {
    date: new Date().toISOString().slice(0, 10),
    method: row.method || 'transfer',
    reference: row.reference || '',
    note: '',
    proofDocumentId: null,
    proofName: '',
  }
}
/** True when the pending amount is a refund (negative) — คืนเงินลูกค้า. */
const settleIsRefund = computed(() => (settleTarget.value?.amount ?? 0) < 0)
async function onSettleFile(e: Event): Promise<void> {
  const file = (e.target as HTMLInputElement).files?.[0]
  if (!file || !props.policyId) return
  settleSaving.value = true
  try {
    const res = await uploadPolicyDocument(props.policyId, 'receipt', file)
    settleForm.value.proofDocumentId = Number(res.data.id)
    settleForm.value.proofName = res.data.fileName
  } catch (err) {
    settleError.value = apiMessage(err)
  } finally {
    settleSaving.value = false
  }
}
async function submitSettle(): Promise<void> {
  if (!props.policyId || !settleTarget.value || settleSaving.value) return
  if (!settleForm.value.date) { settleError.value = 'กรุณาระบุวันที่จ่าย/คืนเงิน'; return }
  settleSaving.value = true
  settleError.value = null
  try {
    await settlePolicyPayment(props.policyId, settleTarget.value.id, {
      settledDate: settleForm.value.date,
      method: settleForm.value.method || null,
      reference: settleForm.value.reference.trim() || null,
      note: settleForm.value.note.trim() || null,
      proofDocumentId: settleForm.value.proofDocumentId,
    })
    settleTarget.value = null
    notify('ok', settleIsRefund.value ? 'บันทึกการคืนเงินแล้ว' : 'บันทึกการรับเงินแล้ว')
    await load()
    emit('changed')
  } catch (e) {
    settleError.value = apiMessage(e)
  } finally {
    settleSaving.value = false
  }
}
</script>

<template>
  <section class="card p-5" data-testid="payment-panel">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <div class="flex items-center gap-2">
          <h2 class="font-semibold text-slate-900">การชำระเงิน</h2>
          <span v-if="summary" :class="['inline-flex px-2 py-0.5 rounded-full text-[11px] font-medium ring-1', chip.cls]" data-testid="payment-status">
            {{ chip.label }}
          </span>
        </div>
        <p class="text-xs text-slate-500 mt-0.5">บันทึกเงินที่ได้รับจากลูกค้า — จ่ายเต็ม / หักคอมมิสชั่น / มีส่วนลด / ผ่อน</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <button type="button" :disabled="!!blockedText" :title="blockedText ?? undefined" data-testid="payment-plan-open" @click="openPlanDialog"
          class="px-3 py-1.5 rounded-lg text-sm border border-brand-300 text-brand-700 bg-white hover:bg-brand-50 disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-1.5">
          <i class="pi pi-cog text-xs" /> สร้าง/แก้ไขแผนการชำระเงิน
        </button>
        <button type="button" :disabled="!!blockedText" :title="blockedText ?? undefined" data-testid="payment-open" @click="openModal"
          class="px-3 py-1.5 rounded-lg text-sm bg-brand-600 text-white hover:bg-brand-700 disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-1.5">
          <i class="pi pi-wallet text-xs" /> บันทึกการชำระเงิน
        </button>
      </div>
    </div>

    <p v-if="blockedText" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" data-testid="payment-blocked-note">
      <i class="pi pi-info-circle mr-1" />{{ blockedText }}
    </p>

    <p v-if="flash" :class="['mt-3 rounded-lg px-3 py-2 text-xs', flash.kind === 'ok' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700']" data-testid="payment-flash">
      <i :class="['mr-1', flash.kind === 'ok' ? 'pi pi-check-circle' : 'pi pi-exclamation-circle']" />{{ flash.text }}
    </p>

    <template v-if="policyId">
      <p v-if="planSummary" class="mt-3 rounded-lg bg-slate-50 border border-slate-100 px-3 py-1.5 text-xs text-slate-600">
        <i class="pi pi-sitemap mr-1 text-slate-400" /><span class="text-slate-400">แผนปัจจุบัน:</span> {{ planSummary }}
      </p>
      <div v-if="summary" class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div class="rounded-lg border border-slate-200 p-3">
          <div class="text-[11px] text-slate-400">เบี้ยที่ต้องชำระ</div>
          <div class="text-lg font-semibold text-slate-900 tabular-nums" data-testid="payment-summary-due">฿{{ fmt(summary.due) }}</div>
        </div>
        <div class="rounded-lg border border-slate-200 p-3">
          <div class="text-[11px] text-slate-400">ชำระแล้ว</div>
          <div class="text-lg font-semibold text-emerald-600 tabular-nums" data-testid="payment-summary-paid">฿{{ fmt(summary.paid) }}</div>
          <div v-if="summary.toCarrier > 0" class="mt-0.5 text-[11px] text-slate-500">
            เข้า InsureHub ฿{{ fmt(summary.toInsureHub) }} · จ่ายตรงบริษัทประกัน ฿{{ fmt(summary.toCarrier) }}
          </div>
        </div>
        <div class="rounded-lg border p-3"
          :class="summary.outstanding > 1 ? 'border-amber-300 bg-amber-50' : summary.outstanding < -1 ? 'border-sky-300 bg-sky-50' : 'border-emerald-300 bg-emerald-50'">
          <div class="text-[11px]" :class="summary.outstanding > 1 ? 'text-amber-600' : summary.outstanding < -1 ? 'text-sky-600' : 'text-emerald-600'">
            {{ summary.outstanding < -1 ? 'ชำระเกินยอด' : 'ยอดค้างชำระ' }}
          </div>
          <div class="text-lg font-semibold tabular-nums"
            :class="summary.outstanding > 1 ? 'text-amber-700' : summary.outstanding < -1 ? 'text-sky-700' : 'text-emerald-700'" data-testid="payment-summary-outstanding">
            ฿{{ fmt(Math.abs(summary.outstanding)) }}
          </div>
        </div>
      </div>
      <p v-if="summary?.status === 'overpaid'" class="mt-2 text-[11px] text-sky-700">
        <i class="pi pi-info-circle mr-1" />ยอดที่บันทึกไว้เกินเบี้ยที่ต้องชำระ ถ้ามีรายการที่บันทึกผิด ให้กด “ยกเลิกรายการ” ในตารางด้านล่าง
      </p>
      <p v-if="summary?.legacySettled" class="mt-2 text-[11px] text-slate-500">
        <i class="pi pi-info-circle mr-1" />กรมธรรม์นี้นำเข้าจากระบบเดิมและถือว่าชำระครบแล้ว หากบันทึกเงินเพิ่ม ระบบจะนับจากรายการที่บันทึกใหม่
      </p>

      <!-- Inline งวด schedule (ops request) — record each งวด with one click,
           no need to open the payment modal. Shown only for installment plans. -->
      <div v-if="schedule.length > 1" class="mt-4 overflow-x-auto rounded-xl border border-slate-200">
        <div class="border-b border-slate-100 bg-slate-50 px-4 py-2 text-xs font-semibold text-slate-600">
          ตารางงวดชำระ ({{ schedule.length }} งวด)
        </div>
        <table class="min-w-full divide-y divide-slate-200 text-sm">
          <thead class="bg-slate-50 text-left text-[11px] uppercase tracking-wide text-slate-500">
            <tr>
              <th class="px-4 py-2">งวด</th>
              <th class="px-4 py-2 text-right">จำนวน</th>
              <th class="px-4 py-2 text-right">ชำระแล้ว</th>
              <th class="px-4 py-2">ครบกำหนด</th>
              <th class="px-4 py-2">สถานะ</th>
              <th class="px-4 py-2"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="s in schedule" :key="s.id" :class="s.status === 'paid' ? '' : 'bg-amber-50/30'">
              <td class="px-4 py-2 text-slate-700">
                งวดที่ {{ s.installmentNo }}/{{ schedule.length }}
                <PolicyPeriodBadge v-if="s.periodLabel" :label="s.periodLabel" class="ml-1" />
              </td>
              <td class="px-4 py-2 text-right text-slate-700">฿{{ fmt(s.amountDue) }}</td>
              <td class="px-4 py-2 text-right text-slate-500">{{ s.amountPaid ? '฿' + fmt(s.amountPaid) : '—' }}</td>
              <td class="px-4 py-2 text-slate-500">{{ s.dueDate ? fmtDate(s.dueDate) : '—' }}</td>
              <td class="px-4 py-2">
                <span v-if="s.status === 'paid'" class="rounded-full bg-emerald-50 px-2 py-0.5 text-xs text-emerald-700">ชำระแล้ว</span>
                <span v-else-if="s.status === 'partial'" class="rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700">ชำระบางส่วน</span>
                <span v-else class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">รอชำระ</span>
              </td>
              <td class="px-4 py-2 text-right">
                <button v-if="s.status !== 'paid' && !blockedText" type="button"
                  class="text-xs font-medium text-emerald-600 hover:text-emerald-700"
                  @click="openQuickPay(s.installmentNo)">
                  <i class="pi pi-check-circle text-[10px]" /> บันทึกชำระ
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <p v-if="loadError" class="mt-3 text-xs text-rose-600"><i class="pi pi-exclamation-circle mr-1" />{{ loadError }}</p>
      <p v-else-if="loading && !rows.length" class="mt-3 text-xs text-slate-400"><i class="pi pi-spin pi-spinner mr-1" />กำลังโหลดประวัติการชำระเงิน…</p>
      <p v-else-if="!rows.length" class="mt-4 text-xs text-slate-400" data-testid="payment-empty">ยังไม่มีรายการชำระเงิน</p>

      <div v-else class="mt-4 overflow-x-auto">
        <table class="w-full text-sm" data-testid="payment-table">
          <thead>
            <tr class="text-left text-xs text-slate-500 border-b border-slate-100">
              <th class="py-2 pr-3 whitespace-nowrap">วันที่ชำระ</th>
              <th class="py-2 pr-3 whitespace-nowrap">งวด</th>
              <th class="py-2 pr-3 text-right whitespace-nowrap">จำนวนเงิน</th>
              <th class="py-2 pr-3">ช่องทาง / ผู้รับชำระ</th>
              <th class="py-2 pr-3 whitespace-nowrap">สลิป</th>
              <th class="py-2 pr-3 whitespace-nowrap">ผู้บันทึก</th>
              <th class="py-2 pl-3 text-right w-28"></th>
            </tr>
          </thead>
          <tbody>
            <template v-for="r in rows" :key="r.id">
              <tr :class="['align-top', r.voidedAt ? 'bg-slate-50/70 text-slate-400' : 'border-b border-slate-50']" :data-testid="`payment-row-${r.id}`">
                <td class="py-2 pr-3 whitespace-nowrap" :class="r.voidedAt ? 'line-through' : 'text-slate-700'">{{ fmtDate(r.paymentDate) }}</td>
                <td class="py-2 pr-3 whitespace-nowrap">
                  <PolicyPeriodBadge v-if="r.periodLabel" :label="r.periodLabel" />
                  <span v-else class="text-slate-300">—</span>
                </td>
                <td class="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                  <!-- For จ่ายหักคอม / มีส่วนลด the headline amount is the CASH actually
                       received (จ่ายจริง); the adjustment (commission kept / discount)
                       is shown below and the total (รวมที่ปิดเบี้ย) spelled out so it is
                       clear: จ่ายจริง + หักคอม = รวม. -->
                  <div :class="r.voidedAt ? 'line-through' : 'font-medium text-slate-900'">
                    ฿{{ fmt(r.amount) }}<span v-if="(r.adjustmentAmount ?? 0) > 0" class="ml-1 text-[10px] font-normal text-slate-400">จ่ายจริง</span>
                  </div>
                  <template v-if="(r.adjustmentAmount ?? 0) > 0">
                    <div class="text-[11px]" :class="r.voidedAt ? '' : 'text-violet-600'">
                      + {{ r.adjustmentKind === 'commission_deducted' ? 'หักคอม' : 'ส่วนลด' }} ฿{{ fmt(r.adjustmentAmount) }}
                    </div>
                    <div class="text-[11px]" :class="r.voidedAt ? '' : 'text-slate-500'">
                      = รวม ฿{{ fmt((r.amount ?? 0) + (r.adjustmentAmount ?? 0)) }}
                    </div>
                  </template>
                </td>
                <td class="py-2 pr-3">
                  <div class="flex flex-wrap items-center gap-1.5">
                    <!-- สลักหลัง (endorsement) payments are a SEPARATE track from the
                         base premium / จ่ายหักคอม — flag them so the two record
                         types don't read as one list. -->
                    <span v-if="r.adjustmentKind === 'endorsement'" class="inline-flex px-1.5 py-0.5 rounded text-[10px] font-medium bg-amber-50 text-amber-700 ring-1 ring-amber-200">สลักหลัง</span>
                    <span>{{ paymentMethodLabel(r.method) }}</span>
                    <span v-if="r.payee === 'carrier'" class="inline-flex px-1.5 py-0.5 rounded text-[10px] font-medium bg-indigo-50 text-indigo-700 ring-1 ring-indigo-200">จ่ายตรงบริษัทประกัน</span>
                    <span v-if="r.payMode && r.payMode !== 'full'" class="text-[11px] text-slate-400">· {{ MODE_LABELS[r.payMode] ?? r.payMode }}</span>
                  </div>
                  <div v-if="r.reference" class="text-[11px] text-slate-500">อ้างอิง {{ r.reference }}</div>
                  <div v-if="r.note" class="text-[11px] text-slate-500">{{ r.note }}</div>
                </td>
                <td class="py-2 pr-3 whitespace-nowrap">
                  <div class="inline-flex items-center gap-2">
                    <button v-if="r.proof" type="button" class="inline-flex items-center gap-1 text-xs text-brand-600 hover:underline" :title="r.proof.fileName" @click="openSlip(r)">
                      <i class="pi pi-paperclip text-[10px]" />ดูสลิป
                    </button>
                    <span v-else-if="!(canRecord && !r.voidedAt)" class="text-slate-300">—</span>
                    <!-- Edit/attach slip without void+redo (ข้อ 2) -->
                    <button v-if="canRecord && !r.voidedAt" type="button"
                      class="inline-flex items-center gap-1 text-[11px] text-slate-400 hover:text-brand-600"
                      :title="r.proof ? 'แก้ไขสลิป' : 'แนบสลิป'"
                      :data-testid="`payment-edit-proof-${r.id}`" @click="startEditProof(r)">
                      <i class="pi pi-pencil text-[10px]" /><span v-if="!r.proof">แนบสลิป</span>
                    </button>
                  </div>
                </td>
                <td class="py-2 pr-3 whitespace-nowrap">
                  <div class="text-slate-600">{{ r.recordedByName ?? '—' }}</div>
                  <div class="text-[10px] text-slate-400">{{ fmtDateTime(r.recordedAt) }}</div>
                </td>
                <td class="py-2 pl-3 text-right whitespace-nowrap">
                  <span v-if="r.voidedAt" class="inline-flex px-1.5 py-0.5 rounded text-[10px] font-medium bg-rose-50 text-rose-600 ring-1 ring-rose-200">ยกเลิกแล้ว</span>
                  <template v-else-if="r.pending">
                    <!-- สลักหลัง: ยอดรอเก็บ/รอคืน — operator confirms the real money move. -->
                    <div class="flex flex-col items-end gap-1">
                      <span :class="['inline-flex px-1.5 py-0.5 rounded text-[10px] font-medium ring-1',
                        r.amount < 0 ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-sky-50 text-sky-700 ring-sky-200']">
                        {{ r.amount < 0 ? 'รอคืนเงิน' : 'รอเก็บเงิน' }}
                      </span>
                      <button type="button" class="text-xs text-brand-600 hover:text-brand-800" :data-testid="`payment-settle-${r.id}`" @click="startSettle(r)">
                        <i class="pi pi-check-circle mr-1 text-[10px]" />{{ r.amount < 0 ? 'บันทึกการคืน' : 'บันทึกการรับ' }}
                      </button>
                      <button v-if="canVoid" type="button" class="text-[11px] text-slate-400 hover:text-rose-600" @click="startVoid(r)">ยกเลิก</button>
                    </div>
                  </template>
                  <button v-else-if="canVoid" type="button" class="text-xs text-slate-500 hover:text-rose-600" :data-testid="`payment-void-${r.id}`" @click="startVoid(r)">
                    <i class="pi pi-ban mr-1 text-[10px]" />ยกเลิกรายการ
                  </button>
                </td>
              </tr>
              <tr v-if="r.voidedAt" class="bg-slate-50/70 border-b border-slate-100">
                <td colspan="7" class="pb-2 pr-3 text-[11px] text-rose-500">
                  ยกเลิกโดย {{ r.voidedByName ?? '—' }} เมื่อ {{ fmtDateTime(r.voidedAt) }} · เหตุผล: {{ r.voidReason }}
                </td>
              </tr>
            </template>
          </tbody>
        </table>
        <p class="mt-2 text-[11px] text-slate-400">
          {{ liveCount }} รายการที่ใช้งาน<span v-if="rows.length > liveCount"> · {{ rows.length - liveCount }} รายการที่ยกเลิก (เก็บไว้เป็นประวัติ ไม่นับในยอด)</span>
        </p>
      </div>

      <!-- Reminder timeline (hub only) — the "see payments + follow-ups together"
           overview. Payment history above is the money record; this is the
           chasing record (ทวง). -->
      <div v-if="showReminders && reminders.length" class="mt-5">
        <h3 class="mb-2 text-sm font-semibold text-slate-700">ประวัติการทวง ({{ reminders.length }})</h3>
        <ul class="divide-y divide-slate-100 text-sm">
          <li v-for="rm in reminders" :key="rm.id" class="py-2">
            <div class="flex items-center justify-between">
              <span class="text-slate-700">
                <i class="pi pi-bell text-[10px] text-amber-500 mr-1" />{{ reminderChannelLabel(rm.channel) }}
                <span v-if="rm.installmentNo" class="text-slate-400"> · งวดที่ {{ rm.installmentNo }}</span>
              </span>
              <span class="text-[11px] text-slate-400">{{ rm.createdAt ? fmtDate(rm.createdAt) : '' }}</span>
            </div>
            <div v-if="rm.note" class="text-xs text-slate-500">{{ rm.note }}</div>
          </li>
        </ul>
      </div>
    </template>
    <p v-else class="mt-4 text-xs text-slate-400">กด “บันทึกการชำระเงิน” ระบบจะบันทึกร่างกรมธรรม์ให้อัตโนมัติ แล้วจึงเปิดหน้ากรอกการชำระเงิน</p>

    <InstallmentPlanDialog
      :open="showPlanDialog"
      :policy-id="policyId"
      :main-premium="mainPremium"
      :compulsory-premium="compulsoryPremium"
      :installment-count="installmentCount"
      :installment-mode="installmentMode"
      :premium-mode="premiumMode"
      :type-of-paid="typeOfPaid"
      :allowed-modes="allowedModes"
      :schedule-applied="scheduleApplied"
      :ensure-draft="ensureDraft"
      @close="showPlanDialog = false" @saved="onPlanSaved" />

    <PolicyPaymentModal
      :open="showModal"
      :policy-id="policyId"
      :expected="expected"
      :carrier-label="carrierLabel"
      :installment-count="installmentCount"
      :frequency-label="frequencyLabel"
      :main-premium="mainPremium"
      :compulsory-premium="compulsoryPremium"
      :installment-mode="installmentMode"
      @close="showModal = false"
      @saved="onSaved"
    />

    <div v-if="voidTarget" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" data-testid="payment-void-dialog"
      @click.self="!voidSaving && (voidTarget = null)">
      <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-5">
        <h3 class="font-semibold text-slate-900">ยกเลิกรายการชำระเงิน</h3>
        <p class="mt-1 text-xs text-slate-500">
          รายการวันที่ {{ fmtDate(voidTarget.paymentDate) }} จำนวน ฿{{ fmt(voidTarget.amount) }} จะไม่ถูกลบ แต่ถูกทำเครื่องหมายว่ายกเลิก
          และตัดออกจากยอดชำระ ยอดงวด และค่าคอมที่ยังไม่เข้ารอบจ่าย
        </p>
        <label class="mt-3 block text-xs font-medium text-slate-700">เหตุผลที่ยกเลิก <span class="text-rose-500">*</span></label>
        <textarea v-model="voidReason" rows="3" maxlength="255" placeholder="เช่น ลงยอดผิด / ลูกค้าโอนผิดบัญชี / บันทึกซ้ำ" data-testid="payment-void-reason"
          class="mt-1 w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
        <p v-if="voidError" class="mt-1 text-xs text-rose-600"><i class="pi pi-exclamation-circle mr-1" />{{ voidError }}</p>
        <div class="mt-4 flex justify-end gap-2">
          <button type="button" :disabled="voidSaving" class="px-3 py-1.5 rounded-lg text-sm text-slate-600 hover:bg-slate-100 disabled:opacity-50" @click="voidTarget = null">ไม่ยกเลิก</button>
          <button type="button" :disabled="voidSaving" data-testid="payment-void-confirm"
            class="px-4 py-1.5 rounded-lg text-sm bg-rose-600 text-white hover:bg-rose-700 disabled:opacity-50" @click="submitVoid">
            <i :class="voidSaving ? 'pi pi-spin pi-spinner' : 'pi pi-ban'" class="text-xs mr-1" />ยืนยันยกเลิกรายการ
          </button>
        </div>
      </div>
    </div>

    <!-- Settle a pending สลักหลัง payment (record the real collection/refund) -->
    <div v-if="settleTarget" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" data-testid="payment-settle-dialog"
      @click.self="!settleSaving && (settleTarget = null)">
      <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-5">
        <h3 class="font-semibold text-slate-900">
          {{ settleIsRefund ? 'บันทึกการคืนเงิน (สลักหลัง)' : 'บันทึกการรับเงิน (สลักหลัง)' }}
        </h3>
        <p class="mt-1 text-xs text-slate-500">
          {{ settleIsRefund ? 'คืนเงินให้ลูกค้า' : 'เก็บเงินเพิ่มจากลูกค้า' }} จำนวน
          <span class="font-medium text-slate-700">฿{{ fmt(Math.abs(settleTarget.amount)) }}</span>
          — บันทึกวันที่ ช่องทาง และแนบหลักฐาน
        </p>
        <div class="mt-3 grid grid-cols-2 gap-3">
          <label class="block text-xs font-medium text-slate-700">วันที่ {{ settleIsRefund ? 'คืนเงิน' : 'รับเงิน' }} <span class="text-rose-500">*</span>
            <DateInput v-model="settleForm.date" data-testid="settle-date"
              :input-class="'mt-1 w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400'" />
          </label>
          <label class="block text-xs font-medium text-slate-700">ช่องทาง
            <select v-model="settleForm.method" class="mt-1 w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm">
              <option value="transfer">โอนเงิน</option>
              <option value="cash">เงินสด</option>
              <option value="credit_card">บัตรเครดิต</option>
              <option value="cheque">เช็ค</option>
            </select>
          </label>
        </div>
        <label class="mt-3 block text-xs font-medium text-slate-700">อ้างอิง (เลขที่สลิป / ธุรกรรม)
          <input v-model="settleForm.reference" type="text" maxlength="255" placeholder="เช่น เลขอ้างอิงการโอน"
            class="mt-1 w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
        </label>
        <label class="mt-3 block text-xs font-medium text-slate-700">หมายเหตุ
          <input v-model="settleForm.note" type="text" maxlength="1000"
            class="mt-1 w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
        </label>
        <div class="mt-3">
          <span class="block text-xs font-medium text-slate-700">หลักฐาน (สลิป / ไฟล์)</span>
          <div class="mt-1 flex items-center gap-2">
            <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-1.5 text-xs text-slate-600 hover:bg-slate-50">
              <i class="pi pi-upload text-[10px]" /> เลือกไฟล์
              <input type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp" :disabled="settleSaving" @change="onSettleFile" />
            </label>
            <span v-if="settleForm.proofName" class="min-w-0 truncate text-[11px] text-emerald-700"><i class="pi pi-check text-[10px]" /> {{ settleForm.proofName }}</span>
          </div>
        </div>
        <p v-if="settleError" class="mt-2 text-xs text-rose-600"><i class="pi pi-exclamation-circle mr-1" />{{ settleError }}</p>
        <div class="mt-4 flex justify-end gap-2">
          <button type="button" :disabled="settleSaving" class="px-3 py-1.5 rounded-lg text-sm text-slate-600 hover:bg-slate-100 disabled:opacity-50" @click="settleTarget = null">ยกเลิก</button>
          <button type="button" :disabled="settleSaving" data-testid="payment-settle-confirm"
            class="px-4 py-1.5 rounded-lg text-sm bg-brand-600 text-white hover:bg-brand-700 disabled:opacity-50" @click="submitSettle">
            <i :class="settleSaving ? 'pi pi-spin pi-spinner' : 'pi pi-check'" class="text-xs mr-1" />{{ settleIsRefund ? 'ยืนยันคืนเงิน' : 'ยืนยันรับเงิน' }}
          </button>
        </div>
      </div>
    </div>

    <!-- Inline quick-pay one งวด — 3 prefilled fields, no full modal. -->
    <div v-if="quickPay" class="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4" @click.self="quickPay = null">
      <div class="w-full max-w-sm rounded-xl bg-white p-5 shadow-xl">
        <h3 class="mb-4 font-semibold text-slate-800">บันทึกชำระ งวดที่ {{ quickPay.no }}</h3>
        <div class="space-y-3">
          <div>
            <label class="mb-1 block text-xs text-slate-500">จำนวนเงิน (บาท)</label>
            <input v-model.number="quickPay.amount" type="number" min="0" step="0.01"
              class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium focus:border-brand-400 focus:outline-none" />
          </div>
          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="mb-1 block text-xs text-slate-500">วันที่ชำระ</label>
              <DateInput v-model="quickPay.date"
                :input-class="'w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none'" />
            </div>
            <div>
              <label class="mb-1 block text-xs text-slate-500">ช่องทาง</label>
              <select v-model="quickPay.method" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">
                <option value="transfer">โอนเงิน</option>
                <option value="cash">เงินสด</option>
                <option value="credit_card">บัตรเครดิต</option>
              </select>
            </div>
          </div>
          <div>
            <label class="mb-1 block text-xs text-slate-500">สลิป / หลักฐาน</label>
            <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-slate-300 px-3 py-2 text-sm text-slate-500 hover:border-brand-400">
              <i class="pi pi-paperclip text-[12px]" />
              <span class="truncate">{{ quickPay.proofName || 'แนบไฟล์สลิป (ไม่บังคับ)' }}</span>
              <input type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp" :disabled="quickSaving" @change="onQuickFile" />
            </label>
          </div>
        </div>
        <div v-if="quickError" class="mt-3 text-sm text-rose-600">{{ quickError }}</div>
        <div class="mt-5 flex justify-end gap-2">
          <button type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-600" @click="quickPay = null">ยกเลิก</button>
          <button type="button" :disabled="quickSaving || !(quickPay.amount > 0)"
            class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-50"
            @click="saveQuickPay">
            <i v-if="quickSaving" class="pi pi-spin pi-spinner mr-1" /> บันทึก
          </button>
        </div>
      </div>
    </div>

    <!-- ── Edit / attach slip on an existing payment (ข้อ 2) ── -->
    <div v-if="proofEdit" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" data-testid="payment-edit-proof-dialog"
      @click.self="!proofSaving && (proofEdit = null)">
      <div class="w-full max-w-sm rounded-xl bg-white p-5 shadow-xl">
        <h3 class="mb-1 font-semibold text-slate-900">{{ proofEdit.row.proof ? 'แก้ไขสลิป' : 'แนบสลิป' }}</h3>
        <p class="mb-4 text-xs text-slate-500">อัปเดตสลิป/หลักฐานของรายการนี้ โดยไม่ต้องยกเลิกแล้วรับใหม่ (ยอดและวันที่ไม่เปลี่ยน)</p>
        <div>
          <label class="mb-1 block text-xs text-slate-500">สลิป / หลักฐาน</label>
          <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-slate-300 px-3 py-2 text-sm text-slate-500 hover:border-brand-400">
            <i class="pi pi-paperclip text-[12px]" />
            <span class="truncate">{{ proofEdit.proofName || 'เลือกไฟล์สลิป' }}</span>
            <input type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp" :disabled="proofSaving" @change="onProofEditFile" />
          </label>
        </div>
        <div v-if="proofError" class="mt-3 text-sm text-rose-600">{{ proofError }}</div>
        <div class="mt-5 flex justify-end gap-2">
          <button type="button" :disabled="proofSaving" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-600 disabled:opacity-50" @click="proofEdit = null">ยกเลิก</button>
          <button type="button" :disabled="proofSaving || !proofEdit.proofDocumentId"
            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-50"
            @click="submitEditProof">
            <i v-if="proofSaving" class="pi pi-spin pi-spinner mr-1" />บันทึกสลิป
          </button>
        </div>
      </div>
    </div>
  </section>
</template>
