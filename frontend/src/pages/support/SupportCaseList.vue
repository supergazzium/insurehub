<script setup lang="ts">
/**
 * เคสขอใบเสนอราคา — the case queue.
 *
 * Phase 3 of docs/support-case-spec.md. Replaces the mock-data queue in
 * AgentSupport.vue. Sorted so work that needs attention surfaces first:
 * unassigned cases, then soonest next action.
 */
import { ref, computed, onMounted, watch } from 'vue'
import { useRouter } from 'vue-router'
import {
  fetchSupportCases,
  fetchAssignableUsers,
  STATUS_LABELS,
  STATUS_BADGE,
  STATUS_DOT,
  FOLLOW_UP_LABELS,
  type SupportCaseRow,
  type SupportCaseStatus,
  type AssignableUser,
  type FollowUpSummary,
  type FollowUpReason,
} from '../../api/supportCases'
import { useAuthStore } from '../../stores/auth'

const router = useRouter()
const auth = useAuthStore()

const rows = ref<SupportCaseRow[]>([])
const owners = ref<AssignableUser[]>([])
const loading = ref(false)
const error = ref<string | null>(null)
const total = ref(0)
const followUp = ref<FollowUpSummary | null>(null)

const statusFilter = ref<SupportCaseStatus | ''>('')
const ownerFilter = ref<string>('')
const overdueOnly = ref(false)
const search = ref('')

const STATUS_ORDER: SupportCaseStatus[] = [
  'new',
  'requesting',
  'quotes_received',
  'sent_to_agent',
  'won',
  'lost',
]

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const res = await fetchSupportCases({
      status: statusFilter.value || undefined,
      ownerUserId: ownerFilter.value || undefined,
      overdueOnly: overdueOnly.value || undefined,
      search: search.value.trim() || undefined,
      perPage: 50,
    })
    rows.value = res.data
    total.value = res.meta?.total ?? res.data.length
    followUp.value = res.meta?.followUp ?? null
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  // Owners are only needed for the filter dropdown; a failure here must not
  // block the queue itself.
  try {
    owners.value = (await fetchAssignableUsers()).data
  } catch {
    owners.value = []
  }
  await load()
})

// Debounce the search box so typing doesn't fire a request per keystroke.
let searchTimer: ReturnType<typeof setTimeout> | null = null
watch(search, () => {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => void load(), 300)
})
watch([statusFilter, ownerFilter, overdueOnly], () => void load())

const counts = computed(() => {
  const out: Record<string, number> = {}
  for (const r of rows.value) out[r.status] = (out[r.status] ?? 0) + 1
  return out
})

const FOLLOW_UP_ORDER: FollowUpReason[] = [
  'unassigned',
  'insurer_silent',
  'quote_not_sent',
  'agent_silent',
  'action_due',
]

/** Days since the case last changed status — the "is this going dark?" signal. */
function daysInStage(row: SupportCaseRow): number | null {
  const since = row.statusChangedAt ?? row.createdAt
  if (!since) return null
  const ms = Date.now() - new Date(since).getTime()
  if (Number.isNaN(ms)) return null
  return Math.max(0, Math.floor(ms / 86_400_000))
}

