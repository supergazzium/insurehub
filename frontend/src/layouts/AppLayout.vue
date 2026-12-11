<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { MODULES, MODULE_GROUPS } from '../types/modules'
import { useAuthStore } from '../stores/auth'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const auth = useAuthStore()

// Remember the collapsed/expanded choice across reloads. Reads may fail or be
// empty (private window, cleared storage) — default to expanded then.
const SIDEBAR_KEY = 'insurehub.sidebarOpen'
function readSidebarPref(): boolean {
  try {
    return localStorage.getItem(SIDEBAR_KEY) !== '0'
  } catch {
    return true
  }
}
const sidebarOpen = ref(readSidebarPref())
watch(sidebarOpen, (open) => {
  try {
    localStorage.setItem(SIDEBAR_KEY, open ? '1' : '0')
  } catch {
    /* storage unavailable — the in-memory state still works for this session */
  }
})
const userMenuOpen = ref(false)

const isAgent = computed(() => auth.user?.role === 'agent')

/** Home target — agents go to their portal, everyone else to the admin dashboard. */
const homeRoute = computed(() => (isAgent.value ? { name: 'portal-dashboard' } : { name: 'dashboard' }))
const activeHomeRoute = computed(() =>
  isAgent.value ? route.name === 'portal-dashboard' : route.name === 'dashboard',
)

/** Top-bar "Profile" target — role-dependent. */
function goToProfile(): void {
  userMenuOpen.value = false
  router.push({ name: isAgent.value ? 'portal-profile' : 'user-account' })
}

/** Top-bar "Settings" target — role-dependent. */
function goToSettings(): void {
  userMenuOpen.value = false
  router.push({ name: isAgent.value ? 'portal-settings' : 'tenant-settings' })
}

async function doLogout(): Promise<void> {
  userMenuOpen.value = false
  try {
    await auth.logout()
  } finally {
    void router.push({ name: 'public-home' })
  }
}

/**
 * Role-aware nav. If the current user is an agent, hide every module
 * except portal modules (which explicitly opt in via `roles: ['agent']`).
 * Non-agent users (admin/staff/super_admin) see everything EXCEPT modules
 * that are agent-only.
 */
const visibleModules = computed(() => {
  const isAgent = auth.user?.role === 'agent'
  return MODULES.filter((m) => {
    if (m.navHidden) return false
    const isAgentOnly = m.roles?.length === 1 && m.roles[0] === 'agent'
    if (isAgent) return m.roles?.includes('agent') ?? false
    if (isAgentOnly) return false
    // If the module declares a required permission, hide it from users
    // whose permission set doesn't include it. Wildcard roles (admin,
    // super_admin) pass automatically via auth.hasPermission().
    if (m.permission) return auth.hasPermission(m.permission)
    return true
  })
})

const groupedModules = computed(() =>
  MODULE_GROUPS
    .map((g) => ({
      ...g,
      modules: visibleModules.value.filter((m) => m.group === g.key),
    }))
    .filter((g) => g.modules.length > 0),
)

const currentCrumbs = computed(() => {
  const homePath = isAgent.value ? '/portal' : '/'
  const crumbs: { label: string; to?: string }[] = [
    { label: t('nav.dashboard'), to: homePath },
  ]
  if (route.name && route.name !== 'dashboard' && route.name !== 'portal-dashboard') {
    const mod = MODULES.find((m) => m.routeName === route.name)
    if (mod) crumbs.push({ label: t(`modules.${mod.i18nKey}.name`) })
  }
  return crumbs
})

const toggleSidebar = () => (sidebarOpen.value = !sidebarOpen.value)

function closeUserMenu(e: MouseEvent) {
  const target = e.target as HTMLElement
  if (!target.closest('.user-menu-anchor')) userMenuOpen.value = false
}
</script>

