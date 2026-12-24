<script setup lang="ts">
/**
 * CarrierChipPicker — pick a handful of insurers out of ~40.
 *
 * The earlier version rendered all 40 as full-width rows, so "which did I
 * pick?" meant hunting through a list where selected and unselected looked
 * nearly identical, and the form carried ~400px of carrier list at all times.
 *
 * This is the Gmail "To:" pattern instead: selected carriers become compact
 * chips that are countable at a glance and removable in one click, and the
 * list only appears while you are actually choosing. Codes lead because that
 * is what staff recognise; the full name is on hover and in the dropdown.
 */
import { ref, computed, nextTick } from 'vue'
import type { CarrierListRow } from '../api/carriers'

const props = defineProps<{
  /** Selected carrier ids (parent-controlled). */
  modelValue: string[]
  /** Every selectable carrier. */
  carriers: CarrierListRow[]
  /** Ids that cannot be removed, with the reason shown on hover. */
  lockedIds?: string[]
  lockedReason?: string
  placeholder?: string
}>()

const emit = defineEmits<{ (e: 'update:modelValue', v: string[]): void }>()

const query = ref('')
const open = ref(false)
const inputRef = ref<HTMLInputElement | null>(null)

const byId = computed(() => new Map(props.carriers.map((c) => [c.id, c])))
const locked = computed(() => new Set(props.lockedIds ?? []))

/** Selected carriers, in the order they were added — not re-sorted, so a
 *  chip never moves out from under the cursor. */
const selected = computed(() =>
  props.modelValue.map((id) => byId.value.get(id)).filter((c): c is CarrierListRow => !!c),
)

/** Unselected carriers matching the query. Matches code, Thai name, English
 *  name and nickname, since a code alone (AET, AIO) means little. */
const suggestions = computed(() => {
  const q = query.value.trim().toLowerCase()
  const pool = props.carriers.filter((c) => !props.modelValue.includes(c.id))
  const rows = q
    ? pool.filter((c) =>
        [c.code, c.name, c.nameEn, c.nicknameTh].some((v) => (v ?? '').toLowerCase().includes(q)),
      )
    : pool
  return rows.slice(0, 8)
})

function add(c: CarrierListRow): void {
  if (props.modelValue.includes(c.id)) return
  emit('update:modelValue', [...props.modelValue, c.id])
  query.value = ''
  // Keep focus so several carriers can be added without re-clicking.
  void nextTick(() => inputRef.value?.focus())
}

function remove(id: string): void {
  if (locked.value.has(id)) return
  emit('update:modelValue', props.modelValue.filter((x) => x !== id))
}

function onBlur(): void {
  // 150ms so a mousedown on a suggestion has time to fire add().
  window.setTimeout(() => { open.value = false }, 150)
}

function onKeydown(e: KeyboardEvent): void {
  if (e.key === 'Enter' && suggestions.value.length) {
    e.preventDefault()
    add(suggestions.value[0])
  } else if (e.key === 'Backspace' && query.value === '' && selected.value.length) {
    // Backspace on an empty box removes the last chip, as in a To: field.
    const last = selected.value[selected.value.length - 1]
    if (!locked.value.has(last.id)) remove(last.id)
  } else if (e.key === 'Escape') {
    open.value = false
  }
}
</script>

<template>
  <div>
    <!-- The box itself holds the chips, so selected carriers read as one
         object rather than as highlighted rows among forty. -->
    <div
      class="flex min-h-[2.5rem] w-full flex-wrap items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2 py-1.5 focus-within:border-brand-400"
      data-testid="carrier-chips"
      @click="inputRef?.focus()"
    >
      <span
        v-for="c in selected"
        :key="c.id"
        :title="c.name"
        :class="['inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium',
          locked.has(c.id) ? 'bg-emerald-100 text-emerald-800' : 'bg-brand-100 text-brand-800']"
        :data-testid="`chip-${c.code}`"
      >
        <i v-if="locked.has(c.id)" class="pi pi-lock text-[9px]" />
        {{ c.code }}
        <button
          v-if="!locked.has(c.id)"
          type="button"
          class="ml-0.5 text-brand-500 hover:text-brand-800"
          :aria-label="`เอา ${c.code} ออก`"
          :data-testid="`remove-${c.code}`"
          @click.stop="remove(c.id)"
        ><i class="pi pi-times text-[9px]" /></button>
      </span>

      <input
        ref="inputRef"
        v-model="query"
        type="text"
        :placeholder="selected.length ? 'เพิ่มบริษัท…' : (placeholder ?? 'ค้นหาบริษัท (ชื่อย่อ หรือชื่อเต็ม)')"
        class="min-w-[8rem] flex-1 border-0 bg-transparent px-1 py-0.5 text-sm outline-none placeholder:text-slate-400"
        data-testid="carrier-search"
        @focus="open = true"
        @blur="onBlur"
        @keydown="onKeydown"
      />
    </div>

    <!-- Dropdown: only while choosing, so the form isn't permanently carrying
         a 40-row list. -->
    <div v-if="open" class="relative">
      <ul
        class="absolute z-20 mt-1 max-h-60 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 shadow-lg"
        data-testid="carrier-suggestions"
      >
        <li v-for="c in suggestions" :key="c.id">
          <button
            type="button"
            class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-sm hover:bg-slate-50"
            :data-testid="`pick-carrier-${c.code}`"
            @mousedown.prevent="add(c)"
          >
            <span class="w-12 shrink-0 font-mono text-xs text-slate-500">{{ c.code }}</span>
            <span class="min-w-0 flex-1 truncate text-slate-800">{{ c.name }}</span>
          </button>
        </li>
        <li v-if="!suggestions.length" class="px-3 py-2 text-xs text-slate-400">
          {{ query ? 'ไม่พบบริษัทที่ค้นหา' : 'เลือกครบทุกบริษัทแล้ว' }}
        </li>
      </ul>
    </div>
  </div>
</template>
