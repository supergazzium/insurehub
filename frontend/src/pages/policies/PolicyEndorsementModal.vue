<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import FormField from '../../components/FormField.vue'
import DateInput from '../../components/DateInput.vue'
import { useI18n } from 'vue-i18n'

// ปรับเบี้ย + ความคุ้มครอง are merged into one type (premium changes drive
// coverage changes); วันที่คุ้มครอง stays separate.
const ENDORSEMENT_PICK = [
  'endorsement.premium_coverage_change', // ปรับเบี้ย / ความคุ้มครอง (รวม)
  'endorsement.date_change',             // เปลี่ยนวันที่คุ้มครอง
] as const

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
  /** ปรับเบี้ย — direction + positive magnitudes (derived from the signed payload). */
  direction: 'increase' | 'decrease'
  additionalPremium: number
  additionalDutyStamp: number
  additionalVat: number
  /** เปลี่ยนความคุ้มครอง / เปลี่ยนวันที่คุ้มครอง. */
  newCoverage: number
  newExpiryDate: string
  beforeCoverage: number
  beforeExpiryDate: string
}

export interface EndorsementSubmit {
  type: string
  reason: string
  effectiveDate: string
  // premium_change / merged premium_coverage_change
  direction?: 'increase' | 'decrease'
  additionalPremium?: number
  additionalDutyStamp?: number | null
  additionalVat?: number | null
  // coverage_change / merged premium_coverage_change
  newCoverage?: number | null
  // date_change
  newExpiryDate?: string | null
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
  /** Disable the submit while the parent's request is in flight. */
  saving?: boolean
  /** Backend validation errors keyed by field. */
  errors?: Record<string, string[]>
}>()

const isEditing = computed<boolean>(() => !!props.initial)
const baseCoverage = computed<number>(() =>
  props.initial ? props.initial.beforeCoverage : props.currentCoverage)
const baseExpiry = computed<string>(() =>
  props.initial ? props.initial.beforeExpiryDate : (props.expiryDate ?? ''))

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'submit', payload: EndorsementSubmit): void
}>()

const type = ref<string>('endorsement.premium_coverage_change')
// Merged premium+coverage form. Legacy rows (premium_change / coverage_change)
// still open in edit mode and render their own fields via these flags.
const isMerged = computed(() => type.value === 'endorsement.premium_coverage_change')
const isPremium = computed(() => type.value === 'endorsement.premium_change' || isMerged.value)
const isCoverage = computed(() => type.value === 'endorsement.coverage_change' || isMerged.value)
const isDate = computed(() => type.value === 'endorsement.date_change')
const seqLabel = computed<number | null>(() => (props.initial ? props.initial.seq : props.nextSeq ?? null))

// ── Form state ───────────────────────────────────────────────────────────
const reason = ref('')                 // single auto-expand รายละเอียด/เหตุผล
const endorsementDate = ref('')        // วันที่มีผล (effectiveDate)
const direction = ref<'increase' | 'decrease'>('increase')  // ปรับเบี้ย
const additionalPremium = ref<number | null>(null)          // positive magnitude
const additionalDutyStamp = ref<number | null>(null)
const additionalVat = ref<number | null>(null)
const newCoverage = ref<number | null>(null)                // เปลี่ยนความคุ้มครอง
const newExpiryDate = ref('')                               // เปลี่ยนวันที่คุ้มครอง

// Reset (or prefill, when editing) the form each time the modal opens.
watch(() => props.open, (open) => {
  if (!open) return
  if (props.initial) {
    type.value = props.initial.type
    reason.value = props.initial.reason
    endorsementDate.value = props.initial.effectiveDate
    direction.value = props.initial.direction
    additionalPremium.value = props.initial.additionalPremium || null
    additionalDutyStamp.value = props.initial.additionalDutyStamp || null
    additionalVat.value = props.initial.additionalVat || null
    newCoverage.value = props.initial.newCoverage || null
    newExpiryDate.value = props.initial.newExpiryDate || ''
  } else {
    type.value = 'endorsement.premium_coverage_change'
    reason.value = ''
    endorsementDate.value = ''
    direction.value = 'increase'
    additionalPremium.value = null
    additionalDutyStamp.value = null
    additionalVat.value = null
    newCoverage.value = props.currentCoverage || null
    newExpiryDate.value = props.expiryDate ?? ''
  }
})

// Sum of the positive magnitudes (the sign is applied server-side from direction).
const additionalTotal = computed<number>(() =>
  Math.round(((Number(additionalPremium.value) || 0)
    + (Number(additionalDutyStamp.value) || 0)
    + (Number(additionalVat.value) || 0)) * 100) / 100,
)

// ── Validation ───────────────────────────────────────────────────────────
const canSubmit = computed<boolean>(() => {
  if (props.saving || reason.value.trim().length === 0 || !endorsementDate.value) return false
  if (isMerged.value) {
    // Premium adjustment required (can be 0); coverage optional (prefilled).
    return additionalPremium.value !== null && Number(additionalPremium.value) >= 0
  }
  if (type.value === 'endorsement.premium_change') return additionalPremium.value !== null && Number(additionalPremium.value) >= 0
  if (type.value === 'endorsement.coverage_change') return newCoverage.value !== null && Number(newCoverage.value) >= 0
  if (isDate.value) return !!newExpiryDate.value
  return false
})

