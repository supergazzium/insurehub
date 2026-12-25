<script setup lang="ts">
/**
 * แคมเปญของฉัน — the agent-portal campaign cards.
 *
 * Spec §02 ("การ์ดบนหน้า Agent"). Three states per card:
 *   not joined    — name / reward / period / basis / target only, plus i for
 *                   the description and the participating products. NO
 *                   performance figures: the spec is explicit that an agent who
 *                   has not pressed เข้าร่วม has no ยอด, no อันดับ, no สิทธิ์แลก.
 *   กำลังสะสม     — progress bar + "เหลืออีก N", Redeem disabled.
 *   ถึงเป้า        — real total + remaining slots (or ไม่จำกัด), Redeem enabled
 *                   while slots remain and the deadline has not passed.
 *   จองสิทธิ์แล้ว  — request no. + queue + status, then tracking once shipped.
 *
 * Every gate shown here is also enforced server-side; `canJoin` / `canRedeem`
 * come from the API precisely so the button state cannot disagree with what
 * the endpoint would do.
 */
import { ref, computed, onMounted } from 'vue'
import {
  fetchMyCampaigns,
  fetchMyCampaign,
  joinMyCampaign,
  redeemMyCampaign,
  formatProgress,
  formatRemaining,
  formatTarget,
  REDEMPTION_BADGE,
  type MyCampaignCard,
} from '../../api/campaigns'
import { ApiError } from '../../api/client'
import { thaiDate, thaiDateTime } from '../../utils/thaiDate'

const cards = ref<MyCampaignCard[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
/** Per-card busy flag so one join doesn't disable every button. */
const busyId = ref<string | null>(null)
const notice = ref<string | null>(null)

/** The card expanded via the i button. */
const detail = ref<MyCampaignCard | null>(null)

const hasCards = computed(() => cards.value.length > 0)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    cards.value = await fetchMyCampaigns()
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ'
  } finally {
    loading.value = false
  }
}

/** Pull the first validation message out of a 422 so the agent sees the reason. */
function messageOf(e: unknown, fallback: string): string {
  if (e instanceof ApiError) {
    const errors = e.body?.errors
    if (errors) {
      for (const key of Object.keys(errors)) {
        // `code` is a machine value (QUOTA_FULL, …) — show the human message.
        if (key !== 'code' && errors[key]?.[0]) return errors[key][0]
      }
    }
    return e.message || fallback
  }
  return e instanceof Error ? e.message : fallback
}

async function join(card: MyCampaignCard): Promise<void> {
  busyId.value = card.id
  notice.value = null
  error.value = null
  try {
    await joinMyCampaign(card.id)
    // Re-fetch rather than patching locally: joining is what unlocks the
    // performance fields, and the server is the only thing that knows them.
    await load()
    notice.value = `เข้าร่วม "${card.name ?? card.campaignCode}" เรียบร้อยแล้ว`
  } catch (e) {
    error.value = messageOf(e, 'เข้าร่วมไม่สำเร็จ')
  } finally {
    busyId.value = null
  }
}

async function redeem(card: MyCampaignCard): Promise<void> {
  busyId.value = card.id
  notice.value = null
  error.value = null
  try {
    const result = await redeemMyCampaign(card.id)
    await load()
    notice.value = `จองสิทธิ์สำเร็จ เลขคำขอ ${result.requestNo} (ลำดับที่ ${result.queueNo})`
  } catch (e) {
    error.value = messageOf(e, 'แลกรางวัลไม่สำเร็จ')
  } finally {
    busyId.value = null
  }
}

async function openDetail(card: MyCampaignCard): Promise<void> {
  detail.value = card
  try {
    // Detail adds the participating-products list.
    detail.value = await fetchMyCampaign(card.id)
  } catch {
    // Keep the list payload we already have rather than blanking the dialog.
  }
}

function periodLabel(card: MyCampaignCard): string {
  if (!card.startDate || !card.endDate) return '—'
  return `${thaiDate(card.startDate)} ถึง ${thaiDate(card.endDate)}`
}

