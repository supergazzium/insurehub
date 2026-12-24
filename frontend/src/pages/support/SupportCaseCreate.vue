<script setup lang="ts">
/**
 * สร้างเคสใหม่ — Phase 3 of docs/support-case-spec.md.
 *
 * Deliberately minimal: the customer may be a cold lead with no customer row
 * yet, and the product isn't known until an insurer quotes, so both are free
 * text. Everything else is optional and editable later on the case page.
 */
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import AgentPicker from '../../components/AgentPicker.vue'
import DateInput from '../../components/DateInput.vue'
import EntityPicker from '../../components/EntityPicker.vue'
import CustomerCreateModal from '../customers/CustomerCreateModal.vue'
import { fetchCustomerList, type CustomerListRow } from '../../api/customers'
import { splitCustomerQuery } from '../../utils/genderFromTitle'
import { createSupportCase, fetchAssignableUsers, type AssignableUser } from '../../api/supportCases'
import { fetchCarrierList, type CarrierListRow } from '../../api/carriers'
import { ApiError } from '../../api/client'

const router = useRouter()

const form = ref({
  customerId: '',
  customerName: '',
  customerPhone: '',
  customerEmail: '',
  agentId: '',
  ownerUserId: '',
  productNote: '',
  targetPremium: '' as string,
  requirements: '',
  nextAction: '',
  nextActionDue: '',
})

const carrierIds = ref<string[]>([])
const carriers = ref<CarrierListRow[]>([])
const owners = ref<AssignableUser[]>([])
const saving = ref(false)
const error = ref<string | null>(null)
const fieldErrors = ref<Record<string, string[]>>({})

onMounted(async () => {
  const [carrierRes, ownerRes] = await Promise.all([
    fetchCarrierList({ activeOnly: true, perPage: 100 }).catch(() => ({ data: [] as CarrierListRow[] })),
    fetchAssignableUsers().catch(() => ({ data: [] as AssignableUser[] })),
  ])
  carriers.value = carrierRes.data ?? []
  owners.value = ownerRes.data ?? []
})

// ── Customer picker ──────────────────────────────────────────────────────
// Typing a name is still allowed (a cold lead has no customer row yet), but
// picking an existing customer links the case so the policy handoff later
// doesn't have to re-create them.
const customerPicked = ref<CustomerListRow | null>(null)
const showCustomerCreate = ref(false)
const customerCreateInitial = ref<Record<string, string> | null>(null)

async function searchCustomers(q: string): Promise<CustomerListRow[]> {
  return (await fetchCustomerList({ q: q || undefined, perPage: 10 })).data
}

function labelOf(c: CustomerListRow): string {
  const person = `${c.firstName ?? ''} ${c.lastName ?? ''}`.trim()
  return person || c.juristicName || c.customerCode || '—'
}

function onCustomerPicked(row: CustomerListRow | null): void {
  customerPicked.value = row
  if (row) {
    form.value.customerName = labelOf(row)
    // Only fill blanks — never clobber what the user already typed.
    if (!form.value.customerPhone && row.phone) form.value.customerPhone = row.phone
    if (!form.value.customerEmail && row.email) form.value.customerEmail = row.email
    if (!form.value.agentId && row.assignedAgentId) form.value.agentId = row.assignedAgentId
  }
}

function openCustomerCreate(query: string): void {
  customerCreateInitial.value = splitCustomerQuery(query)
  showCustomerCreate.value = true
}

function onCustomerCreated(raw: Record<string, unknown>): void {
  showCustomerCreate.value = false
  const row = raw as unknown as CustomerListRow
  form.value.customerId = String(row.id ?? '')
  onCustomerPicked(row)
}

/** Carrier codes are opaque (AET, AIO, IND…) and there are 40 of them, so the
 *  picker matches the full Thai/English name too — same as the case page. */
const carrierSearch = ref('')

const filteredCarriers = computed(() => {
  const q = carrierSearch.value.trim().toLowerCase()
  const rows = carriers.value
  if (!q) {
    // Selected first, so the current set is obvious at a glance.
    return [...rows].sort((a, b) => {
      const aOn = carrierIds.value.includes(a.id) ? 0 : 1
      const bOn = carrierIds.value.includes(b.id) ? 0 : 1
      return aOn - bOn || a.code.localeCompare(b.code)
    })
  }
  return rows.filter((c) =>
    [c.code, c.name, c.nameEn, c.nicknameTh].some((v) => (v ?? '').toLowerCase().includes(q)),
  )
})

function toggleCarrier(id: string): void {
  carrierIds.value = carrierIds.value.includes(id)
    ? carrierIds.value.filter((x) => x !== id)
    : [...carrierIds.value, id]
}

const valid = computed(
  () => form.value.customerName.trim() !== '' && form.value.productNote.trim() !== '',
)

