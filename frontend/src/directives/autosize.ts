// v-autosize — grow a <textarea> to fit its content so no inner scrollbar is
// needed. Applied on mount, on every input, and whenever the bound value
// changes programmatically (e.g. hydrating an existing policy's note).
import type { Directive } from 'vue'

function resize(el: HTMLTextAreaElement): void {
  // Reset first so the box can SHRINK too, not only grow.
  el.style.height = 'auto'
  el.style.height = `${el.scrollHeight}px`
}

export const autosize: Directive<HTMLTextAreaElement> = {
  mounted(el) {
    el.style.overflowY = 'hidden'
    el.style.resize = 'none'
    // @ts-expect-error — stash the handler so we can remove it on unmount.
    el.__autosize__ = () => resize(el)
    // @ts-expect-error
    el.addEventListener('input', el.__autosize__)
    // Size once layout is ready (scrollHeight is 0 before paint).
    requestAnimationFrame(() => resize(el))
  },
  updated(el) {
    // Value may have changed via v-model binding, not a user keystroke.
    requestAnimationFrame(() => resize(el))
  },
  unmounted(el) {
    // @ts-expect-error
    if (el.__autosize__) el.removeEventListener('input', el.__autosize__)
  },
}