function formatThaiDate(iso: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543}`
}

function fmtBaht(n: number | null): string {
  if (n === null) return '—'
  return '฿' + n.toLocaleString('th-TH')
}

function openCase(row: SupportCaseRow): void {
  void router.push({ name: 'support-case-detail', params: { id: row.id } })
}

function showMine(): void {
  ownerFilter.value = String(auth.user?.id ?? '')
}

function clearFilters(): void {
  statusFilter.value = ''
  ownerFilter.value = ''
  overdueOnly.value = false
  search.value = ''
}

const hasFilters = computed(
  () => statusFilter.value !== '' || ownerFilter.value !== '' || overdueOnly.value || search.value !== '',
)
</script>

<template>
  <div class="mx-auto max-w-7xl px-4 py-6">
    <header class="mb-5 flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-xl font-semibold text-slate-800">เคสขอใบเสนอราคา</h1>
        <p class="mt-1 text-sm text-slate-500">
          ติดตามการขอใบเสนอราคาจากบริษัทประกัน · เคสที่ยังไม่มอบหมายและใกล้ครบกำหนดจะแสดงก่อน
        </p>
      </div>
      <RouterLink
        :to="{ name: 'support-case-new' }"
        class="inline-flex items-center gap-2 rounded-lg bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700"
        data-testid="new-case"
      >
        <i class="pi pi-plus" />
        เคสใหม่
      </RouterLink>
    </header>

    <!-- ติดตามงาน — derived counts across ALL open cases, not just this page.
         Clicking filters the queue to work that actually needs chasing. -->
    <div
      v-if="followUp && followUp.total > 0"
      class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3"
      data-testid="followup-bar"
    >
      <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <span class="text-sm font-medium text-amber-900">
          <i class="pi pi-bell mr-1 text-xs" />
          ต้องติดตาม {{ followUp.total }} เคส
        </span>
        <span
          v-for="r in FOLLOW_UP_ORDER"
          :key="r"
          v-show="followUp[r] > 0"
          class="rounded-full bg-white/70 px-2 py-0.5 text-xs text-amber-800 ring-1 ring-amber-200"
        >{{ FOLLOW_UP_LABELS[r] }} {{ followUp[r] }}</span>
        <button
          type="button"
          class="ml-auto text-xs font-medium text-amber-900 underline hover:no-underline"
          data-testid="followup-show"
          @click="overdueOnly = true"
        >ดูเฉพาะที่ต้องติดตาม →</button>
      </div>
    </div>

    <!-- Status chips — count reflects the rows currently loaded. -->
    <div class="mb-4 flex flex-wrap gap-2" data-testid="status-chips">
      <button
        type="button"
        :class="['rounded-full border px-3 py-1 text-xs transition',
          statusFilter === '' ? 'border-slate-800 bg-slate-800 text-white' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50']"
        @click="statusFilter = ''"
      >
        ทั้งหมด
      </button>
      <button
        v-for="s in STATUS_ORDER"
        :key="s"
        type="button"
        :data-testid="`chip-${s}`"
        :class="['inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs transition',
          statusFilter === s ? 'border-slate-800 bg-slate-800 text-white' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50']"
        @click="statusFilter = s"
      >
        <span :class="['h-1.5 w-1.5 rounded-full', statusFilter === s ? 'bg-white' : STATUS_DOT[s]]" />
        {{ STATUS_LABELS[s] }}
        <b v-if="counts[s]" class="ml-0.5">{{ counts[s] }}</b>
      </button>
    </div>

    <!-- Filters -->
    <div class="mb-3 flex flex-wrap items-center gap-2">
      <div class="relative">
        <i class="pi pi-search pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-400" />
        <input
          v-model="search"
          type="search"
          placeholder="ค้นหาเลขเคส / ลูกค้า / แบบประกัน"
          class="w-64 rounded-lg border border-slate-200 py-2 pl-8 pr-3 text-sm focus:border-brand-400 focus:outline-none"
          data-testid="search"
        />
      </div>

      <select
        v-model="ownerFilter"
        class="rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        data-testid="owner-filter"
      >
        <option value="">ผู้รับผิดชอบทั้งหมด</option>
        <option v-for="o in owners" :key="o.id" :value="o.id">{{ o.name }}</option>
      </select>

      <button
        type="button"
        :class="['rounded-lg border px-3 py-2 text-sm transition',
          overdueOnly ? 'border-rose-300 bg-rose-50 text-rose-700' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50']"
        data-testid="overdue-toggle"
        @click="overdueOnly = !overdueOnly"
      >
        <i class="pi pi-clock mr-1 text-xs" />
        เลยกำหนด
      </button>

      <button
        v-if="auth.user?.id"
        type="button"
        class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50"
        @click="showMine"
      >
        งานของฉัน
      </button>

      <button
        v-if="hasFilters"
        type="button"
        class="text-sm text-slate-500 underline hover:text-slate-700"
        @click="clearFilters"
      >
        ล้างตัวกรอง
      </button>

      <span class="ml-auto text-xs text-slate-400">{{ rows.length }} จาก {{ total }} เคส</span>
    </div>

    <div v-if="error" class="mb-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
      {{ error }}
    </div>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="border-b border-slate-200 bg-slate-50 text-left text-xs uppercase tracking-wider text-slate-500">
            <tr>
              <th class="px-4 py-3 font-medium">เลขเคส</th>
              <th class="px-4 py-3 font-medium">ลูกค้า</th>
              <th class="px-4 py-3 font-medium">แบบประกัน</th>
              <th class="px-4 py-3 font-medium">บริษัทที่ขอ</th>
              <th class="px-4 py-3 font-medium">สถานะ</th>
              <th class="px-4 py-3 font-medium">ผู้รับผิดชอบ</th>
              <th class="px-4 py-3 font-medium">งานถัดไป</th>
              <th class="px-4 py-3 text-right font-medium">ค้าง</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr
              v-for="row in rows"
              :key="row.id"
              :class="['cursor-pointer transition hover:bg-slate-50/70',
                row.needsFollowUp ? 'bg-rose-50/40' : '']"
              :data-testid="`case-${row.caseNo}`"
              @click="openCase(row)"
            >
              <td class="whitespace-nowrap px-4 py-3">
                <span class="font-medium text-slate-800">{{ row.caseNo }}</span>
              </td>
              <td class="px-4 py-3">
                <div class="font-medium text-slate-800">{{ row.customerName }}</div>
                <div v-if="row.customerPhone" class="text-xs text-slate-400">{{ row.customerPhone }}</div>
              </td>
              <td class="px-4 py-3">
                <div class="max-w-[14rem] truncate text-slate-700">{{ row.productNote }}</div>
                <div v-if="row.targetPremium !== null" class="text-xs text-slate-400">
                  เป้า {{ fmtBaht(row.targetPremium) }}
                </div>
              </td>
              <td class="px-4 py-3">
                <div v-if="row.insurers?.length" class="flex flex-wrap gap-1">
                  <!-- Codes are opaque abbreviations; the full name is only
                       a hover away rather than bloating the column. -->
                  <span
                    v-for="ins in row.insurers"
                    :key="ins.id"
                    class="cursor-help rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600"
                    :title="ins.carrierName"
                  >{{ ins.carrierCode }}</span>
                </div>
                <span v-else class="text-xs text-slate-300">—</span>
              </td>
              <td class="whitespace-nowrap px-4 py-3">
                <span :class="['inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs ring-1', STATUS_BADGE[row.status]]">
                  <span :class="['h-1.5 w-1.5 rounded-full', STATUS_DOT[row.status]]" />
                  {{ row.statusLabel || STATUS_LABELS[row.status] }}
                </span>
              </td>
              <td class="whitespace-nowrap px-4 py-3">
                <span v-if="row.ownerName" class="text-slate-700">{{ row.ownerName }}</span>
                <span v-else class="rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700">ยังไม่มอบหมาย</span>
              </td>
              <td class="px-4 py-3">
                <div v-if="row.nextAction" class="max-w-[12rem] truncate text-slate-700">{{ row.nextAction }}</div>
                <div v-else class="text-xs text-slate-300">—</div>
                <!-- Server-derived reason wins over the raw date: it explains
                     WHY this is waiting (insurer silent, agent silent, …). -->
                <div v-if="row.followUpLabel" class="text-xs font-medium text-rose-600">
                  <i class="pi pi-exclamation-circle mr-0.5" />{{ row.followUpLabel }}
                </div>
                <div v-else-if="row.nextActionDue" class="text-xs text-slate-400">
                  {{ formatThaiDate(row.nextActionDue) }}
                </div>
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-right">
                <span
                  v-if="daysInStage(row) !== null"
                  :class="['text-xs', (daysInStage(row) ?? 0) >= 7 ? 'font-medium text-amber-700' : 'text-slate-400']"
                >{{ daysInStage(row) }} วัน</span>
              </td>
            </tr>

            <tr v-if="loading">
              <td colspan="8" class="px-4 py-10 text-center text-sm text-slate-400">
                <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลด…
              </td>
            </tr>
            <tr v-else-if="!rows.length">
              <td colspan="8" class="px-4 py-10 text-center text-sm text-slate-400">
                <template v-if="hasFilters">ไม่พบเคสตามตัวกรองที่เลือก</template>
                <template v-else>ยังไม่มีเคส — กด "เคสใหม่" เพื่อเริ่ม</template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>