/** Bar width caps at 100% even when the real figure exceeds target (TC-20). */
function barWidth(card: MyCampaignCard): string {
  return `${Math.min(100, Math.max(0, card.progressPercent ?? 0))}%`
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <header class="rounded-xl bg-gradient-to-r from-brand-600 to-brand-500 text-white p-6">
      <div class="text-sm opacity-90">แคมเปญกระตุ้นยอด</div>
      <h1 class="text-2xl font-semibold mt-1">แคมเปญของฉัน</h1>
      <p class="text-sm opacity-90 mt-2">
        แคมเปญที่คุณได้รับสิทธิ์เข้าร่วม พร้อมความคืบหน้าและการแลกรางวัล
      </p>
    </header>

    <div v-if="notice" class="card p-3 bg-emerald-50 border-emerald-200 text-emerald-800 text-sm flex items-start gap-2">
      <i class="pi pi-check-circle mt-0.5" /><span>{{ notice }}</span>
    </div>
    <div v-if="error" class="card p-3 bg-rose-50 border-rose-200 text-rose-800 text-sm flex items-start gap-2">
      <i class="pi pi-exclamation-triangle mt-0.5" /><span>{{ error }}</span>
    </div>

    <div v-if="loading" class="card p-8 text-center text-slate-500">
      <i class="pi pi-spin pi-spinner text-2xl" />
      <p class="text-sm mt-2">กำลังโหลด…</p>
    </div>

    <!-- No campaign is visible to this agent. -->
    <section v-else-if="!hasCards" class="card p-8 text-center">
      <div class="w-14 h-14 mx-auto rounded-full bg-slate-100 text-slate-400 flex items-center justify-center text-2xl">
        <i class="pi pi-megaphone" />
      </div>
      <h2 class="text-base font-semibold text-slate-900 mt-4">ยังไม่มีแคมเปญที่คุณเข้าร่วมได้</h2>
      <p class="text-sm text-slate-500 mt-2 max-w-md mx-auto">
        เมื่อทีมงานเปิดแคมเปญและกำหนดให้คุณเห็นการ์ด แคมเปญจะแสดงที่หน้านี้
        คุณต้องกด “เข้าร่วม” ด้วยตัวเองก่อน จึงจะเริ่มนับผลงานและมีสิทธิ์แลกรางวัล
      </p>
    </section>

    <div v-else class="grid grid-cols-1 lg:grid-cols-2 gap-4">
      <article v-for="card in cards" :key="card.id" class="card p-5 flex flex-col gap-4">
        <!-- Title row -->
        <div class="flex items-start gap-3">
          <div class="flex-1 min-w-0">
            <div class="flex items-center gap-2 text-xs text-slate-400">
              <span>{{ card.campaignCode }}</span>
              <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">{{ card.statusLabel }}</span>
            </div>
            <h2 class="text-lg font-semibold text-slate-900 mt-1 truncate">{{ card.name ?? '—' }}</h2>
            <p class="text-sm text-slate-600 mt-0.5">
              <i class="pi pi-gift text-slate-400 mr-1" />{{ card.rewardName ?? '—' }}
              <span v-if="card.piecesPerSlot > 1" class="text-xs text-slate-400">
                ({{ card.piecesPerSlot }} ชิ้นต่อสิทธิ์)
              </span>
            </p>
          </div>
          <button
            class="shrink-0 w-8 h-8 rounded-full border border-slate-200 text-slate-500 hover:bg-slate-50"
            title="รายละเอียดและผลิตภัณฑ์ที่ร่วมรายการ"
            @click="openDetail(card)">
            <i class="pi pi-info" />
          </button>
        </div>

        <!-- Period / basis / target — always shown, even before joining. -->
        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
          <div>
            <dt class="text-xs text-slate-400">ระยะเวลา</dt>
            <dd class="text-slate-700">{{ periodLabel(card) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-slate-400">เกณฑ์วันที่</dt>
            <dd class="text-slate-700">
              {{ card.dateBasis === 'coverage' ? 'วันที่เริ่มคุ้มครอง' : 'วันที่แจ้งงาน' }}
            </dd>
          </div>
          <div>
            <dt class="text-xs text-slate-400">เป้าหมายต่อรหัส</dt>
            <dd class="text-slate-900 font-medium">{{ formatTarget(card) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-slate-400">สิทธิ์คงเหลือ</dt>
            <dd class="text-slate-700">
              <span v-if="card.unlimited" class="px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 text-xs">
                ไม่จำกัด
              </span>
              <span v-else>{{ card.remainingQuota }}</span>
            </dd>
          </div>
        </dl>

        <!-- Not joined: no performance at all, just the invitation. -->
        <div v-if="!card.joined" class="rounded-lg bg-slate-50 p-4 text-center">
          <p class="text-sm text-slate-600">
            กด “เข้าร่วม” เพื่อเริ่มนับผลงานของคุณในแคมเปญนี้
          </p>
          <button
            class="mt-3 w-full sm:w-auto rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40 disabled:cursor-not-allowed"
            :disabled="!card.canJoin || busyId === card.id"
            @click="join(card)">
            <i v-if="busyId === card.id" class="pi pi-spin pi-spinner mr-1" />
            เข้าร่วม
          </button>
          <p v-if="!card.canJoin" class="text-xs text-slate-400 mt-2">
            แคมเปญนี้ปิดรับการเข้าร่วมแล้ว
          </p>
        </div>

        <!-- Joined: progress + redeem. -->
        <template v-else>
          <div>
            <div class="flex items-baseline justify-between text-sm">
              <span class="font-medium text-slate-900">{{ formatProgress(card) }}</span>
              <span class="text-slate-500">{{ card.progressPercent ?? 0 }}%</span>
            </div>
            <div class="mt-1.5 h-2 rounded-full bg-slate-100 overflow-hidden">
              <div
                class="h-full rounded-full transition-all"
                :class="card.achieved ? 'bg-emerald-500' : 'bg-brand-500'"
                :style="{ width: barWidth(card) }" />
            </div>
            <p v-if="formatRemaining(card)" class="text-xs text-slate-500 mt-1.5">
              {{ formatRemaining(card) }}
            </p>
            <p v-else-if="card.achieved" class="text-xs text-emerald-700 mt-1.5">
              <i class="pi pi-check-circle mr-1" />ถึงเป้าหมายแล้ว
            </p>
            <p v-if="card.redeemDeadline && !card.redemption" class="text-[11px] text-slate-400 mt-1">
              หมดเขตแลกรางวัล {{ thaiDateTime(card.redeemDeadline) }}
            </p>
          </div>

          <!-- Already reserved: show the request, not a button. -->
          <div v-if="card.redemption" class="rounded-lg border border-slate-200 p-3 text-sm">
            <div class="flex items-center justify-between">
              <span class="text-slate-500 text-xs">เลขคำขอ</span>
              <span class="font-medium text-slate-900">{{ card.redemption.requestNo }}</span>
            </div>
            <div class="flex items-center justify-between mt-1">
              <span class="text-slate-500 text-xs">ลำดับที่</span>
              <span class="text-slate-700">{{ card.redemption.queueNo }}</span>
            </div>
            <div class="flex items-center justify-between mt-1">
              <span class="text-slate-500 text-xs">สถานะ</span>
              <span class="px-1.5 py-0.5 rounded text-xs" :class="REDEMPTION_BADGE[card.redemption.status]">
                {{ card.redemption.statusLabel }}
              </span>
            </div>
            <div v-if="card.redemption.deliveryMethodLabel" class="flex items-center justify-between mt-1">
              <span class="text-slate-500 text-xs">วิธีส่งมอบ</span>
              <span class="text-slate-700">{{ card.redemption.deliveryMethodLabel }}</span>
            </div>
            <div v-if="card.redemption.trackingNo" class="flex items-center justify-between mt-1">
              <span class="text-slate-500 text-xs">เลขติดตาม</span>
              <span class="text-slate-700">{{ card.redemption.trackingNo }}</span>
            </div>
            <p v-if="card.redemption.deliveryNote" class="text-xs text-slate-600 mt-2 whitespace-pre-line">
              {{ card.redemption.deliveryNote }}
            </p>
            <p v-if="card.redemption.holdReason" class="text-xs text-orange-700 mt-2">
              {{ card.redemption.holdReason }}
            </p>
            <p v-if="card.redemption.rejectReason" class="text-xs text-rose-700 mt-2">
              {{ card.redemption.rejectReason }}
            </p>
          </div>

          <!-- Not yet reserved. The spec gives this two distinct looks:
               กำลังสะสม = "ปุ่ม Redeem ยังใช้งานไม่ได้", ถึงเป้า = an open
               Redeem with the remaining slots and the deadline on the card. -->
          <div v-else>
            <!-- ถึงเป้า — call the agent to action. -->
            <div v-if="card.canRedeem" class="rounded-lg bg-emerald-50 border border-emerald-200 p-4">
              <p class="text-sm font-medium text-emerald-900 text-center">
                <i class="pi pi-check-circle mr-1" />คุณถึงเป้าหมายแล้ว — กดรับรางวัลได้เลย
              </p>
              <button
                class="mt-3 w-full rounded-lg bg-emerald-600 px-4 py-3 text-base font-semibold text-white
                       hover:bg-emerald-700 active:bg-emerald-800 shadow-sm
                       disabled:opacity-40 disabled:cursor-not-allowed"
                :disabled="busyId === card.id"
                @click="redeem(card)">
                <i v-if="busyId === card.id" class="pi pi-spin pi-spinner mr-2" />
                <i v-else class="pi pi-gift mr-2" />
                แลกรางวัล
              </button>
              <p class="text-xs text-emerald-800 mt-2 text-center">
                <span v-if="card.unlimited">ไม่จำกัดสิทธิ์</span>
                <span v-else>เหลือ {{ card.remainingQuota }} สิทธิ์ — ใครกดก่อนได้ก่อน</span>
                <span v-if="card.redeemDeadline"> · หมดเขต {{ thaiDateTime(card.redeemDeadline) }}</span>
              </p>
            </div>

            <!-- กำลังสะสม / closed — button visibly inert, with the reason. -->
            <div v-else>
              <button
                class="w-full rounded-lg bg-slate-200 px-4 py-2.5 text-sm font-medium text-slate-500 cursor-not-allowed"
                disabled>
                <i class="pi pi-lock mr-1" />แลกรางวัล
              </button>
              <p v-if="!card.achieved" class="text-xs text-slate-500 mt-2 text-center">
                สะสมให้ถึงเป้าหมายก่อนจึงจะกดรับรางวัลได้
              </p>
              <p v-else-if="!card.unlimited && card.remainingQuota === 0" class="text-xs text-rose-600 mt-2 text-center">
                สิทธิ์เต็มแล้ว
              </p>
              <p v-else class="text-xs text-slate-500 mt-2 text-center">
                หมดเขตแลกรางวัลแล้ว
              </p>
            </div>
          </div>
        </template>
      </article>
    </div>

    <!-- Detail dialog (the i button). -->
    <div
      v-if="detail"
      class="fixed inset-0 z-50 bg-slate-900/40 flex items-center justify-center p-4"
      @click.self="detail = null">
      <div class="bg-white rounded-xl max-w-lg w-full max-h-[80vh] overflow-y-auto">
        <div class="flex items-start justify-between p-5 border-b border-slate-100">
          <div>
            <div class="text-xs text-slate-400">{{ detail.campaignCode }}</div>
            <h3 class="text-lg font-semibold text-slate-900">{{ detail.name ?? '—' }}</h3>
          </div>
          <button class="text-slate-400 hover:text-slate-700" @click="detail = null">
            <i class="pi pi-times" />
          </button>
        </div>
        <div class="p-5 space-y-4 text-sm">
          <div>
            <h4 class="text-xs font-semibold text-slate-500 mb-1">รายละเอียด</h4>
            <!-- Plain text with newlines preserved — never rendered as HTML. -->
            <p class="text-slate-700 whitespace-pre-line">{{ detail.description || '—' }}</p>
          </div>
          <div>
            <h4 class="text-xs font-semibold text-slate-500 mb-1">ผลิตภัณฑ์ที่ร่วมรายการ</h4>
            <ul v-if="detail.products?.length" class="space-y-1">
              <li v-for="p in detail.products" :key="p.id" class="text-slate-700">
                <span class="text-slate-400 text-xs mr-1">{{ p.code }}</span>{{ p.name }}
              </li>
            </ul>
            <p v-else class="text-slate-400">—</p>
          </div>
          <div v-if="detail.redeemDeadline">
            <h4 class="text-xs font-semibold text-slate-500 mb-1">หมดเขตแลกรางวัล</h4>
            <p class="text-slate-700">{{ thaiDateTime(detail.redeemDeadline) }}</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
