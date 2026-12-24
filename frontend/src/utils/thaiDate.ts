// Thai date/time display helpers for the campaign screens.
//
// The spec writes dates as วว/ดด/ปปปป and shows times as "8 ม.ค. 14:10", so the
// raw ISO strings the API returns (2027-01-31, 2026-12-24T11:20:40+00:00) must
// not reach the screen. Matches the house convention already used in
// TenantSettings.vue — `toLocaleDateString('th-TH', …)`.
//
// Years render as Buddhist era, which is what `th-TH` does by default and what
// every other Thai-facing screen in the app shows.

/** `2027-01-31` → `31 ม.ค. 2570`. Date-only columns are timezone-free. */
export function thaiDate(value: string | null | undefined): string {
  if (!value) return '—'
  // Date-only strings must not be parsed as UTC midnight and then shifted —
  // that can render the previous day. Build a local date from the parts.
  const dateOnly = /^\d{4}-\d{2}-\d{2}$/.test(value)
  const d = dateOnly
    ? new Date(Number(value.slice(0, 4)), Number(value.slice(5, 7)) - 1, Number(value.slice(8, 10)))
    : new Date(value)
  if (Number.isNaN(d.getTime())) return value
  return d.toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: 'numeric' })
}

/**
 * `2026-12-24T11:20:40+00:00` → `24 ธ.ค. 2569 18:20`.
 * Timestamps come back as absolute instants (UTC); rendering in the viewer's
 * zone shows Thai local time for Thai users.
 */
export function thaiDateTime(value: string | null | undefined): string {
  if (!value) return '—'
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return value
  return (
    d.toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: 'numeric' }) +
    ' ' +
    d.toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit', hour12: false })
  )
}

/** `8 ม.ค. 14:10` — the compact form the spec's ranking table uses. */
export function thaiDayTime(value: string | null | undefined): string {
  if (!value) return '—'
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return value
  return (
    d.toLocaleDateString('th-TH', { day: 'numeric', month: 'short' }) +
    ' ' +
    d.toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit', hour12: false })
  )
}

/** `31 ม.ค. 2570 – 28 ก.พ. 2570`, or `—` when either end is missing. */
export function thaiDateRange(
  start: string | null | undefined,
  end: string | null | undefined,
): string {
  if (!start || !end) return '—'
  return `${thaiDate(start)} – ${thaiDate(end)}`
}
