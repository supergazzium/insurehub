<script setup lang="ts">
/**
 * กรมธรรม์ของฉัน — the agent's own policies.
 *
 * A lean table (policy no, product, customer, expiry, เบี้ยรวม) of every
 * policy where the signed-in agent is the writing agent, sorted soonest-
 * expiring first so renewals surface. The expiry is what an agent acts on,
 * so each row carries a status chip (คุ้มครองอยู่ / ใกล้หมดอายุ / หมดอายุ).
 * A row opens the existing read-only portal policy view.
 */
import { ref, computed, onMounted, watch } from 'vue'
import { useRouter } from 'vue-router'
import { fetchMyPolicies, type MyPolicyRow } from '../../api/portal'

const router = useRouter()

const rows = ref<MyPolicyRow[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const q = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    rows.value = (await fetchMyPolicies({ q: q.value.trim() || undefined })).data
  } catch {
    error.value = 'โหลดรายการกรมธรรม์ไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}
onMounted(load)

// Debounce the search so typing doesn't fire a request per keystroke.
let timer: ReturnType<typeof setTimeout> | null = null
watch(q, () => {
  if (timer) clearTimeout(timer)
  timer = setTimeout(() => void load(), 300)
})

const fmtBaht = (n: number) => '฿' + (n ?? 0).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

function fmtDate(iso: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543}`
}

/** Expiry-driven coverage chip. ใกล้หมดอายุ = within 60 days — the renewal window. */
function coverage(iso: string | null): { label: string; cls: string } {
  if (!iso) return { label: '—', cls: 'bg-slate-100 text-slate-500' }
  const exp = new Date(iso)
  if (Number.isNaN(exp.getTime())) return { label: '—', cls: 'bg-slate-100 text-slate-500' }
  const today = new Date(); today.setHours(0, 0, 0, 0)
  const days = Math.round((exp.getTime() - today.getTime()) / 86_400_000)
  if (days < 0) return { label: 'หมดอายุ', cls: 'bg-rose-50 text-rose-700' }
  if (days <= 60) return { label: `ใกล้หมดอายุ (${days} วัน)`, cls: 'bg-amber-50 text-amber-700' }
  return { label: 'คุ้มครองอยู่', cls: 'bg-emerald-50 text-emerald-700' }
}

const totalPremium = computed(() => rows.value.reduce((s, r) => s + (r.annualPremium || 0), 0))

function openPolicy(id: string): void {
  const route = router.resolve({ name: 'portal-policy-view', params: { id } })
  window.open(route.href, '_blank', 'noopener')
}
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold text-slate-900">กรมธรรม์ของฉัน</h1>
        <p class="text-sm text-slate-500 mt-1">กรมธรรม์ที่คุณเป็นผู้ขาย — เรียงตามวันหมดอายุที่ใกล้ที่สุด</p>
      </div>
      <div class="relative w-full sm:w-auto">
        <i class="pi pi-search pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-400" />
        <input
          v-model="q"
          type="text"
          placeholder="ค้นหา เลขกรมธรรม์ / ผลิตภัณฑ์ / ลูกค้า"
          class="w-full sm:w-72 rounded-lg border border-slate-200 py-2 pl-9 pr-3 text-sm focus:border-brand-400 focus:outline-none"
          data-testid="policy-search"
        />
      </div>
    </header>

    <section class="card overflow-hidden">
      <div v-if="error" class="border-b border-rose-100 bg-rose-50 px-4 py-2 text-sm text-rose-700">{{ error }}</div>

      <div v-if="loading" class="px-4 py-10 text-center text-sm text-slate-400">
        <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลด…
      </div>

      <template v-else>
        <div class="flex items-center justify-between px-4 py-3 text-xs text-slate-500">
          <span>{{ rows.length }} กรมธรรม์</span>
          <span>เบี้ยรวมทั้งหมด <span class="font-medium text-slate-700">{{ fmtBaht(totalPremium) }}</span></span>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-400">
              <tr>
                <th class="px-4 py-2 text-left">เลขกรมธรรม์</th>
                <th class="px-4 py-2 text-left">ผลิตภัณฑ์</th>
                <th class="px-4 py-2 text-left">ลูกค้า</th>
                <th class="px-4 py-2 text-left">วันหมดอายุ</th>
                <th class="px-4 py-2 text-right">เบี้ยรวม</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="!rows.length">
                <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-400" data-testid="no-policies">
                  {{ q ? 'ไม่พบกรมธรรม์ที่ค้นหา' : 'ยังไม่มีกรมธรรม์ที่คุณเป็นผู้ขาย' }}
                </td>
              </tr>
              <tr
                v-for="p in rows"
                :key="p.id"
                class="cursor-pointer hover:bg-slate-50"
                :data-testid="`policy-${p.id}`"
                @click="openPolicy(p.id)"
              >
                <td class="px-4 py-2.5">
                  <span class="font-mono text-xs font-medium text-sky-700">{{ p.policyNo || '—' }}</span>
                </td>
                <td class="px-4 py-2.5 text-slate-700">{{ p.productName || '—' }}</td>
                <td class="px-4 py-2.5 text-slate-700">{{ p.customerName || '—' }}</td>
                <td class="px-4 py-2.5">
                  <div class="text-slate-700">{{ fmtDate(p.expiryDate) }}</div>
                  <span :class="['mt-0.5 inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium', coverage(p.expiryDate).cls]">
                    {{ coverage(p.expiryDate).label }}
                  </span>
                </td>
                <td class="px-4 py-2.5 text-right font-medium text-slate-900">{{ fmtBaht(p.annualPremium) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="rows.length >= 500" class="px-4 py-2 text-[11px] text-slate-400">
          แสดง 500 รายการแรก — ใช้ช่องค้นหาเพื่อจำกัดผลลัพธ์
        </p>
      </template>
    </section>
  </div>
</template>
