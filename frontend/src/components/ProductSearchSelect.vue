<script setup lang="ts">
// Searchable product dropdown — used for rider selection inside the Riders
// array. Fetches products from GET /products filtered by carrier +
// insure_type + mainRider, with debounced text search. Emits the selected
// product's display name (v-model) plus a `select` event carrying the full
// row so the caller can capture id/code/premium context.
//
// Kept generic (props drive the filters) so it can back any "pick a product"
// field, not just riders.
import { ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { fetchProductList, type ProductListRow, type ProductListFilters } from '../api/products'

const props = defineProps<{
  modelValue: string | undefined
  carrierId?: string | null
  insureType?: 'life' | 'non-life' | 'tax' | null
  mainRider?: string          // e.g. 'Rider'
  placeholder?: string
  disabled?: boolean
  disabledHint?: string       // shown when disabled (e.g. "เลือกสินค้าหลักก่อน")
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', v: string): void
  (e: 'select', row: ProductListRow): void
}>()

const open = ref(false)
const query = ref('')
const options = ref<ProductListRow[]>([])
const loading = ref(false)
let timer: number | undefined
const root = ref<HTMLElement | null>(null)

// The dropdown is teleported to <body> and fixed-positioned under the input so
// it escapes the riders table's `overflow-x-auto` clip (UAT C16 — "hard to
// scroll"). menuStyle anchors it to the input's live bounding rect.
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

function filters(q: string): ProductListFilters {
  const f: ProductListFilters = { activeOnly: true, perPage: 50 }
  if (q) f.q = q
  if (props.carrierId) f.carrierId = props.carrierId
  if (props.insureType) f.insureType = props.insureType
  if (props.mainRider) f.mainRider = props.mainRider
  return f
}

async function load(q: string): Promise<void> {
  if (props.disabled) { options.value = []; return }
  loading.value = true
  try {
    const res = await fetchProductList(filters(q))
    options.value = res.data
  } catch {
    options.value = []
  } finally {
    loading.value = false
  }
}

function onInput(v: string): void {
  query.value = v
  open.value = true
  void nextTick(positionMenu)
  if (timer) window.clearTimeout(timer)
  timer = window.setTimeout(() => void load(v), 250)
}

function choose(row: ProductListRow): void {
  emit('update:modelValue', row.name)
  emit('select', row)
  query.value = ''
  open.value = false
}

function focusOpen(): void {
  if (props.disabled) return
  open.value = true
  void nextTick(positionMenu)
  if (options.value.length === 0) void load('')
}

// Re-prime when the carrier/insureType context changes (e.g. main product
// switched to a different carrier).
watch(() => [props.carrierId, props.insureType, props.mainRider], () => {
  options.value = []
  if (open.value) void load(query.value)
})

function onDocClick(e: MouseEvent): void {
  const t = e.target as Node
  if (root.value && !root.value.contains(t) && !menuEl.value?.contains(t)) open.value = false
}
const menuEl = ref<HTMLElement | null>(null)
function onReposition(): void { if (open.value) positionMenu() }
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
  <div ref="root" class="relative" data-product-search>
    <input
      type="text"
      :disabled="disabled"
      :placeholder="disabled ? (disabledHint ?? placeholder) : placeholder"
      :value="open ? query : (modelValue ?? '')"
      @focus="focusOpen"
      @input="onInput(($event.target as HTMLInputElement).value)"
      class="w-full border border-slate-200 rounded-md px-2 py-1 text-sm focus:outline-none focus:border-brand-400 disabled:bg-slate-50 disabled:text-slate-400"
    />
    <!-- Teleported to <body> + fixed-positioned so the list escapes the riders
         table's overflow clip and stays easy to scan/scroll (UAT C16). Widened
         past the (often narrow, in-table) input so long rider names fit. -->
    <Teleport to="body">
      <ul
        v-if="open && !disabled"
        ref="menuEl"
        :style="menuStyle"
        class="fixed z-[60] w-max max-w-[min(32rem,90vw)] max-h-72 overflow-y-auto overflow-x-hidden rounded-md border border-slate-200 bg-white shadow-lg text-sm"
      >
        <li v-if="loading" class="px-3 py-2 text-slate-400">กำลังค้นหา…</li>
        <li v-else-if="options.length === 0" class="px-3 py-2 text-slate-400">ไม่พบสัญญาเพิ่มเติม</li>
        <li
          v-for="row in options" :key="row.id"
          @click="choose(row)"
          class="px-3 py-2 hover:bg-brand-50 cursor-pointer leading-snug"
        >
          <div class="text-slate-800">{{ row.name }}</div>
          <div class="text-slate-400 text-xs">{{ row.code }}</div>
        </li>
      </ul>
    </Teleport>
  </div>
</template>
