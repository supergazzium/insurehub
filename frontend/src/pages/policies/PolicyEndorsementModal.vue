<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import FormField from '../../components/FormField.vue'
import DateInput from '../../components/DateInput.vue'
import { useI18n } from 'vue-i18n'
import { ENDORSEMENT_TYPES } from '../../api/endorsements'
import { decomposeByFormula, type TaxFormula } from '../../utils/premiumBreakdown'

const { t } = useI18n()

function fmt(x: number): string {
  return new Intl.NumberFormat('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(x || 0)
}

/** Prefill shape when editing an existing endorsement. */
export interface EndorsementInitial {
  type: string
  seq: number | null
  reason: string
  effectiveDate: string
  detail: string
  newAnnualPremium: number
  newCoverage: number
  additionalPremium: number
  additionalDutyStamp: number
  additionalVat: number
  /** The premium BEFORE this endorsement — the read-only "current" figures
   *  shown while editing (so the diff still reads old → new correctly). */
  beforeAnnualPremium: number
  beforeCoverage: number
}

export interface EndorsementSubmit {
  type: string
  reason: string
  effectiveDate: string
  detail: string | null
  newAnnualPremium: number
  newCoverage: number | null
  additionalPremium: number
  additionalDutyStamp: number | null
  additionalVat: number | null
  // P1 — structured delta for the non-premium types (coverage / date change),
  // sent to the general endorsement endpoint as `changes`.
  changes?: Record<string, unknown>
}

const props = defineProps<{
  open: boolean
  /** Current policy figures — the "before" side of a NEW endorsement. */
  currentAnnualPremium: number
  currentCoverage: number
  /** Coverage window, for the remaining-days reference calc. */
  effectiveDate: string | null
  expiryDate: string | null
  /** When set, the modal opens in edit mode prefilled from this endorsement. */
  initial?: EndorsementInitial | null
  nextSeq?: number | null
  /** Installment term — when ≥2, premium figures are annual and we show the
   *  per-งวด equivalent so an installment policy isn't ambiguous (P4). */
  installmentTerm?: number | null
  /** Disable the submit while the parent's request is in flight. */
  saving?: boolean
  /** Backend validation errors keyed by field. */
  errors?: Record<string, string[]>
}>()

const isEditing = computed<boolean>(() => !!props.initial)
/** The "before" premium/coverage to show + diff against (edit vs new). */
const baseAnnualPremium = computed<number>(() =>
  props.initial ? props.initial.beforeAnnualPremium : props.currentAnnualPremium)
const baseCoverage = computed<number>(() =>
  props.initial ? props.initial.beforeCoverage : props.currentCoverage)

// P4 — on an installment policy the premium figures are ANNUAL; show the
// per-งวด equivalent (÷ term) so staff know what the yearly number means.
const isInstallment = computed<boolean>(() => (Number(props.installmentTerm) || 0) >= 2)
const perInstallmentHint = computed<string | null>(() => {
  if (!isInstallment.value) return null
  const term = Number(props.installmentTerm)
  const newP = Number(newAnnualPremium.value) || 0
  if (newP <= 0) return `แบ่งผ่อน ${term} งวด`
  return `≈ ${fmt(newP / term)} ต่องวด (${term} งวด)`
})

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'submit', payload: EndorsementSubmit): void
}>()

const type = ref<string>('endorsement.premium_change')
const isPremium = computed(() => type.value === 'endorsement.premium_change')
// P1 — each endorsement type gets the fields it actually changes, instead of
// every non-premium type collapsing to a single free-text note.
const isCoverage = computed(() => type.value === 'endorsement.coverage_change')
const isDate = computed(() => type.value === 'endorsement.date_change')
const seqLabel = computed<number | null>(() => (props.initial ? props.initial.seq : props.nextSeq ?? null))

