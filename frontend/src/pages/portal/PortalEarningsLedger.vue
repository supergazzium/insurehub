<script setup lang="ts">
/**
 * ค่าคอมของฉัน (ledger) — the internal-style commission ledger, on the portal.
 *
 * Ported from the ค่าคอม tab of the back-office AgentViewPage.vue so an agent
 * sees the SAME view as staff: stream cards (ขายเอง / ทีม / รวม) as the primary
 * filter, an orthogonal สถานะ chip axis, and one unified ledger table with
 * ฐาน×เรท, tier and per-installment rows.
 *
 * Data comes from me/agent/commission-detail (fetchMyCommissionDetail), which
 * the server scopes to the signed-in agent — the identical AgentCommissionResponse
 * the internal page uses. The one portal difference: the policy cell is plain
 * text, because an agent cannot open the back-office policy editor.
 */
import { ref, computed, onMounted } from 'vue'
import { fetchMyCommissionDetail, type AgentCommissionResponse, type AgentCommissionLedgerRow } from '../../api/portal'
import { fmtDateThai } from '../../util/dateFormat'

const data = ref<AgentCommissionResponse | null>(null)
const loading = ref(true)

onMounted(async () => {
  try {
    data.value = await fetchMyCommissionDetail()
  } catch {
    data.value = null
  } finally {
    loading.value = false
  }
})

const money2 = (n: number) => n.toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

const PAYOUT_LABEL: Record<string, string> = { DIRECT_COMMISSION: 'ค่าคอมผู้ขาย', REFERRAL_FEE: 'ค่าแนะนำ', MANAGEMENT_DIFFERENTIAL: 'ส่วนต่างบริหาร', ENDORSEMENT_COMMISSION: 'ค่าคอมสลักหลัง' }
const PAYOUT_BADGE: Record<string, string> = { DIRECT_COMMISSION: 'bg-sky-50 text-sky-700', REFERRAL_FEE: 'bg-violet-50 text-violet-700', MANAGEMENT_DIFFERENTIAL: 'bg-amber-50 text-amber-700', ENDORSEMENT_COMMISSION: 'bg-teal-50 text-teal-700' }

// A row is ขายเอง (direct) when the agent is the selling agent; otherwise ทีม.
const ownCode = computed(() => data.value?.agent?.code ?? '')
function rowStream(l: { sourceAgentCode: string | null }): 'direct' | 'referral' {
  return l.sourceAgentCode && l.sourceAgentCode === ownCode.value ? 'direct' : 'referral'
}
const streamTotals = computed(() => {
  const t = { direct: 0, referral: 0 }
  for (const l of data.value?.ledger ?? []) t[rowStream(l)] += l.amount || 0
  return t
})
const streamCounts = computed(() => {
  const c = { direct: 0, referral: 0, all: 0 }
  for (const l of data.value?.ledger ?? []) { c[rowStream(l)]++; c.all++ }
  return c
})

type StreamFilter = '' | 'direct' | 'referral'
const ledgerFilter = ref<StreamFilter>('')
type StatusFilter = '' | 'accrued' | 'settled'
const statusFilter = ref<StatusFilter>('')
const STATUS_FILTERS: { key: StatusFilter; label: string }[] = [
  { key: '', label: 'ทั้งหมด' },
  { key: 'accrued', label: 'ลงบัญชีแล้ว' },
  { key: 'settled', label: 'จ่ายแล้ว' },
]
function rowStatus(l: { status: string }): Exclude<StatusFilter, ''> {
  return l.status === 'settled' ? 'settled' : 'accrued'
}
const STATUS_LABEL: Record<string, string> = { accrued: 'ลงบัญชีแล้ว', settled: 'จ่ายแล้ว' }
const STATUS_BADGE: Record<string, string> = { accrued: 'bg-sky-50 text-sky-700', settled: 'bg-slate-100 text-slate-600' }

