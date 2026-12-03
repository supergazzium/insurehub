// Remembers the operator's last-used payment channel so the record / quick-pay
// default matches what they usually pick (ops polish). localStorage-backed and
// fully guarded — a private window or blocked storage just falls back to the
// default, never throws.
type Channel = 'transfer' | 'credit_card' | 'cash' | 'cheque' | 'directDebit'

const KEY = 'insurehub.lastPaymentChannel'
const DEFAULT: Channel = 'transfer'
const VALID: ReadonlySet<string> = new Set(['transfer', 'credit_card', 'cash', 'cheque', 'directDebit'])

/** The last channel the operator recorded with, or 'transfer' if none/unavailable. */
export function lastPaymentChannel(): Channel {
  try {
    const v = window.localStorage.getItem(KEY)
    return v && VALID.has(v) ? (v as Channel) : DEFAULT
  } catch {
    return DEFAULT
  }
}

/** Remember the channel just used. Silently ignores storage failures. */
export function rememberPaymentChannel(channel: string | null | undefined): void {
  if (!channel || !VALID.has(channel)) return
  try {
    window.localStorage.setItem(KEY, channel)
  } catch {
    /* storage unavailable — ignore */
  }
}