function submit(): void {
  if (!canSubmit.value) return
  const base = { type: type.value, reason: reason.value.trim(), effectiveDate: endorsementDate.value }
  if (isMerged.value) {
    emit('submit', {
      ...base,
      direction: direction.value,
      additionalPremium: Number(additionalPremium.value),
      additionalDutyStamp: additionalDutyStamp.value !== null ? Number(additionalDutyStamp.value) : null,
      additionalVat: additionalVat.value !== null ? Number(additionalVat.value) : null,
      newCoverage: newCoverage.value !== null ? Number(newCoverage.value) : null,
    })
  } else if (type.value === 'endorsement.premium_change') {
    emit('submit', {
      ...base,
      direction: direction.value,
      additionalPremium: Number(additionalPremium.value),
      additionalDutyStamp: additionalDutyStamp.value !== null ? Number(additionalDutyStamp.value) : null,
      additionalVat: additionalVat.value !== null ? Number(additionalVat.value) : null,
    })
  } else if (type.value === 'endorsement.coverage_change') {
    emit('submit', { ...base, newCoverage: Number(newCoverage.value) })
  } else {
    emit('submit', { ...base, newExpiryDate: newExpiryDate.value })
  }
}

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
          <p class="text-xs text-slate-500 mt-0.5">{{ t('endorsement.modalSubtitle') }}</p>
        </div>
        <button type="button" @click="emit('close')" class="text-slate-400 hover:text-slate-600">
          <i class="pi pi-times" />
        </button>
      </div>

      <div class="p-5 space-y-5">
        <div>
          <div class="text-xs font-medium text-slate-600 mb-1.5">{{ t('endorsement.typeLabel') }}</div>
          <div class="flex flex-wrap gap-2" data-testid="endorsement-type-picker">
            <button v-for="tp in ENDORSEMENT_PICK" :key="tp" type="button"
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

        <!-- Common fields: วันที่มีผล + a single auto-expand รายละเอียด/เหตุผล. -->
        <FormField :label="t('endorsement.effectiveDate')" required errorKey="effectiveDate" :errors="errors">
          <DateInput v-model="endorsementDate" />
        </FormField>
        <FormField :label="t('endorsement.reason')" required errorKey="reason" :errors="errors">
          <textarea v-model="reason" v-autosize rows="2" :placeholder="t('endorsement.reasonPlaceholder')" data-testid="endorsement-reason"
            class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
        </FormField>

        <!-- A) ความคุ้มครอง (เดิม → ใหม่) — shown first; required only on the
             legacy coverage_change type, optional on the merged form. -->
        <div v-if="isCoverage" class="rounded-lg border border-slate-200 p-4 grid grid-cols-1 md:grid-cols-2 gap-4">
          <FormField :label="t('endorsement.currentCoverage')">
            <div class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-1.5 text-sm text-slate-600">{{ fmt(baseCoverage) }}</div>
          </FormField>
          <FormField :label="t('endorsement.newCoverage2')" :required="!isMerged" errorKey="newCoverage" :errors="errors">
            <input type="number" min="0" step="1" v-model.number="newCoverage" data-testid="endorsement-new-coverage"
              class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
            <p v-if="isMerged" class="mt-1 text-[11px] text-slate-400">ไม่เปลี่ยน = คงความคุ้มครองเดิม (ปรับเฉพาะเบี้ย)</p>
          </FormField>
        </div>

        <!-- B) ปรับเบี้ย — เพิ่ม/ลด toggle + amounts (own-sale pro-rata) -->
        <div v-if="isPremium" class="rounded-lg border border-slate-200 p-4 space-y-3">
          <div class="inline-flex rounded-lg border border-slate-200 overflow-hidden" data-testid="endorsement-direction">
            <button type="button" @click="direction='increase'" data-testid="endorsement-dir-increase"
              :class="direction==='increase' ? 'bg-emerald-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50'"
              class="px-3 py-1.5 text-sm">{{ t('endorsement.dir.increase') }}</button>
            <button type="button" @click="direction='decrease'" data-testid="endorsement-dir-decrease"
              :class="direction==='decrease' ? 'bg-rose-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50'"
              class="px-3 py-1.5 text-sm">{{ t('endorsement.dir.decrease') }}</button>
          </div>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <FormField :label="direction==='increase' ? t('endorsement.addlToCollect') : t('endorsement.addlToRefund')"
              required errorKey="additionalPremium" :errors="errors">
              <input type="number" min="0" step="0.01" v-model.number="additionalPremium" data-testid="endorsement-additional"
                class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
            </FormField>
            <FormField :label="t('endorsement.additionalDuty')">
              <input type="number" min="0" step="0.01" v-model.number="additionalDutyStamp"
                class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
            </FormField>
            <FormField :label="t('endorsement.additionalVat')">
              <input type="number" min="0" step="0.01" v-model.number="additionalVat"
                class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm focus:outline-none focus:border-brand-400" />
            </FormField>
          </div>
          <div class="flex justify-between text-sm font-medium pt-1 border-t border-slate-100"
            :class="direction==='increase' ? 'text-emerald-700' : 'text-rose-700'">
            <span>{{ direction==='increase' ? t('endorsement.addlTotalCollect') : t('endorsement.addlTotalRefund') }}</span>
            <span>{{ direction==='increase' ? '+' : '−' }}{{ fmt(additionalTotal) }}</span>
          </div>
        </div>

        <!-- C) เปลี่ยนวันที่คุ้มครอง (expiry only) -->
        <div v-else-if="isDate" class="rounded-lg border border-slate-200 p-4 grid grid-cols-1 md:grid-cols-2 gap-4">
          <FormField :label="t('endorsement.currentExpiry')">
            <div class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-1.5 text-sm text-slate-600">{{ baseExpiry || '—' }}</div>
          </FormField>
          <FormField :label="t('endorsement.newExpiry')" required errorKey="newExpiryDate" :errors="errors">
            <DateInput v-model="newExpiryDate" data-testid="endorsement-new-expiry" />
          </FormField>
        </div>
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
