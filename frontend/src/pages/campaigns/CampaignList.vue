<script setup lang="ts">
/**
 * รายการแคมเปญ — the staff campaign queue.
 *
 * Shows name, period, status, and the audience/participant counts the spec
 * asks for. Creating opens the form; clicking a row opens the detail page.
 */
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import {
  fetchCampaigns,
  formatSatang,
  CAMPAIGN_STATUS_BADGE,
  type CampaignRow,
} from '../../api/campaigns'
import { useAuthStore } from '../../stores/auth'
import { thaiDate } from '../../utils/thaiDate'

const router = useRouter()
const auth = useAuthStore()

const rows = ref<CampaignRow[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const statusFilter = ref('')
const search = ref('')

const STATUSES = [
  { value: '', label: 'ทุกสถานะ' },
  { value: 'draft', label: 'แบบร่าง' },
  { value: 'pending_approval', label: 'รออนุมัติ' },
  { value: 'approved', label: 'อนุมัติแล้ว' },
  { value: 'scheduled', label: 'รอเริ่มแคมเปญ' },
  { value: 'active', label: 'กำลังดำเนินการ' },
  { value: 'settling', label: 'รอสรุปยอด' },
  { value: 'finalized', label: 'สรุปยอดแล้ว' },
  { value: 'terminated', label: 'ยุติก่อนกำหนด' },
]

const canCreate = computed(() => auth.hasPermission('campaigns.create'))

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const res = await fetchCampaigns({
      status: statusFilter.value || undefined,
      search: search.value.trim() || undefined,
    })
    rows.value = res.data
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

function targetLabel(row: CampaignRow): string {
  if (row.metric === 'premium') {
    return `${formatSatang(row.targetPremiumSatang ?? 0)} บาท`
  }
  if (row.metric === 'cases') {
    return `${row.targetCases ?? 0} เคส`
  }
  return '—'
}

function periodLabel(row: CampaignRow): string {
  if (!row.startDate || !row.endDate) return '—'
  return `${thaiDate(row.startDate)} → ${thaiDate(row.endDate)}`
}

function open(row: CampaignRow): void {
  void router.push({ name: 'campaign-detail', params: { id: row.id } })
}

onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <header class="flex items-start justify-between gap-4">
      <div>
        <h1 class="text-2xl font-semibold text-slate-900">แคมเปญกระตุ้นยอด</h1>
        <p class="text-sm text-slate-500 mt-1">
          สร้างแคมเปญเป้าหมายต่อรหัสตัวแทน ติดตามผลงาน และจัดการการแลกรางวัล
        </p>
      </div>
      <button
        v-if="canCreate"
        class="shrink-0 rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700"
        @click="router.push({ name: 'campaign-new' })">
        <i class="pi pi-plus mr-1" />สร้างแคมเปญ
      </button>
    </header>

    <div class="card p-4 flex flex-wrap items-end gap-3">
      <div>
        <label class="text-xs font-medium text-slate-500">สถานะ</label>
        <select
          v-model="statusFilter"
          class="block rounded-lg border border-slate-200 px-3 py-2 text-sm"
          @change="load">
          <option v-for="s in STATUSES" :key="s.value" :value="s.value">{{ s.label }}</option>
        </select>
      </div>
      <div class="flex-1 min-w-[12rem]">
        <label class="text-xs font-medium text-slate-500">ค้นหา</label>
        <input
          v-model="search"
          class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
          placeholder="ชื่อแคมเปญหรือรหัส"
          @keyup.enter="load" />
      </div>
      <button
        class="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-600 hover:bg-slate-50"
        @click="load">
        ค้นหา
      </button>
    </div>

    <p v-if="error" class="card p-3 bg-rose-50 border-rose-200 text-rose-800 text-sm">{{ error }}</p>

    <div v-if="loading" class="card p-8 text-center text-slate-400">
      <i class="pi pi-spin pi-spinner text-2xl" />
    </div>

    <section v-else-if="rows.length === 0" class="card p-8 text-center">
      <div class="w-14 h-14 mx-auto rounded-full bg-slate-100 text-slate-400 flex items-center justify-center text-2xl">
        <i class="pi pi-megaphone" />
      </div>
      <h2 class="text-base font-semibold text-slate-900 mt-4">ยังไม่มีแคมเปญ</h2>
      <p class="text-sm text-slate-500 mt-1">กด “สร้างแคมเปญ” เพื่อเริ่มต้น</p>
    </section>

    <div v-else class="card overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 text-xs text-slate-500">
          <tr>
            <th class="px-4 py-2 text-left">รหัส / ชื่อ</th>
            <th class="px-4 py-2 text-left">ช่วงเวลา</th>
            <th class="px-4 py-2 text-left">เป้าหมาย</th>
            <th class="px-4 py-2 text-right">เห็นการ์ด</th>
            <th class="px-4 py-2 text-right">เข้าร่วม</th>
            <th class="px-4 py-2 text-right">สิทธิ์คงเหลือ</th>
            <th class="px-4 py-2 text-left">สถานะ</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in rows" :key="row.id"
            class="border-t border-slate-100 hover:bg-slate-50 cursor-pointer"
            @click="open(row)">
            <td class="px-4 py-2.5">
              <div class="text-xs text-slate-400">{{ row.campaignCode }}</div>
              <div class="font-medium text-slate-900">{{ row.name ?? '—' }}</div>
              <div class="text-xs text-slate-500">{{ row.rewardName ?? '—' }}</div>
            </td>
            <td class="px-4 py-2.5 text-slate-600">
              {{ periodLabel(row) }}
              <div class="text-xs text-slate-400">{{ row.dateBasisLabel }}</div>
            </td>
            <td class="px-4 py-2.5 text-slate-700">{{ targetLabel(row) }}</td>
            <td class="px-4 py-2.5 text-right text-slate-700">{{ row.audienceCount ?? '—' }}</td>
            <td class="px-4 py-2.5 text-right text-slate-700">{{ row.participantCount ?? '—' }}</td>
            <td class="px-4 py-2.5 text-right text-slate-700">
              <span v-if="row.unlimited" class="text-xs px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700">
                ไม่จำกัด
              </span>
              <span v-else>{{ row.remainingQuota }}</span>
            </td>
            <td class="px-4 py-2.5">
              <span class="px-2 py-0.5 rounded text-xs" :class="CAMPAIGN_STATUS_BADGE[row.status] ?? 'bg-slate-100 text-slate-600'">
                {{ row.statusLabel }}
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
