<script setup lang="ts">
// Client-side searchable <select> replacement for a bounded, already-loaded
// list (e.g. the ~46 carriers). Filters options by code/name as you type.
// The dropdown is teleported to <body> + fixed-positioned so it never gets
// clipped by a parent's overflow (same pattern as ProductSearchSelect).
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'

export interface SelectOption {
  id: string | number
  code?: string | null
  name: string
}

const props = defineProps<{
  modelValue: string | number | null | undefined
  options: SelectOption[]
  placeholder?: string
  loading?: boolean
  loadingText?: string
  disabled?: boolean
}>()

const emit = defineEmits<{ (e: 'update:modelValue', v: string): void }>()

const open = ref(false)
const query = ref('')
const root = ref<HTMLElement | null>(null)
const menuEl = ref<HTMLElement | null>(null)

const selectedLabel = computed<string>(() => {
  const sel = props.options.find((o) => String(o.id) === String(props.modelValue))
  if (!sel) return ''
  return sel.code ? `${sel.code} · ${sel.name}` : sel.name
})

const filtered = computed<SelectOption[]>(() => {
  const q = query.value.trim().toLowerCase()
  if (!q) return props.options
  return props.options.filter((o) =>
    `${o.code ?? ''} ${o.name}`.toLowerCase().includes(q))
})

const menuStyle = ref<Record<string, string>>({})
function positionMenu(): void {
  const el = root.value
  if (!el) return
  const r = el.getBoundingClientRect()
  const vh = window.innerHeight
  const below = vh - r.bottom
  const openUp = below < 240 && r.top > below
  menuStyle.value = openUp
    ? { left: `${r.left}px`, bottom: `${vh - r.top + 4}px`, minWidth: `${r.width}px` }
    : { left: `${r.left}px`, top: `${r.bottom + 4}px`, minWidth: `${r.width}px` }
}

function focusOpen(): void {
  if (props.disabled) return
  open.value = true
  query.value = ''
  void nextTick(positionMenu)
}
function choose(o: SelectOption): void {
  emit('update:modelValue', String(o.id))
  open.value = false
  query.value = ''
}
function clear(): void {
  emit('update:modelValue', '')
  open.value = false
  query.value = ''
}

function onDocClick(e: MouseEvent): void {
  const t = e.target as Node
  if (root.value && !root.value.contains(t) && !menuEl.value?.contains(t)) open.value = false
}
function onReposition(): void { if (open.value) positionMenu() }
watch(() => props.options, () => { if (open.value) void nextTick(positionMenu) })
onMounted(() => {
  document.addEventListener('click', onDocClick)
  window.addEventListener('scroll', onReposition, true)
  window.addEventListener('resize', onReposition)
})
onBeforeUnmount(() => {
  document.removeEventListener('click', onDocClick)
  window.removeEventListener('scroll', onReposition, true)
  window.removeEventListener('resize', onReposition)
})
</script>

<template>
  <div ref="root" class="relative" data-searchable-select>
    <input
      type="text"
      :disabled="disabled"
      :placeholder="loading ? (loadingText ?? placeholder) : placeholder"
      :value="open ? query : selectedLabel"
      @focus="focusOpen"
      @input="open = true; query = ($event.target as HTMLInputElement).value"
      class="w-full border border-slate-200 rounded-lg px-3 py-1.5 text-sm bg-white focus:outline-none focus:border-brand-400 disabled:bg-slate-50 disabled:text-slate-400"
    />
    <i class="pi pi-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-[10px] text-slate-400 pointer-events-none" />
    <Teleport to="body">
      <ul
        v-if="open && !disabled"
        ref="menuEl"
        :style="menuStyle"
        class="fixed z-[60] w-max max-w-[min(32rem,90vw)] max-h-72 overflow-y-auto overflow-x-hidden rounded-md border border-slate-200 bg-white shadow-lg text-sm"
      >
        <li v-if="loading" class="px-3 py-2 text-slate-400">{{ loadingText ?? 'กำลังโหลด…' }}</li>
        <li v-else class="px-3 py-1.5 text-slate-400 text-xs cursor-pointer hover:bg-slate-50" @click="clear">
          — ไม่ระบุ —
        </li>
        <li v-if="!loading && filtered.length === 0" class="px-3 py-2 text-slate-400">ไม่พบรายการ</li>
        <li
          v-for="o in filtered" :key="o.id"
          @click="choose(o)"
          :class="['px-3 py-2 hover:bg-brand-50 cursor-pointer leading-snug',
            String(o.id) === String(modelValue) ? 'bg-brand-50/60' : '']"
        >
          <span v-if="o.code" class="text-slate-400 text-xs mr-1">{{ o.code }}</span>{{ o.name }}
        </li>
      </ul>
    </Teleport>
  </div>
</template>
