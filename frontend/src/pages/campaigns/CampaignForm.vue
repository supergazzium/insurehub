<script setup lang="ts">
/**
 * สร้าง/แก้ไขแคมเปญ — spec §01 ("ข้อมูลบังคับก่อนส่งอนุมัติ").
 *
 * A draft saves even when incomplete; the server runs the completeness gate at
 * submit. So this form validates shape (ranges, decimals) but does NOT block
 * saving on missing fields — that would remove the draft affordance the spec
 * asks for.
 *
 * Three rules worth reading the code for:
 *   • ไม่จำกัด is a checkbox that DISABLES the number input and sends quota
 *     null — not the previously-typed number (TC-40). 0 is a legal value that
 *     closes redemption (TC-37).
 *   • Switching metric clears the other target ("ล้างค่าเมื่อเปลี่ยนแบบ").
 *   • Premium targets are entered in บาท and sent in satang; the conversion
 *     happens once, here.
 */
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  createCampaign,
  updateCampaign,
  fetchCampaign,
  type CampaignPayload,
  type CampaignMetric,
  type CampaignDateBasis,
} from '../../api/campaigns'
import { ApiError } from '../../api/client'
import FormField from '../../components/FormField.vue'
import DateInput from '../../components/DateInput.vue'

const route = useRoute()
const router = useRouter()

const id = computed(() => (route.params.id as string | undefined) ?? null)
const isEdit = computed(() => id.value !== null)

const saving = ref(false)
const loading = ref(false)
const error = ref<string | null>(null)
const errors = ref<Record<string, string[]>>({})

const form = ref({
  name: '',
  rewardName: '',
  piecesPerSlot: 1,
  description: '',
  unlimited: false,
  quota: '' as string,
  startDate: '',
  endDate: '',
  dateBasis: 'submitted' as CampaignDateBasis,
  metric: 'cases' as CampaignMetric,
  targetCases: '' as string,
  /** Entered in บาท; converted to satang on save. */
  targetPremiumBaht: '' as string,
})

/** Ticking ไม่จำกัด must not leave a stale number behind (TC-40). */
function onUnlimitedChange(): void {
  if (form.value.unlimited) form.value.quota = ''
}

/** Changing the target shape clears the other figure. */
function onMetricChange(): void {
  if (form.value.metric === 'cases') form.value.targetPremiumBaht = ''
  else form.value.targetCases = ''
}

function buildPayload(): CampaignPayload {
  const f = form.value
  const payload: CampaignPayload = {
    name: f.name.trim() || null,
    rewardName: f.rewardName.trim() || null,
    piecesPerSlot: Number(f.piecesPerSlot) || 1,
    description: f.description.trim() || null,
    unlimited: f.unlimited,
    // unlimited ⇒ null. Otherwise an empty box stays null so the draft can be
    // saved incomplete; the submit gate is what demands a number (TC-41).
    quota: f.unlimited ? null : (f.quota === '' ? null : Number(f.quota)),
    startDate: f.startDate || null,
    endDate: f.endDate || null,
    dateBasis: f.dateBasis,
    metric: f.metric,
    targetCases: null,
    targetPremiumSatang: null,
  }
  if (f.metric === 'cases') {
    payload.targetCases = f.targetCases === '' ? null : Number(f.targetCases)
  } else {
    payload.targetPremiumSatang = f.targetPremiumBaht === ''
      ? null
      : Math.round(Number(f.targetPremiumBaht) * 100)
  }
  return payload
}

async function save(): Promise<void> {
  saving.value = true
  error.value = null
  errors.value = {}
  try {
    const payload = buildPayload()
    const row = isEdit.value
      ? await updateCampaign(id.value as string, payload)
      : await createCampaign(payload)
    void router.push({ name: 'campaign-detail', params: { id: row.id } })
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) {
      errors.value = e.body?.errors ?? {}
      error.value = e.body?.message ?? 'ข้อมูลไม่ถูกต้อง'
    } else {
      error.value = e instanceof Error ? e.message : 'บันทึกไม่สำเร็จ'
    }
  } finally {
    saving.value = false
  }
}

