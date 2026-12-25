<script setup lang="ts">
/**
 * เอกสารในเคส — every file on a case, in one place, with two views.
 *
 * Files reach a case three ways: an insurer's quotation PDF (inbound), the
 * copy we forwarded (outbound), and a document uploaded directly against the
 * case (upload) — an agent's photo/PDF on the ขอราคา form, or an internal
 * reference file. This section flattens all of them.
 *
 * Two tabs:
 *   ทั้งหมด  — every file, grouped by where it came from.
 *   สำคัญ   — only the files an internal user flagged as mattering for this
 *            case (the is_selected flag; multi-select). Separate from the
 *            single won-quotation marker.
 *
 * Internal users can upload a file and toggle สำคัญ per file.
 */
import { ref, computed, onMounted, watch } from 'vue'
import {
  fetchCaseFiles,
  downloadCaseAttachment,
  uploadCaseDocument,
  toggleCaseFileSelected,
  type CaseFile,
} from '../../api/supportCases'

const props = defineProps<{
  caseId: string
  /** Bump to force a reload (e.g. after a reply with a PDF is ingested). */
  reloadKey?: number
}>()

const files = ref<CaseFile[]>([])
const loading = ref(false)
const error = ref<string | null>(null)
/** The row currently being opened/downloaded/toggled, so only its button spins. */
const busyId = ref<string | null>(null)
const uploading = ref(false)
const tab = ref<'all' | 'selected'>('all')
const fileInput = ref<HTMLInputElement | null>(null)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    files.value = (await fetchCaseFiles(props.caseId)).data
  } catch {
    error.value = 'โหลดรายการเอกสารไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(() => props.reloadKey, load)

const inbound = computed(() => files.value.filter((f) => f.direction === 'inbound'))
const outbound = computed(() => files.value.filter((f) => f.direction === 'outbound'))
const uploads = computed(() => files.value.filter((f) => f.direction === 'upload'))
const selected = computed(() => files.value.filter((f) => f.isSelected))

function fmtSize(bytes: number | null | undefined): string {
  if (!bytes || bytes <= 0) return ''
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

function fmtDate(iso: string | null | undefined): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const pad = (x: number) => String(x).padStart(2, '0')
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543} ${pad(d.getHours())}:${pad(d.getMinutes())}`
}

function isPdf(f: CaseFile): boolean {
  return (f.mimeType ?? '').includes('pdf') || /\.pdf$/i.test(f.name)
}
function isImage(f: CaseFile): boolean {
  return (f.mimeType ?? '').startsWith('image/') || /\.(jpe?g|png|webp|gif)$/i.test(f.name)
}

async function act(f: CaseFile, mode: 'open' | 'download'): Promise<void> {
  busyId.value = f.id
  error.value = null
  try {
    await downloadCaseAttachment(props.caseId, f.id, f.name, mode)
  } catch {
    error.value = 'เปิดไฟล์ไม่สำเร็จ'
  } finally {
    busyId.value = null
  }
}

/** Toggle the สำคัญ flag; optimistic, reverts on failure. */
async function toggleSelected(f: CaseFile): Promise<void> {
  const next = !f.isSelected
  f.isSelected = next
  busyId.value = f.id
  try {
    await toggleCaseFileSelected(props.caseId, f.id, next)
  } catch {
    f.isSelected = !next
    error.value = 'อัปเดตสถานะไม่สำเร็จ'
  } finally {
    busyId.value = null
  }
}

function pickFile(): void {
  fileInput.value?.click()
}
async function onFilePicked(e: Event): Promise<void> {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = '' // allow re-selecting the same file
  if (!file) return
  uploading.value = true
  error.value = null
  try {
    await uploadCaseDocument(props.caseId, file)
    await load()
  } catch {
    error.value = 'อัปโหลดไฟล์ไม่สำเร็จ (รองรับรูปภาพและ PDF ไม่เกิน 25MB)'
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
      <h2 class="text-sm font-semibold text-slate-800">เอกสารในเคส</h2>
      <div class="flex items-center gap-2">
        <!-- Tabs: all vs สำคัญ -->
        <div class="flex rounded-lg bg-slate-100 p-0.5 text-xs">
          <button
            type="button"
            :class="['rounded-md px-2.5 py-1 font-medium', tab === 'all' ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500']"
            data-testid="tab-all"
            @click="tab = 'all'"
          >ทั้งหมด ({{ files.length }})</button>
          <button
            type="button"
            :class="['rounded-md px-2.5 py-1 font-medium', tab === 'selected' ? 'bg-white text-amber-700 shadow-sm' : 'text-slate-500']"
            data-testid="tab-selected"
            @click="tab = 'selected'"
          >สำคัญ ({{ selected.length }})</button>
        </div>
        <button
          type="button"
          :disabled="uploading"
          class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
          data-testid="upload-doc"
          @click="pickFile"
        >
          <i :class="uploading ? 'pi pi-spin pi-spinner' : 'pi pi-upload'" class="mr-1 text-[10px]" />อัปโหลด
        </button>
        <input
          ref="fileInput"
          type="file"
          accept="image/*,application/pdf"
          class="hidden"
          @change="onFilePicked"
        />
      </div>
    </header>

    <div v-if="error" class="border-b border-rose-100 bg-rose-50 px-4 py-2 text-sm text-rose-700">{{ error }}</div>

    <div v-if="loading" class="px-4 py-6 text-center text-sm text-slate-400">
      <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลดเอกสาร…
    </div>

    <!-- สำคัญ tab -->
    <template v-else-if="tab === 'selected'">
      <p v-if="!selected.length" class="px-4 py-6 text-center text-sm text-slate-400" data-testid="no-selected">
        ยังไม่ได้เลือกไฟล์สำคัญ — กดดาวที่ไฟล์ในแท็บ “ทั้งหมด” เพื่อเลือกไฟล์ที่สำคัญกับเคสนี้
      </p>
      <ul v-else class="divide-y divide-slate-100">
        <li v-for="f in selected" :key="f.id" class="flex flex-wrap items-center gap-2 px-4 py-2.5" :data-testid="`doc-${f.id}`">
          <i :class="[isPdf(f) ? 'pi pi-file-pdf text-rose-500' : isImage(f) ? 'pi pi-image text-sky-500' : 'pi pi-file text-slate-400', 'text-base']" />
          <div class="min-w-0 flex-1">
            <span class="truncate text-sm text-slate-800" :title="f.name">{{ f.name }}</span>
            <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-400">
              <span v-if="f.carrierCode" :title="f.carrierName ?? ''">{{ f.carrierCode }}</span>
              <span v-if="f.dateAt">· {{ fmtDate(f.dateAt) }}</span>
              <span v-if="fmtSize(f.sizeBytes)">· {{ fmtSize(f.sizeBytes) }}</span>
            </div>
          </div>
          <div class="flex shrink-0 items-center gap-1">
            <button type="button" :disabled="busyId === f.id" class="rounded-lg px-1.5 py-1.5 text-xs text-amber-500 hover:bg-amber-50 disabled:opacity-50" :title="'เอาออกจากสำคัญ'" :data-testid="`star-${f.id}`" @click="toggleSelected(f)"><i class="pi pi-star-fill text-[12px]" /></button>
            <button type="button" :disabled="busyId === f.id" class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50" @click="act(f, 'open')"><i :class="busyId === f.id ? 'pi pi-spin pi-spinner' : 'pi pi-eye'" class="mr-1 text-[10px]" />เปิด</button>
            <button type="button" :disabled="busyId === f.id" class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50" @click="act(f, 'download')"><i class="pi pi-download mr-1 text-[10px]" />บันทึก</button>
          </div>
        </li>
      </ul>
    </template>

    <!-- ทั้งหมด tab -->
    <template v-else>
      <p v-if="!files.length" class="px-4 py-6 text-center text-sm text-slate-400" data-testid="no-documents">
        ยังไม่มีเอกสารในเคสนี้ — ใบเสนอราคาจากบริษัทประกันจะปรากฏที่นี่โดยอัตโนมัติ
      </p>
      <template v-else>
        <template v-for="group in [
          { key: 'inbound', label: 'ได้รับจากบริษัทประกัน', icon: 'pi-inbox', rows: inbound },
          { key: 'upload', label: 'อัปโหลด (ตัวแทน / เจ้าหน้าที่)', icon: 'pi-upload', rows: uploads },
          { key: 'outbound', label: 'ส่งให้ตัวแทน / ลูกค้า', icon: 'pi-send', rows: outbound },
        ]" :key="group.key">
          <div v-if="group.rows.length" class="border-t border-slate-100 first:border-t-0">
            <p class="bg-slate-50 px-4 py-1.5 text-xs font-medium text-slate-500">
              <i :class="['pi mr-1 text-[10px]', group.icon]" />{{ group.label }}
            </p>
            <ul class="divide-y divide-slate-100">
              <li v-for="f in group.rows" :key="f.id" class="flex flex-wrap items-center gap-2 px-4 py-2.5" :data-testid="`doc-${f.id}`">
                <i :class="[isPdf(f) ? 'pi pi-file-pdf text-rose-500' : isImage(f) ? 'pi pi-image text-sky-500' : 'pi pi-file text-slate-400', 'text-base']" />
                <div class="min-w-0 flex-1">
                  <div class="flex items-center gap-1.5">
                    <span class="truncate text-sm text-slate-800" :title="f.name">{{ f.name }}</span>
                    <span v-if="f.isWon" class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700" title="ใบเสนอราคาที่ลูกค้าเลือก">
                      <i class="pi pi-check-circle mr-0.5 text-[8px]" />ที่เลือกซื้อ
                    </span>
                  </div>
                  <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-400">
                    <span v-if="f.carrierCode" :title="f.carrierName ?? ''">{{ f.carrierCode }}</span>
                    <span v-if="f.dateAt">· {{ fmtDate(f.dateAt) }}</span>
                    <span v-if="fmtSize(f.sizeBytes)">· {{ fmtSize(f.sizeBytes) }}</span>
                  </div>
                </div>
                <div class="flex shrink-0 items-center gap-1">
                  <!-- สำคัญ toggle (star) -->
                  <button
                    type="button"
                    :disabled="busyId === f.id"
                    :class="['rounded-lg px-1.5 py-1.5 text-xs disabled:opacity-50', f.isSelected ? 'text-amber-500 hover:bg-amber-50' : 'text-slate-300 hover:bg-slate-50 hover:text-amber-400']"
                    :title="f.isSelected ? 'เอาออกจากสำคัญ' : 'ทำเครื่องหมายว่าสำคัญ'"
                    :data-testid="`star-${f.id}`"
                    @click="toggleSelected(f)"
                  >
                    <i :class="f.isSelected ? 'pi pi-star-fill' : 'pi pi-star'" class="text-[12px]" />
                  </button>
                  <button type="button" :disabled="busyId === f.id" class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50" :data-testid="`open-${f.id}`" @click="act(f, 'open')"><i :class="busyId === f.id ? 'pi pi-spin pi-spinner' : 'pi pi-eye'" class="mr-1 text-[10px]" />เปิด</button>
                  <button type="button" :disabled="busyId === f.id" class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50" :data-testid="`download-${f.id}`" @click="act(f, 'download')"><i class="pi pi-download mr-1 text-[10px]" />บันทึก</button>
                </div>
              </li>
            </ul>
          </div>
        </template>
      </template>
    </template>
  </section>
</template>
