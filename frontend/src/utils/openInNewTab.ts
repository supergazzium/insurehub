import type { Router, RouteLocationRaw } from 'vue-router'

/**
 * Open a routed destination in a NEW browser tab instead of navigating the
 * current one. Used by list pages so an operator can open a row (policy,
 * customer, …) to work on it without losing the list they're working through —
 * they close the tab and they're back on the same filtered/scrolled list.
 *
 * `router.resolve` yields the full href (including the app's BASE_URL, e.g.
 * /insurehub), so the new tab lands on the right SPA route.
 *
 * NOTE: we must NOT pass `'noopener'` in the feature string. Per the HTML
 * spec, `window.open(..., 'noopener')` always returns `null` — even on a
 * successful open — so a `!win` check then wrongly treats every click as a
 * blocked popup and ALSO navigates the current tab. That produced the
 * "opens two tabs" bug (new tab + current-tab navigation). Instead we open
 * normally (so the return value is a real window on success, null only when
 * actually blocked) and sever the opener reference manually.
 */
export function openInNewTab(router: Router, to: RouteLocationRaw): void {
  const href = router.resolve(to).href
  const win = window.open(href, '_blank')
  if (win) {
    // Sever the back-reference so the opened tab can't touch this window
    // (same protection `noopener` gives, without nulling the return value).
    win.opener = null
    return
  }
  // Popup blockers return null when window.open isn't tied closely enough to
  // the click gesture. Rather than leave the operator on a row that "does
  // nothing", fall back to navigating the current tab.
  void router.push(to)
}