async function submit(): Promise<void> {
  if (!valid.value || saving.value) return
  saving.value = true
  error.value = null
  fieldErrors.value = {}
  try {
    // v-model on a number input gives a number; String() accepts either.
    const premium = String(form.value.targetPremium ?? '').trim()
    const res = await createSupportCase({
      customerId: form.value.customerId || null,
      customerName: form.value.customerName.trim(),
      customerPhone: form.value.customerPhone.trim() || null,
      customerEmail: form.value.customerEmail.trim() || null,
      agentId: form.value.agentId || null,
      ownerUserId: form.value.ownerUserId || null,
      productNote: form.value.productNote.trim(),
      targetPremium: premium === '' ? null : Number(premium),
      requirements: form.value.requirements.trim() || null,
      nextAction: form.value.nextAction.trim() || null,
      nextActionDue: form.value.nextActionDue || null,
      carrierIds: carrierIds.value.length ? carrierIds.value : undefined,
    })
    await router.push({ name: 'support-case-detail', params: { id: res.data.id } })
  } catch (e) {
    if (e instanceof ApiError && e.body?.errors) {
      fieldErrors.value = e.body.errors
    }
    error.value = e instanceof Error ? e.message : 'สร้างเคสไม่สำเร็จ'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="mx-auto max-w-3xl px-4 py-6">
    <div class="mb-4">
      <RouterLink
        :to="{ name: 'support-cases' }"
        class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"
      >
        <i class="pi pi-arrow-left text-xs" />
        กลับไปรายการเคส
      </RouterLink>
    </div>

    <header class="mb-5">
      <h1 class="text-xl font-semibold text-slate-800">เคสใหม่</h1>
      <p class="mt-1 text-sm text-slate-500">
        กรอกเฉพาะข้อมูลที่มี — แก้ไขเพิ่มเติมภายหลังได้ในหน้าเคส
      </p>
    </header>

    <div v-if="error" class="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
      {{ error }}
    </div>

    <form class="space-y-5" @submit.prevent="submit">
      <!-- Customer -->
      <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
        <h2 class="mb-3 text-xs font-medium uppercase tracking-wider text-slate-400">ลูกค้า</h2>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div class="sm:col-span-2">
            <label class="block text-xs font-medium text-slate-500">
              ลูกค้า <span class="text-rose-500">*</span>
            </label>
            <!-- Search existing customers, or type a name for a cold lead that
                 has no customer row yet. -->
            <EntityPicker
              v-model="form.customerId"
              :fetch="searchCustomers"
              :render-label="labelOf"
              :render-primary="(r: CustomerListRow) => r.customerCode ?? ''"
              :render-secondary="(r: CustomerListRow) => [r.phone, r.email].filter(Boolean).join(' · ')"
              placeholder="ค้นหาชื่อ / รหัส / เบอร์โทร"
              icon-class="pi-user"
              new-label="ลูกค้าใหม่"
              class="mt-1"
              @picked="(r) => onCustomerPicked(r as CustomerListRow | null)"
              @new-click="openCustomerCreate"
            />
            <div class="mt-1.5">
              <label class="block text-xs text-slate-400">
                ชื่อที่จะใช้ในเคส <span class="text-rose-500">*</span>
              </label>
              <input
                v-model="form.customerName"
                type="text"
                required
                placeholder="หรือพิมพ์ชื่อลูกค้าใหม่ที่ยังไม่มีในระบบ"
                class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
                data-testid="customer-name"
              />
              <p v-if="form.customerId" class="mt-1 text-xs text-emerald-600">
                <i class="pi pi-check-circle mr-0.5" />ผูกกับลูกค้าในระบบแล้ว — จะใช้ข้อมูลนี้ตอนสร้างกรมธรรม์
              </p>
              <p v-else class="mt-1 text-xs text-slate-400">
                ยังไม่ผูกกับลูกค้าในระบบ — สร้างลูกค้าได้ภายหลังตอนออกกรมธรรม์
              </p>
            </div>
            <p v-if="fieldErrors.customerName" class="mt-1 text-xs text-rose-600">
              {{ fieldErrors.customerName[0] }}
            </p>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-500">โทรศัพท์</label>
            <input
              v-model="form.customerPhone"
              type="tel"
              class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
            />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-500">อีเมล</label>
            <input
              v-model="form.customerEmail"
              type="email"
              class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
            />
            <p v-if="fieldErrors.customerEmail" class="mt-1 text-xs text-rose-600">
              {{ fieldErrors.customerEmail[0] }}
            </p>
          </div>
        </div>
      </section>

      <!-- What we're shopping for -->
      <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
        <h2 class="mb-3 text-xs font-medium uppercase tracking-wider text-slate-400">สิ่งที่ต้องการขอราคา</h2>
        <div class="space-y-3">
          <div>
            <label class="block text-xs font-medium text-slate-500">
              แบบประกันที่ต้องการ <span class="text-rose-500">*</span>
            </label>
            <input
              v-model="form.productNote"
              type="text"
              required
              placeholder="เช่น ประกันชีวิตตลอดชีพ ทุน 1 ล้าน"
              class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
              data-testid="product-note"
            />
            <p class="mt-1 text-xs text-slate-400">
              ยังไม่ต้องระบุผลิตภัณฑ์ที่แน่นอน — เลือกได้หลังบริษัทประกันเสนอราคา
            </p>
          </div>
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
              <label class="block text-xs font-medium text-slate-500">เบี้ยเป้าหมาย (บาท/ปี)</label>
              <input
                v-model="form.targetPremium"
                type="number"
                min="0"
                step="0.01"
                class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
              />
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-500">ตัวแทนผู้ขาย</label>
              <AgentPicker v-model="form.agentId" placeholder="ค้นหาตัวแทน…" class="mt-1" />
            </div>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-500">ความต้องการเพิ่มเติม</label>
            <textarea
              v-model="form.requirements"
              rows="3"
              placeholder="รายละเอียดที่จะแจ้งบริษัทประกัน เช่น อายุ อาชีพ ประวัติสุขภาพ"
              class="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
            />
          </div>
        </div>
      </section>

      <!-- Insurers to shop -->
      <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
        <h2 class="mb-1 text-xs font-medium uppercase tracking-wider text-slate-400">บริษัทประกันที่จะขอราคา</h2>
        <p class="mb-3 text-xs text-slate-400">เลือกเฉพาะบริษัทที่จะส่งอีเมล — เพิ่ม/ลดภายหลังได้</p>
        <template v-if="carriers.length">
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
          <div class="max-h-64 space-y-1 overflow-y-auto" data-testid="carrier-picker">
            <button
              v-for="c in filteredCarriers"
              :key="c.id"
              type="button"
              :title="c.name"
              :class="['flex w-full items-center gap-2 rounded-lg border px-3 py-1.5 text-left text-sm transition',
                carrierIds.includes(c.id)
                  ? 'border-brand-500 bg-brand-50'
                  : 'border-slate-200 bg-white hover:bg-slate-50']"
              :data-testid="`pick-carrier-${c.code}`"
              @click="toggleCarrier(c.id)"
            >
              <i v-if="carrierIds.includes(c.id)" class="pi pi-check-circle text-[11px] text-brand-600" />
              <span v-else class="h-3 w-3 rounded-full border border-slate-300" />
              <span class="w-12 shrink-0 font-mono text-xs text-slate-500">{{ c.code }}</span>
              <span class="min-w-0 flex-1 truncate text-slate-800">{{ c.name }}</span>
            </button>
            <p v-if="!filteredCarriers.length" class="py-3 text-center text-xs text-slate-400">
              ไม่พบบริษัทที่ค้นหา
            </p>
          </div>
        </template>
        <p v-else class="text-sm text-slate-400">ยังไม่มีบริษัทประกันในระบบ</p>
      </section>

      <!-- Ownership + next action -->
      <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
        <h2 class="mb-3 text-xs font-medium uppercase tracking-wider text-slate-400">การมอบหมาย</h2>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-medium text-slate-500">ผู้รับผิดชอบ</label>
            <select
              v-model="form.ownerUserId"
              class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
              data-testid="owner-select"
            >
              <option value="">— มอบหมายภายหลัง —</option>
              <option v-for="o in owners" :key="o.id" :value="o.id">{{ o.name }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-500">กำหนดงานถัดไป</label>
            <DateInput v-model="form.nextActionDue" class="mt-1 w-full" />
          </div>
          <div class="sm:col-span-2">
            <label class="block text-xs font-medium text-slate-500">งานถัดไป</label>
            <input
              v-model="form.nextAction"
              type="text"
              placeholder="เช่น ส่งอีเมลขอใบเสนอราคา"
              class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
            />
          </div>
        </div>
      </section>

      <CustomerCreateModal
        :open="showCustomerCreate"
        :initial="customerCreateInitial"
        @close="showCustomerCreate = false"
        @created="onCustomerCreated"
      />

      <div class="flex justify-end gap-2">
        <RouterLink
          :to="{ name: 'support-cases' }"
          class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-50"
        >ยกเลิก</RouterLink>
        <button
          type="submit"
          :disabled="!valid || saving"
          class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
          data-testid="submit-case"
        >
          <i v-if="saving" class="pi pi-spin pi-spinner mr-1 text-xs" />
          สร้างเคส
        </button>
      </div>
    </form>
  </div>
</template>
