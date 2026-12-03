<script setup lang="ts">
// Standalone payment hub — /policies/:id/payments. Mounts the same
// PolicyPaymentPanel as the wizard, but sources its props from the SAVED policy
// (fetchPolicy) instead of the live wizard form — fixing the coupling bug where
// an unsaved premium edit skewed the plan preview / schedule (B1). Recording a
// payment no longer requires loading the 3000-line editor (P6).
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { fetchPolicy } from '../../api/policies'
import { fetchProduct, type PremiumMode } from '../../api/products'
import { ApiError } from '../../api/client'
import PolicyPaymentPanel from './PolicyPaymentPanel.vue'
import type { ExpectedPremium } from './PolicyPaymentModal.vue'

const route = useRoute()
const router = useRouter()
const id = computed(() => String(route.params.id))

const policy = ref<Record<string, unknown> | null>(null)
const allowedModes = ref<PremiumMode[] | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)

const num = (v: unknown): number => Number(v) || 0

const premium = computed(() => (policy.value?.premium ?? {}) as Record<string, unknown>)
const installment = computed(() => (policy.value?.installment ?? {}) as Record<string, unknown>)

const expected = computed<ExpectedPremium>(() => ({
  netPremium: num(premium.value.net),
  dutyStamp: num(premium.value.dutyStamp),
  vat: num(premium.value.vat),
  totalPremiumPaid: num(premium.value.totalPaid),
  discountAmount: num(installment.value.discountAmount),
  commissionAmount: 0,
}))

const installmentCount = computed(() => {
  const t = Number(installment.value.term ?? policy.value?.installmentTerm) || 0
  return t > 1 ? t : 1
})
const installmentMode = computed(() => (installment.value.mode ?? policy.value?.installmentMode ?? null) as string | null)
const premiumMode = computed(() => (policy.value?.premiumMode ?? null) as string | null)
const typeOfPaid = computed(() => (installment.value.typeOfPaid ?? policy.value?.typeOfPaid ?? null) as string | null)
const carrierLabel = computed(() => (policy.value?.carrierName ?? '') as string)
// Base the plan/preview on main + Σ riders (server-computed, matches
// InstallmentSchedule::plan()). Fall back to main alone for older payloads.
const mainPremium = computed(() =>
  num(premium.value.mainPlusRider ?? premium.value.main ?? policy.value?.mainPremium),
)
const compulsoryPremium = computed(() => num(premium.value.compulsory))
// พ.ร.บ. is motor-only — the plan dialog shows its field only when this is true.
const isMotor = computed(() =>
  ((policy.value?.risk as { kind?: string } | undefined)?.kind ?? policy.value?.productType) === 'motor',
)
const title = computed(() => (policy.value?.policyNo ?? policy.value?.applicationNo ?? '—') as string)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const res = await fetchPolicy(id.value)
    policy.value = res.data as unknown as Record<string, unknown>
    const pid = policy.value?.productId
    if (pid) {
      try {
        const prod = await fetchProduct(String(pid))
        allowedModes.value = (prod.data as unknown as { effectivePremiumModes?: PremiumMode[] }).effectivePremiumModes ?? null
      } catch { allowedModes.value = null }
    }
  } catch (e: unknown) {
    error.value = e instanceof ApiError ? e.message : 'โหลดข้อมูลกรมธรรม์ไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

// The policy already exists on this route, so ensureDraft is a no-op.
async function ensureDraft(): Promise<void> { /* policy already saved */ }

onMounted(load)
</script>

<template>
  <div class="mx-auto max-w-4xl px-4 py-6">
    <button type="button" class="mb-4 flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"
      @click="router.back()">
      <i class="pi pi-arrow-left" /> กลับ
    </button>

    <div v-if="loading" class="py-16 text-center text-slate-400">กำลังโหลด…</div>
    <div v-else-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</div>

    <template v-else-if="policy">
      <header class="mb-4">
        <h1 class="text-xl font-semibold text-slate-800">การชำระเงิน</h1>
        <p class="mt-0.5 text-sm text-slate-500">
          กรมธรรม์ {{ title }}
          <button type="button" class="ml-2 text-brand-600 hover:underline"
            @click="router.push({ name: 'policy-edit-draft', params: { id } })">
            เปิดกรมธรรม์
          </button>
        </p>
      </header>

      <PolicyPaymentPanel
        :policy-id="id"
        :expected="expected"
        :carrier-label="carrierLabel"
        :installment-count="installmentCount"
        :main-premium="mainPremium"
        :compulsory-premium="compulsoryPremium"
        :is-motor="isMotor"
        :installment-mode="installmentMode"
        :premium-mode="premiumMode"
        :type-of-paid="typeOfPaid"
        :allowed-modes="allowedModes"
        :show-reminders="true"
        :ensure-draft="ensureDraft"
        @changed="load"
      />
    </template>
  </div>
</template>