// ── Form state ───────────────────────────────────────────────────────────
const reason = ref('')
const endorsementDate = ref('')
const detail = ref('')
const newAnnualPremium = ref<number | null>(null)
const newCoverage = ref<number | null>(null)
const additionalPremium = ref<number | null>(null)
const additionalDutyStamp = ref<number | null>(null)
const additionalVat = ref<number | null>(null)
// coverage-change: the new สุม assured; date-change: the new coverage window.
const changeCoverage = ref<number | null>(null)
const changeNewStart = ref('')
const changeNewEnd = ref('')
// C12 — tax split for the additional premium, so อากร/VAT aren't hand-keyed.
// 0 = ไม่มีภาษี (whole amount is net). Operator can still override any field.
const taxFormula = ref<TaxFormula>(1)
const TAX_FORMULAS: { value: TaxFormula; label: string }[] = [
  { value: 0, label: 'ไม่มีภาษี' },
  { value: 1, label: 'สูตร 1' },
  { value: 2, label: 'สูตร 2' },
  { value: 3, label: 'สูตร 3' },
  { value: 4, label: 'สูตร 4' },
]
// Track whether the operator has hand-edited a field, so auto-fill never
// clobbers a manual value.
const touchedAddPremium = ref(false)
const touchedTax = ref(false)

// Reset (or prefill, when editing) the form each time the modal opens.
watch(() => props.open, (open) => {
  if (!open) return
  // On every open, treat values as system-provided until the operator edits.
  touchedAddPremium.value = false
  touchedTax.value = false
  taxFormula.value = 1
  if (props.initial) {
    type.value = props.initial.type
    reason.value = props.initial.reason
    endorsementDate.value = props.initial.effectiveDate
    detail.value = props.initial.detail
    newAnnualPremium.value = props.initial.newAnnualPremium
    newCoverage.value = props.initial.newCoverage || null
    additionalPremium.value = props.initial.additionalPremium
    additionalDutyStamp.value = props.initial.additionalDutyStamp || null
    additionalVat.value = props.initial.additionalVat || null
    // Editing: keep the stored figures — don't let the auto-fill overwrite them.
    touchedAddPremium.value = true
    touchedTax.value = true
  } else {
    type.value = 'endorsement.premium_change'
    reason.value = ''
    endorsementDate.value = ''
    detail.value = ''
    newAnnualPremium.value = null
    newCoverage.value = props.currentCoverage || null
    additionalPremium.value = null
    additionalDutyStamp.value = null
    additionalVat.value = null
    changeCoverage.value = props.currentCoverage || null
    changeNewStart.value = props.effectiveDate ?? ''
    changeNewEnd.value = props.expiryDate ?? ''
  }
})

// ── Reference numbers (display-only) ─────────────────────────────────────
function parseDate(s: string | null): Date | null {
  if (!s) return null
  const d = new Date(s)
  return Number.isNaN(d.getTime()) ? null : d
}
const DAY = 1000 * 60 * 60 * 24

/** Days remaining from the endorsement date to policy expiry. */
const remainingDays = computed<number | null>(() => {
  const end = parseDate(props.expiryDate)
  const from = parseDate(endorsementDate.value)
  if (!end || !from) return null
  return Math.max(0, Math.round((end.getTime() - from.getTime()) / DAY))
})
/** Total days in the coverage window. */
const totalDays = computed<number | null>(() => {
  const start = parseDate(props.effectiveDate)
  const end = parseDate(props.expiryDate)
  if (!start || !end) return null
  return Math.max(1, Math.round((end.getTime() - start.getTime()) / DAY))
})
/** ส่วนต่างเบี้ยรายปี = ใหม่ − เดิม (annual). */
const annualDelta = computed<number>(() =>
  Math.round(Math.max(0, (Number(newAnnualPremium.value) || 0) - (Number(baseAnnualPremium.value) || 0)) * 100) / 100,
)
/** Suggested pro-rata additional premium (reference only). */
const suggestedProrata = computed<number | null>(() => {
  if (remainingDays.value === null || totalDays.value === null) return null
  if (annualDelta.value <= 0) return 0
  return Math.round(annualDelta.value * (remainingDays.value / totalDays.value) * 100) / 100
})

function applySuggestion(): void {
  if (suggestedProrata.value !== null) additionalPremium.value = suggestedProrata.value
}

// ── Validation ───────────────────────────────────────────────────────────
const canSubmit = computed<boolean>(() => {
  if (props.saving || reason.value.trim().length === 0 || !endorsementDate.value) return false
  if (isPremium.value) {
    return Number(newAnnualPremium.value) > 0 &&
      Number(newAnnualPremium.value) > Number(baseAnnualPremium.value) &&
      additionalPremium.value !== null &&
      Number(additionalPremium.value) >= 0
  }
  // coverage-change needs a new สุม assured; date-change needs the new window.
  if (isCoverage.value) return Number(changeCoverage.value) >= 0 && changeCoverage.value !== null
  if (isDate.value) return !!changeNewStart.value && !!changeNewEnd.value
  return true // cancel_reissue / other — reason + date are enough
})