const filteredLedger = computed(() => {
  let rows: AgentCommissionLedgerRow[] = data.value?.ledger ?? []
  if (ledgerFilter.value) rows = rows.filter((l) => rowStream(l) === ledgerFilter.value)
  if (statusFilter.value) rows = rows.filter((l) => rowStatus(l) === statusFilter.value)
  return [...rows].sort((a, b) => (new Date(b.paymentDate || b.createdAt || 0).getTime()) - (new Date(a.paymentDate || a.createdAt || 0).getTime()))
})
const filteredLedgerTotal = computed(() => filteredLedger.value.reduce((s, l) => s + (l.amount || 0), 0))
const ledgerGrandTotal = computed(() => streamTotals.value.direct + streamTotals.value.referral)
function clearLedgerFilters(): void {
  ledgerFilter.value = ''
  statusFilter.value = ''
}
</script>

<template>
  <section v-if="loading" class="card p-5 text-center text-sm text-slate-400">
    <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลดค่าคอม…
  </section>

  <!-- Only render the ledger block when there's something to show; the summary
       + history sections on PortalEarnings cover the empty case. -->
  <section v-else-if="data && data.ledger.length" class="card p-5">
    <h2 class="mb-3 text-sm font-semibold text-slate-700">ค่าคอมของฉัน (รายการที่ลงบัญชี)</h2>

    <!-- Stream cards = primary filter. Single-select toggle; รวม clears. -->
    <div class="mb-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
      <button type="button" @click="ledgerFilter = ledgerFilter === 'direct' ? '' : 'direct'"
        :class="['rounded-lg border p-3 text-left transition', ledgerFilter === 'direct' ? 'border-sky-400 ring-1 ring-sky-300 bg-sky-50' : 'border-slate-200 hover:border-sky-300']">
        <div class="text-[10px] text-slate-500">ขายเอง <span class="text-slate-400">(รวมสลักหลังของตัวเอง)</span></div>
        <div class="text-base font-semibold text-sky-700">฿{{ money2(streamTotals.direct) }}</div>
        <div class="text-[10px] text-slate-400">{{ streamCounts.direct }} รายการ</div></button>
      <button type="button" @click="ledgerFilter = ledgerFilter === 'referral' ? '' : 'referral'"
        :class="['rounded-lg border p-3 text-left transition', ledgerFilter === 'referral' ? 'border-violet-400 ring-1 ring-violet-300 bg-violet-50' : 'border-slate-200 hover:border-violet-300']">
        <div class="text-[10px] text-slate-500">ทีม <span class="text-slate-400">(ค่าแนะนำ/บริหาร)</span></div>
        <div class="text-base font-semibold text-violet-700">฿{{ money2(streamTotals.referral) }}</div>
        <div class="text-[10px] text-slate-400">{{ streamCounts.referral }} รายการ</div></button>
      <button type="button" @click="clearLedgerFilters"
        :class="['rounded-lg border p-3 text-left transition', !ledgerFilter ? 'border-brand-300 ring-1 ring-brand-200 bg-brand-50' : 'border-brand-200 bg-brand-50/50 hover:border-brand-300']">
        <div class="text-[10px] text-brand-600">รวม (ทั้งหมด)</div>
        <div class="text-base font-semibold text-brand-700">฿{{ money2(ledgerGrandTotal) }}</div>
        <div class="text-[10px] text-brand-400">{{ streamCounts.all }} รายการ</div></button>
    </div>

    <!-- สถานะ chips — orthogonal axis, composes AND with the stream cards. -->
    <div class="mb-2 flex flex-wrap items-center gap-1.5">
      <span class="text-[11px] text-slate-400">สถานะ:</span>
      <button v-for="f in STATUS_FILTERS" :key="f.key" type="button" @click="statusFilter = f.key"
        :class="['rounded-full px-2.5 py-1 text-[11px] font-medium transition', statusFilter === f.key ? 'bg-brand-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200']">{{ f.label }}</button>
      <button v-if="ledgerFilter || statusFilter" type="button" @click="clearLedgerFilters" class="ml-1 text-[11px] text-slate-400 underline hover:text-slate-600">ล้างตัวกรอง</button>
    </div>
    <p class="mb-2 flex items-center justify-between text-[11px] text-slate-400">
      <span>{{ filteredLedger.length }} รายการ</span>
      <span class="font-medium text-slate-600">รวม ฿{{ money2(filteredLedgerTotal) }}</span>
    </p>

    <!-- ONE unified ledger table: วันที่ · กรมธรรม์/รายการ · ประเภท · สถานะ · ฐาน×เรท · tier · ยอด. -->
    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-slate-200 text-sm">
        <thead class="text-left text-[10px] uppercase tracking-wide text-slate-400">
          <tr>
            <th class="py-1.5 pr-3">วันที่</th>
            <th class="py-1.5 pr-3">กรมธรรม์ / รายการ</th>
            <th class="py-1.5 pr-3">ประเภท</th>
            <th class="py-1.5 pr-3">สถานะ</th>
            <th class="hidden py-1.5 pr-3 text-right sm:table-cell">ฐาน × เรท</th>
            <th class="hidden py-1.5 pr-3 sm:table-cell">Tier</th>
            <th class="py-1.5 text-right">ยอด</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-if="!filteredLedger.length"><td colspan="7" class="py-3 text-center text-xs text-slate-400">— ไม่มีรายการในตัวกรองนี้ —</td></tr>
          <tr v-for="l in filteredLedger" :key="l.id">
            <td class="py-1.5 pr-3 text-xs text-slate-500 whitespace-nowrap">{{ fmtDateThai(l.paymentDate || l.createdAt) }}</td>
            <td class="py-1.5 pr-3 text-xs">
              <!-- Plain text in the portal: an agent cannot open the back-office
                   policy editor, so this is not a link. -->
              <span class="font-medium text-slate-800">{{ l.policyNo || l.applicationNo || '—' }}</span>
              <span v-if="l.installmentNo" class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-500 whitespace-nowrap">
                งวดที่ {{ l.installmentNo }}<template v-if="l.installmentTotal">/{{ l.installmentTotal }}</template>
              </span>
              <div v-if="l.sourceAgentName" class="truncate text-[10px] text-slate-400" :title="l.sourceAgentName">{{ l.sourceAgentName }}</div>
            </td>
            <td class="py-1.5 pr-3 whitespace-nowrap">
              <span :class="['rounded-full px-1.5 py-0.5 text-[10px] font-medium', rowStream(l) === 'direct' ? 'bg-sky-50 text-sky-700' : 'bg-violet-50 text-violet-700']">{{ rowStream(l) === 'direct' ? 'ขายเอง' : 'ทีม' }}</span>
              <span :class="['ml-1 rounded-full px-1.5 py-0.5 text-[10px]', PAYOUT_BADGE[l.payoutType]]">{{ PAYOUT_LABEL[l.payoutType] || l.payoutType }}</span>
            </td>
            <td class="py-1.5 pr-3 whitespace-nowrap">
              <span :class="['rounded-full px-2 py-0.5 text-[10px] font-medium', STATUS_BADGE[rowStatus(l)]]">{{ STATUS_LABEL[rowStatus(l)] }}</span>
              <span v-if="l.paymentPending" class="ml-1 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-700"
                title="รอบันทึกการชำระ/คืนเงินของสลักหลัง">{{ l.amount < 0 ? 'รอคืนเงิน' : 'รอชำระ' }}</span>
            </td>
            <td class="hidden py-1.5 pr-3 text-right text-[11px] whitespace-nowrap sm:table-cell"
              :class="l.basePremium < 0 ? 'text-rose-600' : 'text-slate-500'">
              ฿{{ money2(l.basePremium) }} × {{ (l.rateApplied * 100).toFixed(2) }}%
            </td>
            <td class="hidden py-1.5 pr-3 sm:table-cell">
              <span v-if="l.tierCode || l.rankLevelAtAccrual !== null"
                class="inline-flex items-center gap-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600"
                :title="l.tierNameTh || l.tierCode || ''">
                <span v-if="l.tierNameTh || l.tierCode">{{ l.tierNameTh || l.tierCode }}</span>
                <span v-if="l.rankLevelAtAccrual !== null">· Lv{{ l.rankLevelAtAccrual }}</span>
              </span>
              <span v-else class="text-[10px] text-slate-300">—</span>
            </td>
            <td class="py-1.5 text-right whitespace-nowrap" :class="l.amount < 0 ? 'font-medium text-rose-600' : 'text-slate-800'">
              ฿{{ money2(l.amount) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p class="mt-2 text-[10px] text-slate-400">* “จ่ายแล้ว” = ปิดในบัญชี ไม่ได้แปลว่ามีใบจ่าย — ดูใบจ่ายจริงที่ “ประวัติการรับเงิน” ด้านล่าง</p>
  </section>
</template>