<template>
  <div class="min-h-screen flex bg-slate-50" @click="closeUserMenu">
    <!-- Sidebar -->
    <aside
      :class="[
        // Pinned to the viewport so the collapse button (footer) is always
        // reachable and the nav scrolls internally instead of the whole aside
        // growing to full page height (which pushed ย่อเมนู off-screen).
        'bg-white border-r border-slate-200 transition-all duration-200 flex flex-col',
        'sticky top-0 h-screen shrink-0',
        sidebarOpen ? 'w-64' : 'w-[72px]',
      ]"
    >
      <div class="h-16 flex items-center gap-3 px-4 border-b border-slate-200 shrink-0 overflow-hidden">
        <RouterLink :to="homeRoute" class="flex items-center gap-3 min-w-0">
          <!-- Collapsed: owl-only crop -->
          <div
            v-if="!sidebarOpen"
            class="w-10 h-10 shrink-0 rounded-lg overflow-hidden bg-white flex items-center justify-center"
          >
            <img
              src="/brand/logo.png"
              alt="InsureHub"
              class="h-10 w-auto"
              style="object-fit: cover; object-position: left center; max-width: 40px;"
            />
          </div>
          <!-- Expanded: full wordmark -->
          <img
            v-else
            src="/brand/logo.png"
            alt="InsureHub"
            class="h-9 w-auto object-contain"
          />
        </RouterLink>
      </div>

      <nav class="flex-1 overflow-y-auto py-3">
        <RouterLink
          :to="homeRoute"
          class="mx-2 mb-3 px-3 py-2 rounded-lg flex items-center gap-3 text-sm transition"
          :class="[
            activeHomeRoute
              ? 'bg-brand-50 text-brand-700 font-medium'
              : 'text-slate-600 hover:bg-slate-50',
            sidebarOpen ? '' : 'justify-center',
          ]"
          :title="!sidebarOpen ? t('nav.dashboard') : ''"
        >
          <i class="pi pi-home shrink-0" />
          <span v-if="sidebarOpen">{{ t('nav.dashboard') }}</span>
        </RouterLink>

        <div v-for="group in groupedModules" :key="group.key" class="mb-4">
          <div
            v-if="sidebarOpen"
            class="px-5 mb-1 text-[10px] font-semibold text-slate-400 uppercase tracking-wider"
          >
            {{ group.labelTh }}
          </div>
          <div v-else class="mx-3 my-2 border-t border-slate-100" />
          <RouterLink
            v-for="m in group.modules"
            :key="m.key"
            :to="m.routePath"
            class="mx-2 px-3 py-2 rounded-lg flex items-center gap-3 text-sm transition"
            :class="[
              $route.name === m.routeName
                ? 'bg-brand-50 text-brand-700 font-medium'
                : 'text-slate-600 hover:bg-slate-50',
              sidebarOpen ? '' : 'justify-center',
            ]"
            :title="!sidebarOpen ? t(`modules.${m.i18nKey}.name`) : ''"
          >
            <i :class="[m.icon, 'shrink-0']" />
            <span v-if="sidebarOpen" class="truncate">
              {{ t(`modules.${m.i18nKey}.short`) }}
            </span>
          </RouterLink>
        </div>
      </nav>

      <div class="p-3 border-t border-slate-200">
        <button
          class="w-full px-3 py-2 rounded-lg text-slate-500 hover:bg-slate-50 flex items-center gap-3 text-sm"
          :class="sidebarOpen ? '' : 'justify-center'"
          :title="!sidebarOpen ? 'ขยายเมนู' : ''"
          @click="toggleSidebar"
        >
          <i :class="sidebarOpen ? 'pi pi-angle-double-left' : 'pi pi-angle-double-right'" />
          <span v-if="sidebarOpen">ย่อเมนู</span>
        </button>
      </div>
    </aside>

    <!-- Main column -->
    <div class="flex-1 flex flex-col min-w-0">
      <!-- Topbar -->
      <header class="h-16 bg-white border-b border-slate-200 flex items-center justify-between px-6 shrink-0">
        <div class="flex items-center gap-3 text-sm">
          <template v-for="(c, idx) in currentCrumbs" :key="idx">
            <span v-if="idx > 0" class="text-slate-300">/</span>
            <RouterLink
              v-if="c.to"
              :to="c.to"
              class="text-slate-500 hover:text-slate-900 transition"
            >
              {{ c.label }}
            </RouterLink>
            <span v-else class="text-slate-900 font-medium">{{ c.label }}</span>
          </template>
        </div>

        <div class="flex items-center gap-3">
          <div class="relative hidden md:block">
            <i class="pi pi-search absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-sm" />
            <input
              type="search"
              :placeholder="t('common.search') + '...'"
              class="pl-9 pr-3 py-2 w-64 text-sm bg-slate-50 border border-slate-200 rounded-lg focus:outline-none focus:border-brand-400 focus:bg-white"
            />
          </div>

          <!-- B-3b — the bell had a hard-coded red "unread" dot but no click
               handler, while notifications is still a placeholder. Dropped the
               fake dot (nothing is unread yet) and made the bell actually open
               the notifications page. -->
          <button type="button" :title="t('modules.notifications.name')"
            class="w-9 h-9 rounded-lg hover:bg-slate-100 flex items-center justify-center text-slate-500"
            @click="router.push({ name: 'notifications' })">
            <i class="pi pi-bell" />
          </button>

          <div class="user-menu-anchor relative">
            <button
              class="flex items-center gap-2 px-2 py-1 rounded-lg hover:bg-slate-100"
              @click.stop="userMenuOpen = !userMenuOpen"
            >
              <div class="w-8 h-8 rounded-full bg-brand-600 text-white flex items-center justify-center text-sm font-medium">
                {{ (auth.user?.name || '?').charAt(0).toUpperCase() }}
              </div>
              <div class="hidden md:block text-right">
                <div class="text-sm text-slate-900 font-medium leading-tight">{{ auth.user?.name || '—' }}</div>
                <div class="text-[11px] text-slate-500 leading-tight">{{ auth.user?.email || '' }}</div>
              </div>
              <i class="pi pi-angle-down text-slate-400 text-xs" />
            </button>

            <div
              v-if="userMenuOpen"
              class="absolute right-0 mt-2 w-48 bg-white rounded-lg shadow-lg border border-slate-200 py-1 z-50"
            >
              <button class="w-full px-3 py-2 text-left text-sm hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                @click="goToProfile">
                <i class="pi pi-user text-slate-400" /> {{ t('topbar.profile') }}
              </button>
              <button class="w-full px-3 py-2 text-left text-sm hover:bg-slate-50 flex items-center gap-2 text-slate-700"
                @click="goToSettings">
                <i class="pi pi-cog text-slate-400" /> {{ t('topbar.settings') }}
              </button>
              <div class="border-t border-slate-100 my-1" />
              <button class="w-full px-3 py-2 text-left text-sm hover:bg-slate-50 flex items-center gap-2 text-rose-600"
                @click="doLogout">
                <i class="pi pi-sign-out" /> {{ t('topbar.logout') }}
              </button>
            </div>
          </div>
        </div>
      </header>

      <!-- Content -->
      <main class="flex-1 overflow-y-auto p-6">
        <div class="max-w-7xl mx-auto">
          <RouterView />
        </div>
      </main>
    </div>
  </div>
</template>
