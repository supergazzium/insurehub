<script setup lang="ts">
/**
 * รายละเอียดแคมเปญ — the staff detail page.
 *
 * Tabs mirror the spec's own grouping: ภาพรวม (status + actions),
 * ผลิตภัณฑ์, ผู้เห็นการ์ด, สรุปผลงาน (incl. the call list), รายการงาน,
 * รางวัล, ประวัติ.
 *
 * Every button here is permission-gated client-side AND server-side. The
 * client gate only hides what the user cannot do; the server is what refuses
 * it. `allowedTransitions` comes from the API so the action buttons reflect
 * the real state machine rather than a second copy of it.
 */
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  fetchCampaign, campaignAction, setCampaignProducts,
  fetchAudience, addAudience, removeAudience,
  fetchPerformance, fetchCampaignJobs, recalculateCampaign,
  fetchRewards, rewardAction, settleCampaign, fetchCampaignEvents,
  fetchCalls, logCall, downloadAccountingExport,
  uploadRewardProof, downloadRewardProof, DELIVERY_METHODS, DELIVERY_NOTE_MAX,
  formatSatang, CAMPAIGN_STATUS_BADGE, REDEMPTION_BADGE, JOB_REASON_LABELS,
  CALL_OUTCOMES, CALL_NOTE_MAX, callOutcomeNeedsTime,
  type CampaignRow, type AudienceRow, type PerformanceRow, type PerformanceSummary,
  type PerformanceGroup, type CampaignJobRow, type RewardRow, type CampaignEventRow,
  type CampaignAction, type RewardAction, type CallLogRow, type CallOutcome,
} from '../../api/campaigns'
import { fetchProductList, type ProductListRow } from '../../api/products'
import { ApiError } from '../../api/client'
import { useAuthStore } from '../../stores/auth'
import CampaignAudiencePicker from '../../components/CampaignAudiencePicker.vue'
import { thaiDate, thaiDateTime, thaiDayTime } from '../../utils/thaiDate'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const id = computed(() => route.params.id as string)

type Tab = 'overview' | 'products' | 'audience' | 'performance' | 'jobs' | 'rewards' | 'calls' | 'events'
const tab = ref<Tab>('overview')

const campaign = ref<CampaignRow | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const notice = ref<string | null>(null)
const busy = ref(false)

const can = (key: string): boolean => auth.hasPermission(`campaigns.${key}`)

function report(e: unknown, fallback: string): void {
  if (e instanceof ApiError) {
    // A 403 is a permission problem, not a data problem. Laravel's default
    // body is English ("This action is unauthorized."), which would otherwise
    // surface untranslated in a Thai UI.
    if (e.status === 403) {
      error.value = 'คุณไม่มีสิทธิ์ใช้งานส่วนนี้'
      return
    }
    const errs = e.body?.errors
    if (errs) {
      for (const k of Object.keys(errs)) {
        if (k !== 'code' && errs[k]?.[0]) { error.value = errs[k][0]; return }
      }
    }
    error.value = e.message || fallback
    return
  }
  error.value = e instanceof Error ? e.message : fallback
}

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    campaign.value = await fetchCampaign(id.value)
  } catch (e) {
    report(e, 'โหลดข้อมูลไม่สำเร็จ')
  } finally {
    loading.value = false
  }
}

// ── Overview actions ───────────────────────────────────────────────────────

const ACTION_LABELS: Record<CampaignAction, string> = {
  submit: 'ส่งขออนุมัติ',
  return: 'ส่งกลับให้แก้ไข',
  approve: 'อนุมัติ',
  publish: 'เผยแพร่',
  terminate: 'ยุติก่อนกำหนด',
}
const ACTION_PERMISSION: Record<CampaignAction, string> = {
  submit: 'submit', return: 'return', approve: 'approve', publish: 'publish', terminate: 'terminate',
}

/**
 * Tabs the user may actually open. Each panel's data endpoint has its own
 * permission tick, so showing a tab the user cannot load just produces a raw
 * 403 when they click it — found by the E2E pass (a desk user without
 * rewards.view saw รางวัล and got "This action is unauthorized").
 */
const visibleTabs = computed<[Tab, string][]>(() => {
  const all: [Tab, string, boolean][] = [
    ['overview', 'ภาพรวม', true],
    ['products', 'ผลิตภัณฑ์', can('view')],
    ['audience', 'ผู้เห็นการ์ด', can('audience.view')],
    ['performance', 'สรุปผลงาน', can('performance.view')],
    ['jobs', 'รายการงาน', can('jobs.view')],
    ['rewards', 'รางวัล', can('rewards.view')],
    ['calls', 'ติดตามโทร', can('calls.view')],
    ['events', 'ประวัติ', can('audit.view')],
  ]
  return all.filter((t) => t[2]).map((t) => [t[0], t[1]])
})

/** Which buttons to offer, derived from the server's own transition list. */
const availableActions = computed<CampaignAction[]>(() => {
  const c = campaign.value
  if (!c) return []
  const allowed = c.allowedTransitions
  const out: CampaignAction[] = []
  if (allowed.includes('pending_approval')) out.push('submit')
  if (c.status === 'pending_approval' && allowed.includes('draft')) out.push('return')
  if (allowed.includes('approved')) out.push('approve')
  if (allowed.includes('scheduled') || allowed.includes('active')) out.push('publish')
  if (allowed.includes('terminated')) out.push('terminate')
  return out.filter((a) => can(ACTION_PERMISSION[a]))
})

