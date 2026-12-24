<script setup lang="ts">
// #3 — role-aware dashboard dispatcher. Picks the role-specific dashboard for
// the signed-in user's role; roles without a bespoke dashboard yet fall back
// to the generic KPI + module-launcher view below.
import { computed, onMounted, defineAsyncComponent } from 'vue'
import { useI18n } from 'vue-i18n'
import { MODULES, MODULE_GROUPS } from '../types/modules'
import { useReportsStore } from '../stores/reports'
import { useAuthStore } from '../stores/auth'

const { t } = useI18n()
const reports = useReportsStore()
const auth = useAuthStore()

// Lazy-load each role dashboard so the generic view isn't bundled with them.
const ROLE_DASHBOARDS: Record<string, ReturnType<typeof defineAsyncComponent>> = {
  executive: defineAsyncComponent(() => import('./dashboards/ExecutiveDashboard.vue')),
}
const roleDashboard = computed(() => ROLE_DASHBOARDS[auth.user?.role ?? ''] ?? null)

onMounted(() => {
  void reports.loadKpis()
})

// Thai-locale compact currency: ฿1.69M etc.
function formatBaht(n: number): string {
  if (n >= 1_000_000) return `฿${(n / 1_000_000).toFixed(2)}M`
  if (n >= 1_000) return `฿${(n / 1_000).toFixed(1)}K`
  return `฿${Math.round(n).toLocaleString()}`
}

const stats = computed(() => {
  const k = reports.kpis
  if (!k) {
    return [
      { key: 'activePolicies', value: '—', delta: '', icon: 'pi pi-file', tone: 'sky' },
      { key: 'newCustomers', value: '—', delta: '', icon: 'pi pi-user-plus', tone: 'emerald' },
      { key: 'premiumVolume', value: '—', delta: '', icon: 'pi pi-chart-line', tone: 'violet' },
      { key: 'pendingPayouts', value: '—', delta: '', icon: 'pi pi-wallet', tone: 'amber' },
    ]
  }
  return [
    {
      key: 'activePolicies',
      value: k.activePolicies.toLocaleString(),
      delta: `จาก ${k.totalPolicies.toLocaleString()} ทั้งหมด`,
      icon: 'pi pi-file',
      tone: 'sky',
    },
    {
      key: 'newCustomers',
      value: k.totalCustomers.toLocaleString(),
      delta: `${k.totalAgents} ตัวแทน`,
      icon: 'pi pi-user-plus',
      tone: 'emerald',
    },
    {
      key: 'premiumVolume',
      value: formatBaht(k.inForcePremium),
      delta: 'in-force premium',
      icon: 'pi pi-chart-line',
      tone: 'violet',
    },
    {
      key: 'pendingPayouts',
      value: k.expiring60d.toLocaleString(),
      delta: 'กรมธรรม์ที่จะครบกำหนดใน 60 วัน',
      icon: 'pi pi-wallet',
      tone: 'amber',
    },
  ]
})

const toneClasses: Record<string, string> = {
  sky: 'bg-sky-50 text-sky-700',
  emerald: 'bg-emerald-50 text-emerald-700',
  violet: 'bg-violet-50 text-violet-700',
  amber: 'bg-amber-50 text-amber-700',
}

// `navHidden` modules are excluded here too, not just from the sidebar —
// otherwise a module hidden from the nav is still one click away on the
// dashboard launcher, which defeats the point of hiding it.
const groupedModules = MODULE_GROUPS.map((g) => ({
  ...g,
  modules: MODULES.filter((m) => m.group === g.key && !m.navHidden),
})).filter((g) => g.modules.length > 0)
</script>

<template>
  <!-- Role-specific dashboard when one exists for this user's role (#3). -->
  <component :is="roleDashboard" v-if="roleDashboard" />

  <!-- Generic fallback: KPI grid + module launcher. -->
  <div v-else class="space-y-8">
    <section>
      <h1 class="text-2xl font-semibold text-slate-900">{{ t('dashboard.welcome') }}</h1>
      <p class="text-slate-500 mt-1">{{ t('app.tagline') }}</p>
    </section>

    <section v-if="reports.error" class="card p-4 bg-rose-50 border-rose-200 text-rose-700 text-sm">
      {{ reports.error }}
    </section>

    <section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
      <div v-for="s in stats" :key="s.key" class="card p-5" :aria-busy="reports.loading">
        <div class="flex items-center justify-between">
          <div :class="['w-10 h-10 rounded-lg flex items-center justify-center', toneClasses[s.tone]]">
            <i :class="s.icon" />
          </div>
          <span class="text-xs text-slate-500">{{ s.delta }}</span>
        </div>
        <div class="mt-4">
          <div class="text-2xl font-semibold text-slate-900">{{ s.value }}</div>
          <div class="text-sm text-slate-500 mt-0.5">
            {{ t(`dashboard.stats.${s.key}`) }}
          </div>
        </div>
      </div>
    </section>

    <section>
      <h2 class="text-lg font-semibold text-slate-900 mb-3">{{ t('nav.modules') }}</h2>
      <div class="space-y-6">
        <div v-for="group in groupedModules" :key="group.key">
          <h3 class="text-xs font-medium text-slate-400 uppercase tracking-wider mb-2">
            {{ group.labelTh }}
          </h3>
          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <RouterLink
              v-for="m in group.modules"
              :key="m.key"
              :to="m.routePath"
              class="card p-4 hover:border-brand-300 hover:shadow-md transition group"
            >
              <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-lg bg-slate-50 group-hover:bg-brand-50 text-slate-600 group-hover:text-brand-600 flex items-center justify-center transition">
                  <i :class="m.icon" />
                </div>
                <div class="flex-1 min-w-0">
                  <div class="flex items-center gap-2 text-xs text-slate-400 mb-0.5">
                    <span>#{{ m.number }}</span>
                    <span>·</span>
                    <span>{{ m.functions.length }} ฟังก์ชัน</span>
                  </div>
                  <div class="font-medium text-slate-900 group-hover:text-brand-700 transition">
                    {{ t(`modules.${m.i18nKey}.name`) }}
                  </div>
                  <div class="text-xs text-slate-500 mt-1 line-clamp-2">
                    {{ t(`modules.${m.i18nKey}.description`) }}
                  </div>
                </div>
              </div>
            </RouterLink>
          </div>
        </div>
      </div>
    </section>
  </div>
</template>
