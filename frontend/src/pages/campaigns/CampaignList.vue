<script setup lang="ts">
/**
 * แคมเปญกระตุ้นยอด — staff campaign list (module shell).
 *
 * Step 2 of the Campaign build: permissions + module registration only. The
 * campaign tables, qualification engine and redeem flow are not built yet, so
 * this page deliberately renders nothing but a status notice — it must not
 * imply working functionality that isn't there.
 *
 * Field mapping and the open data decisions: docs/campaign-field-mapping.md
 * Spec: ~/Desktop/insurehub-feedback/Campaign Creator Function - Ihos/
 */
import { useAuthStore } from '../../stores/auth'

const auth = useAuthStore()

const stages = [
  { done: true, label: 'สิทธิ์การใช้งาน 24 ข้อ และการลงทะเบียนโมดูล' },
  { done: false, label: 'สร้าง/อนุมัติ/เผยแพร่แคมเปญ (สถานะและประวัติการเปลี่ยนแปลง)' },
  { done: false, label: 'กำหนดผู้เห็นการ์ด และการกดเข้าร่วมของตัวแทน' },
  { done: false, label: 'ชุดคำนวณยอดกลาง (การ์ด / รายงาน / อันดับ / สิทธิ์แลก)' },
  { done: false, label: 'การแลกรางวัลและการจองสิทธิ์แบบกันกดซ้ำ' },
  { done: false, label: 'สรุปยอด 30 วัน การส่งมอบรางวัล และส่งออกข้อมูลบัญชี' },
]
</script>

<template>
  <div class="space-y-6">
    <header class="card p-6">
      <div class="flex items-start gap-4">
        <div class="w-12 h-12 rounded-xl bg-brand-50 text-brand-600 flex items-center justify-center text-2xl">
          <i class="pi pi-megaphone" />
        </div>
        <div class="flex-1">
          <div class="flex items-center gap-3 text-xs text-slate-500 mb-1">
            <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-slate-100 rounded-md">โมดูล 16</span>
            <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-amber-50 text-amber-700 rounded-md">
              <i class="pi pi-clock text-[10px]" />
              กำลังพัฒนา
            </span>
          </div>
          <h1 class="text-2xl font-semibold text-slate-900">แคมเปญกระตุ้นยอด</h1>
          <p class="text-slate-500 mt-1">
            สร้างแคมเปญเป้าหมายต่อรหัสตัวแทน ติดตามผลงานและอันดับ และจัดการการแลกรางวัล
          </p>
        </div>
      </div>
    </header>

    <section class="card p-6">
      <h2 class="text-sm font-semibold text-slate-900 mb-4">ความคืบหน้าการพัฒนา</h2>
      <ul class="space-y-2">
        <li v-for="s in stages" :key="s.label" class="flex items-start gap-3 text-sm">
          <i
            :class="s.done ? 'pi pi-check-circle text-emerald-600' : 'pi pi-circle text-slate-300'"
            class="mt-0.5"
          />
          <span :class="s.done ? 'text-slate-900' : 'text-slate-500'">{{ s.label }}</span>
        </li>
      </ul>
      <p class="text-xs text-slate-400 mt-4">
        ขั้นตอนนี้ลงทะเบียนสิทธิ์และโมดูลไว้ก่อน จึงยังไม่มีข้อมูลแคมเปญให้แสดง
      </p>
    </section>

    <section v-if="auth.hasPermission('campaigns.create')" class="card p-6">
      <h2 class="text-sm font-semibold text-slate-900 mb-2">สิทธิ์ของคุณ</h2>
      <p class="text-sm text-slate-500">
        คุณมีสิทธิ์สร้างแคมเปญแล้ว — ปุ่มสร้างจะเปิดใช้งานเมื่อหน้าจัดทำแคมเปญพร้อมใช้
      </p>
    </section>
  </div>
</template>
