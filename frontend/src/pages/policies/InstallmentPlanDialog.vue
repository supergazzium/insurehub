<script setup lang="ts">
// สร้าง/แก้ไขแผนการชำระเงิน — defines the installment plan SHAPE (payee / interest
// mode / frequency+count), separate from recording money. Saves the plan onto the
// policy via the existing `payment` section PATCH; writes no payment row and never
// fires the commission pipeline. Locks once any งวด has been paid.
import { computed, reactive, ref, watch } from 'vue'
import {
  calcInstallment, INSTALLMENT_MODES, type InstallmentMode, type InstallmentResult,
} from '../../utils/installmentCalc'
import { patchPolicySection } from '../../api/policies'
import { ApiError } from '../../api/client'

type PremiumMode = 'monthly' | 'quarterly' | 'semiannual' | 'annual' | 'single'

const props = defineProps<{
  open: boolean
  policyId: string | null
  mainPremium?: number
  compulsoryPremium?: number
  installmentCount?: number
  installmentMode?: string | null
  premiumMode?: string | null
  typeOfPaid?: string | null
  scheduleApplied?: boolean           // lock when money already recorded
  allowedModes?: string[] | null      // product-allowed premium modes (filters ความถี่)
  isMotor?: boolean                   // พ.ร.บ. (compulsory motor insurance) applies to motor only
  ensureDraft: () => Promise<void>
}>()

const emit = defineEmits<{ (e: 'close'): void; (e: 'saved'): void }>()

// ── Frequency → count. รายปี/จ่ายครั้งเดียว = one payment (not an installment). ──
const ALL_FREQ: { value: PremiumMode; label: string; count: number }[] = [
  { value: 'monthly', label: 'รายเดือน', count: 12 },
  { value: 'quarterly', label: 'ราย 3 เดือน', count: 4 },
  { value: 'semiannual', label: 'ราย 6 เดือน', count: 2 },
  { value: 'annual', label: 'รายปี (จ่ายครั้งเดียว)', count: 1 },
]
// An InsureHub installment plan is about how the CUSTOMER repays InsureHub, not
// how the carrier bills — so every product (incl. วินาศภัย, which the carrier
// bills รายปี) can be split into งวด. The frequency here is a count preset
// (รายเดือน→12, ราย 3 เดือน→4, …); it is NOT written back to the policy's
// premium_mode (that stays the carrier's cadence). So offer the full list
// regardless of the product's allowed_premium_modes.
const FREQ = computed(() => ALL_FREQ)

// Non-life (วินาศภัย): the carrier bills รายปี, so the "ความถี่" preset is a
// fiction that only confuses. For these products we hide the frequency dropdown
// and let the operator type จำนวนงวด directly. Signal: the product offers no
// sub-annual billing mode.
const isNonLife = computed(() => {
  const a = props.allowedModes
  if (!a || a.length === 0) return true   // unknown → treat as non-life (annual)
  return !a.some((m) => m === 'monthly' || m === 'quarterly' || m === 'semiannual')
})

const form = reactive({
  payee: 'insurehub' as 'insurehub' | 'carrier',   // ผ่อนไปที่ใคร
  mode: 'A' as InstallmentMode,                     // คิดดอกแบบไหน
  frequency: 'quarterly' as PremiumMode,
  count: 4,
  compulsory: 0,
})

const saving = ref(false)
const error = ref<string | null>(null)

// Hydrate from the policy's current plan when the dialog opens.
watch(() => props.open, (o) => {
  if (!o) return
  error.value = null
  form.payee = props.typeOfPaid === 'split' ? 'carrier' : 'insurehub'
  const m = (props.installmentMode ?? '').toUpperCase()
  form.mode = (['A', 'B', 'C', 'D'] as const).includes(m as InstallmentMode) ? (m as InstallmentMode) : 'A'
  // Source of truth for งวด is installmentCount (= installment_term); the
  // frequency is the matching preset (12→รายเดือน, 4→ราย 3 เดือน, …). We no
  // longer read premiumMode here, so a saved plan reopens with its real count.
  // Non-life has no frequency UI, so default it straight to a 2-งวด plan the
  // operator can edit; life keeps the quarterly default.
  const savedCount = Number(props.installmentCount) > 1 ? Number(props.installmentCount) : 0
  form.count = savedCount || (isNonLife.value ? 2 : 4)
  form.frequency = ALL_FREQ.find((f) => f.count === form.count)?.value ?? 'quarterly'
  form.compulsory = Number(props.compulsoryPremium) || 0
})

// Frequency drives the งวด count (operator can still fine-tune count for non-annual).
watch(() => form.frequency, (f) => {
  const c = FREQ.value.find((x) => x.value === f)?.count ?? 1
  form.count = c
})

const isInstallment = computed(() => form.count >= 2)
const mainBase = computed(() => Number(props.mainPremium) || 0)

