<script setup lang="ts">
/**
 * Case mail — request quotations, read replies, forward the PDF.
 *
 * Phase 4 of docs/support-case-spec.md, restyled in-page: the composers are
 * sections inside this panel rather than modal overlays, matching the
 * inline-card pattern used on the agent/policy pages.
 */
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import {
  fetchCaseMail,
  requestQuote,
  forwardQuote,
  uploadMailAttachment,
  downloadCaseAttachment,
  type CaseMailThread,
  type CaseMailAttachment,
  type SupportCaseRow,
  type SupportCaseInsurerRow,
  type ZohoAttachmentRef,
} from '../../api/supportCases'
import { ApiError } from '../../api/client'

const props = defineProps<{ caseRow: SupportCaseRow }>()
const emit = defineEmits<{ (e: 'case-updated', row: SupportCaseRow): void }>()

const threads = ref<CaseMailThread[]>([])
const loading = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)

async function loadMail(): Promise<void> {
  loading.value = true
  try {
    threads.value = (await fetchCaseMail(props.caseRow.id)).data
  } catch {
    threads.value = []
  } finally {
    loading.value = false
  }
}

onMounted(loadMail)
watch(() => props.caseRow.id, loadMail)

function errMessage(e: unknown, fallback: string): string {
  if (e instanceof ApiError && e.body?.errors) {
    const first = Object.values(e.body.errors)[0]
    if (Array.isArray(first) && first.length) return first[0]
  }
  return e instanceof Error ? e.message : fallback
}

// ── Ask an insurer ───────────────────────────────────────────────────────
const showAsk = ref(false)
const askInsurer = ref<SupportCaseInsurerRow | null>(null)
const askForm = ref({ to: '', cc: '', subject: '', body: '' })
const askFiles = ref<ZohoAttachmentRef[]>([])
const uploading = ref(false)
const askPanel = ref<HTMLElement | null>(null)

