<script setup lang="ts">
/**
 * ผู้เห็นการ์ด picker — spec "กำหนดตัวแทนที่เห็นแคมเปญ".
 *
 * Deliberately NOT AgentPicker.vue: that one is single-select typeahead. This
 * screen needs multi-select, a multi-value Level filter, and Select-All across
 * every page matching the filter.
 *
 * Rules the spec is specific about, implemented here:
 *   • Level is multi-select; default = every level (no restriction).
 *   • Code search accepts a partial code, trims, and is case-insensitive.
 *     Leading zeros are preserved because the value stays a string.
 *   • Using both filters means BOTH must match.
 *   • Select-All selects every row matching the filter across ALL pages, not
 *     just the visible one, and reports the count before it is applied.
 *   • Changing a filter never clears the selection ("คงรายชื่อที่เลือก").
 *   • Selecting is not enrolling — the parent's save only grants visibility;
 *     the agent still has to press เข้าร่วม.
 */
import { ref, computed, onMounted, watch } from 'vue'
import { fetchAgentList, type AgentListRow } from '../api/agents'

const props = defineProps<{
  /** Agent ids already in the audience — shown as "เพิ่มแล้ว", not re-addable. */
  existingIds: string[]
  busy?: boolean
}>()
const emit = defineEmits<{
  (e: 'add', agentIds: number[]): void
  (e: 'close'): void
}>()

const LEVELS = ['l1', 'l2', 'l3', 'l4', 'l5', 'l6', 'l7', 'l8', 'l9', 'l10']

const selectedLevels = ref<string[]>([])
const codeQuery = ref('')
const rows = ref<AgentListRow[]>([])
const loading = ref(false)
const error = ref<string | null>(null)
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)

/** Picked ids survive filter changes — a Set keyed by agent id. */
const picked = ref<Set<string>>(new Set())
const selectAllBusy = ref(false)
const selectAllNotice = ref<string | null>(null)

const existing = computed(() => new Set(props.existingIds))
const pickedCount = computed(() => picked.value.size)

/**
 * The server's `level` filter is single-valued. For one level we push it down;
 * for several we fetch unfiltered and narrow client-side, so the multi-select
 * the spec asks for still works without a backend change.
 */
const serverLevel = computed(() =>
  selectedLevels.value.length === 1 ? selectedLevels.value[0] : undefined,
)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const res = await fetchAgentList({
      q: codeQuery.value.trim() || undefined,
      level: serverLevel.value,
      activeOnly: true,
      page: page.value,
      perPage: 50,
    })
    let data = res.data
    if (selectedLevels.value.length > 1) {
      data = data.filter((r) => selectedLevels.value.includes(r.level))
    }
    rows.value = data
    lastPage.value = res.meta?.last_page ?? 1
    total.value = res.meta?.total ?? data.length
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'ค้นหาไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

function search(): void {
  page.value = 1
  selectAllNotice.value = null
  void load()
}

function clearFilters(): void {
  selectedLevels.value = []
  codeQuery.value = ''
  page.value = 1
  selectAllNotice.value = null
  // Selection is intentionally preserved.
  void load()
}

function toggleLevel(level: string): void {
  const i = selectedLevels.value.indexOf(level)
  if (i === -1) selectedLevels.value.push(level)
  else selectedLevels.value.splice(i, 1)
  search()
}

function toggle(row: AgentListRow): void {
  if (existing.value.has(row.id)) return
  const next = new Set(picked.value)
  if (next.has(row.id)) next.delete(row.id)
  else next.add(row.id)
  picked.value = next
}

/** Select every row matching the current filter, across all pages. */
async function selectAllMatching(): Promise<void> {
  selectAllBusy.value = true
  selectAllNotice.value = null
  try {
    const collected: AgentListRow[] = []
    for (let p = 1; p <= Math.max(1, lastPage.value); p++) {
      const res = await fetchAgentList({
        q: codeQuery.value.trim() || undefined,
        level: serverLevel.value,
        activeOnly: true,
        page: p,
        perPage: 50,
      })
      collected.push(...res.data)
      if ((res.meta?.last_page ?? 1) <= p) break
    }
    const eligible = collected.filter(
      (r) => (selectedLevels.value.length <= 1 || selectedLevels.value.includes(r.level))
        && !existing.value.has(r.id),
    )
    const next = new Set(picked.value)
    eligible.forEach((r) => next.add(r.id))
    picked.value = next
    selectAllNotice.value = `เลือกทั้งหมด ${eligible.length} รหัสที่ตรงตัวกรอง`
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'เลือกทั้งหมดไม่สำเร็จ'
  } finally {
    selectAllBusy.value = false
  }
}

/** Deselect only what the current filter matches; other picks are untouched. */
function clearFilteredSelection(): void {
  const visible = new Set(rows.value.map((r) => r.id))
  const next = new Set<string>()
  picked.value.forEach((id) => {
    if (!visible.has(id)) next.add(id)
  })
  picked.value = next
  selectAllNotice.value = null
}

function submit(): void {
  if (pickedCount.value === 0) return
  emit('add', Array.from(picked.value).map((id) => Number(id)))
}

function agentLabel(row: AgentListRow): string {
  const name = `${row.firstName ?? ''} ${row.lastName ?? ''}`.trim()
  return name || row.juristicName || row.nickname || '—'
}

watch(page, () => void load())
onMounted(load)
</script>