function submit(): void {
  if (!canSubmit.value) return
  // P1 — build the structured delta + a readable detail line for the two
  // field-carrying non-premium types, so the history shows the actual change,
  // not just a free-text note.
  let changes: Record<string, unknown> | undefined
  let autoDetail: string | null = detail.value.trim() || null
  if (isCoverage.value) {
    changes = { coverageBefore: baseCoverage.value, coverageAfter: Number(changeCoverage.value) }
    autoDetail = `ทุนประกัน ${fmt(baseCoverage.value)} → ${fmt(Number(changeCoverage.value))}` + (detail.value.trim() ? ` · ${detail.value.trim()}` : '')
  } else if (isDate.value) {
    changes = {
      startBefore: props.effectiveDate, startAfter: changeNewStart.value,
      endBefore: props.expiryDate, endAfter: changeNewEnd.value,
    }
    autoDetail = `วันคุ้มครอง ${props.effectiveDate ?? '—'}→${changeNewStart.value} · สิ้นสุด ${props.expiryDate ?? '—'}→${changeNewEnd.value}` + (detail.value.trim() ? ` · ${detail.value.trim()}` : '')
  }
  emit('submit', {
    type: type.value,
    reason: reason.value.trim(),
    effectiveDate: endorsementDate.value,
    detail: autoDetail,
    newAnnualPremium: Number(newAnnualPremium.value),
    newCoverage: newCoverage.value !== null ? Number(newCoverage.value) : null,
    additionalPremium: Number(additionalPremium.value),
    additionalDutyStamp: additionalDutyStamp.value !== null ? Number(additionalDutyStamp.value) : null,
    additionalVat: additionalVat.value !== null ? Number(additionalVat.value) : null,
    changes,
  })
}

const additionalTotal = computed<number>(() =>
  Math.round(((Number(additionalPremium.value) || 0)
    + (Number(additionalDutyStamp.value) || 0)
    + (Number(additionalVat.value) || 0)) * 100) / 100,
)

// C12 auto-fill #1 — when เบี้ยใหม่ changes, default เบี้ยเพิ่มที่ต้องเก็บ to the
// annual increase (ใหม่ − เดิม) unless the operator has typed their own value.
// This removes the "why is เบี้ยเพิ่ม blank / do I compute it myself?" confusion.
watch(() => newAnnualPremium.value, () => {
  if (!isPremium.value || touchedAddPremium.value) return
  additionalPremium.value = annualDelta.value > 0 ? annualDelta.value : null
})
// C12 auto-fill #2 — derive อากร/VAT from เบี้ยเพิ่ม via the chosen สูตร, so they
// aren't hand-keyed. decomposeByFormula back-solves net/duty/vat from a gross;
// here เบี้ยเพิ่ม is treated as the gross, and we surface its duty + vat.
watch([() => additionalPremium.value, () => taxFormula.value], () => {
  if (!isPremium.value || touchedTax.value) return
  const gross = Number(additionalPremium.value) || 0
  if (gross <= 0) { additionalDutyStamp.value = null; additionalVat.value = null; return }
  const parts = decomposeByFormula(gross, taxFormula.value)
  additionalDutyStamp.value = parts.duty || null
  additionalVat.value = parts.vat || null
})

