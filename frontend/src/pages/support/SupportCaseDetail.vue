<script setup lang="ts">
/**
 * Case detail — facts on the left, the work on the right.
 *
 * Phase 3 of docs/support-case-spec.md. Status is changed ONLY through the
 * transition endpoint, and the dropdown is populated from the server's
 * `allowedTransitions`, so the UI can never offer an illegal jump.
 */
import { ref, computed, onMounted, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import DateInput from '../../components/DateInput.vue'
import CaseMailPanel from './CaseMailPanel.vue'
import AgentPicker from '../../components/AgentPicker.vue'
import { fetchCarrierList, type CarrierListRow } from '../../api/carriers'
import {
  fetchSupportCase,
  updateSupportCase,
  assignSupportCase,
  transitionSupportCase,
  addSupportCaseNote,
  fetchAssignableUsers,
  STATUS_LABELS,
  STATUS_BADGE,
  STATUS_DOT,
  LOST_REASON_LABELS,
  INSURER_STATE_LABELS,
  INSURER_STATE_BADGE,
  EVENT_LABELS,
  EVENT_ICONS,
  type SupportCaseRow,
  type SupportCaseEventRow,
  type SupportCaseStatus,
  type LostReason,
  type AssignableUser,
} from '../../api/supportCases'

const route = useRoute()
const router = useRouter()
const caseId = computed(() => String(route.params.id))

const row = ref<SupportCaseRow | null>(null)
const owners = ref<AssignableUser[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const busy = ref(false)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    row.value = (await fetchSupportCase(caseId.value)).data
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'โหลดเคสไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  try {
    owners.value = (await fetchAssignableUsers()).data
  } catch {
    owners.value = []
  }
  await load()
})

// ── Assignment ───────────────────────────────────────────────────────────
async function changeOwner(e: Event): Promise<void> {
  const value = (e.target as HTMLSelectElement).value
  if (!row.value) return
  busy.value = true
  error.value = null
  try {
    row.value = (await assignSupportCase(row.value.id, value || null)).data
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'มอบหมายไม่สำเร็จ'
  } finally {
    busy.value = false
  }
}

// ── Status transition ────────────────────────────────────────────────────
const showTransition = ref(false)
const targetStatus = ref<SupportCaseStatus | null>(null)
const transitionReason = ref('')
const lostReason = ref<LostReason | ''>('')
const lostNote = ref('')
const wonCarrierId = ref<string>('')

const transitionPanel = ref<HTMLElement | null>(null)

function openTransition(to: SupportCaseStatus): void {
  targetStatus.value = to
  transitionReason.value = ''
  lostReason.value = ''
  lostNote.value = ''
  wonCarrierId.value = row.value?.wonCarrierId ?? ''
  showTransition.value = true
  // An in-page panel can open below the fold — unlike a modal, which always
  // centres itself. Bring it into view so the action isn't silently missed.
  void nextTick(() => {
    transitionPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  })
}

function closeTransition(): void {
  showTransition.value = false
  targetStatus.value = null
}

const transitionValid = computed(() => {
  if (!targetStatus.value) return false
  // The server enforces this too; mirroring it here avoids a pointless 422.
  if (targetStatus.value === 'lost' && lostReason.value === '') return false
  return true
})

async function submitTransition(): Promise<void> {
  if (!row.value || !targetStatus.value || !transitionValid.value) return
  busy.value = true
  error.value = null
  try {
    row.value = (await transitionSupportCase(row.value.id, {
      status: targetStatus.value,
      reason: transitionReason.value.trim() || null,
      lostReason: targetStatus.value === 'lost' ? (lostReason.value as LostReason) : null,
      lostNote: targetStatus.value === 'lost' ? lostNote.value.trim() || null : null,
      wonCarrierId: targetStatus.value === 'won' ? wonCarrierId.value || null : null,
    })).data
    closeTransition()
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'เปลี่ยนสถานะไม่สำเร็จ'
  } finally {
    busy.value = false
  }
}

// ── Next action (inline edit) ────────────────────────────────────────────
const editingNextAction = ref(false)
const nextActionDraft = ref('')
const nextActionDueDraft = ref('')

function startEditNextAction(): void {
  nextActionDraft.value = row.value?.nextAction ?? ''
  nextActionDueDraft.value = row.value?.nextActionDue ?? ''
  editingNextAction.value = true
}

