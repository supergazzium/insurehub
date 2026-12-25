<script setup lang="ts">
/**
 * เคสขอใบเสนอราคาของฉัน — the agent-portal view.
 *
 * Phase 6 of docs/support-case-spec.md. Read-only except for two things an
 * agent genuinely owns: opening a case, and reporting the customer's decision
 * once staff have sent the quotation.
 */
import { ref, computed, onMounted, nextTick } from 'vue'
import {
  fetchMyCases,
  createMyCase,
  uploadMyCaseDocument,
  reportOutcome,
  fetchMyCaseAttachments,
  downloadMyCaseAttachment,
  STATUS_LABELS,
  STATUS_BADGE,
  STATUS_DOT,
  LOST_REASON_LABELS,
  INSURER_STATE_LABELS,
  searchMyCustomers,
  createMyCustomer,
  customerLabel,
  type SupportCaseRow,
  type PortalCaseAttachment,
  type LostReason,
  type PickerCustomer,
} from '../../api/supportCases'
import { ApiError } from '../../api/client'
import EntityPicker from '../../components/EntityPicker.vue'

const rows = ref<SupportCaseRow[]>([])
const loading = ref(true)
const busy = ref(false)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    rows.value = (await fetchMyCases({ perPage: 50 })).data
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

onMounted(load)

function errMessage(e: unknown, fallback: string): string {
  if (e instanceof ApiError && e.body?.errors) {
    const first = Object.values(e.body.errors)[0]
    if (Array.isArray(first) && first.length) return first[0]
  }
  return e instanceof Error ? e.message : fallback
}

// ── New case ─────────────────────────────────────────────────────────────
const showNew = ref(false)
const newFiles = ref<File[]>([])
const newPanel = ref<HTMLElement | null>(null)
const form = ref({
  customerId: '',
  customerName: '',
  customerPhone: '',
  customerEmail: '',
  productNote: '',
  targetPremium: '',
  requirements: '',
})