function typeKey(full: string): string {
  return full.replace('endorsement.', '')
}
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" data-testid="endorsement-modal">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-2xl max-h-[90vh] overflow-y-auto">
      <div class="flex items-center justify-between px-5 py-4 border-b border-slate-100">
        <div>
          <div class="flex items-center gap-2">
            <h3 class="font-semibold text-slate-900">{{ isEditing ? t('endorsement.editTitle') : t('endorsement.modalTitle') }}</h3>
            <span v-if="seqLabel" data-testid="endorsement-modal-seq"
              class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-amber-50 text-amber-800 ring-1 ring-amber-200 text-xs font-semibold">
              ${{ seqLabel }} · {{ t('periodBadge.endorsement', { n: seqLabel }) }}
            </span>
          </div>
          <p class="text-xs text-slate-500 mt-0.5">{{ isPremium ? t('endorsement.modalSubtitle') : t('endorsement.generalSubtitle') }}</p>
        </div>
        <button type="button" @click="emit('close')" class="text-slate-400 hover:text-slate-600">
          <i class="pi pi-times" />
        </button>
      </div>

      <div class="p-5 space-y-5">
        <div>
          <div class="text-xs font-medium text-slate-600 mb-1.5">{{ t('endorsement.typeLabel') }}</div>
          <div class="flex flex-wrap gap-2" data-testid="endorsement-type-picker">
            <button v-for="tp in ENDORSEMENT_TYPES" :key="tp" type="button"
              :disabled="isEditing && tp !== type"
              :data-testid="`endorsement-type-${typeKey(tp)}`"
              :class="[
                'px-3 py-1.5 rounded-lg text-sm border transition',
                tp === type ? 'bg-brand-600 border-brand-600 text-white' : 'bg-white border-slate-200 text-slate-700 hover:border-brand-300',
                isEditing && tp !== type ? 'opacity-40 cursor-not-allowed' : '',
              ]"
              @click="type = tp">
              {{ t(`endorsement.types.${typeKey(tp)}`) }}
            </button>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <FormField :label="t('endorsement.effectiveDate')" required errorKey="effectiveDate" :errors="errors">
            <DateInput v-model="endorsementDate" />
          </FormField>
          <FormField :label="t('endorsement.reason')" required errorKey="reason" :errors="errors">
            <input type="text" v-model="reason" :placeholder="t('endorsement.reasonPlaceholder')" data-testid="endorsement-reason"
              class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
          </FormField>
        </div>

        <!-- P1 — เปลี่ยนความคุ้มครอง: edit the sum-assured (เดิม → ใหม่). -->
        <div v-if="isCoverage" class="rounded-lg border border-slate-200 p-4 grid grid-cols-1 md:grid-cols-2 gap-4">
          <FormField label="ทุนประกันเดิม">
            <div class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-1.5 text-sm text-slate-600">{{ fmt(baseCoverage) }}</div>
          </FormField>
          <FormField label="ทุนประกันใหม่" required>
            <input type="number" min="0" step="1" v-model.number="changeCoverage" data-testid="endorsement-new-coverage"
              class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
          </FormField>
        </div>

        <!-- P1 — เปลี่ยนวันที่คุ้มครอง: edit the coverage window (เดิม → ใหม่). -->
        <div v-if="isDate" class="rounded-lg border border-slate-200 p-4 grid grid-cols-1 md:grid-cols-2 gap-4">
          <FormField label="วันเริ่มคุ้มครองเดิม">
            <div class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-1.5 text-sm text-slate-600">{{ props.effectiveDate ?? '—' }}</div>
          </FormField>
          <FormField label="วันเริ่มคุ้มครองใหม่" required>
            <DateInput v-model="changeNewStart" placeholder="วว/ดด/ปปปป"
              input-class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
          </FormField>
          <FormField label="วันสิ้นสุดเดิม">
            <div class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-1.5 text-sm text-slate-600">{{ props.expiryDate ?? '—' }}</div>
          </FormField>
          <FormField label="วันสิ้นสุดใหม่" required>
            <DateInput v-model="changeNewEnd" placeholder="วว/ดด/ปปปป"
              input-class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
          </FormField>
        </div>

        <FormField v-if="!isPremium" :label="isCoverage || isDate ? 'หมายเหตุเพิ่มเติม' : t('endorsement.detail')" errorKey="detail" :errors="errors">
          <textarea v-model="detail" rows="3" :placeholder="t('endorsement.detailPlaceholder')" data-testid="endorsement-detail"
            class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
        </FormField>

        <template v-if="isPremium">
          <div class="rounded-lg border border-slate-200 p-4 space-y-3">
            <div class="text-sm font-medium text-slate-700">{{ t('endorsement.premiumSection') }}</div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <FormField :label="t('endorsement.currentPremium')">
                <div class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-1.5 text-sm text-slate-600">
                  {{ fmt(baseAnnualPremium) }}
                </div>
                <p v-if="isInstallment" class="text-[10px] text-slate-400 mt-1">
                  ≈ {{ fmt(baseAnnualPremium / Number(installmentTerm)) }} ต่องวด
                </p>
              </FormField>
              <FormField :label="t('endorsement.newPremium')" required errorKey="newAnnualPremium" :errors="errors">
                <input type="number" min="0" step="0.01" v-model.number="newAnnualPremium"
                  class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
                <!-- P4 — per-งวด equivalent for installment policies, so the
                     "รายปี" figure isn't ambiguous on a monthly plan. -->
                <p v-if="perInstallmentHint" class="text-[10px] text-slate-500 mt-1">
                  <i class="pi pi-info-circle mr-0.5" />{{ perInstallmentHint }}
                </p>
              </FormField>
              <FormField :label="t('endorsement.currentCoverage')">
                <div class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-1.5 text-sm text-slate-600">
                  {{ fmt(baseCoverage) }}
                </div>
              </FormField>
              <FormField :label="t('endorsement.newCoverage')" :hint="t('endorsement.newCoverageHint')">
                <input type="number" min="0" step="1" v-model.number="newCoverage"
                  class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
              </FormField>
            </div>
          </div>

          <div v-if="annualDelta > 0" class="rounded-lg bg-brand-50 border border-brand-100 p-4 text-xs text-slate-600 space-y-1">
            <div class="font-medium text-slate-700 mb-1">{{ t('endorsement.referenceTitle') }}</div>
            <div class="flex justify-between"><span>{{ t('endorsement.annualDelta') }}</span><span>{{ fmt(annualDelta) }}</span></div>
            <div v-if="remainingDays !== null && totalDays !== null" class="flex justify-between">
              <span>{{ t('endorsement.remainingRatio') }}</span><span>{{ remainingDays }} / {{ totalDays }} {{ t('endorsement.days') }}</span>
            </div>
            <div v-if="suggestedProrata !== null" class="flex justify-between font-medium text-brand-700">
              <span>{{ t('endorsement.suggestedProrata') }}</span>
              <span class="flex items-center gap-2">
                {{ fmt(suggestedProrata) }}
                <button type="button" @click="applySuggestion"
                  class="px-2 py-0.5 rounded bg-brand-600 text-white text-[10px] hover:bg-brand-700">
                  {{ t('endorsement.useSuggestion') }}
                </button>
              </span>
            </div>
          </div>

          <div class="rounded-lg border border-slate-200 p-4 space-y-3">
            <div class="flex items-center justify-between flex-wrap gap-2">
              <div class="text-sm font-medium text-slate-700">{{ t('endorsement.additionalSection') }}</div>
              <!-- C12 — tax split auto-computes from เบี้ยเพิ่ม via the chosen
                   สูตร so อากร/VAT aren't hand-keyed. Changing a field by hand
                   stops the auto-fill for that field. -->
              <div class="inline-flex rounded-lg border border-slate-200 overflow-hidden">
                <button v-for="f in TAX_FORMULAS" :key="f.value" type="button"
                  @click="taxFormula = f.value; touchedTax = false"
                  :class="['px-2.5 py-1 text-xs', taxFormula === f.value && !touchedTax ? 'bg-brand-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']">
                  {{ f.label }}
                </button>
              </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
              <FormField :label="t('endorsement.additionalPremium')" required errorKey="additionalPremium" :errors="errors">
                <input type="number" min="0" step="0.01" v-model.number="additionalPremium" @input="touchedAddPremium = true"
                  class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
              </FormField>
              <FormField :label="t('endorsement.additionalDuty')">
                <input type="number" min="0" step="0.01" v-model.number="additionalDutyStamp" @input="touchedTax = true"
                  class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
              </FormField>
              <FormField :label="t('endorsement.additionalVat')">
                <input type="number" min="0" step="0.01" v-model.number="additionalVat" @input="touchedTax = true"
                  class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
              </FormField>
            </div>
            <div class="flex justify-between text-sm font-medium text-slate-800 pt-1 border-t border-slate-100">
              <span>{{ t('endorsement.additionalTotal') }}</span>
              <span>{{ fmt(additionalTotal) }}</span>
            </div>
          </div>
        </template>
      </div>

      <div class="flex items-center justify-end gap-2 px-5 py-4 border-t border-slate-100">
        <button type="button" @click="emit('close')"
          class="px-3 py-1.5 rounded-lg text-sm text-slate-600 hover:bg-slate-100">
          {{ t('endorsement.cancel') }}
        </button>
        <button type="button" @click="submit" :disabled="!canSubmit" data-testid="endorsement-submit"
          class="px-4 py-1.5 rounded-lg text-sm bg-brand-600 text-white hover:bg-brand-700 disabled:opacity-50 disabled:cursor-not-allowed">
          {{ saving ? t('endorsement.saving') : (isEditing ? t('endorsement.saveEdit') : t('endorsement.confirm')) }}
        </button>
      </div>
    </div>
  </div>
</template>