async function saveNextAction(): Promise<void> {
  if (!row.value) return
  busy.value = true
  error.value = null
  try {
    row.value = (await updateSupportCase(row.value.id, {
      nextAction: nextActionDraft.value.trim() || null,
      nextActionDue: nextActionDueDraft.value || null,
    })).data
    editingNextAction.value = false
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'บันทึกไม่สำเร็จ'
  } finally {
    busy.value = false
  }
}

// ── Notes ────────────────────────────────────────────────────────────────
const noteDraft = ref('')

async function submitNote(): Promise<void> {
  if (!row.value || !noteDraft.value.trim()) return
  busy.value = true
  error.value = null
  try {
    row.value = (await addSupportCaseNote(row.value.id, noteDraft.value.trim())).data
    noteDraft.value = ''
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'บันทึกโน้ตไม่สำเร็จ'
  } finally {
    busy.value = false
  }
}

// ── Inline card editing ──────────────────────────────────────────────────
// Mirrors AgentViewPage's pattern: one card in edit mode at a time, saved via
// PATCH. The backend already accepted every one of these fields — only the UI
// was missing, so a case could not be corrected after it was created.
type EditCard = 'customer' | 'product' | 'insurers' | null
const editCard = ref<EditCard>(null)

const draft = ref({
  customerName: '',
  customerPhone: '',
  customerEmail: '',
  agentId: '',
  productNote: '',
  targetPremium: '',
  requirements: '',
})
const draftCarrierIds = ref<string[]>([])
const carriers = ref<CarrierListRow[]>([])
/** Carrier codes are opaque abbreviations (AET, AIO, IND…), so the picker is
 *  searchable by full name as well — nobody remembers 33 of them. */
const carrierSearch = ref('')

const filteredCarriers = computed(() => {
  const q = carrierSearch.value.trim().toLowerCase()
  const rows = carriers.value
  if (!q) {
    // No query: show selected + locked first so the current set is obvious.
    return [...rows].sort((a, b) => {
      const aOn = draftCarrierIds.value.includes(a.id) || carrierLocked(a.id) ? 0 : 1
      const bOn = draftCarrierIds.value.includes(b.id) || carrierLocked(b.id) ? 0 : 1
      return aOn - bOn || a.code.localeCompare(b.code)
    })
  }
  return rows.filter((c) =>
    [c.code, c.name, c.nameEn, c.nicknameTh].some((v) => (v ?? '').toLowerCase().includes(q)),
  )
})

async function loadCarriers(): Promise<void> {
  if (carriers.value.length) return
  try {
    carriers.value = (await fetchCarrierList({ activeOnly: true, perPage: 100 })).data ?? []
  } catch {
    carriers.value = []
  }
}

async function openEdit(card: Exclude<EditCard, null>): Promise<void> {
  if (!row.value) return
  const r = row.value
  draft.value = {
    customerName: r.customerName,
    customerPhone: r.customerPhone ?? '',
    customerEmail: r.customerEmail ?? '',
    agentId: r.agentId ?? '',
    productNote: r.productNote,
    targetPremium: r.targetPremium !== null ? String(r.targetPremium) : '',
    requirements: r.requirements ?? '',
  }
  draftCarrierIds.value = (r.insurers ?? []).map((i) => i.carrierId)
  carrierSearch.value = ''
  editCard.value = card
  if (card === 'insurers') await loadCarriers()
}

function toggleDraftCarrier(id: string): void {
  draftCarrierIds.value = draftCarrierIds.value.includes(id)
    ? draftCarrierIds.value.filter((x) => x !== id)
    : [...draftCarrierIds.value, id]
}

/** A carrier already asked can't be dropped — its thread and reply history
 *  belong to this case, and removing the row would orphan them. */
function carrierLocked(carrierId: string): boolean {
  const ins = (row.value?.insurers ?? []).find((i) => i.carrierId === carrierId)
  return ins !== undefined && ins.state !== 'pending'
}

