<script setup lang="ts">
/**
 * แคมเปญของฉัน — the agent-portal campaign cards (module shell).
 *
 * Step 2 of the Campaign build: route + nav + module registration. The
 * campaign tables and me/campaigns endpoint are not built yet, so this page
 * shows an explicit empty state instead of inventing cards. Once the engine
 * lands, replace `campaigns` with a fetch from me/campaigns.
 *
 * Visibility will be ownership-based (audience membership), enforced
 * server-side — agents hold none of the staff `campaigns.*` permissions by
 * design, mirroring MeSupportCaseController.
 */
import { ref } from 'vue'

// Placeholder for the future me/campaigns payload. Intentionally empty: there
// is no campaign data in the system yet, and showing fake cards would make the
// build look further along than it is.
const campaigns = ref<unknown[]>([])
const engineReady = false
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

    <!-- Empty state — no campaign exists in the system yet. -->
    <section v-if="campaigns.length === 0" class="card p-8 text-center">
      <div class="w-14 h-14 mx-auto rounded-full bg-slate-100 text-slate-400 flex items-center justify-center text-2xl">
        <i class="pi pi-megaphone" />
      </div>
      <h2 class="text-base font-semibold text-slate-900 mt-4">ยังไม่มีแคมเปญที่คุณเข้าร่วมได้</h2>
      <p class="text-sm text-slate-500 mt-2 max-w-md mx-auto">
        เมื่อทีมงานเปิดแคมเปญและกำหนดให้คุณเห็นการ์ด แคมเปญจะแสดงที่หน้านี้
        คุณต้องกด “เข้าร่วม” ด้วยตัวเองก่อน จึงจะเริ่มนับผลงานและมีสิทธิ์แลกรางวัล
      </p>

      <div v-if="!engineReady" class="mt-6 inline-flex items-start gap-2 text-left px-4 py-3 rounded-lg bg-amber-50 text-amber-800 text-xs max-w-md">
        <i class="pi pi-info-circle mt-0.5" />
        <span>
          ขณะนี้ระบบแคมเปญอยู่ระหว่างพัฒนา — หน้านี้และเมนูถูกเตรียมไว้แล้ว
          แต่ยังไม่เปิดให้สร้างแคมเปญจริง
        </span>
      </div>
    </section>
  </div>
</template>