function openAsk(insurer: SupportCaseInsurerRow): void {
  askInsurer.value = insurer
  askFiles.value = []
  error.value = null
  const c = props.caseRow
  askForm.value = {
    to: '',
    cc: '',
    subject: `ขอใบเสนอราคา — ${c.customerName} (${c.caseNo})`,
    body:
      `<p>เรียน ทีมงาน ${insurer.carrierName}</p>` +
      `<p>รบกวนขอใบเสนอราคาสำหรับลูกค้าดังนี้</p>` +
      `<ul>` +
      `<li>ชื่อลูกค้า: ${c.customerName}</li>` +
      `<li>แบบประกันที่ต้องการ: ${c.productNote}</li>` +
      (c.targetPremium !== null ? `<li>เบี้ยเป้าหมาย: ${c.targetPremium.toLocaleString('th-TH')} บาท/ปี</li>` : '') +
      `</ul>` +
      (c.requirements ? `<p>${c.requirements.replace(/\n/g, '<br>')}</p>` : '') +
      `<p>ขอบคุณครับ/ค่ะ</p>`,
  }
  showAsk.value = true
  void nextTick(() => askPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}

async function onPickFile(e: Event): Promise<void> {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  uploading.value = true
  error.value = null
  try {
    askFiles.value = [...askFiles.value, await uploadMailAttachment(file)]
  } catch (e2) {
    error.value = errMessage(e2, 'อัปโหลดไฟล์ไม่สำเร็จ')
  } finally {
    uploading.value = false
  }
}

const askValid = computed(
  () => askForm.value.to.trim() !== '' && askForm.value.subject.trim() !== '',
)

async function submitAsk(): Promise<void> {
  if (!askInsurer.value || !askValid.value) return
  busy.value = true
  error.value = null
  try {
    const res = await requestQuote(props.caseRow.id, askInsurer.value.id, {
      to: askForm.value.to.trim(),
      cc: askForm.value.cc.trim() || null,
      subject: askForm.value.subject.trim(),
      body: askForm.value.body,
      attachments: askFiles.value.length ? askFiles.value : undefined,
    })
    emit('case-updated', res.data)
    showAsk.value = false
    await loadMail()
  } catch (e) {
    error.value = errMessage(e, 'ส่งอีเมลไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Forward a quotation ──────────────────────────────────────────────────
const showForward = ref(false)
const forwardForm = ref({ to: '', cc: '', subject: '', body: '' })
const forwardIds = ref<string[]>([])
const forwardPanel = ref<HTMLElement | null>(null)

/** Every stored inbound file across all threads — what we can forward. */
const forwardable = computed(() => {
  const out: Array<CaseMailAttachment & { carrierCode: string | null }> = []
  for (const t of threads.value) {
    for (const m of t.messages) {
      if (m.direction !== 'inbound') continue
      for (const a of m.attachments) {
        if (a.available) out.push({ ...a, carrierCode: t.carrierCode })
      }
    }
  }
  return out
})

function openForward(preselect?: string): void {
  const c = props.caseRow
  forwardIds.value = preselect ? [preselect] : []
  error.value = null
  forwardForm.value = {
    to: c.customerEmail ?? '',
    cc: '',
    subject: `ใบเสนอราคา — ${c.customerName} (${c.caseNo})`,
    body:
      `<p>เรียน คุณ${c.agentName ?? 'ตัวแทน'}</p>` +
      `<p>ขอส่งใบเสนอราคาสำหรับลูกค้า ${c.customerName} ตามไฟล์แนบ</p>` +
      `<p>รบกวนแจ้งผลการตัดสินใจของลูกค้าด้วยครับ/ค่ะ</p>`,
  }
  showForward.value = true
  void nextTick(() => forwardPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}

function toggleForwardId(id: string): void {
  forwardIds.value = forwardIds.value.includes(id)
    ? forwardIds.value.filter((x) => x !== id)
    : [...forwardIds.value, id]
}

const forwardValid = computed(
  () => forwardForm.value.to.trim() !== '' && forwardIds.value.length > 0,
)

async function submitForward(): Promise<void> {
  if (!forwardValid.value) return
  busy.value = true
  error.value = null
  try {
    const res = await forwardQuote(props.caseRow.id, {
      to: forwardForm.value.to.trim(),
      cc: forwardForm.value.cc.trim() || null,
      subject: forwardForm.value.subject.trim(),
      body: forwardForm.value.body,
      attachmentIds: forwardIds.value,
    })
    emit('case-updated', res.data)
    showForward.value = false
    await loadMail()
  } catch (e) {
    error.value = errMessage(e, 'ส่งต่อไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Helpers ──────────────────────────────────────────────────────────────
async function openAttachment(a: CaseMailAttachment): Promise<void> {
  try {
    await downloadCaseAttachment(props.caseRow.id, a.id, a.name, 'open')
  } catch (e) {
    error.value = errMessage(e, 'เปิดไฟล์ไม่สำเร็จ')
  }
}

function fmtBytes(n: number | null): string {
  if (n === null || n === 0) return ''
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(0)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}

function fmtWhen(iso: string | null): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const pad = (x: number) => String(x).padStart(2, '0')
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543} ${pad(d.getHours())}:${pad(d.getMinutes())}`
}

/** Strip HTML to a short preview — the body is stored as HTML. */
function preview(html: string): string {
  const text = html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()
  return text.length > 180 ? text.slice(0, 180) + '…' : text
}

const canForward = computed(() => forwardable.value.length > 0)
</script>

<template>
  <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
      <h2 class="text-sm font-semibold text-slate-800">อีเมลขอใบเสนอราคา</h2>
      <button
        v-if="canForward"
        type="button"
        class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-700"
        data-testid="open-forward"
        @click="openForward()"
      >
        <i class="pi pi-send mr-1 text-[10px]" />
        ส่งต่อใบเสนอราคา
      </button>
    </header>

    <div v-if="error" class="border-b border-rose-100 bg-rose-50 px-4 py-2 text-sm text-rose-700">
      {{ error }}
    </div>

    <!-- Per-insurer rows: ask, or see where the reply stands. -->
    <ul class="divide-y divide-slate-100">
      <li
        v-for="ins in caseRow.insurers ?? []"
        :key="ins.id"
        class="flex flex-wrap items-center gap-2 px-4 py-3"
      >
        <div class="min-w-0 flex-1">
          <span class="font-medium text-slate-800">{{ ins.carrierCode }}</span>
          <span class="ml-1 text-xs text-slate-400">{{ ins.carrierName }}</span>
        </div>
        <button
          type="button"
          :disabled="busy"
          class="rounded-lg bg-white px-3 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
          :data-testid="`ask-${ins.carrierCode}`"
          @click="openAsk(ins)"
        >
          <i class="pi pi-envelope mr-1 text-[10px]" />
          {{ ins.askedAt ? 'ส่งอีเมลอีกครั้ง' : 'ส่งอีเมลขอราคา' }}
        </button>
      </li>
      <li v-if="!(caseRow.insurers ?? []).length" class="px-4 py-6 text-center text-sm text-slate-400">
        ยังไม่ได้เลือกบริษัทประกัน — แก้ไขได้ในหน้าเคส
      </li>
    </ul>

    <!-- Threads -->
    <div class="border-t border-slate-100">
      <div v-if="loading" class="px-4 py-6 text-center text-sm text-slate-400">
        <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลดอีเมล…
      </div>
      <template v-else>
        <article
          v-for="t in threads"
          :key="t.id"
          class="border-b border-slate-100 last:border-b-0"
        >
          <header class="flex flex-wrap items-baseline gap-2 bg-slate-50/60 px-4 py-2">
            <span v-if="t.carrierCode" class="rounded bg-slate-200 px-1.5 py-0.5 text-xs text-slate-700">
              {{ t.carrierCode }}
            </span>
            <span class="min-w-0 flex-1 truncate text-xs text-slate-600">{{ t.subject }}</span>
            <span class="text-xs text-slate-400">{{ fmtWhen(t.lastMessageAt) }}</span>
          </header>

          <ul class="divide-y divide-slate-50">
            <li v-for="m in t.messages" :key="m.id" class="px-4 py-2.5">
              <div class="flex flex-wrap items-baseline gap-2">
                <span
                  :class="['rounded px-1.5 py-0.5 text-[10px]',
                    m.direction === 'inbound' ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700']"
                >{{ m.direction === 'inbound' ? 'ได้รับ' : 'ส่งออก' }}</span>
                <span class="min-w-0 flex-1 truncate text-xs text-slate-500">
                  {{ m.direction === 'inbound' ? m.fromAddress : m.toAddresses }}
                </span>
                <span class="text-xs text-slate-400">{{ fmtWhen(m.sentAt ?? m.receivedAt) }}</span>
              </div>

              <p v-if="m.status === 'failed'" class="mt-1 text-xs text-rose-600">
                <i class="pi pi-exclamation-triangle mr-1" />ส่งไม่สำเร็จ{{ m.error ? `: ${m.error}` : '' }}
              </p>
              <p class="mt-1 text-sm text-slate-600">{{ preview(m.content) }}</p>

              <!-- Attachments: the insurer's PDF is the deliverable. -->
              <div v-if="m.attachments.length" class="mt-2 flex flex-wrap gap-2">
                <template v-for="a in m.attachments" :key="a.id">
                  <button
                    v-if="a.available"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-700 hover:bg-slate-50"
                    :data-testid="`attachment-${a.id}`"
                    @click="openAttachment(a)"
                  >
                    <i class="pi pi-file-pdf text-rose-500" />
                    <span class="max-w-[14rem] truncate">{{ a.name }}</span>
                    <span class="text-slate-400">{{ fmtBytes(a.sizeBytes) }}</span>
                  </button>
                  <span
                    v-else
                    class="inline-flex items-center gap-1.5 rounded-lg border border-dashed border-slate-200 px-2 py-1 text-xs text-slate-400"
                    :title="a.direction === 'inbound' ? 'ดาวน์โหลดไฟล์ไม่สำเร็จ — ระบบจะลองใหม่' : 'ไฟล์ที่แนบไปกับอีเมลขาออก'"
                  >
                    <i class="pi pi-file" />
                    <span class="max-w-[14rem] truncate">{{ a.name }}</span>
                  </span>
                </template>
              </div>

              <div v-if="m.direction === 'inbound' && m.attachments.some((a) => a.available)" class="mt-2">
                <button
                  type="button"
                  class="text-xs text-brand-600 hover:underline"
                  @click="openForward(m.attachments.find((a) => a.available)?.id)"
                >ส่งต่อไฟล์นี้ให้ตัวแทน →</button>
              </div>
            </li>
          </ul>
        </article>

        <p v-if="!threads.length" class="px-4 py-6 text-center text-sm text-slate-400">
          ยังไม่มีอีเมลในเคสนี้
        </p>
      </template>
    </div>

    <!-- ── Ask: in-page composer (was a modal overlay) ──────────────── -->
    <section
      v-if="showAsk && askInsurer"
      ref="askPanel"
      class="border-t-2 border-brand-200 bg-brand-50/30 p-4"
      data-testid="ask-panel"
    >
      <div>
        <div class="mb-1 flex items-center justify-between">
          <h3 class="text-sm font-semibold text-slate-800">
            ขอใบเสนอราคาจาก {{ askInsurer.carrierCode }}
          </h3>
          <button
            type="button"
            class="text-xs text-slate-500 hover:text-slate-700"
            @click="showAsk = false"
          ><i class="pi pi-times text-[10px]" /> ยกเลิก</button>
        </div>
        <p class="mt-0.5 text-xs text-slate-500">
          การตอบกลับจะเข้าเคสนี้อัตโนมัติ พร้อมไฟล์แนบที่บริษัทส่งมา
        </p>

        <label class="mt-4 block text-xs font-medium text-slate-500">
          ถึง <span class="text-rose-500">*</span>
        </label>
        <input
          v-model="askForm.to"
          type="text"
          placeholder="underwriting@example.co.th, คั่นหลายอีเมลด้วย ,"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
          data-testid="ask-to"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">สำเนาถึง (CC)</label>
        <input
          v-model="askForm.cc"
          type="text"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">
          หัวข้อ <span class="text-rose-500">*</span>
        </label>
        <input
          v-model="askForm.subject"
          type="text"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">เนื้อหา (HTML)</label>
        <textarea
          v-model="askForm.body"
          rows="8"
          class="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 font-mono text-xs focus:border-brand-400 focus:outline-none"
        />

        <div class="mt-3">
          <label class="block text-xs font-medium text-slate-500">ไฟล์แนบ</label>
          <input type="file" class="mt-1 block text-xs" :disabled="uploading" @change="onPickFile" />
          <p v-if="uploading" class="mt-1 text-xs text-slate-400">
            <i class="pi pi-spin pi-spinner mr-1" />กำลังอัปโหลด…
          </p>
          <ul v-if="askFiles.length" class="mt-2 space-y-1">
            <li v-for="f in askFiles" :key="f.attachmentPath" class="text-xs text-slate-600">
              <i class="pi pi-paperclip mr-1" />{{ f.attachmentName }}
            </li>
          </ul>
        </div>

        <div class="mt-3 flex justify-end">
          <button
            type="button"
            :disabled="busy || uploading || !askValid"
            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
            data-testid="submit-ask"
            @click="submitAsk"
          >
            <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-xs" />
            ส่งอีเมล
          </button>
        </div>
      </div>
    </section>

    <!-- ── Forward: in-page composer (was a modal overlay) ──────────── -->
    <section
      v-if="showForward"
      ref="forwardPanel"
      class="border-t-2 border-brand-200 bg-brand-50/30 p-4"
      data-testid="forward-panel"
    >
      <div>
        <div class="mb-1 flex items-center justify-between">
          <h3 class="text-sm font-semibold text-slate-800">ส่งต่อใบเสนอราคา</h3>
          <button
            type="button"
            class="text-xs text-slate-500 hover:text-slate-700"
            @click="showForward = false"
          ><i class="pi pi-times text-[10px]" /> ยกเลิก</button>
        </div>
        <p class="mt-0.5 text-xs text-slate-500">
          ส่งไฟล์เดิมจากบริษัทประกันต่อให้ตัวแทน/ลูกค้า โดยไม่แก้ไขไฟล์
        </p>

        <label class="mt-4 block text-xs font-medium text-slate-500">
          เลือกไฟล์ <span class="text-rose-500">*</span>
        </label>
        <ul class="mt-1 space-y-1">
          <li v-for="a in forwardable" :key="a.id">
            <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm hover:bg-slate-50">
              <input
                type="checkbox"
                :checked="forwardIds.includes(a.id)"
                :data-testid="`forward-pick-${a.id}`"
                @change="toggleForwardId(a.id)"
              />
              <i class="pi pi-file-pdf text-rose-500" />
              <span class="min-w-0 flex-1 truncate">{{ a.name }}</span>
              <span v-if="a.carrierCode" class="rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">
                {{ a.carrierCode }}
              </span>
              <span class="text-xs text-slate-400">{{ fmtBytes(a.sizeBytes) }}</span>
            </label>
          </li>
        </ul>

        <label class="mt-3 block text-xs font-medium text-slate-500">
          ถึง <span class="text-rose-500">*</span>
        </label>
        <input
          v-model="forwardForm.to"
          type="text"
          placeholder="อีเมลตัวแทนหรือลูกค้า"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
          data-testid="forward-to"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">สำเนาถึง (CC)</label>
        <input
          v-model="forwardForm.cc"
          type="text"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">หัวข้อ</label>
        <input
          v-model="forwardForm.subject"
          type="text"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">เนื้อหา (HTML)</label>
        <textarea
          v-model="forwardForm.body"
          rows="6"
          class="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 font-mono text-xs focus:border-brand-400 focus:outline-none"
        />

        <p class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">
          <i class="pi pi-info-circle mr-1" />
          ต้องการส่งทาง LINE / WhatsApp แทน? กดที่ชื่อไฟล์ในรายการอีเมลเพื่อเปิดและบันทึกไฟล์ แล้วส่งเองได้เลย
        </p>

        <div class="mt-3 flex justify-end">
          <button
            type="button"
            :disabled="busy || !forwardValid"
            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
            data-testid="submit-forward"
            @click="submitForward"
          >
            <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-xs" />
            ส่งต่อ
          </button>
        </div>
      </div>
    </section>
  </section>
</template>