async function saveCard(): Promise<void> {
  if (!row.value || !editCard.value) return
  busy.value = true
  error.value = null
  try {
    const payload: Record<string, unknown> = {}
    if (editCard.value === 'customer') {
      payload.customerName = draft.value.customerName.trim()
      payload.customerPhone = draft.value.customerPhone.trim() || null
      payload.customerEmail = draft.value.customerEmail.trim() || null
      payload.agentId = draft.value.agentId || null
    } else if (editCard.value === 'product') {
      payload.productNote = draft.value.productNote.trim()
      // `<input type="number">` + v-model yields a NUMBER, not a string, so
      // .trim() blows up. Coerce through String() to accept either.
      const p = String(draft.value.targetPremium ?? '').trim()
      payload.targetPremium = p === '' ? null : Number(p)
      payload.requirements = draft.value.requirements.trim() || null
    } else {
      // Keep locked carriers in the set regardless of what the UI shows.
      const locked = (row.value.insurers ?? [])
        .filter((i) => i.state !== 'pending')
        .map((i) => i.carrierId)
      payload.carrierIds = [...new Set([...draftCarrierIds.value, ...locked])]
    }
    row.value = (await updateSupportCase(row.value.id, payload)).data
    editCard.value = null
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'บันทึกไม่สำเร็จ'
  } finally {
    busy.value = false
  }
}

// ── Handoff to the policy wizard ─────────────────────────────────────────
/**
 * Hand the case off to the policy wizard. Mirrors the renewal flow
 * (`/policies/new?renewFrom=`): the wizard fetches the prefill itself, so we
 * only need to carry the case id in the URL.
 */
async function goCreatePolicy(): Promise<void> {
  if (!row.value) return
  await router.push({ name: 'policy-new', query: { fromCase: row.value.id } })
}

// ── Display helpers ──────────────────────────────────────────────────────
function formatThaiDate(iso: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543}`
}

function formatThaiDateTime(iso: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543} ${pad(d.getHours())}:${pad(d.getMinutes())}`
}

function fmtBaht(n: number | null): string {
  if (n === null) return '—'
  return '฿' + n.toLocaleString('th-TH')
}

const isOverdue = computed(() => {
  const due = row.value?.nextActionDue
  if (!due) return false
  return due < new Date().toISOString().slice(0, 10)
})

/** Events newest-first — the timeline reads top-down like a feed. */
const timeline = computed(() => [...(row.value?.events ?? [])].reverse())

function eventSummary(ev: SupportCaseEventRow): string {
  if (ev.type === 'status_changed' && ev.fromStatus && ev.toStatus) {
    return `${STATUS_LABELS[ev.fromStatus]} → ${STATUS_LABELS[ev.toStatus]}`
  }
  if (ev.type === 'assigned') {
    const id = ev.meta?.owner_user_id
    if (id === null || id === undefined) return 'ยกเลิกการมอบหมาย'
    const found = owners.value.find((o) => o.id === String(id))
    return found ? `มอบหมายให้ ${found.name}` : 'มอบหมายผู้รับผิดชอบ'
  }
  return EVENT_LABELS[ev.type] ?? ev.type
}
</script>

