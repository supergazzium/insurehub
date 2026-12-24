<script setup lang="ts">
/**
 * เอกสารในเคส — one place to see and manage every file on a case.
 *
 * The documents are the deliverable of this flow: an insurer's quotation PDF
 * arrives as an inbound attachment, and the copy forwarded to the agent is an
 * outbound one. Until now those files lived only inside the individual mail
 * threads, so "give me everything on this case" meant opening each thread in
 * turn. This section flattens them into one list an internal user can scan.
 *
 * It reads the same /files endpoint the composer already uses for re-attach,
 * so nothing new is uploaded or stored — this is purely a read/àccess view.
 */
import { ref, computed, onMounted, watch } from 'vue'
import {
  fetchCaseFiles,
  downloadCaseAttachment,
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
/** The row currently being opened/downloaded, so only its button spins. */
const busyId = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const res = await fetchCaseFiles(props.caseId)
    files.value = res.data
  } catch {
    error.value = 'โหลดรายการเอกสารไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

onMounted(load)
watch(() => props.reloadKey, load)

/** Insurer quotations we received. */
const inbound = computed(() => files.value.filter((f) => f.direction === 'inbound'))
/** Copies we sent on to the agent / customer. */
const outbound = computed(() => files.value.filter((f) => f.direction === 'outbound'))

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

/** A PDF opens in a new tab; anything else downloads. */
function isPdf(f: CaseFile): boolean {
  return (f.mimeType ?? '').includes('pdf') || /\.pdf$/i.test(f.name)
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
</script>

<template>
  <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
    <header class="flex items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
      <h2 class="text-sm font-semibold text-slate-800">เอกสารในเคส</h2>
      <span class="text-xs text-slate-400">{{ files.length }} ไฟล์</span>
    </header>

    <div v-if="error" class="border-b border-rose-100 bg-rose-50 px-4 py-2 text-sm text-rose-700">
      {{ error }}
    </div>

    <div v-if="loading" class="px-4 py-6 text-center text-sm text-slate-400">
      <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลดเอกสาร…
    </div>

    <p
      v-else-if="!files.length"
      class="px-4 py-6 text-center text-sm text-slate-400"
      data-testid="no-documents"
    >
      ยังไม่มีเอกสารในเคสนี้ — ใบเสนอราคาจากบริษัทประกันจะปรากฏที่นี่โดยอัตโนมัติ
    </p>

    <template v-else>
      <!-- Received from insurers -->
      <div v-if="inbound.length">
        <p class="bg-slate-50 px-4 py-1.5 text-xs font-medium text-slate-500">
          <i class="pi pi-inbox mr-1 text-[10px]" />ได้รับจากบริษัทประกัน
        </p>
        <ul class="divide-y divide-slate-100">
          <li
            v-for="f in inbound"
            :key="f.id"
            class="flex flex-wrap items-center gap-2 px-4 py-2.5"
            :data-testid="`doc-${f.id}`"
          >
            <i
              :class="[isPdf(f) ? 'pi pi-file-pdf text-rose-500' : 'pi pi-file text-slate-400', 'text-base']"
            />
            <div class="min-w-0 flex-1">
              <div class="flex items-center gap-1.5">
                <span class="truncate text-sm text-slate-800" :title="f.name">{{ f.name }}</span>
                <span
                  v-if="f.isWon"
                  class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700"
                  title="ใบเสนอราคาที่ลูกค้าเลือก"
                >
                  <i class="pi pi-star-fill mr-0.5 text-[8px]" />ที่เลือก
                </span>
              </div>
              <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-400">
                <span v-if="f.carrierCode" :title="f.carrierName ?? ''">{{ f.carrierCode }}</span>
                <span v-if="f.dateAt">· {{ fmtDate(f.dateAt) }}</span>
                <span v-if="fmtSize(f.sizeBytes)">· {{ fmtSize(f.sizeBytes) }}</span>
              </div>
            </div>
            <div class="flex shrink-0 items-center gap-1">
              <button
                type="button"
                :disabled="busyId === f.id"
                class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
                :data-testid="`open-${f.id}`"
                @click="act(f, 'open')"
              >
                <i :class="busyId === f.id ? 'pi pi-spin pi-spinner' : 'pi pi-eye'" class="mr-1 text-[10px]" />
                เปิด
              </button>
              <button
                type="button"
                :disabled="busyId === f.id"
                class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
                :data-testid="`download-${f.id}`"
                @click="act(f, 'download')"
              >
                <i class="pi pi-download mr-1 text-[10px]" />บันทึก
              </button>
            </div>
          </li>
        </ul>
      </div>

      <!-- Sent on to the agent / customer -->
      <div v-if="outbound.length" :class="inbound.length ? 'border-t border-slate-100' : ''">
        <p class="bg-slate-50 px-4 py-1.5 text-xs font-medium text-slate-500">
          <i class="pi pi-send mr-1 text-[10px]" />ส่งให้ตัวแทน / ลูกค้า
        </p>
        <ul class="divide-y divide-slate-100">
          <li
            v-for="f in outbound"
            :key="f.id"
            class="flex flex-wrap items-center gap-2 px-4 py-2.5"
            :data-testid="`doc-${f.id}`"
          >
            <i
              :class="[isPdf(f) ? 'pi pi-file-pdf text-rose-500' : 'pi pi-file text-slate-400', 'text-base']"
            />
            <div class="min-w-0 flex-1">
              <span class="truncate text-sm text-slate-800" :title="f.name">{{ f.name }}</span>
              <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-400">
                <span v-if="f.carrierCode" :title="f.carrierName ?? ''">{{ f.carrierCode }}</span>
                <span v-if="f.dateAt">· {{ fmtDate(f.dateAt) }}</span>
                <span v-if="fmtSize(f.sizeBytes)">· {{ fmtSize(f.sizeBytes) }}</span>
              </div>
            </div>
            <div class="flex shrink-0 items-center gap-1">
              <button
                type="button"
                :disabled="busyId === f.id"
                class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
                :data-testid="`open-${f.id}`"
                @click="act(f, 'open')"
              >
                <i :class="busyId === f.id ? 'pi pi-spin pi-spinner' : 'pi pi-eye'" class="mr-1 text-[10px]" />
                เปิด
              </button>
              <button
                type="button"
                :disabled="busyId === f.id"
                class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
                :data-testid="`download-${f.id}`"
                @click="act(f, 'download')"
              >
                <i class="pi pi-download mr-1 text-[10px]" />บันทึก
              </button>
            </div>
          </li>
        </ul>
      </div>
    </template>
  </section>
</template>