async function runAction(action: CampaignAction): Promise<void> {
  let reason: string | undefined
  if (action === 'terminate' || action === 'return') {
    const input = window.prompt(action === 'terminate' ? 'เหตุผลที่ยุติแคมเปญ' : 'เหตุผลที่ส่งกลับ')
    if (input === null) return
    reason = input
  }
  busy.value = true
  error.value = null
  notice.value = null
  try {
    campaign.value = await campaignAction(id.value, action, reason)
    notice.value = `${ACTION_LABELS[action]}เรียบร้อยแล้ว`
  } catch (e) {
    report(e, 'ดำเนินการไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Products ───────────────────────────────────────────────────────────────

const productSearch = ref('')
const productRows = ref<ProductListRow[]>([])
const productsLoading = ref(false)
const pickedProducts = ref<Set<string>>(new Set())

async function loadProducts(): Promise<void> {
  productsLoading.value = true
  try {
    const res = await fetchProductList({ q: productSearch.value.trim() || undefined, perPage: 50 })
    productRows.value = res.data
  } catch (e) {
    report(e, 'โหลดผลิตภัณฑ์ไม่สำเร็จ')
  } finally {
    productsLoading.value = false
  }
}

function toggleProduct(p: ProductListRow): void {
  const next = new Set(pickedProducts.value)
  if (next.has(p.id)) next.delete(p.id)
  else next.add(p.id)
  pickedProducts.value = next
}

async function saveProducts(): Promise<void> {
  busy.value = true
  error.value = null
  try {
    campaign.value = await setCampaignProducts(id.value, Array.from(pickedProducts.value).map(Number))
    notice.value = 'บันทึกผลิตภัณฑ์แล้ว'
  } catch (e) {
    report(e, 'บันทึกไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Audience ───────────────────────────────────────────────────────────────

const audience = ref<AudienceRow[]>([])
const audienceSummary = ref({ visible: 0, joined: 0, notJoined: 0 })
const pickerOpen = ref(false)

async function loadAudience(): Promise<void> {
  try {
    const res = await fetchAudience(id.value)
    audience.value = res.data
    audienceSummary.value = res.summary
  } catch (e) {
    report(e, 'โหลดรายชื่อไม่สำเร็จ')
  }
}

async function onAddAudience(agentIds: number[]): Promise<void> {
  busy.value = true
  error.value = null
  try {
    const res = await addAudience(id.value, agentIds)
    notice.value = `เพิ่ม ${res.added} รหัส (ข้ามซ้ำ ${res.skipped}) รวม ${res.total} รหัส`
    pickerOpen.value = false
    await Promise.all([loadAudience(), load()])
  } catch (e) {
    report(e, 'เพิ่มผู้เห็นการ์ดไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

async function onRemoveAudience(row: AudienceRow): Promise<void> {
  busy.value = true
  try {
    await removeAudience(id.value, row.agentId)
    await Promise.all([loadAudience(), load()])
  } catch (e) {
    report(e, 'ลบไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Performance ────────────────────────────────────────────────────────────

const perfRows = ref<PerformanceRow[]>([])
const perfSummary = ref<PerformanceSummary | null>(null)
const perfGroup = ref<PerformanceGroup>('all')
const perfSearch = ref('')
const perfUpdatedAt = ref<string | null>(null)

const PERF_GROUPS: { value: PerformanceGroup; label: string }[] = [
  { value: 'all', label: 'ทั้งหมด' },
  { value: 'joined', label: 'เข้าร่วมแล้ว' },
  { value: 'not_joined', label: 'ยังไม่เข้าร่วม' },
  { value: 'near', label: 'ใกล้ถึงเป้า' },
  { value: 'achieved', label: 'ถึงเป้าแล้ว' },
  { value: 'redeemed', label: 'แลกแล้ว' },
]

async function loadPerformance(): Promise<void> {
  try {
    const res = await fetchPerformance(id.value, {
      group: perfGroup.value,
      search: perfSearch.value.trim() || undefined,
    })
    perfRows.value = res.data
    perfSummary.value = res.summary
    perfUpdatedAt.value = res.updatedAt
  } catch (e) {
    report(e, 'โหลดสรุปผลงานไม่สำเร็จ')
  }
}

async function recalc(): Promise<void> {
  busy.value = true
  try {
    const res = await recalculateCampaign(id.value)
    notice.value = `คำนวณใหม่แล้ว (${res.jobs} งาน / ${res.agents} รหัส)`
    await loadPerformance()
  } catch (e) {
    report(e, 'คำนวณใหม่ไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

/** Figures are in the metric's own unit — satang for premium campaigns. */
function unitValue(v: number | null): string {
  if (v === null) return '–'
  return perfSummary.value?.metric === 'premium' ? formatSatang(v) : String(v)
}

// ── Jobs ───────────────────────────────────────────────────────────────────

const jobs = ref<CampaignJobRow[]>([])
const jobsTotal = ref(0)
const jobFilter = ref<'' | 'true' | 'false'>('')

async function loadJobs(): Promise<void> {
  try {
    const res = await fetchCampaignJobs(id.value, {
      eligible: jobFilter.value === '' ? undefined : jobFilter.value === 'true',
    })
    jobs.value = res.data
    jobsTotal.value = res.meta.total
  } catch (e) {
    report(e, 'โหลดรายการงานไม่สำเร็จ')
  }
}

// ── Rewards ────────────────────────────────────────────────────────────────

const rewards = ref<RewardRow[]>([])
const rewardSummary = ref<{ total: number; quota: number | null; unlimited: boolean; remainingQuota: number | null } | null>(null)

async function loadRewards(): Promise<void> {
  try {
    const res = await fetchRewards(id.value)
    rewards.value = res.data
    rewardSummary.value = res.summary
  } catch (e) {
    report(e, 'โหลดรายการรางวัลไม่สำเร็จ')
  }
}

async function runRewardAction(row: RewardRow, action: RewardAction): Promise<void> {
  const body: { reason?: string; trackingNo?: string } = {}
  if (action === 'hold' || action === 'reject') {
    const input = window.prompt(action === 'hold' ? 'เหตุผลที่พักการจัดส่ง' : 'เหตุผลที่ไม่ผ่าน')
    if (input === null) return
    body.reason = input
  }
  if (action === 'deliver') {
    // Delivery needs a method, an optional note and an optional proof file —
    // too much for a prompt(), so it gets a dialog.
    deliverTarget.value = row
    deliverForm.value = { method: 'courier', trackingNo: '', note: '' }
    deliverFile.value = null
    return
  }
  busy.value = true
  error.value = null
  try {
    await rewardAction(id.value, row.id, action, body)
    await Promise.all([loadRewards(), load()])
    notice.value = 'อัปเดตสถานะรางวัลแล้ว'
  } catch (e) {
    report(e, 'อัปเดตไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Delivery dialog ────────────────────────────────────────────────────────

const deliverTarget = ref<RewardRow | null>(null)
const deliverForm = ref({ method: 'courier', trackingNo: '', note: '' })
const deliverFile = ref<File | null>(null)

const deliverNeedsTracking = computed(
  () => DELIVERY_METHODS.find((m) => m.value === deliverForm.value.method)?.tracking ?? false,
)

function onProofPicked(e: Event): void {
  const input = e.target as HTMLInputElement
  deliverFile.value = input.files?.[0] ?? null
}

async function submitDelivery(): Promise<void> {
  const row = deliverTarget.value
  if (!row) return
  busy.value = true
  error.value = null
  try {
    await rewardAction(id.value, row.id, 'deliver', {
      deliveryMethod: deliverForm.value.method,
      trackingNo: deliverForm.value.trackingNo.trim() || undefined,
      deliveryNote: deliverForm.value.note.trim() || undefined,
    })
    // Upload after the status change so a failed upload cannot leave a
    // request marked delivered-but-unsaved; the proof can be added later.
    if (deliverFile.value) {
      await uploadRewardProof(id.value, row.id, deliverFile.value)
    }
    deliverTarget.value = null
    await Promise.all([loadRewards(), load()])
    notice.value = 'บันทึกการส่งมอบแล้ว'
  } catch (e) {
    report(e, 'บันทึกการส่งมอบไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

/** Attach evidence to an already-delivered request. */
async function attachProof(row: RewardRow, e: Event): Promise<void> {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  busy.value = true
  error.value = null
  try {
    await uploadRewardProof(id.value, row.id, file)
    await loadRewards()
    notice.value = 'แนบหลักฐานแล้ว'
  } catch (err) {
    report(err, 'แนบหลักฐานไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

async function getProof(row: RewardRow): Promise<void> {
  try {
    await downloadRewardProof(id.value, row.id, row.proofFileName ?? 'proof')
  } catch (e) {
    report(e, 'ดาวน์โหลดหลักฐานไม่สำเร็จ')
  }
}

async function runSettle(): Promise<void> {
  busy.value = true
  try {
    const res = await settleCampaign(id.value)
    notice.value = `สรุปยอดแล้ว — ยืนยัน ${res.verified} / พักไว้ ${res.held}`
    await Promise.all([loadRewards(), loadPerformance()])
  } catch (e) {
    report(e, 'สรุปยอดไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Call log ───────────────────────────────────────────────────────────────

const calls = ref<CallLogRow[]>([])
const callSummary = ref({ total: 0, dueCallbacks: 0 })
const callDueOnly = ref(false)
/** The agent the compose box is aimed at, set by the โทร button on สรุปผลงาน. */
const callTarget = ref<{ agentId: string; agentCode: string; agentName: string } | null>(null)
const callForm = ref<{ outcome: CallOutcome; note: string; nextCallAt: string }>({
  outcome: 'answered', note: '', nextCallAt: '',
})

async function loadCalls(): Promise<void> {
  try {
    const res = await fetchCalls(id.value, { dueOnly: callDueOnly.value || undefined })
    calls.value = res.data
    callSummary.value = res.summary
  } catch (e) {
    report(e, 'โหลดประวัติการติดตามไม่สำเร็จ')
  }
}

/** Open the compose box for one agent (from the performance table). */
function startCall(row: PerformanceRow): void {
  callTarget.value = { agentId: row.agentId, agentCode: row.agentCode, agentName: row.agentName }
  callForm.value = { outcome: 'answered', note: '', nextCallAt: '' }
  tab.value = 'calls'
  if (!loaded.value.has('calls')) { loaded.value.add('calls'); void loadCalls() }
}

async function submitCall(): Promise<void> {
  if (!callTarget.value) return
  busy.value = true
  error.value = null
  try {
    await logCall(id.value, {
      agentId: callTarget.value.agentId,
      outcome: callForm.value.outcome,
      note: callForm.value.note.trim() || undefined,
      nextCallAt: callOutcomeNeedsTime(callForm.value.outcome)
        ? new Date(callForm.value.nextCallAt).toISOString()
        : undefined,
    })
    notice.value = 'บันทึกผลการโทรแล้ว'
    callTarget.value = null
    await loadCalls()
  } catch (e) {
    report(e, 'บันทึกผลการโทรไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Accounting export ──────────────────────────────────────────────────────

async function exportAccounting(): Promise<void> {
  if (!campaign.value) return
  busy.value = true
  error.value = null
  try {
    await downloadAccountingExport(id.value, campaign.value.campaignCode)
    notice.value = 'ส่งออกข้อมูลรางวัลแล้ว (เฉพาะรายการที่ยืนยันแล้ว)'
  } catch (e) {
    report(e, 'ส่งออกไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Events ─────────────────────────────────────────────────────────────────

const events = ref<CampaignEventRow[]>([])

async function loadEvents(): Promise<void> {
  try {
    events.value = (await fetchCampaignEvents(id.value)).data
  } catch (e) {
    report(e, 'โหลดประวัติไม่สำเร็จ')
  }
}

// Lazy-load each tab's data the first time it is opened.
const loaded = ref<Set<Tab>>(new Set(['overview']))
watch(tab, async (t) => {
  if (loaded.value.has(t)) return
  loaded.value.add(t)
  if (t === 'products') {
    pickedProducts.value = new Set((campaign.value?.products ?? []).map((p) => p.id))
    await loadProducts()
  }
  if (t === 'audience') await loadAudience()
  if (t === 'performance') await loadPerformance()
  if (t === 'jobs') await loadJobs()
  if (t === 'rewards') await loadRewards()
  if (t === 'calls') await loadCalls()
  if (t === 'events') await loadEvents()
})

onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <button class="text-sm text-slate-500 hover:text-slate-700" @click="router.push({ name: 'campaigns' })">
      <i class="pi pi-arrow-left mr-1" />รายการแคมเปญ
    </button>

    <div v-if="loading" class="card p-8 text-center text-slate-400">
      <i class="pi pi-spin pi-spinner text-2xl" />
    </div>

    <template v-else-if="campaign">
      <header class="card p-5">
        <div class="flex items-start justify-between gap-4">
          <div class="min-w-0">
            <div class="flex items-center gap-2 text-xs text-slate-400">
              <span>{{ campaign.campaignCode }}</span>
              <span class="px-2 py-0.5 rounded" :class="CAMPAIGN_STATUS_BADGE[campaign.status] ?? 'bg-slate-100'">
                {{ campaign.statusLabel }}
              </span>
            </div>
            <h1 class="text-2xl font-semibold text-slate-900 mt-1">{{ campaign.name ?? '—' }}</h1>
            <p class="text-sm text-slate-500 mt-0.5">
              <i class="pi pi-gift mr-1" />{{ campaign.rewardName ?? '—' }}
              <span v-if="campaign.piecesPerSlot > 1"> · {{ campaign.piecesPerSlot }} ชิ้นต่อสิทธิ์</span>
            </p>
          </div>
          <button
            v-if="campaign.isEditable && can('edit')"
            class="shrink-0 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-600 hover:bg-slate-50"
            @click="router.push({ name: 'campaign-edit', params: { id: campaign.id } })">
            <i class="pi pi-pencil mr-1" />แก้ไข
          </button>
        </div>

        <dl class="grid grid-cols-2 md:grid-cols-4 gap-4 mt-4 text-sm">
          <div>
            <dt class="text-xs text-slate-400">ช่วงเวลา</dt>
            <dd class="text-slate-700">{{ thaiDate(campaign.startDate) }} → {{ thaiDate(campaign.endDate) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-slate-400">เกณฑ์วันที่</dt>
            <dd class="text-slate-700">{{ campaign.dateBasisLabel }}</dd>
          </div>
          <div>
            <dt class="text-xs text-slate-400">เป้าหมายต่อรหัส</dt>
            <dd class="text-slate-900 font-medium">
              <span v-if="campaign.metric === 'premium'">{{ formatSatang(campaign.targetPremiumSatang ?? 0) }} บาท</span>
              <span v-else-if="campaign.metric === 'cases'">{{ campaign.targetCases ?? 0 }} เคส</span>
              <span v-else>—</span>
            </dd>
          </div>
          <div>
            <dt class="text-xs text-slate-400">สิทธิ์คงเหลือ</dt>
            <dd class="text-slate-700">
              <span v-if="campaign.unlimited" class="text-xs px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700">
                ไม่จำกัด
              </span>
              <span v-else>{{ campaign.remainingQuota }} / {{ campaign.quota }}</span>
            </dd>
          </div>
        </dl>

        <div v-if="availableActions.length" class="flex flex-wrap gap-2 mt-4 pt-4 border-t border-slate-100">
          <button
            v-for="a in availableActions" :key="a"
            class="rounded-lg px-3 py-2 text-sm font-medium"
            :class="a === 'terminate'
              ? 'border border-rose-200 text-rose-700 hover:bg-rose-50'
              : 'bg-brand-600 text-white hover:bg-brand-700'"
            :disabled="busy"
            @click="runAction(a)">
            {{ ACTION_LABELS[a] }}
          </button>
        </div>
        <p v-if="campaign.terminateReason" class="text-xs text-rose-700 mt-3">
          เหตุผลที่ยุติ: {{ campaign.terminateReason }}
        </p>
      </header>

      <p v-if="notice" class="card p-3 bg-emerald-50 border-emerald-200 text-emerald-800 text-sm">{{ notice }}</p>
      <p v-if="error" class="card p-3 bg-rose-50 border-rose-200 text-rose-800 text-sm">{{ error }}</p>

      <!-- Tabs -->
      <div class="flex gap-1 border-b border-slate-200 overflow-x-auto">
        <button
          v-for="t in visibleTabs" :key="t[0]"
          class="px-3 py-2 text-sm whitespace-nowrap border-b-2 -mb-px"
          :class="tab === t[0] ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-slate-500 hover:text-slate-700'"
          @click="tab = t[0]">
          {{ t[1] }}
        </button>
      </div>

      <!-- ภาพรวม -->
      <section v-if="tab === 'overview'" class="card p-5 space-y-3 text-sm">
        <div>
          <h3 class="text-xs font-semibold text-slate-500 mb-1">รายละเอียด</h3>
          <p class="text-slate-700 whitespace-pre-line">{{ campaign.description || '—' }}</p>
        </div>
        <dl class="grid grid-cols-2 md:grid-cols-3 gap-4 pt-3 border-t border-slate-100">
          <div><dt class="text-xs text-slate-400">ผู้เห็นการ์ด</dt><dd>{{ campaign.audienceCount ?? '—' }}</dd></div>
          <div><dt class="text-xs text-slate-400">เข้าร่วมแล้ว</dt><dd>{{ campaign.participantCount ?? '—' }}</dd></div>
          <div><dt class="text-xs text-slate-400">ผลิตภัณฑ์</dt><dd>{{ campaign.productCount ?? '—' }}</dd></div>
          <div><dt class="text-xs text-slate-400">อนุมัติเมื่อ</dt><dd>{{ thaiDateTime(campaign.approvedAt) }}</dd></div>
          <div><dt class="text-xs text-slate-400">เผยแพร่เมื่อ</dt><dd>{{ thaiDateTime(campaign.publishedAt) }}</dd></div>
          <div><dt class="text-xs text-slate-400">กำหนดสรุปยอด</dt><dd>{{ thaiDateTime(campaign.cutoffAt) }}</dd></div>
        </dl>
      </section>

      <!-- ผลิตภัณฑ์ -->
      <section v-else-if="tab === 'products'" class="card p-5 space-y-3">
        <div v-if="!campaign.isEditable" class="text-sm text-slate-500">
          แก้ไขผลิตภัณฑ์ได้เฉพาะแบบร่าง — ปัจจุบันเลือกไว้ {{ campaign.productCount ?? 0 }} รายการ
          <ul class="mt-2 space-y-1">
            <li v-for="p in campaign.products ?? []" :key="p.id" class="text-slate-700">
              <span class="text-xs text-slate-400 mr-1">{{ p.code }}</span>{{ p.name }}
            </li>
          </ul>
        </div>
        <template v-else>
          <div class="flex items-end gap-2">
            <div class="flex-1">
              <label class="text-xs font-medium text-slate-500">ค้นหาผลิตภัณฑ์</label>
              <input v-model="productSearch" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
                placeholder="ชื่อหรือรหัสผลิตภัณฑ์" @keyup.enter="loadProducts" />
            </div>
            <button class="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-600 hover:bg-slate-50"
              @click="loadProducts">ค้นหา</button>
          </div>
          <p class="text-xs text-slate-500">เลือกแล้ว {{ pickedProducts.size }} รายการ</p>
          <div v-if="productsLoading" class="py-6 text-center text-slate-400"><i class="pi pi-spin pi-spinner" /></div>
          <div v-else class="border border-slate-100 rounded-lg max-h-72 overflow-y-auto">
            <label v-for="p in productRows" :key="p.id"
              class="flex items-center gap-2 px-3 py-2 border-b border-slate-50 text-sm hover:bg-slate-50 cursor-pointer">
              <input type="checkbox" :checked="pickedProducts.has(p.id)" @change="toggleProduct(p)" />
              <span class="text-xs text-slate-400">{{ p.code }}</span>
              <span class="text-slate-800">{{ p.name }}</span>
            </label>
          </div>
          <div class="flex justify-end">
            <button
              class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
              :disabled="busy || pickedProducts.size === 0 || !can('products.select')"
              @click="saveProducts">บันทึกผลิตภัณฑ์</button>
          </div>
        </template>
      </section>

      <!-- ผู้เห็นการ์ด -->
      <section v-else-if="tab === 'audience'" class="card p-5 space-y-3">
        <div class="flex items-center justify-between">
          <div class="text-sm text-slate-600">
            เห็นการ์ด {{ audienceSummary.visible }} · เข้าร่วมแล้ว {{ audienceSummary.joined }} ·
            ยังไม่เข้าร่วม {{ audienceSummary.notJoined }}
          </div>
          <button
            v-if="can('audience.edit') || can('audience.add')"
            class="rounded-lg bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700"
            @click="pickerOpen = true">
            <i class="pi pi-plus mr-1" />เพิ่มตัวแทน
          </button>
        </div>
        <p class="text-xs text-slate-400">
          การเพิ่มรายชื่อให้สิทธิ์ “เห็นการ์ด” เท่านั้น ตัวแทนต้องกดเข้าร่วมเอง
        </p>
        <div class="border border-slate-100 rounded-lg overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 text-xs text-slate-500">
              <tr>
                <th class="px-3 py-2 text-left">รหัส</th><th class="px-3 py-2 text-left">ชื่อ</th>
                <th class="px-3 py-2 text-left">Level</th><th class="px-3 py-2 text-left">สถานะ</th>
                <th class="px-3 py-2"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in audience" :key="r.agentId" class="border-t border-slate-100">
                <td class="px-3 py-2 font-medium text-slate-900">{{ r.agentCode }}</td>
                <td class="px-3 py-2 text-slate-700">{{ r.agentName }}</td>
                <td class="px-3 py-2 text-slate-500">{{ (r.level ?? '').toUpperCase() }}</td>
                <td class="px-3 py-2">
                  <span v-if="r.joined" class="text-xs px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700">เข้าร่วมแล้ว</span>
                  <span v-else class="text-xs px-1.5 py-0.5 rounded bg-slate-100 text-slate-500">ยังไม่เข้าร่วม</span>
                </td>
                <td class="px-3 py-2 text-right">
                  <button v-if="campaign.isEditable && can('audience.edit')"
                    class="text-xs text-rose-600 hover:text-rose-700" :disabled="busy"
                    @click="onRemoveAudience(r)">ลบ</button>
                </td>
              </tr>
              <tr v-if="audience.length === 0"><td colspan="5" class="px-3 py-6 text-center text-slate-500">ยังไม่มีรายชื่อ</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- สรุปผลงาน -->
      <section v-else-if="tab === 'performance'" class="card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex flex-wrap gap-1">
            <button v-for="g in PERF_GROUPS" :key="g.value"
              class="px-2 py-1 rounded text-xs border"
              :class="perfGroup === g.value ? 'bg-brand-600 border-brand-600 text-white' : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50'"
              @click="perfGroup = g.value; loadPerformance()">{{ g.label }}</button>
          </div>
          <div class="flex items-center gap-2">
            <input v-model="perfSearch" class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm"
              placeholder="ชื่อหรือรหัส" @keyup.enter="loadPerformance" />
            <button class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm text-slate-600 hover:bg-slate-50"
              :disabled="busy" @click="recalc">คำนวณใหม่</button>
          </div>
        </div>
        <p v-if="perfSummary" class="text-xs text-slate-500">
          เห็นการ์ด {{ perfSummary.visible }} · เข้าร่วม {{ perfSummary.joined }} ·
          ถึงเป้า {{ perfSummary.achieved }} · แลกแล้ว {{ perfSummary.redeemed }}
          <span v-if="perfUpdatedAt"> · อัปเดต {{ thaiDateTime(perfUpdatedAt) }}</span>
        </p>
        <div class="border border-slate-100 rounded-lg overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 text-xs text-slate-500">
              <tr>
                <th class="px-3 py-2 text-left">อันดับ</th><th class="px-3 py-2 text-left">รหัส / ชื่อ</th>
                <th class="px-3 py-2 text-right">ยอด / เป้า</th><th class="px-3 py-2 text-right">ขาด</th>
                <th class="px-3 py-2 text-left">ถึงเป้าครั้งแรก</th><th class="px-3 py-2 text-left">สถานะ</th>
                <th v-if="perfSummary?.contactVisible" class="px-3 py-2 text-left">เบอร์โทร</th>
                <th v-if="can('calls.write')" class="px-3 py-2 text-left">บันทึกโทร</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in perfRows" :key="r.agentId" class="border-t border-slate-100">
                <td class="px-3 py-2 text-slate-500">{{ r.rank ?? '–' }}</td>
                <td class="px-3 py-2">
                  <div class="font-medium text-slate-900">{{ r.agentCode }}</div>
                  <div class="text-xs text-slate-500">{{ r.agentName }}</div>
                </td>
                <td class="px-3 py-2 text-right text-slate-700">
                  {{ unitValue(r.actual) }}<span v-if="perfSummary"> / {{ unitValue(perfSummary.target) }}</span>
                  <div v-if="r.progressPercent !== null" class="text-xs text-slate-400">{{ r.progressPercent }}%</div>
                </td>
                <td class="px-3 py-2 text-right text-slate-700">{{ unitValue(r.remaining) }}</td>
                <td class="px-3 py-2 text-xs text-slate-500">{{ thaiDayTime(r.firstAchievedAt) }}</td>
                <td class="px-3 py-2">
                  <span v-if="r.redemptionStatus" class="text-xs px-1.5 py-0.5 rounded" :class="REDEMPTION_BADGE[r.redemptionStatus]">
                    {{ r.requestNo }}
                  </span>
                  <span v-else-if="r.achieved" class="text-xs text-emerald-700">ถึงเป้า ยังไม่แลก</span>
                  <span v-else-if="r.joined" class="text-xs text-slate-500">กำลังสะสม</span>
                  <span v-else class="text-xs text-slate-400">ยังไม่เข้าร่วม</span>
                </td>
                <td v-if="perfSummary?.contactVisible" class="px-3 py-2 whitespace-nowrap">
                  <a v-if="r.phone" :href="`tel:${r.phone}`" class="text-brand-600 hover:text-brand-700">{{ r.phone }}</a>
                  <span v-else class="text-slate-400">—</span>
                </td>
                <!-- Own column, gated on calls.write ALONE. The spec keeps
                     "ดูเบอร์โทรและกดโทร" and "บันทึกผลการโทร" as separate
                     ticks, and the desk roles hold the latter without the
                     former — nesting this inside the phone column made their
                     granted permission unreachable (E2E BUG-6). -->
                <td v-if="can('calls.write')" class="px-3 py-2">
                  <button v-if="r.joined"
                    class="text-xs text-brand-600 hover:text-brand-700 inline-flex items-center gap-1"
                    title="บันทึกผลการโทร"
                    @click="startCall(r)">
                    <i class="pi pi-phone" />บันทึก
                  </button>
                  <span v-else class="text-slate-300 text-xs">—</span>
                </td>
              </tr>
              <tr v-if="perfRows.length === 0">
                <td :colspan="6 + (perfSummary?.contactVisible ? 1 : 0) + (can('calls.write') ? 1 : 0)"
                  class="px-3 py-6 text-center text-slate-500">ไม่พบข้อมูล</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- รายการงาน -->
      <section v-else-if="tab === 'jobs'" class="card p-5 space-y-3">
        <div class="flex items-center gap-2">
          <select v-model="jobFilter" class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm" @change="loadJobs">
            <option value="">ทั้งหมด</option>
            <option value="true">นับยอด</option>
            <option value="false">ไม่นับยอด</option>
          </select>
          <span class="text-xs text-slate-500">ทั้งหมด {{ jobsTotal }} รายการ</span>
        </div>
        <div class="border border-slate-100 rounded-lg overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 text-xs text-slate-500">
              <tr>
                <th class="px-3 py-2 text-left">เลขที่งาน</th><th class="px-3 py-2 text-left">รหัสตัวแทน</th>
                <th class="px-3 py-2 text-left">วันที่ตามเกณฑ์</th><th class="px-3 py-2 text-right">เบี้ยรวม</th>
                <th class="px-3 py-2 text-left">ผล</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="j in jobs" :key="j.id" class="border-t border-slate-100">
                <td class="px-3 py-2 text-slate-900">{{ j.jobNo ?? j.policyId }}</td>
                <td class="px-3 py-2 text-slate-700">{{ j.agentCode ?? '—' }}</td>
                <td class="px-3 py-2 text-slate-600">{{ thaiDate(j.basisDate) }}</td>
                <td class="px-3 py-2 text-right text-slate-700">{{ formatSatang(j.grossSatang) }}</td>
                <td class="px-3 py-2">
                  <span v-if="j.eligible" class="text-xs px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700">นับยอด</span>
                  <span v-else class="text-xs px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">
                    {{ j.reason ? (JOB_REASON_LABELS[j.reason] ?? j.reason) : 'ไม่นับ' }}
                  </span>
                </td>
              </tr>
              <tr v-if="jobs.length === 0"><td colspan="5" class="px-3 py-6 text-center text-slate-500">
                ยังไม่มีรายการ — กด “คำนวณใหม่” ในแท็บสรุปผลงาน
              </td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- รางวัล -->
      <section v-else-if="tab === 'rewards'" class="card p-5 space-y-3">
        <div class="flex items-center justify-between">
          <p v-if="rewardSummary" class="text-xs text-slate-500">
            คำขอ {{ rewardSummary.total }} รายการ ·
            <span v-if="rewardSummary.unlimited">ไม่จำกัดสิทธิ์</span>
            <span v-else>คงเหลือ {{ rewardSummary.remainingQuota }} / {{ rewardSummary.quota }}</span>
          </p>
          <div class="flex items-center gap-2">
            <button v-if="can('accounting.view') && can('accounting.export')"
              class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm text-slate-600 hover:bg-slate-50"
              :disabled="busy" title="ส่งออกเฉพาะรายการที่ยืนยันแล้ว"
              @click="exportAccounting">
              <i class="pi pi-download mr-1" />ส่งออกบัญชี
            </button>
            <button v-if="can('rewards.verify')"
              class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm text-slate-600 hover:bg-slate-50"
              :disabled="busy" @click="runSettle">สรุปยอดและยืนยันสิทธิ์</button>
          </div>
        </div>
        <div class="border border-slate-100 rounded-lg overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 text-xs text-slate-500">
              <tr>
                <th class="px-3 py-2 text-left">ลำดับ</th><th class="px-3 py-2 text-left">เลขคำขอ</th>
                <th class="px-3 py-2 text-left">ตัวแทน</th><th class="px-3 py-2 text-right">ชิ้น</th>
                <th class="px-3 py-2 text-left">สถานะ</th><th class="px-3 py-2 text-left">เลขติดตาม</th>
                <th class="px-3 py-2"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in rewards" :key="r.id" class="border-t border-slate-100">
                <td class="px-3 py-2 text-slate-500">{{ r.queueNo }}</td>
                <td class="px-3 py-2 text-slate-900">{{ r.requestNo }}</td>
                <td class="px-3 py-2">
                  <div class="text-slate-900">{{ r.agentCode }}</div>
                  <div class="text-xs text-slate-500">{{ r.agentName }}</div>
                </td>
                <td class="px-3 py-2 text-right text-slate-700">{{ r.pieces }}</td>
                <td class="px-3 py-2">
                  <span class="text-xs px-1.5 py-0.5 rounded" :class="REDEMPTION_BADGE[r.status]">{{ r.statusLabel }}</span>
                  <div v-if="r.holdReason" class="text-xs text-orange-700 mt-1">{{ r.holdReason }}</div>
                  <div v-if="r.rejectReason" class="text-xs text-rose-700 mt-1">{{ r.rejectReason }}</div>
                </td>
                <td class="px-3 py-2 text-slate-600">
                  <div v-if="r.deliveryMethodLabel" class="text-xs text-slate-700">{{ r.deliveryMethodLabel }}</div>
                  <div v-if="r.trackingNo" class="text-xs text-slate-600">{{ r.trackingNo }}</div>
                  <div v-if="r.deliveryNote" class="text-xs text-slate-500 max-w-[14rem] truncate" :title="r.deliveryNote">
                    {{ r.deliveryNote }}
                  </div>
                  <button v-if="r.hasProof"
                    class="text-xs text-brand-600 hover:text-brand-700 inline-flex items-center gap-1 mt-0.5"
                    @click="getProof(r)">
                    <i class="pi pi-paperclip" />หลักฐาน
                  </button>
                  <label v-else-if="r.status === 'delivered' && can('rewards.deliver')"
                    class="text-xs text-slate-500 hover:text-brand-700 cursor-pointer inline-flex items-center gap-1 mt-0.5">
                    <i class="pi pi-upload" />แนบหลักฐาน
                    <input type="file" class="hidden" accept="image/*,application/pdf"
                      @change="attachProof(r, $event)" />
                  </label>
                  <span v-if="!r.deliveryMethodLabel && !r.trackingNo && !r.hasProof && r.status !== 'delivered'"
                    class="text-slate-400">—</span>
                </td>
                <td class="px-3 py-2 text-right whitespace-nowrap">
                  <button v-if="r.allowedTransitions.includes('verified') && can('rewards.verify')"
                    class="text-xs text-sky-700 hover:underline mr-2" :disabled="busy"
                    @click="runRewardAction(r, 'verify')">ยืนยัน</button>
                  <button v-if="r.allowedTransitions.includes('held') && can('rewards.hold')"
                    class="text-xs text-orange-700 hover:underline mr-2" :disabled="busy"
                    @click="runRewardAction(r, 'hold')">พักไว้</button>
                  <button v-if="r.allowedTransitions.includes('delivered') && can('rewards.deliver')"
                    class="text-xs text-emerald-700 hover:underline mr-2" :disabled="busy"
                    @click="runRewardAction(r, 'deliver')">ส่งมอบ</button>
                  <button v-if="r.allowedTransitions.includes('rejected') && can('rewards.hold')"
                    class="text-xs text-rose-600 hover:underline" :disabled="busy"
                    @click="runRewardAction(r, 'reject')">ไม่ผ่าน</button>
                </td>
              </tr>
              <tr v-if="rewards.length === 0"><td colspan="7" class="px-3 py-6 text-center text-slate-500">ยังไม่มีคำขอแลกรางวัล</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- ติดตามโทร -->
      <section v-else-if="tab === 'calls'" class="card p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <p class="text-xs text-slate-500">
            บันทึก {{ callSummary.total }} รายการ
            <span v-if="callSummary.dueCallbacks" class="ml-2 px-1.5 py-0.5 rounded bg-amber-50 text-amber-700">
              ถึงกำหนดโทรกลับ {{ callSummary.dueCallbacks }}
            </span>
          </p>
          <label class="flex items-center gap-2 text-sm text-slate-600">
            <input v-model="callDueOnly" type="checkbox" @change="loadCalls" />
            เฉพาะที่ถึงกำหนดโทรกลับ
          </label>
        </div>

        <!-- Compose box, opened by the โทร button on สรุปผลงาน. -->
        <div v-if="callTarget" class="rounded-lg border border-brand-200 bg-brand-50/40 p-4 space-y-3">
          <div class="flex items-center justify-between">
            <div class="text-sm">
              <span class="font-medium text-slate-900">{{ callTarget.agentCode }}</span>
              <span class="text-slate-500 ml-2">{{ callTarget.agentName }}</span>
            </div>
            <button class="text-slate-400 hover:text-slate-700" @click="callTarget = null">
              <i class="pi pi-times" />
            </button>
          </div>
          <div class="flex flex-wrap gap-4 text-sm">
            <label v-for="o in CALL_OUTCOMES" :key="o.value" class="flex items-center gap-2">
              <input v-model="callForm.outcome" type="radio" :value="o.value" /> {{ o.label }}
            </label>
          </div>
          <div v-if="callOutcomeNeedsTime(callForm.outcome)">
            <label class="text-xs font-medium text-slate-500">วันเวลาที่จะโทรกลับ</label>
            <input v-model="callForm.nextCallAt" type="datetime-local"
              class="block w-full md:w-72 rounded-lg border border-slate-200 px-3 py-2 text-sm" />
            <p class="text-[10px] text-slate-400 mt-0.5">ต้องเป็นวันเวลาในอนาคต</p>
          </div>
          <div>
            <label class="text-xs font-medium text-slate-500">หมายเหตุ</label>
            <textarea v-model="callForm.note" rows="2" :maxlength="CALL_NOTE_MAX"
              class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" />
            <p class="text-[10px] text-slate-400">{{ callForm.note.length }} / {{ CALL_NOTE_MAX }}</p>
          </div>
          <div class="flex justify-end">
            <button
              class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
              :disabled="busy || (callOutcomeNeedsTime(callForm.outcome) && !callForm.nextCallAt)"
              @click="submitCall">
              <i v-if="busy" class="pi pi-spin pi-spinner mr-1" />บันทึกผลการโทร
            </button>
          </div>
        </div>
        <p v-else class="text-xs text-slate-400">
          เลือก “โทร” จากแท็บสรุปผลงานเพื่อบันทึกผลการโทรของตัวแทนรายนั้น
        </p>

        <div class="border border-slate-100 rounded-lg overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 text-xs text-slate-500">
              <tr>
                <th class="px-3 py-2 text-left">เวลา</th><th class="px-3 py-2 text-left">ตัวแทน</th>
                <th class="px-3 py-2 text-left">ผล</th><th class="px-3 py-2 text-left">ยอดขณะโทร</th>
                <th class="px-3 py-2 text-left">นัดโทรกลับ</th><th class="px-3 py-2 text-left">หมายเหตุ</th>
                <th class="px-3 py-2 text-left">ผู้โทร</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="c in calls" :key="c.id" class="border-t border-slate-100">
                <td class="px-3 py-2 text-xs text-slate-500">{{ thaiDayTime(c.createdAt) }}</td>
                <td class="px-3 py-2">
                  <div class="text-slate-900">{{ c.agentCode }}</div>
                  <div class="text-xs text-slate-500">{{ c.agentName }}</div>
                </td>
                <td class="px-3 py-2">
                  <span class="text-xs px-1.5 py-0.5 rounded"
                    :class="c.outcome === 'answered' ? 'bg-emerald-50 text-emerald-700'
                      : c.outcome === 'call_back' ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600'">
                    {{ c.outcomeLabel }}
                  </span>
                </td>
                <td class="px-3 py-2 text-slate-600">
                  <span v-if="c.actualAtCall !== null">{{ c.actualAtCall }} / {{ c.targetAtCall }}</span>
                  <span v-else class="text-slate-400">—</span>
                </td>
                <td class="px-3 py-2 text-xs text-slate-600">{{ thaiDateTime(c.nextCallAt) }}</td>
                <td class="px-3 py-2 text-slate-700 max-w-xs truncate" :title="c.note ?? ''">{{ c.note ?? '—' }}</td>
                <td class="px-3 py-2 text-xs text-slate-500">{{ c.callerName ?? '—' }}</td>
              </tr>
              <tr v-if="calls.length === 0">
                <td colspan="7" class="px-3 py-6 text-center text-slate-500">ยังไม่มีบันทึกการโทร</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- ประวัติ -->
      <section v-else-if="tab === 'events'" class="card p-5">
        <ol class="space-y-3">
          <li v-for="e in events" :key="e.id" class="flex gap-3 text-sm">
            <div class="w-2 h-2 rounded-full bg-slate-300 mt-1.5 shrink-0" />
            <div class="min-w-0">
              <div class="text-slate-800">
                {{ e.type }}
                <span v-if="e.fromStatus && e.toStatus" class="text-xs text-slate-500">
                  ({{ e.fromStatus }} → {{ e.toStatus }})
                </span>
              </div>
              <div v-if="e.body" class="text-xs text-slate-600">{{ e.body }}</div>
              <div class="text-xs text-slate-400">{{ e.userName ?? 'ระบบ' }} · {{ thaiDateTime(e.createdAt) }}</div>
            </div>
          </li>
          <li v-if="events.length === 0" class="text-sm text-slate-500 text-center py-6">ยังไม่มีประวัติ</li>
        </ol>
      </section>

      <!-- บันทึกการส่งมอบ -->
      <div v-if="deliverTarget"
        class="fixed inset-0 z-50 bg-slate-900/40 flex items-center justify-center p-4"
        @click.self="deliverTarget = null">
        <div class="bg-white rounded-xl max-w-lg w-full">
          <div class="flex items-start justify-between p-5 border-b border-slate-100">
            <div>
              <h3 class="text-lg font-semibold text-slate-900">บันทึกการส่งมอบรางวัล</h3>
              <p class="text-xs text-slate-500 mt-0.5">
                {{ deliverTarget.requestNo }} · {{ deliverTarget.agentCode }} {{ deliverTarget.agentName }}
                · {{ deliverTarget.pieces }} ชิ้น
              </p>
            </div>
            <button class="text-slate-400 hover:text-slate-700" @click="deliverTarget = null">
              <i class="pi pi-times" />
            </button>
          </div>

          <div class="p-5 space-y-4">
            <div>
              <div class="text-xs font-medium text-slate-500 mb-1.5">วิธีการส่งมอบ</div>
              <div class="flex flex-wrap gap-4 text-sm">
                <label v-for="m in DELIVERY_METHODS" :key="m.value" class="flex items-center gap-2">
                  <input v-model="deliverForm.method" type="radio" :value="m.value" /> {{ m.label }}
                </label>
              </div>
            </div>

            <div v-if="deliverNeedsTracking">
              <label class="text-xs font-medium text-slate-500">เลขติดตามพัสดุ</label>
              <input v-model="deliverForm.trackingNo" maxlength="64"
                class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
                placeholder="เช่น TH1234567890" />
            </div>

            <div>
              <label class="text-xs font-medium text-slate-500">หมายเหตุ</label>
              <textarea v-model="deliverForm.note" rows="2" :maxlength="DELIVERY_NOTE_MAX"
                class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
                placeholder="เช่น ผู้รับ / สาขา / สภาพของรางวัล" />
              <p class="text-[10px] text-slate-400">{{ deliverForm.note.length }} / {{ DELIVERY_NOTE_MAX }}</p>
            </div>

            <div>
              <label class="text-xs font-medium text-slate-500">หลักฐานการส่งมอบ (ภาพถ่าย/ใบเสร็จ)</label>
              <input type="file" accept="image/*,application/pdf" class="block w-full text-sm mt-1"
                @change="onProofPicked" />
              <p class="text-[10px] text-slate-400 mt-0.5">
                ไม่บังคับ · jpg / png / webp / pdf · ไม่เกิน 10 MB · แนบภายหลังได้
              </p>
              <p v-if="deliverFile" class="text-xs text-emerald-700 mt-1">
                <i class="pi pi-paperclip mr-1" />{{ deliverFile.name }}
              </p>
            </div>
          </div>

          <div class="flex items-center justify-end gap-2 p-5 border-t border-slate-100">
            <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50"
              @click="deliverTarget = null">ยกเลิก</button>
            <button
              class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
              :disabled="busy" @click="submitDelivery">
              <i v-if="busy" class="pi pi-spin pi-spinner mr-1" />ยืนยันการส่งมอบ
            </button>
          </div>
        </div>
      </div>

      <CampaignAudiencePicker
        v-if="pickerOpen"
        :existing-ids="audience.map((a) => a.agentId)"
        :busy="busy"
        @add="onAddAudience"
        @close="pickerOpen = false" />
    </template>
  </div>
</template>