// Live preview — mirrors InstallmentSchedule::plan() for EVERY multi-งวด count.
// The A/B/C finance model (down-payment + fee/interest on งวด 1) now covers
// รายเดือน (12 งวด) too, so mode B/C changes the schedule at any frequency.
const preview = computed<InstallmentResult | null>(() => {
  if (!isInstallment.value || mainBase.value <= 0) return null
  try { return calcInstallment(mainBase.value, form.compulsory, form.count, form.mode) } catch { return null }
})

const fmt = (n: number) => (n || 0).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

async function save(): Promise<void> {
  if (props.scheduleApplied || saving.value) return
  saving.value = true
  error.value = null
  try {
    if (!props.policyId) { await props.ensureDraft() }
    if (!props.policyId) { saving.value = false; return }
    // Do NOT write premiumMode — the งวด count rides on installmentTerm, and the
    // schedule engine (InstallmentSchedule::plan) splits off installment_term ≥ 2
    // with monthly spacing for A/B/C plans. Overwriting premium_mode to the
    // installment frequency would (a) misreport the carrier's billing cadence and
    // (b) 422 for products whose allowed_premium_modes is รายปี only (วินาศภัย).
    await patchPolicySection(props.policyId, 'payment', {
      typeOfPaid: form.payee === 'carrier' ? 'split' : 'installment',
      installmentMode: isInstallment.value ? form.mode : null,
      installmentTerm: isInstallment.value ? form.count : null,
    })
    emit('saved')
  } catch (e: unknown) {
    error.value = e instanceof ApiError ? e.message : 'บันทึกแผนไม่สำเร็จ'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="emit('close')">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-3xl max-h-[90vh] overflow-y-auto">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between sticky top-0 bg-white z-10">
        <div class="text-lg font-semibold text-slate-900">สร้าง/แก้ไขแผนการชำระเงิน</div>
        <button class="text-slate-400 hover:text-slate-700 p-1" @click="emit('close')"><i class="pi pi-times" /></button>
      </div>

      <div class="p-5 space-y-5">
        <p v-if="scheduleApplied" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
          <i class="pi pi-lock mr-1.5" />มีการรับชำระแล้ว — เปลี่ยนแผนไม่ได้ จนกว่าจะยกเลิกรายการชำระทั้งหมด
        </p>

        <fieldset :disabled="scheduleApplied" class="space-y-5" :class="scheduleApplied && 'opacity-60'">
          <!-- ① ผ่อนไปที่ใคร -->
          <div>
            <div class="text-xs uppercase tracking-wider text-slate-400 mb-2">① ผ่อนไปที่ใคร / ใครสำรองจ่าย</div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <label :class="['rounded-lg border p-3 cursor-pointer text-sm', form.payee === 'insurehub' ? 'border-brand-500 bg-brand-50' : 'border-slate-200 hover:bg-slate-50']">
                <div class="flex items-center gap-2 font-medium text-slate-800"><input type="radio" value="insurehub" v-model="form.payee" class="accent-brand-500" /> ผ่อนกับ InsureHub</div>
                <p class="mt-1 text-[11px] text-slate-500">InsureHub สำรองจ่ายเบี้ยให้บริษัทประกันก่อน ลูกค้าผ่อนคืน InsureHub (มีความเสี่ยง)</p>
              </label>
              <label :class="['rounded-lg border p-3 cursor-pointer text-sm', form.payee === 'carrier' ? 'border-brand-500 bg-brand-50' : 'border-slate-200 hover:bg-slate-50']">
                <div class="flex items-center gap-2 font-medium text-slate-800"><input type="radio" value="carrier" v-model="form.payee" class="accent-brand-500" /> แบ่งชำระ จ่ายตรงบริษัทประกัน</div>
                <p class="mt-1 text-[11px] text-slate-500">ลูกค้าโอนให้บริษัทประกันเองเป็นงวด ๆ InsureHub ไม่ได้สำรองจ่าย ไม่มีความเสี่ยง</p>
              </label>
            </div>
          </div>

          <!-- ② คิดดอก/ค่าธรรมเนียม -->
          <div v-if="isInstallment">
            <div class="text-xs uppercase tracking-wider text-slate-400 mb-2">② คิดดอกเบี้ย / ค่าธรรมเนียมแบบไหน</div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <label v-for="m in INSTALLMENT_MODES" :key="m.value"
                :class="['rounded-lg border p-3 cursor-pointer text-sm', form.mode === m.value ? 'border-brand-500 bg-brand-50' : 'border-slate-200 hover:bg-slate-50']">
                <div class="flex items-center gap-2 font-medium text-slate-800">
                  <input type="radio" :value="m.value" v-model="form.mode" class="accent-brand-500" />
                  <span v-if="m.value === 'A'">ไม่คิดอะไรเลย</span>
                  <span v-else-if="m.value === 'D'">ไม่คิดอะไรเลย-หารเท่าทุกงวด</span>
                  <span v-else-if="m.value === 'B'">คิดค่าธรรมเนียม 2%</span>
                  <span v-else>คิดดอกเบี้ย + ค่าธรรมเนียม</span>
                </div>
                <p class="mt-1 text-[11px] text-slate-500">{{ m.hint }}</p>
                <span class="mt-1 inline-block text-[9px] uppercase tracking-wider text-slate-300">Mode {{ m.value }}</span>
              </label>
            </div>
          </div>

          <!-- ③ จำนวนงวด (+ ความถี่ สำหรับประกันชีวิต) -->
          <div>
            <div class="text-xs uppercase tracking-wider text-slate-400 mb-2">③ กี่งวด{{ isNonLife ? '' : ' / ความถี่' }}</div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <!-- ประกันวินาศภัย: no ความถี่ dropdown — the carrier bills รายปี, so
                   the operator simply picks how many งวด to split into. -->
              <div v-if="!isNonLife">
                <label class="block text-[11px] text-slate-500 mb-1">ความถี่</label>
                <select v-model="form.frequency" class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm">
                  <option v-for="f in FREQ" :key="f.value" :value="f.value">{{ f.label }}</option>
                </select>
              </div>
              <div v-if="isNonLife || isInstallment">
                <label class="block text-[11px] text-slate-500 mb-1">จำนวนงวด</label>
                <input v-model.number="form.count" type="number" min="1" max="120" class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm" />
              </div>
              <!-- พ.ร.บ. is compulsory MOTOR insurance — only motor (ประกันรถ)
                   has it. Hide the field for non-motor วินาศภัย (fire / PA /
                   health / travel), where it's meaningless. -->
              <div v-if="isInstallment && isMotor">
                <label class="block text-[11px] text-slate-500 mb-1">พ.ร.บ. (งวดแรก)</label>
                <input v-model.number="form.compulsory" type="number" min="0" step="0.01" class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm" />
              </div>
            </div>
            <p class="mt-1 text-[11px] text-slate-500"><i class="pi pi-info-circle mr-1" />{{ isNonLife ? 'ใส่จำนวนงวด = 1 คือชำระเต็มครั้งเดียว · 2 ขึ้นไป = ผ่อน' : 'รายปี (จ่ายครั้งเดียว) = ชำระเต็มครั้งเดียว ไม่ใช่การผ่อน' }}</p>
          </div>

          <!-- Live preview -->
          <div v-if="preview" class="rounded-lg border border-indigo-200 bg-indigo-50/40 p-3">
            <div class="mb-2 text-[11px] font-medium text-indigo-800">ตัวอย่างงวดที่ลูกค้าต้องจ่าย (คำนวณสด)</div>
            <table class="w-full text-sm">
              <thead class="text-left text-[11px] text-slate-500"><tr><th class="py-1">งวด</th><th class="py-1 text-right">จำนวน</th></tr></thead>
              <tbody>
                <tr v-for="l in preview.installments" :key="l.index" class="border-t border-indigo-100/60">
                  <td class="py-1 text-slate-700">{{ l.index }}/{{ preview.installmentCount }}</td>
                  <td class="py-1 text-right tabular-nums text-slate-800">฿{{ fmt(l.amount) }}</td>
                </tr>
              </tbody>
              <tfoot><tr class="border-t border-indigo-200"><td class="py-1 font-medium text-emerald-700">รวมลูกค้าจ่าย</td><td class="py-1 text-right font-medium text-emerald-700 tabular-nums">฿{{ fmt(preview.totalCustomerPayment) }}</td></tr></tfoot>
            </table>
            <div class="mt-1 flex flex-wrap gap-x-4 text-[11px] text-slate-500">
              <span>ค่าธรรมเนียมลูกค้า ฿{{ fmt(preview.customerFee) }}</span>
              <span>ดอกเบี้ยลูกค้า ฿{{ fmt(preview.customerInterest) }}</span>
              <span v-if="preview.agentFeeCost > 0" class="text-amber-700">ตัวแทนรับภาระ Fee ฿{{ fmt(preview.agentFeeCost) }}</span>
              <span v-if="preview.agentInterestCost > 0" class="text-amber-700">ตัวแทนรับภาระดอกเบี้ย ฿{{ fmt(preview.agentInterestCost) }}</span>
            </div>
          </div>
          <p v-else-if="isInstallment" class="text-[11px] text-rose-600"><i class="pi pi-info-circle mr-1" />กรอกเบี้ยหลัก &gt; 0 เพื่อดูตัวอย่างงวด</p>
        </fieldset>

        <div v-if="error" class="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ error }}</div>
      </div>

      <div class="px-5 py-4 border-t border-slate-200 flex justify-end gap-2 sticky bottom-0 bg-white">
        <button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50" @click="emit('close')">ยกเลิก</button>
        <button type="button" :disabled="saving || scheduleApplied"
          class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-50"
          @click="save">
          <i v-if="saving" class="pi pi-spin pi-spinner mr-1" /> บันทึกแผนการชำระเงิน
        </button>
      </div>
    </div>
  </div>
</template>