async function load(): Promise<void> {
  if (!isEdit.value) return
  loading.value = true
  try {
    const row = await fetchCampaign(id.value as string)
    form.value = {
      name: row.name ?? '',
      rewardName: row.rewardName ?? '',
      piecesPerSlot: row.piecesPerSlot,
      description: row.description ?? '',
      unlimited: row.unlimited,
      quota: row.quota === null ? '' : String(row.quota),
      startDate: row.startDate ?? '',
      endDate: row.endDate ?? '',
      dateBasis: row.dateBasis,
      metric: (row.metric || 'cases') as CampaignMetric,
      targetCases: row.targetCases === null ? '' : String(row.targetCases),
      targetPremiumBaht: row.targetPremiumSatang === null ? '' : String(row.targetPremiumSatang / 100),
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-4 max-w-3xl">
    <header>
      <button class="text-sm text-slate-500 hover:text-slate-700" @click="router.back()">
        <i class="pi pi-arrow-left mr-1" />กลับ
      </button>
      <h1 class="text-2xl font-semibold text-slate-900 mt-2">
        {{ isEdit ? 'แก้ไขแคมเปญ' : 'สร้างแคมเปญ' }}
      </h1>
      <p class="text-sm text-slate-500 mt-1">
        บันทึกร่างได้แม้กรอกไม่ครบ ระบบจะตรวจความครบถ้วนตอนส่งขออนุมัติ
      </p>
    </header>

    <p v-if="error" class="card p-3 bg-rose-50 border-rose-200 text-rose-800 text-sm">{{ error }}</p>

    <div v-if="loading" class="card p-8 text-center text-slate-400">
      <i class="pi pi-spin pi-spinner text-2xl" />
    </div>

    <template v-else>
      <section class="card p-5 space-y-4">
        <h2 class="text-sm font-semibold text-slate-900">ชื่อและรางวัล</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <FormField label="ชื่อแคมเปญ" error-key="name" :errors="errors">
            <input v-model="form.name" maxlength="120"
              class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" />
          </FormField>
          <FormField label="ชื่อรางวัล" error-key="rewardName" :errors="errors">
            <input v-model="form.rewardName" maxlength="120"
              class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" />
          </FormField>
          <FormField label="จำนวนชิ้นต่อสิทธิ์" error-key="piecesPerSlot" :errors="errors"
            hint="จำนวนของรางวัลที่ได้รับต่อ 1 สิทธิ์ ไม่กระทบจำนวนสิทธิ์คงเหลือ">
            <input v-model.number="form.piecesPerSlot" type="number" min="1" step="1"
              class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" />
          </FormField>
        </div>
      </section>

      <section class="card p-5 space-y-4">
        <h2 class="text-sm font-semibold text-slate-900">จำนวนสิทธิ์</h2>
        <label class="flex items-center gap-2 text-sm text-slate-700">
          <input v-model="form.unlimited" type="checkbox" @change="onUnlimitedChange" />
          ไม่จำกัดจำนวนสิทธิ์
        </label>
        <FormField label="จำนวนสิทธิ์ต่อแคมเปญ" error-key="quota" :errors="errors"
          hint="จำนวนเต็ม 0–99,999,999 — ค่า 0 คือไม่มีสิทธิ์ให้แลก">
          <input
            v-model="form.quota" type="number" min="0" max="99999999" step="1"
            :disabled="form.unlimited"
            class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm disabled:bg-slate-50 disabled:text-slate-400" />
        </FormField>
      </section>

      <section class="card p-5 space-y-4">
        <h2 class="text-sm font-semibold text-slate-900">ช่วงแคมเปญ</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <FormField label="วันเริ่ม" error-key="startDate" :errors="errors">
            <DateInput v-model="form.startDate" />
          </FormField>
          <FormField label="วันสิ้นสุด" error-key="endDate" :errors="errors">
            <DateInput v-model="form.endDate" :min="form.startDate || null" />
          </FormField>
        </div>
        <div>
          <div class="text-xs font-medium text-slate-500 mb-1.5">เกณฑ์วันที่ (เลือก 1 แบบ)</div>
          <div class="flex flex-wrap gap-4 text-sm">
            <label class="flex items-center gap-2">
              <input v-model="form.dateBasis" type="radio" value="submitted" /> วันที่แจ้งงาน
            </label>
            <label class="flex items-center gap-2">
              <input v-model="form.dateBasis" type="radio" value="coverage" /> วันที่เริ่มคุ้มครอง
            </label>
          </div>
        </div>
      </section>

      <section class="card p-5 space-y-4">
        <h2 class="text-sm font-semibold text-slate-900">เป้าหมายต่อรหัส</h2>
        <div class="flex flex-wrap gap-4 text-sm">
          <label class="flex items-center gap-2">
            <input v-model="form.metric" type="radio" value="cases" @change="onMetricChange" /> จำนวนเคส
          </label>
          <label class="flex items-center gap-2">
            <input v-model="form.metric" type="radio" value="premium" @change="onMetricChange" />
            เบี้ยรวมภาษีและอากร
          </label>
        </div>
        <FormField v-if="form.metric === 'cases'" label="จำนวนเคส" error-key="targetCases" :errors="errors"
          hint="จำนวนเต็มตั้งแต่ 1">
          <input v-model="form.targetCases" type="number" min="1" step="1"
            class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" />
        </FormField>
        <FormField v-else label="เบี้ยรวมภาษีและอากร (บาท)" error-key="targetPremiumSatang" :errors="errors"
          hint="ตั้งแต่ 0.01 บาท ทศนิยมไม่เกิน 2 ตำแหน่ง">
          <input v-model="form.targetPremiumBaht" type="number" min="0.01" step="0.01"
            class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" />
        </FormField>
      </section>

      <section class="card p-5 space-y-4">
        <h2 class="text-sm font-semibold text-slate-900">รายละเอียด</h2>
        <FormField label="รายละเอียดแคมเปญ" error-key="description" :errors="errors"
          hint="สูงสุด 3,000 ตัวอักษร แสดงเป็นข้อความธรรมดา">
          <textarea v-model="form.description" rows="5" maxlength="3000"
            class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" />
        </FormField>
      </section>

      <div class="flex items-center justify-end gap-2">
        <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50"
          @click="router.back()">
          ยกเลิก
        </button>
        <button
          class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
          :disabled="saving"
          @click="save">
          <i v-if="saving" class="pi pi-spin pi-spinner mr-1" />
          {{ isEdit ? 'บันทึก' : 'บันทึกร่าง' }}
        </button>
      </div>
    </template>
  </div>
</template>