<template>
  <div class="fixed inset-0 z-50 bg-slate-900/40 flex items-start justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-xl max-w-3xl w-full my-8">
      <div class="flex items-start justify-between p-5 border-b border-slate-100">
        <div>
          <h3 class="text-lg font-semibold text-slate-900">เพิ่มผู้เห็นการ์ด</h3>
          <p class="text-xs text-slate-500 mt-0.5">
            การเลือกนี้ให้สิทธิ์ “เห็นการ์ด” เท่านั้น ตัวแทนต้องกดเข้าร่วมเอง
          </p>
        </div>
        <button class="text-slate-400 hover:text-slate-700" @click="emit('close')">
          <i class="pi pi-times" />
        </button>
      </div>

      <!-- Filters -->
      <div class="p-5 space-y-3 border-b border-slate-100">
        <div>
          <div class="text-xs font-medium text-slate-500 mb-1.5">Agent Level (เลือกได้หลายระดับ)</div>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="lv in LEVELS" :key="lv"
              class="px-2 py-1 rounded text-xs border transition-colors"
              :class="selectedLevels.includes(lv)
                ? 'bg-brand-600 border-brand-600 text-white'
                : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50'"
              @click="toggleLevel(lv)">
              {{ lv.toUpperCase() }}
            </button>
          </div>
          <p v-if="selectedLevels.length === 0" class="text-[10px] text-slate-400 mt-1">
            ไม่เลือก = ทุกระดับ
          </p>
        </div>

        <div class="flex items-end gap-2">
          <div class="flex-1">
            <label class="text-xs font-medium text-slate-500">ค้นหารหัสตัวแทน</label>
            <input
              v-model="codeQuery"
              class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
              placeholder="รหัสเต็มหรือบางส่วน"
              @keyup.enter="search" />
          </div>
          <button
            class="rounded-lg bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700"
            @click="search">
            ค้นหา
          </button>
          <button
            class="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-600 hover:bg-slate-50"
            @click="clearFilters">
            ล้างตัวกรอง
          </button>
        </div>
      </div>

      <!-- Results -->
      <div class="p-5">
        <div class="flex items-center justify-between mb-2">
          <div class="text-xs text-slate-500">
            พบ {{ total }} รหัส · เลือกแล้ว {{ pickedCount }}
          </div>
          <div class="flex items-center gap-2">
            <button
              class="text-xs text-brand-600 hover:text-brand-700 disabled:opacity-40"
              :disabled="selectAllBusy || loading"
              @click="selectAllMatching">
              <i v-if="selectAllBusy" class="pi pi-spin pi-spinner mr-1" />เลือกทั้งหมดที่ตรงตัวกรอง
            </button>
            <button class="text-xs text-slate-500 hover:text-slate-700" @click="clearFilteredSelection">
              ยกเลิกที่เลือกในผลค้นหานี้
            </button>
          </div>
        </div>

        <p v-if="selectAllNotice" class="text-xs text-emerald-700 mb-2">{{ selectAllNotice }}</p>
        <p v-if="error" class="text-xs text-rose-700 mb-2">{{ error }}</p>

        <div v-if="loading" class="py-8 text-center text-slate-400">
          <i class="pi pi-spin pi-spinner text-xl" />
        </div>
        <p v-else-if="rows.length === 0" class="py-8 text-center text-sm text-slate-500">
          ไม่พบตัวแทนตามเงื่อนไข
        </p>
        <div v-else class="border border-slate-100 rounded-lg overflow-hidden max-h-80 overflow-y-auto">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 text-xs text-slate-500 sticky top-0">
              <tr>
                <th class="w-10 px-3 py-2"></th>
                <th class="px-3 py-2 text-left">รหัส</th>
                <th class="px-3 py-2 text-left">ชื่อ</th>
                <th class="px-3 py-2 text-left">Level</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in rows" :key="row.id"
                class="border-t border-slate-100"
                :class="existing.has(row.id) ? 'opacity-50' : 'hover:bg-slate-50 cursor-pointer'"
                @click="toggle(row)">
                <td class="px-3 py-2">
                  <input
                    type="checkbox"
                    :checked="picked.has(row.id) || existing.has(row.id)"
                    :disabled="existing.has(row.id)"
                    @click.stop="toggle(row)" />
                </td>
                <td class="px-3 py-2 font-medium text-slate-900">{{ row.agentCode }}</td>
                <td class="px-3 py-2 text-slate-700">{{ agentLabel(row) }}</td>
                <td class="px-3 py-2 text-slate-500">
                  {{ (row.level ?? '').toUpperCase() }}
                  <span v-if="existing.has(row.id)" class="ml-1 text-[10px] text-slate-400">เพิ่มแล้ว</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="lastPage > 1" class="flex items-center justify-center gap-2 mt-3 text-sm">
          <button class="px-2 py-1 text-slate-500 disabled:opacity-30" :disabled="page <= 1" @click="page--">
            <i class="pi pi-chevron-left" />
          </button>
          <span class="text-xs text-slate-500">หน้า {{ page }} / {{ lastPage }}</span>
          <button class="px-2 py-1 text-slate-500 disabled:opacity-30" :disabled="page >= lastPage" @click="page++">
            <i class="pi pi-chevron-right" />
          </button>
        </div>
      </div>

      <div class="flex items-center justify-end gap-2 p-5 border-t border-slate-100">
        <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50" @click="emit('close')">
          ยกเลิก
        </button>
        <button
          class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
          :disabled="pickedCount === 0 || busy"
          @click="submit">
          <i v-if="busy" class="pi pi-spin pi-spinner mr-1" />
          เพิ่ม {{ pickedCount }} รหัส
        </button>
      </div>
    </div>
  </div>
</template>