<template>
  <div class="mx-auto max-w-7xl px-4 py-6">
    <!-- Breadcrumb + title -->
    <div class="mb-4">
      <RouterLink
        :to="{ name: 'support-cases' }"
        class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"
      >
        <i class="pi pi-arrow-left text-xs" />
        กลับไปรายการเคส
      </RouterLink>
    </div>

    <div v-if="loading" class="rounded-xl border border-slate-200 bg-white p-10 text-center text-slate-400">
      <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลด…
    </div>

    <div v-else-if="!row" class="rounded-xl border border-rose-200 bg-rose-50 p-6 text-center text-rose-700">
      {{ error ?? 'ไม่พบเคสนี้' }}
    </div>

    <template v-else>
      <header class="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div>
          <div class="flex items-center gap-3">
            <h1 class="text-xl font-semibold text-slate-800">{{ row.caseNo }}</h1>
            <span :class="['inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs ring-1', STATUS_BADGE[row.status]]">
              <span :class="['h-1.5 w-1.5 rounded-full', STATUS_DOT[row.status]]" />
              {{ row.statusLabel || STATUS_LABELS[row.status] }}
            </span>

            <!-- Owner belongs in the header: in a shared queue, "whose is
                 this?" must be answerable at a glance to avoid two people
                 working the same case. -->
            <span
              v-if="row.ownerName"
              class="inline-flex items-center gap-1.5 text-xs text-slate-500"
              :title="`ผู้รับผิดชอบ: ${row.ownerName}`"
            >
              <span class="flex h-5 w-5 items-center justify-center rounded-full bg-slate-200 text-[10px] font-medium text-slate-600">
                {{ row.ownerName.trim().charAt(0) }}
              </span>
              {{ row.ownerName }}
            </span>
            <span
              v-else
              class="rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700"
            >ยังไม่มอบหมาย</span>
          </div>
          <p class="mt-1 text-sm text-slate-500">
            {{ row.customerName }} · {{ row.productNote }}
          </p>
        </div>

        <!-- Action bar — options come from the server's allowedTransitions. -->
        <div class="flex flex-wrap items-center gap-2">
          <button
            v-for="to in row.allowedTransitions"
            :key="to"
            type="button"
            :disabled="busy"
            :data-testid="`transition-${to}`"
            :class="['rounded-lg px-3 py-2 text-sm font-medium transition disabled:opacity-50',
              to === 'won' ? 'bg-emerald-600 text-white hover:bg-emerald-700'
              : to === 'lost' ? 'bg-rose-50 text-rose-700 ring-1 ring-rose-200 hover:bg-rose-100'
              : 'bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50']"
            @click="openTransition(to)"
          >
            <i
              v-if="to === 'won' || to === 'lost'"
              :class="['mr-1 text-xs', to === 'won' ? 'pi pi-check' : 'pi pi-times']"
            />
            {{ STATUS_LABELS[to] }}
          </button>

          <!-- The handoff. Only in `won`, and only once. -->
          <button
            v-if="row.status === 'won' && !row.convertedPolicyId"
            type="button"
            :disabled="busy"
            class="rounded-lg bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-50"
            data-testid="create-policy"
            @click="goCreatePolicy"
          >
            <i class="pi pi-file-edit mr-1 text-xs" />
            สร้างกรมธรรม์
          </button>
          <RouterLink
            v-else-if="row.convertedPolicyId"
            :to="`/policies/${row.convertedPolicyId}`"
            class="rounded-lg bg-white px-3 py-2 text-sm text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-50"
          >
            <i class="pi pi-check-circle mr-1 text-xs" />
            ดูกรมธรรม์
          </RouterLink>
        </div>
      </header>

      <div v-if="error" class="mb-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
        {{ error }}
      </div>

      <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <!-- ── Left: facts ─────────────────────────────────────────── -->
        <aside class="space-y-4">
          <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="mb-3 flex items-center justify-between">
              <h2 class="text-xs font-medium uppercase tracking-wider text-slate-400">ข้อมูลลูกค้า</h2>
              <button
                v-if="editCard !== 'customer'"
                type="button"
                class="text-xs text-brand-600 hover:underline"
                data-testid="edit-customer"
                @click="openEdit('customer')"
              ><i class="pi pi-pencil mr-0.5 text-[10px]" />แก้ไข</button>
            </div>

            <!-- Edit mode -->
            <div v-if="editCard === 'customer'" class="space-y-2">
              <div>
                <label class="block text-xs text-slate-400">ชื่อลูกค้า</label>
                <input v-model="draft.customerName" type="text"
                  class="mt-0.5 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm focus:border-brand-400 focus:outline-none" />
              </div>
              <div>
                <label class="block text-xs text-slate-400">โทรศัพท์</label>
                <input v-model="draft.customerPhone" type="tel"
                  class="mt-0.5 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm focus:border-brand-400 focus:outline-none" />
              </div>
              <div>
                <label class="block text-xs text-slate-400">อีเมล</label>
                <input v-model="draft.customerEmail" type="email"
                  class="mt-0.5 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm focus:border-brand-400 focus:outline-none" />
              </div>
              <div>
                <label class="block text-xs text-slate-400">ตัวแทนผู้ขาย</label>
                <AgentPicker v-model="draft.agentId" placeholder="ค้นหาตัวแทน…" class="mt-0.5" />
              </div>
              <div class="flex gap-2 pt-1">
                <button type="button" :disabled="busy"
                  class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-700 disabled:opacity-50"
                  data-testid="save-customer" @click="saveCard">บันทึก</button>
                <button type="button" class="rounded-lg px-3 py-1.5 text-xs text-slate-500 hover:bg-slate-50"
                  @click="editCard = null">ยกเลิก</button>
              </div>
            </div>

            <dl v-else class="space-y-2.5 text-sm">
              <div>
                <dt class="text-xs text-slate-400">ลูกค้า</dt>
                <dd class="text-slate-800">{{ row.customerName }}</dd>
              </div>
              <div v-if="row.customerPhone">
                <dt class="text-xs text-slate-400">โทรศัพท์</dt>
                <dd class="text-slate-800">{{ row.customerPhone }}</dd>
              </div>
              <div v-if="row.customerEmail">
                <dt class="text-xs text-slate-400">อีเมล</dt>
                <dd class="break-all text-slate-800">{{ row.customerEmail }}</dd>
              </div>
              <div v-if="row.agentName">
                <dt class="text-xs text-slate-400">ตัวแทนผู้ขาย</dt>
                <dd class="text-slate-800">
                  {{ row.agentName }}
                  <span v-if="row.agentCode" class="text-xs text-slate-400">({{ row.agentCode }})</span>
                </dd>
              </div>
            </dl>
          </section>

          <!-- What we're shopping for — editable, since the product intent
               often sharpens after the first carrier conversation. -->
          <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="mb-3 flex items-center justify-between">
              <h2 class="text-xs font-medium uppercase tracking-wider text-slate-400">สิ่งที่ขอราคา</h2>
              <button
                v-if="editCard !== 'product'"
                type="button"
                class="text-xs text-brand-600 hover:underline"
                data-testid="edit-product"
                @click="openEdit('product')"
              ><i class="pi pi-pencil mr-0.5 text-[10px]" />แก้ไข</button>
            </div>

            <div v-if="editCard === 'product'" class="space-y-2">
              <div>
                <label class="block text-xs text-slate-400">แบบประกันที่ต้องการ</label>
                <input v-model="draft.productNote" type="text"
                  class="mt-0.5 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm focus:border-brand-400 focus:outline-none" />
              </div>
              <div>
                <label class="block text-xs text-slate-400">เบี้ยเป้าหมาย (บาท/ปี)</label>
                <input v-model="draft.targetPremium" type="number" min="0"
                  class="mt-0.5 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm focus:border-brand-400 focus:outline-none" />
              </div>
              <div>
                <label class="block text-xs text-slate-400">ความต้องการเพิ่มเติม</label>
                <textarea v-model="draft.requirements" rows="3"
                  class="mt-0.5 w-full resize-y rounded-lg border border-slate-200 px-2 py-1.5 text-sm focus:border-brand-400 focus:outline-none" />
              </div>
              <div class="flex gap-2 pt-1">
                <button type="button" :disabled="busy"
                  class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-700 disabled:opacity-50"
                  data-testid="save-product" @click="saveCard">บันทึก</button>
                <button type="button" class="rounded-lg px-3 py-1.5 text-xs text-slate-500 hover:bg-slate-50"
                  @click="editCard = null">ยกเลิก</button>
              </div>
            </div>

            <dl v-else class="space-y-2.5 text-sm">
              <div>
                <dt class="text-xs text-slate-400">แบบประกันที่ต้องการ</dt>
                <dd class="text-slate-800">{{ row.productNote }}</dd>
              </div>
              <div v-if="row.targetPremium !== null">
                <dt class="text-xs text-slate-400">เบี้ยเป้าหมาย</dt>
                <dd class="text-slate-800">{{ fmtBaht(row.targetPremium) }}</dd>
              </div>
              <div v-if="row.requirements">
                <dt class="text-xs text-slate-400">ความต้องการเพิ่มเติม</dt>
                <dd class="whitespace-pre-wrap text-slate-700">{{ row.requirements }}</dd>
              </div>
            </dl>
          </section>

          <!-- Owner -->
          <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <h2 class="mb-3 text-xs font-medium uppercase tracking-wider text-slate-400">ผู้รับผิดชอบ</h2>
            <select
              :value="row.ownerUserId ?? ''"
              :disabled="busy"
              class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none disabled:opacity-50"
              data-testid="owner-select"
              @change="changeOwner"
            >
              <option value="">— ยังไม่มอบหมาย —</option>
              <option v-for="o in owners" :key="o.id" :value="o.id">{{ o.name }}</option>
            </select>
            <p v-if="!row.ownerUserId" class="mt-2 text-xs text-amber-600">
              <i class="pi pi-exclamation-circle mr-1" />
              ต้องมอบหมายก่อนจึงจะเริ่มขอใบเสนอราคาได้
            </p>
          </section>

          <!-- Next action -->
          <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="mb-3 flex items-center justify-between">
              <h2 class="text-xs font-medium uppercase tracking-wider text-slate-400">งานถัดไป</h2>
              <button
                v-if="!editingNextAction"
                type="button"
                class="text-xs text-brand-600 hover:underline"
                data-testid="edit-next-action"
                @click="startEditNextAction"
              >แก้ไข</button>
            </div>

            <template v-if="editingNextAction">
              <input
                v-model="nextActionDraft"
                type="text"
                placeholder="เช่น โทรติดตาม AIA"
                class="mb-2 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
              />
              <DateInput v-model="nextActionDueDraft" class="mb-2 w-full" />
              <div class="flex gap-2">
                <button
                  type="button"
                  :disabled="busy"
                  class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-700 disabled:opacity-50"
                  @click="saveNextAction"
                >บันทึก</button>
                <button
                  type="button"
                  class="rounded-lg px-3 py-1.5 text-xs text-slate-500 hover:bg-slate-50"
                  @click="editingNextAction = false"
                >ยกเลิก</button>
              </div>
            </template>

            <template v-else>
              <p v-if="row.nextAction" class="text-sm text-slate-800">{{ row.nextAction }}</p>
              <p v-else class="text-sm text-slate-400">ยังไม่ได้กำหนด</p>
              <p
                v-if="row.nextActionDue"
                :class="['mt-1 text-xs', isOverdue ? 'font-medium text-rose-600' : 'text-slate-400']"
              >
                <i v-if="isOverdue" class="pi pi-exclamation-circle mr-0.5" />
                ครบกำหนด {{ formatThaiDate(row.nextActionDue) }}
              </p>
            </template>
          </section>

          <!-- Loss detail -->
          <section v-if="row.status === 'lost'" class="rounded-xl border border-rose-200 bg-rose-50 p-4">
            <h2 class="mb-2 text-xs font-medium uppercase tracking-wider text-rose-500">เหตุผลที่ปฏิเสธ</h2>
            <p class="text-sm font-medium text-rose-800">
              {{ row.lostReason ? LOST_REASON_LABELS[row.lostReason] : '—' }}
            </p>
            <p v-if="row.lostNote" class="mt-1 whitespace-pre-wrap text-sm text-rose-700">{{ row.lostNote }}</p>
          </section>
        </aside>

        <!-- ── Right: the work ─────────────────────────────────────── -->
        <div class="space-y-5 lg:col-span-2">
          <!-- Status change — in-page panel, matching the inline-card pattern
               used on the agent/policy pages rather than a modal overlay. -->
          <section
            v-if="showTransition && targetStatus"
            ref="transitionPanel"
            class="rounded-xl border-2 border-brand-200 bg-white p-4 shadow-sm"
            data-testid="transition-panel"
          >
            <div class="mb-3 flex items-center justify-between">
              <h2 class="text-sm font-semibold text-slate-800">
                เปลี่ยนสถานะเป็น "{{ STATUS_LABELS[targetStatus] }}"
              </h2>
              <button
                type="button"
                class="text-xs text-slate-500 hover:text-slate-700"
                @click="closeTransition"
              ><i class="pi pi-times text-[10px]" /> ยกเลิก</button>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <!-- Lost requires a reason; insurer_declined vs customer_declined
                   are deliberately separate outcomes. -->
              <div v-if="targetStatus === 'lost'">
                <label class="block text-xs font-medium text-slate-500">
                  เหตุผล <span class="text-rose-500">*</span>
                </label>
                <select
                  v-model="lostReason"
                  class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
                  data-testid="lost-reason"
                >
                  <option value="">— เลือกเหตุผล —</option>
                  <option v-for="(label, key) in LOST_REASON_LABELS" :key="key" :value="key">{{ label }}</option>
                </select>
              </div>
              <div v-if="targetStatus === 'lost'">
                <label class="block text-xs font-medium text-slate-500">รายละเอียดเพิ่มเติม</label>
                <input
                  v-model="lostNote"
                  type="text"
                  class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
                />
              </div>

              <div v-if="targetStatus === 'won'" class="sm:col-span-2">
                <label class="block text-xs font-medium text-slate-500">บริษัทที่ลูกค้าเลือก</label>
                <select
                  v-model="wonCarrierId"
                  class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
                  data-testid="won-carrier"
                >
                  <option value="">— ยังไม่ระบุ —</option>
                  <option v-for="ins in row?.insurers ?? []" :key="ins.id" :value="ins.carrierId">
                    {{ ins.carrierCode }} — {{ ins.carrierName }}
                  </option>
                </select>
              </div>

              <div class="sm:col-span-2">
                <label class="block text-xs font-medium text-slate-500">หมายเหตุ</label>
                <input
                  v-model="transitionReason"
                  type="text"
                  placeholder="เหตุผลในการเปลี่ยนสถานะ (ถ้ามี)"
                  class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
                />
              </div>
            </div>

            <div class="mt-3 flex justify-end">
              <button
                type="button"
                :disabled="busy || !transitionValid"
                class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
                data-testid="confirm-transition"
                @click="submitTransition"
              >
                <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-xs" />
                ยืนยัน
              </button>
            </div>
          </section>
          <!-- Insurers -->
          <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
              <h2 class="text-sm font-semibold text-slate-800">บริษัทประกันที่ขอใบเสนอราคา</h2>
              <div class="flex items-center gap-3">
                <span class="text-xs text-slate-400">{{ row.insurers?.length ?? 0 }} บริษัท</span>
                <button
                  v-if="editCard !== 'insurers'"
                  type="button"
                  class="text-xs text-brand-600 hover:underline"
                  data-testid="edit-insurers"
                  @click="openEdit('insurers')"
                ><i class="pi pi-plus mr-0.5 text-[10px]" />เพิ่ม/แก้ไขบริษัท</button>
              </div>
            </header>

            <!-- Add or remove carriers after creation: staff routinely decide
                 to shop one more company once the first quotes land. -->
            <div v-if="editCard === 'insurers'" class="border-b border-slate-100 bg-slate-50/60 p-4">
              <p class="mb-2 text-xs text-slate-500">
                เลือกบริษัทที่จะขอราคา — บริษัทที่ส่งอีเมลไปแล้วจะถอดออกไม่ได้ (ประวัติอีเมลผูกกับเคสนี้)
              </p>
              <!-- Searchable: the code alone (AET, AIO, IND…) is meaningless
                   to most staff, so match on full Thai/English name too. -->
              <div class="relative mb-2">
                <i class="pi pi-search pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-xs text-slate-400" />
                <input
                  v-model="carrierSearch"
                  type="search"
                  placeholder="ค้นหาบริษัท (ชื่อย่อ หรือชื่อเต็ม)"
                  class="w-full rounded-lg border border-slate-200 py-1.5 pl-8 pr-3 text-sm focus:border-brand-400 focus:outline-none"
                  data-testid="carrier-search"
                />
              </div>

              <div
                v-if="carriers.length"
                class="max-h-64 space-y-1 overflow-y-auto"
                data-testid="insurer-picker"
              >
                <button
                  v-for="c in filteredCarriers"
                  :key="c.id"
                  type="button"
                  :disabled="carrierLocked(c.id)"
                  :title="carrierLocked(c.id) ? `${c.name} — ส่งอีเมลไปแล้ว ถอดออกไม่ได้` : c.name"
                  :class="['flex w-full items-center gap-2 rounded-lg border px-3 py-1.5 text-left text-sm transition',
                    carrierLocked(c.id)
                      ? 'cursor-not-allowed border-emerald-200 bg-emerald-50'
                      : draftCarrierIds.includes(c.id)
                        ? 'border-brand-500 bg-brand-50'
                        : 'border-slate-200 bg-white hover:bg-slate-50']"
                  :data-testid="`pick-carrier-${c.code}`"
                  @click="toggleDraftCarrier(c.id)"
                >
                  <i
                    v-if="carrierLocked(c.id)"
                    class="pi pi-lock text-[11px] text-emerald-600"
                  />
                  <i
                    v-else-if="draftCarrierIds.includes(c.id)"
                    class="pi pi-check-circle text-[11px] text-brand-600"
                  />
                  <span v-else class="h-3 w-3 rounded-full border border-slate-300" />
                  <span class="w-12 shrink-0 font-mono text-xs text-slate-500">{{ c.code }}</span>
                  <span class="min-w-0 flex-1 truncate text-slate-800">{{ c.name }}</span>
                </button>
                <p v-if="!filteredCarriers.length" class="py-3 text-center text-xs text-slate-400">
                  ไม่พบบริษัทที่ค้นหา
                </p>
              </div>
              <p v-else class="text-sm text-slate-400">กำลังโหลดรายชื่อบริษัท…</p>
              <div class="mt-3 flex gap-2">
                <button type="button" :disabled="busy"
                  class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-700 disabled:opacity-50"
                  data-testid="save-insurers" @click="saveCard">บันทึก</button>
                <button type="button" class="rounded-lg px-3 py-1.5 text-xs text-slate-500 hover:bg-slate-50"
                  @click="editCard = null">ยกเลิก</button>
              </div>
            </div>

            <table v-if="row.insurers?.length" class="w-full text-sm">
              <thead class="border-b border-slate-100 bg-slate-50/60 text-left text-xs uppercase tracking-wider text-slate-500">
                <tr>
                  <th class="px-4 py-2 font-medium">บริษัท</th>
                  <th class="px-4 py-2 font-medium">สถานะ</th>
                  <th class="px-4 py-2 font-medium">ส่งเมื่อ</th>
                  <th class="px-4 py-2 font-medium">ตอบกลับ</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="ins in row.insurers" :key="ins.id">
                  <td class="px-4 py-2.5">
                    <span class="font-medium text-slate-800">{{ ins.carrierCode }}</span>
                    <span class="ml-1 text-xs text-slate-400">{{ ins.carrierName }}</span>
                  </td>
                  <td class="px-4 py-2.5">
                    <span :class="['rounded-full px-2 py-0.5 text-xs', INSURER_STATE_BADGE[ins.state]]">
                      {{ INSURER_STATE_LABELS[ins.state] }}
                    </span>
                  </td>
                  <td class="px-4 py-2.5 text-xs text-slate-500">{{ formatThaiDate(ins.askedAt) }}</td>
                  <td class="px-4 py-2.5 text-xs text-slate-500">{{ formatThaiDate(ins.repliedAt) }}</td>
                </tr>
              </tbody>
            </table>
            <p v-else class="px-4 py-6 text-center text-sm text-slate-400">
              ยังไม่ได้เลือกบริษัทประกัน
            </p>

          </section>

          <!-- Mail: ask insurers, read replies, forward the PDF. -->
          <CaseMailPanel :case-row="row" @case-updated="(r) => (row = r)" />

          <!-- Timeline -->
          <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <header class="border-b border-slate-200 px-4 py-3">
              <h2 class="text-sm font-semibold text-slate-800">ประวัติการทำงาน</h2>
            </header>

            <!-- Add note -->
            <div class="border-b border-slate-100 p-4">
              <textarea
                v-model="noteDraft"
                rows="2"
                placeholder="บันทึกภายใน — ลูกค้าและบริษัทประกันไม่เห็นข้อความนี้"
                class="w-full resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
                data-testid="note-input"
              />
              <div class="mt-2 flex justify-end">
                <button
                  type="button"
                  :disabled="busy || !noteDraft.trim()"
                  class="rounded-lg bg-slate-800 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-900 disabled:opacity-40"
                  data-testid="note-submit"
                  @click="submitNote"
                >บันทึก</button>
              </div>
            </div>

            <ol class="divide-y divide-slate-100">
              <!-- Internal notes are visually unmistakable from anything the
                   carrier or agent received. Blurring that line is the classic
                   shared-inbox leak, so a note gets an amber rail + tag while
                   mail stays plain. -->
              <li
                v-for="ev in timeline"
                :key="ev.id"
                :class="['flex gap-3 px-4 py-3',
                  ev.type === 'note' ? 'border-l-4 border-amber-400 bg-amber-50/40' : '']"
              >
                <div
                  :class="['mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs',
                    ev.type === 'note' ? 'bg-amber-100 text-amber-700'
                    : ev.type === 'email_received' ? 'bg-emerald-50 text-emerald-700'
                    : ev.type === 'email_sent' || ev.type === 'pdf_forwarded' ? 'bg-blue-50 text-blue-700'
                    : 'bg-slate-100 text-slate-500']"
                >
                  <i :class="EVENT_ICONS[ev.type] ?? 'pi pi-circle'" />
                </div>
                <div class="min-w-0 flex-1">
                  <div class="flex flex-wrap items-baseline gap-x-2">
                    <span class="text-sm font-medium text-slate-800">{{ eventSummary(ev) }}</span>
                    <span
                      v-if="ev.type === 'note'"
                      class="rounded bg-amber-200 px-1.5 py-0.5 text-[10px] font-medium text-amber-900"
                    >ภายใน · ลูกค้าไม่เห็น</span>
                    <span
                      v-else-if="ev.type === 'email_sent' || ev.type === 'pdf_forwarded'"
                      class="rounded bg-blue-100 px-1.5 py-0.5 text-[10px] text-blue-800"
                    >ส่งออกแล้ว</span>
                    <span class="text-xs text-slate-400">{{ formatThaiDateTime(ev.at) }}</span>
                  </div>
                  <p v-if="ev.body" class="mt-0.5 whitespace-pre-wrap text-sm text-slate-600">{{ ev.body }}</p>
                  <p v-if="ev.userName" class="mt-0.5 text-xs text-slate-400">โดย {{ ev.userName }}</p>
                </div>
              </li>
              <li v-if="!timeline.length" class="px-4 py-6 text-center text-sm text-slate-400">
                ยังไม่มีประวัติ
              </li>
            </ol>
          </section>
        </div>
      </div>
    </template>

  </div>
</template>