function openNew(): void {
  form.value = {
    customerId: '',
    customerName: '',
    customerPhone: '',
    customerEmail: '',
    productNote: '',
    targetPremium: '',
    requirements: '',
  }
  error.value = null
  showNew.value = true
  void nextTick(() => newPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}

// ── Customer picker — the SAME form as staff, but only this agent's book.
// Typing a name is still allowed for a brand-new lead.
const customerCreating = ref(false)

async function searchCustomers(q: string): Promise<PickerCustomer[]> {
  return (await searchMyCustomers(q)).data
}

function onCustomerPicked(row: PickerCustomer | null): void {
  if (!row) return
  form.value.customerName = customerLabel(row)
  if (!form.value.customerPhone && row.phone) form.value.customerPhone = row.phone
  if (!form.value.customerEmail && row.email) form.value.customerEmail = row.email
}

/** Quick-add from the picker: name + contact only, assigned to this agent. */
async function quickCreateCustomer(query: string): Promise<void> {
  const name = (query || form.value.customerName).trim()
  if (!name) {
    error.value = 'กรอกชื่อลูกค้าก่อนจึงจะเพิ่มได้'
    return
  }
  const [first, ...rest] = name.split(/\s+/)
  customerCreating.value = true
  error.value = null
  try {
    const row = (await createMyCustomer({
      firstName: first,
      lastName: rest.join(' ') || null,
      phone: form.value.customerPhone.trim() || null,
      email: form.value.customerEmail.trim() || null,
    })).data
    form.value.customerId = row.id
    onCustomerPicked(row)
  } catch (e) {
    error.value = errMessage(e, 'เพิ่มลูกค้าไม่สำเร็จ')
  } finally {
    customerCreating.value = false
  }
}

const newValid = computed(
  () => form.value.customerName.trim() !== '' && form.value.productNote.trim() !== '',
)

function onNewFiles(e: Event): void {
  const input = e.target as HTMLInputElement
  newFiles.value = [...newFiles.value, ...Array.from(input.files ?? [])]
  input.value = ''
}
function removeNewFile(i: number): void {
  newFiles.value = newFiles.value.filter((_, idx) => idx !== i)
}

async function submitNew(): Promise<void> {
  if (!newValid.value) return
  busy.value = true
  error.value = null
  try {
    // v-model on a number input gives a number; String() accepts either.
    const premium = String(form.value.targetPremium ?? '').trim()
    const created = await createMyCase({
      customerId: form.value.customerId || null,
      customerName: form.value.customerName.trim(),
      customerPhone: form.value.customerPhone.trim() || null,
      customerEmail: form.value.customerEmail.trim() || null,
      productNote: form.value.productNote.trim(),
      targetPremium: premium === '' ? null : Number(premium),
      requirements: form.value.requirements.trim() || null,
    })
    // Upload any files the agent attached, now that the case exists. A failed
    // upload must not lose the case, so failures are swallowed with a note.
    const newCaseId = created.data.id
    if (newCaseId && newFiles.value.length) {
      for (const f of newFiles.value) {
        try { await uploadMyCaseDocument(newCaseId, f) } catch { /* keep going */ }
      }
    }
    newFiles.value = []
    showNew.value = false
    await load()
  } catch (e) {
    error.value = errMessage(e, 'เปิดเคสไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Expanded row: attachments + outcome ──────────────────────────────────
const openId = ref<string | null>(null)
const attachments = ref<Record<string, PortalCaseAttachment[]>>({})

async function toggleRow(row: SupportCaseRow): Promise<void> {
  if (openId.value === row.id) {
    openId.value = null
    return
  }
  openId.value = row.id
  if (attachments.value[row.id] === undefined) {
    try {
      attachments.value = {
        ...attachments.value,
        [row.id]: (await fetchMyCaseAttachments(row.id)).data,
      }
    } catch {
      attachments.value = { ...attachments.value, [row.id]: [] }
    }
  }
}

async function download(caseId: string, a: PortalCaseAttachment): Promise<void> {
  try {
    await downloadMyCaseAttachment(caseId, a.id, a.name)
  } catch (e) {
    error.value = errMessage(e, 'ดาวน์โหลดไม่สำเร็จ')
  }
}

// ── Report the outcome ───────────────────────────────────────────────────
const showOutcome = ref(false)
const outcomePanel = ref<HTMLElement | null>(null)
const outcomeCase = ref<SupportCaseRow | null>(null)
const outcome = ref<'won' | 'lost'>('won')
const lostReason = ref<LostReason | ''>('')
const outcomeNote = ref('')
const wonCarrierId = ref('')

function openOutcome(row: SupportCaseRow, which: 'won' | 'lost'): void {
  outcomeCase.value = row
  outcome.value = which
  lostReason.value = ''
  outcomeNote.value = ''
  wonCarrierId.value = ''
  error.value = null
  showOutcome.value = true
  void nextTick(() => outcomePanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}

const outcomeValid = computed(() => {
  if (outcome.value === 'lost') return lostReason.value !== ''
  return true
})

async function submitOutcome(): Promise<void> {
  if (!outcomeCase.value || !outcomeValid.value) return
  busy.value = true
  error.value = null
  try {
    await reportOutcome(outcomeCase.value.id, {
      outcome: outcome.value,
      lostReason: outcome.value === 'lost' ? (lostReason.value as LostReason) : null,
      note: outcomeNote.value.trim() || null,
      wonCarrierId: outcome.value === 'won' ? wonCarrierId.value || null : null,
    })
    showOutcome.value = false
    await load()
  } catch (e) {
    error.value = errMessage(e, 'แจ้งผลไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Helpers ──────────────────────────────────────────────────────────────
function fmtBaht(n: number | null): string {
  return n === null ? '—' : '฿' + n.toLocaleString('th-TH')
}

function fmtDate(iso: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543}`
}

function fmtBytes(n: number | null): string {
  if (n === null || n === 0) return ''
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(0)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}
</script>

<template>
  <div class="mx-auto max-w-5xl px-4 py-6">
    <header class="mb-5 flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-xl font-semibold text-slate-800">เคสขอใบเสนอราคาของฉัน</h1>
        <p class="mt-1 text-sm text-slate-500">
          ส่งเรื่องให้ทีมงานขอใบเสนอราคาจากบริษัทประกัน และแจ้งผลเมื่อลูกค้าตัดสินใจ
        </p>
      </div>
      <button
        type="button"
        class="rounded-lg bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700"
        data-testid="portal-new-case"
        @click="openNew"
      >
        <i class="pi pi-plus mr-1 text-xs" />
        เปิดเคสใหม่
      </button>
    </header>

    <div v-if="error" class="mb-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
      {{ error }}
    </div>

    <!-- ── New case: in-page form (was a modal overlay) ─────────────── -->
    <section
      v-if="showNew"
      ref="newPanel"
      class="mb-4 rounded-xl border-2 border-brand-200 bg-white p-4 shadow-sm"
      data-testid="new-case-panel"
    >
      <div>
        <div class="mb-1 flex items-center justify-between">
          <h3 class="text-sm font-semibold text-slate-800">เปิดเคสใหม่</h3>
          <button
            type="button"
            class="text-xs text-slate-500 hover:text-slate-700"
            @click="showNew = false"
          ><i class="pi pi-times text-[10px]" /> ยกเลิก</button>
        </div>
        <p class="mt-0.5 text-xs text-slate-500">
          ทีมงานจะติดต่อบริษัทประกันขอใบเสนอราคาให้
        </p>

        <label class="mt-4 block text-xs font-medium text-slate-500">
          ลูกค้า <span class="text-rose-500">*</span>
        </label>
        <!-- Searches only THIS agent's customers; the staff form is identical
             but searches the whole book. -->
        <EntityPicker
          v-model="form.customerId"
          :fetch="searchCustomers"
          :render-label="customerLabel"
          :render-primary="(r: PickerCustomer) => r.customerCode ?? ''"
          :render-secondary="(r: PickerCustomer) => [r.phone, r.email].filter(Boolean).join(' · ')"
          placeholder="ค้นหาลูกค้าของฉัน (ชื่อ / รหัส / เบอร์โทร)"
          icon-class="pi-user"
          class="mt-1"
          @picked="(r) => onCustomerPicked(r as PickerCustomer | null)"
        />
        <div class="mt-1.5">
          <label class="block text-xs text-slate-400">
            ชื่อที่จะใช้ในเคส <span class="text-rose-500">*</span>
          </label>
          <input
            v-model="form.customerName"
            type="text"
            placeholder="หรือพิมพ์ชื่อลูกค้าใหม่"
            class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
            data-testid="portal-customer-name"
          />
          <div class="mt-1 flex items-center gap-3">
            <p v-if="form.customerId" class="text-xs text-emerald-600">
              <i class="pi pi-check-circle mr-0.5" />ผูกกับลูกค้าของฉันแล้ว
            </p>
            <button
              v-else-if="form.customerName.trim()"
              type="button"
              :disabled="customerCreating"
              class="text-xs text-brand-600 hover:underline disabled:opacity-50"
              data-testid="portal-quick-customer"
              @click="quickCreateCustomer('')"
            >
              <i v-if="customerCreating" class="pi pi-spin pi-spinner mr-0.5 text-[10px]" />
              <i v-else class="pi pi-user-plus mr-0.5 text-[10px]" />
              เพิ่ม "{{ form.customerName.trim() }}" เป็นลูกค้าของฉัน
            </button>
            <p v-else class="text-xs text-slate-400">เลือกจากรายชื่อ หรือพิมพ์ชื่อลูกค้าใหม่</p>
          </div>
        </div>

        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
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
          </div>
        </div>

        <label class="mt-3 block text-xs font-medium text-slate-500">
          แบบประกันที่ลูกค้าต้องการ <span class="text-rose-500">*</span>
        </label>
        <input
          v-model="form.productNote"
          type="text"
          placeholder="เช่น ประกันชีวิตตลอดชีพ ทุน 1 ล้าน"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
          data-testid="portal-product-note"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">เบี้ยเป้าหมาย (บาท/ปี)</label>
        <input
          v-model="form.targetPremium"
          type="number"
          min="0"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">รายละเอียดเพิ่มเติม</label>
        <textarea
          v-model="form.requirements"
          rows="3"
          placeholder="อายุ อาชีพ ประวัติสุขภาพ หรือเงื่อนไขที่ลูกค้าต้องการ"
          class="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">ไฟล์แนบ (รูปภาพ / PDF)</label>
        <label class="mt-1 flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-slate-300 px-3 py-2 text-sm text-slate-500 hover:border-brand-400">
          <i class="pi pi-paperclip text-xs" />
          <span>เลือกไฟล์ — บัตรประชาชน รูปรถ เล่มทะเบียน ฯลฯ</span>
          <input type="file" accept="image/*,application/pdf" multiple class="hidden" @change="onNewFiles" />
        </label>
        <ul v-if="newFiles.length" class="mt-2 space-y-1">
          <li v-for="(f, i) in newFiles" :key="i" class="flex items-center justify-between rounded bg-slate-50 px-2 py-1 text-xs text-slate-600">
            <span class="truncate">{{ f.name }}</span>
            <button type="button" class="text-slate-400 hover:text-rose-600" @click="removeNewFile(i)"><i class="pi pi-times text-[10px]" /></button>
          </li>
        </ul>

        <div class="mt-3 flex justify-end">
          <button
            type="button"
            :disabled="busy || !newValid"
            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
            data-testid="portal-submit-case"
            @click="submitNew"
          >
            <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-xs" />
            เปิดเคส
          </button>
        </div>
      </div>
    </section>
    <div v-if="loading" class="rounded-xl border border-slate-200 bg-white p-10 text-center text-slate-400">
      <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลด…
    </div>

    <p v-else-if="!rows.length" class="rounded-xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-400">
      ยังไม่มีเคส — กด "เปิดเคสใหม่" เพื่อส่งเรื่องให้ทีมงาน
    </p>

    <ul v-else class="space-y-3">
      <li
        v-for="row in rows"
        :key="row.id"
        class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"
      >
        <button
          type="button"
          class="flex w-full flex-wrap items-center gap-3 px-4 py-3 text-left hover:bg-slate-50"
          :data-testid="`portal-case-${row.caseNo}`"
          @click="toggleRow(row)"
        >
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-baseline gap-2">
              <span class="font-medium text-slate-800">{{ row.customerName }}</span>
              <span class="text-xs text-slate-400">{{ row.caseNo }}</span>
            </div>
            <div class="truncate text-sm text-slate-500">{{ row.productNote }}</div>
          </div>
          <span :class="['inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs ring-1', STATUS_BADGE[row.status]]">
            <span :class="['h-1.5 w-1.5 rounded-full', STATUS_DOT[row.status]]" />
            {{ row.statusLabel || STATUS_LABELS[row.status] }}
          </span>
          <i :class="['pi text-xs text-slate-400', openId === row.id ? 'pi-chevron-up' : 'pi-chevron-down']" />
        </button>

        <div v-if="openId === row.id" class="border-t border-slate-100 px-4 py-3">
          <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            <div>
              <dt class="text-xs text-slate-400">เบี้ยเป้าหมาย</dt>
              <dd class="text-slate-800">{{ fmtBaht(row.targetPremium) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-slate-400">ผู้ดูแลเคส</dt>
              <dd class="text-slate-800">{{ row.ownerName ?? 'รอมอบหมาย' }}</dd>
            </div>
            <div>
              <dt class="text-xs text-slate-400">เปิดเคสเมื่อ</dt>
              <dd class="text-slate-800">{{ fmtDate(row.createdAt) }}</dd>
            </div>
            <div v-if="row.status === 'lost' && row.lostReason">
              <dt class="text-xs text-slate-400">เหตุผล</dt>
              <dd class="text-slate-800">{{ LOST_REASON_LABELS[row.lostReason] }}</dd>
            </div>
          </dl>

          <div v-if="row.insurers?.length" class="mt-3">
            <div class="mb-1 text-xs text-slate-400">บริษัทที่ขอราคา</div>
            <div class="flex flex-wrap gap-2">
              <span
                v-for="ins in row.insurers"
                :key="ins.id"
                class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600"
              >
                {{ ins.carrierCode }} · {{ INSURER_STATE_LABELS[ins.state] }}
              </span>
            </div>
          </div>

          <!-- The quotation PDFs staff forwarded. Downloadable so the agent
               can pass them to the customer over LINE/WhatsApp. -->
          <div v-if="(attachments[row.id] ?? []).length" class="mt-3">
            <div class="mb-1 text-xs text-slate-400">ใบเสนอราคา</div>
            <div class="flex flex-wrap gap-2">
              <button
                v-for="a in attachments[row.id]"
                :key="a.id"
                type="button"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-700 hover:bg-slate-50"
                :data-testid="`portal-file-${a.id}`"
                @click="download(row.id, a)"
              >
                <i class="pi pi-file-pdf text-rose-500" />
                <span class="max-w-[14rem] truncate">{{ a.name }}</span>
                <span class="text-slate-400">{{ fmtBytes(a.sizeBytes) }}</span>
              </button>
            </div>
          </div>

          <!-- Step 7: the agent reports the customer's decision. -->
          <div v-if="row.status === 'sent_to_agent'" class="mt-4 flex flex-wrap gap-2">
            <button
              type="button"
              class="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-medium text-white hover:bg-emerald-700"
              :data-testid="`portal-won-${row.caseNo}`"
              @click="openOutcome(row, 'won')"
            >
              <i class="pi pi-check mr-1 text-xs" />
              ลูกค้าตัดสินใจทำ
            </button>
            <button
              type="button"
              class="rounded-lg bg-white px-3 py-2 text-sm text-rose-700 ring-1 ring-rose-200 hover:bg-rose-50"
              :data-testid="`portal-lost-${row.caseNo}`"
              @click="openOutcome(row, 'lost')"
            >
              <i class="pi pi-times mr-1 text-xs" />
              ลูกค้าปฏิเสธ
            </button>
          </div>
          <p v-else-if="row.status === 'won'" class="mt-4 text-sm text-emerald-700">
            <i class="pi pi-check-circle mr-1" />แจ้งผลแล้ว — ทีมงานกำลังออกกรมธรรม์
          </p>
        </div>
      </li>
    </ul>


    <!-- ── Outcome: in-page form (was a modal overlay) ──────────────── -->
    <section
      v-if="showOutcome && outcomeCase"
      ref="outcomePanel"
      class="mt-4 rounded-xl border-2 border-brand-200 bg-white p-4 shadow-sm"
      data-testid="outcome-panel"
    >
      <div>
        <div class="mb-1 flex items-center justify-between">
          <h3 class="text-sm font-semibold text-slate-800">
            {{ outcome === 'won' ? 'ลูกค้าตัดสินใจทำ' : 'ลูกค้าปฏิเสธ' }}
          </h3>
          <button
            type="button"
            class="text-xs text-slate-500 hover:text-slate-700"
            @click="showOutcome = false"
          ><i class="pi pi-times text-[10px]" /> ยกเลิก</button>
        </div>
        <p class="mt-0.5 text-xs text-slate-500">{{ outcomeCase.customerName }} · {{ outcomeCase.caseNo }}</p>

        <template v-if="outcome === 'won'">
          <label class="mt-4 block text-xs font-medium text-slate-500">บริษัทที่ลูกค้าเลือก</label>
          <select
            v-model="wonCarrierId"
            class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
          >
            <option value="">— ยังไม่ระบุ —</option>
            <option v-for="ins in outcomeCase.insurers ?? []" :key="ins.id" :value="ins.carrierId">
              {{ ins.carrierCode }} — {{ ins.carrierName }}
            </option>
          </select>
        </template>

        <template v-else>
          <label class="mt-4 block text-xs font-medium text-slate-500">
            เหตุผล <span class="text-rose-500">*</span>
          </label>
          <select
            v-model="lostReason"
            class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
            data-testid="portal-lost-reason"
          >
            <option value="">— เลือกเหตุผล —</option>
            <option v-for="(label, key) in LOST_REASON_LABELS" :key="key" :value="key">{{ label }}</option>
          </select>
        </template>

        <label class="mt-3 block text-xs font-medium text-slate-500">หมายเหตุ</label>
        <textarea
          v-model="outcomeNote"
          rows="2"
          class="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <div class="mt-3 flex justify-end">
          <button
            type="button"
            :disabled="busy || !outcomeValid"
            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
            data-testid="portal-submit-outcome"
            @click="submitOutcome"
          >
            <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-xs" />
            ยืนยัน
          </button>
        </div>
      </div>
    </section>
  </div>
</template>
