# Live EDIT probe plan — PolicyApplicationWizard.vue (edit-draft / edit mode)

Target component: `frontend/src/pages/policies/PolicyApplicationWizard.vue`
Routes: `/policies/:id/edit-draft` (prop `id` → `hydrateFromDraft(id)`).
Backend: `PolicyController@updateDraft` (draft rows) / `@update` (non-draft),
`PolicyRequest`, `PolicyVerification`.

This plan is EDIT-specific — it targets what a first create-mode pass misses:
the **hydration → touched-flag → recompute** web. Code anchors are cited so the
orchestrator can read the exact lines while running each probe.

## Mechanism the probes exploit (why EDIT differs from CREATE)

On hydrate (`hydrateFromDraft`, 1873-2139):
- `form.grossPremiumInput = form.mainPremium` (1972) — "เบี้ยรวม" is seeded from
  stored `main_premium`.
- Line 2029-2036 force-sets `touched.dutyStamp/vat/totalPremiumPaid/
  netCustomerPaid/mainPremium = true` so recalc watchers won't stomp saved values.
- `hydrating.value` is released on a **`setTimeout(…,100)`** (2137) — a 100 ms
  window where every watcher still behaves as "hydrating".

The net-edit watcher (971-997) only clears `touched.dutyStamp/vat/
totalPremiumPaid` (983-986). It does **NOT** clear `touched.mainPremium`, and
**no watcher ever re-syncs `grossPremiumInput`** from a net edit. Payload line
1669 persists `mainPremium: form.grossPremiumInput || form.mainPremium` — the
stale hydrated gross, not the net-derived main. `annualPremium` is derived from
`mainPlusRiderTotal = grossPremiumInput + riders` (1080-1096) and is frozen
while hydrating. This is the root the prior #1/#2 fixes did NOT close on edit.

## Fixtures to pick (ask the operator to select these existing policies)

- **F1** — a **draft motor** policy with a non-zero net premium, อากร, VAT, total
  (no riders). Primary fixture for recompute probes.
- **F2** — a **draft life** policy that **has at least one rider** with a rider
  premium > 0 (exercises `riderPremiumTotal` / `mainPlusRiderTotal`).
- **F3** — a **draft** policy set to a sub-annual `premiumMode` (รายเดือน/
  รายสามเดือน) with `installmentCount`/`installmentTerm` populated.
- **F4** — an **issued/active** (non-draft) policy for status-lock + non-draft
  update-path probes. (Read-only recon first; see safety note.)
- **F5** — a policy with WHT **excluded** at source (`wht.status='exclude'`) and
  one with WHT included, to probe the checkbox hydrate.

## Safety note (write operations)

All premium/status writes are reversible via re-save, but F4 is an in-force
policy. For every write probe: (1) screenshot BEFORE (list + edit view + the
GET `/policies/{id}` JSON), (2) perform the single edit, (3) screenshot AFTER
+ re-GET JSON, (4) restore the original value and re-save. Never leave a
production row mutated. Prefer draft fixtures (F1-F3) for destructive checks;
use F4 only for the status-lock and non-draft-path probes that require it.

---

## PROBES

### P1 — net edit does NOT recompute main_premium / annual_premium (ROOT) 🔴
- **Fixture:** F1 (draft motor, net>0, no riders).
- **Steps:**
  1. Open edit. Record GET JSON `main_premium`, `annual_premium`, `net_premium`,
     and the on-screen "เบี้ยรวม" (grossPremiumInput) + "เบี้ยสุทธิ" (netPremium).
  2. In "เบี้ยสุทธิ" (Section 4 net) change the value materially (e.g. +1000).
     Do NOT touch "เบี้ยรวม".
  3. Observe: do อากร/VAT/รวมเบี้ยที่ต้องชำระ recompute? (expected yes). Does
     "เบี้ยรวม"/main change? Does annual change?
  4. Wait for autosave (800 ms) → re-GET JSON.
- **HYPOTHESIS:** อากร/VAT/total recompute, but `main_premium` and
  `annual_premium` persist the OLD hydrated value (frozen via
  `touched.mainPremium` never cleared + grossPremiumInput never re-synced).
  Stored `main_premium` now disagrees with the premium the operator just set.
- **PASS:** main_premium & annual_premium update to reflect the new net.
- **FAIL:** either stays at the pre-edit value after save.

### P2 — editing "เบี้ยรวม" on edit vs the stale net 🔴
- **Fixture:** F1.
- **Steps:** Open edit. Change ONLY "เบี้ยรวม" (grossPremiumInput) to a new value
  (e.g. 20000). Do NOT press a สูตร button and do NOT touch net. Autosave →
  re-GET.
- **HYPOTHESIS:** `main_premium` and `annual_premium` DO update (grossPremiumInput
  drives the payload + mainPlusRiderTotal watcher fires post-hydration), but
  `net_premium`/อากร/VAT/total stay stale because the forward net→duty→vat chain
  only fires on a NET edit, not a gross edit — so the policy now has a main that
  is inconsistent with its own net/VAT breakdown until a สูตร is run.
- **PASS:** net/duty/VAT recompute to match the new gross, OR a สูตร is clearly
  required and the UI says so.
- **FAIL:** silent inconsistency main ⟂ net with no prompt.

### P3 — commission does NOT follow a net edit on edit mode 🔴
- **Fixture:** F1 (draft, has commHubToAgentRate/Amount loaded).
- **Steps:** Open edit, record commission rate + amount. Edit net (+5000).
  Autosave → re-GET commission fields.
- **HYPOTHESIS:** Commission AMOUNT should = rate × net (watcher 523-528) but on
  edit `touched.commHubToAgentAmount`/`commCarrierToHubAmount` are set true by
  hydrate (2015-2018), so the amount stays frozen at the hydrated value while
  the rate stays. Result: stored commission amount no longer equals rate×net —
  a money figure silently wrong after a premium edit.
- **PASS:** commission amount re-derives from the new net.
- **FAIL:** amount frozen; rate×net ≠ stored amount.

### P4 — running a สูตร on edit: does it fix main/annual, and does the 100ms hydrate window swallow it? 🟠
- **Fixture:** F1.
- **Steps:**
  1. Open edit. IMMEDIATELY (within ~1 s of load) click a สูตร button, then a
     second time after ~3 s.
  2. Compare the resulting net/duty/VAT/total each time; re-GET after save.
- **HYPOTHESIS:** A สูตร click that lands inside the `setTimeout(…,100)` hydrate
  window (2137) runs while `hydrating` is still true, so `applyFormula`'s
  watchers (e.g. `mainPlusRiderTotal`→annual guard at 1093-1096, totalPaid
  watcher 1005-1010) short-circuit — the formula partly no-ops. The late click
  behaves correctly. Demonstrates a load-race the operator can trip.
- **PASS:** both clicks produce identical correct breakdowns.
- **FAIL:** early click yields a different / stale result than the late click.

### P5 — editing ส่วนลด (discount) recomputes net-customer-paid but NOT total/VAT 🟠
- **Fixture:** F1.
- **Steps:** Open edit. Change ส่วนลด (discountAmount). Observe ยอดสุทธิที่ต้องชำระ
  (netCustomerPaid) and รวมเบี้ยที่ต้องชำระ (totalPremiumPaid). Autosave → re-GET.
- **HYPOTHESIS:** `recomputeNetCustomerPaid` (1036-1046) is NOT touch-gated during
  hydration-clear (it drops `touched.netCustomerPaid` on any non-hydrating call,
  1040) so ยอดสุทธิ updates; but total/อากร/VAT do not react to a discount edit on
  edit mode — consistent with prior #11. Confirm the asymmetry: some derived
  fields live-update on edit, others are frozen, with no visible rule.
- **PASS:** consistent recompute behavior across the derived premium fields.
- **FAIL:** mixed (netCustomerPaid updates, total/duty/vat frozen).

### P6 — installmentCount manual edit is lost on save/reload 🔴
- **Fixture:** F3 (sub-annual mode, count populated).
- **Steps:** Open edit. Leave premiumMode as-is. Manually change "จำนวนงวด"
  (installmentCount) to a different number (e.g. 12→6). Autosave → reload the
  edit page (fresh GET) and read installmentCount again.
- **HYPOTHESIS:** Payload sends only `installmentTerm` (1678), never
  `installmentCount`; the mode watcher (948-956) only rewrites term on a MODE
  change, not a count change. So term stays "12", count persists as term on
  reload → the 6 is discarded (prior #2). Payment schedule rows rebuild from the
  wrong count.
- **PASS:** reloaded count = 6.
- **FAIL:** reloaded count reverts to 12.

### P7 — changing premiumMode on edit wipes the loaded installment plan 🟠
- **Fixture:** F3.
- **Steps:** Open edit. Change premiumMode (e.g. รายเดือน → รายปี, then back).
  Observe installmentCount/installmentTerm after each change. Re-GET.
- **HYPOTHESIS:** Mode watcher (948-956) unconditionally resets count+term to the
  mode default on every mode change (guarded only by `hydrating`). A custom plan
  (count≠default) is destroyed silently; prior #7. Also: a product change can
  flip mode via the product watcher and trigger the same wipe.
- **PASS:** a custom count survives an incidental mode change (or a confirm
  prompt appears).
- **FAIL:** count/term snap to default with no warning.

### P8 — WHT checkbox hydrate fidelity (included vs excluded) 🟠
- **Fixture:** F5 (one WHT-excluded, one WHT-included policy).
- **Steps:** Open each in edit. Confirm the "หัก ณ ที่จ่าย" checkbox state matches
  source (`wht.status`). Then on the excluded one, edit net and confirm whtAmt
  stays 0 (not auto-recomputed to 1%). Re-GET.
- **HYPOTHESIS:** Hydrate sets `whtEnabled = wht.status==='exclude' ? false …`
  (1984-1988); the whtEnabled watcher skips during hydration (1029). On a later
  net edit, `recomputeWht` returns early when `!whtEnabled` (1019) — so excluded
  stays 0. Likely PASS, but verify the fallback branch: a policy with
  `wht.status` null but `whtAmt>0` loads the checkbox ON and may re-derive 1% on
  a net edit, changing a hand-set WHT.
- **PASS:** checkbox + amount faithful to source; excluded stays 0 on net edit.
- **FAIL:** checkbox mismatched, or excluded policy auto-books 1% on net edit.

### P9 — status dropdown: invalid transition on a DRAFT (verify ON vs OFF) 🔴
- **Fixture:** F1 (draft).
- **Steps:**
  1. Open edit. In the status `<select>` (2515-2517) pick "active" (or "issued").
  2. Autosave fires → observe: 202 pending-verify response (verify ON) OR a
     silent flip to active (verify OFF). Re-GET status + check events.
- **HYPOTHESIS:** The dropdown offers ALL coded statuses with no transition
  filter (statusOptions = every coded row, 155-157; prior #8). Backend
  `PolicyRequest` validates `status` with a flat `in:` list (no matrix). On a
  draft, `isCreateTransition(draft,'active')` = true → routes through
  maker-checker IF `PolicyVerification::enabled(tenant)`. **If verify is
  disabled for the tenant, `interceptUpdate` is skipped and the status writes
  straight through** — draft→active with zero guard, bypassing
  payment/quotation. Determine which path this tenant is on.
- **PASS:** invalid transition is blocked or gated regardless of verify setting.
- **FAIL:** draft flips to active/cancelled directly (verify-off tenant), or the
  UI shows active optimistically (badge 2213-2214) before the server rejects.

### P10 — non-draft edit path: which fields are silently dropped / locked 🟠
- **Fixture:** F4 (issued/active).
- **Steps:**
  1. Open edit (must click "แก้ไข" — `editing` starts false when `props.id`,
     222). Record which premium fields are editable.
  2. Edit `net_premium` (a LOCKED_AFTER_ISSUED + KEY_COLUMN field) and a
     non-locked field (e.g. notes) together. Save via `savePolicyNow`
     (`updatePolicy` → `@update`). Observe response.
- **HYPOTHESIS:** For an issued policy, `update` → `interceptUpdate` →
  `keyChanges` finds net_premium changed → routes to a maker-checker `update`
  verify (202), OR LOCKED_AFTER_ISSUED rejects it in `patchSection` (770-782).
  But the wizard's `savePolicyNow` goes through `/update`, not `patchSection`,
  so the LOCK_TRIGGER check may NOT apply there — only `keyChanges` verify. If
  verify is off, an issued policy's net_premium edits straight through with no
  endorsement — the exact "Access lets you edit anything" regression the design
  meant to stop. Confirm the effective guard on the wizard's actual save path.
- **PASS:** locked financial field on an issued policy cannot be silently
  changed via the wizard save.
- **FAIL:** it writes through (verify-off), or the UI let the operator edit it
  with no indication it would be rejected/gated.

### P11 — partial draft resume: nothing lost or silently changed on round-trip 🟠
- **Fixture:** F2 (draft life w/ rider — richest field set).
- **Steps:**
  1. Open edit, screenshot every section + full GET JSON (baseline).
  2. Make NO edits. Trigger an autosave by toggling one trivial field and
     reverting it, OR just reload the page.
  3. Re-GET JSON and diff against baseline (riders.rows, commission, coverageBasis/
     coverageYears/coverageToAge, freelook, premium block).
- **HYPOTHESIS:** A no-op reopen should round-trip identically. Risk points:
  rider rows (hydrated via schema vs the no-schema fallback 2061-2067),
  `annualPremium` (could be re-derived if the 100ms window released mid-watcher),
  commission override vector. Any field that differs after a no-op reopen is a
  hydrate/serialize mismatch.
- **PASS:** JSON identical pre/post no-op reopen.
- **FAIL:** any field drifts (esp. riders, annual, commission, coverage basis).

### P12 — dropdowns pre-select the saved value on edit (carrier/product/status/
mode/coverageBasis) 🟠
- **Fixture:** F2 (life, cascade-heavy) + F1 (motor).
- **Steps:** Open each edit. Verify every `<select>` shows the SAVED option
  selected, not blank/first-option: insureType-driven carrier, carrier-driven
  product, premiumMode, status, salesChannel, coverageBasis.
- **HYPOTHESIS:** Hydrate normalizes insure_type casing then
  `loadCarriersForInsureType` + `loadProductsForCarrier` (2045-2050) BEFORE the
  select renders; a `<select>` can't display an orphan value. If a carrier/
  product option list fails to load (await race or empty list), the select shows
  blank while `form.carrierId` holds the id — operator sees "no carrier" on a
  policy that has one, and a save could null it if they don't notice.
- **PASS:** every dropdown shows the stored selection.
- **FAIL:** any dropdown blank/mis-selected while the id is set underneath.

### P13 — concurrent / stale edit: no server-version guard 🟡
- **Fixture:** F1.
- **Steps:** Open the same draft in two browser tabs. In tab A change net + save.
  In tab B (loaded with the OLD values) change a different field + save. Re-GET.
- **HYPOTHESIS:** No ETag/updated_at/version check on `updateDraft`/`update` —
  tab B's buildDraftPayload sends its full stale scalar bag, so B's save
  overwrites A's net change (last-writer-wins) with the old value. No conflict
  warning. (409 only fires for draft→non-draft racing, 405-414, not for
  concurrent field edits.)
- **PASS:** a stale overwrite is detected / warned.
- **FAIL:** silent last-writer-wins clobbers the first edit.

### P14 — dates: off-by-one / BE-year on edit round-trip 🟡
- **Fixture:** F1.
- **Steps:** Open edit, note effectiveDate/expiryDate as shown (dd/MM/yyyy) vs
  GET JSON (yyyy-MM-dd). Edit expiryDate via the picker AND via text entry
  (type a BE year like 2568). Save → re-GET.
- **HYPOTHESIS:** DateInput parses Gregorian only (prior #5). On edit, a stored CE
  date displays fine, but a Thai operator editing via text in BE produces a
  543-year-off save with no warning; also confirm the displayed date equals the
  stored date (no TZ off-by-one on hydrate).
- **PASS:** display = stored; BE text entry rejected/flagged.
- **FAIL:** off-by-one on hydrate, or BE year accepted as CE.

### P15 — freelook end date: manual value lost once delivery marked done 🟡
- **Fixture:** a life policy draft with delivery not yet done.
- **Steps:** Open edit, type a manual `freelookEndDate`. Save. Then mark
  delivered + set deliveredDate. Observe the freelook field (switches from
  editable input to read-only computed, template 3298-3309). Re-GET.
- **HYPOTHESIS:** Once `delivered && deliveredDate`, `freelookComputed` becomes
  non-null and `applyServerState` (1563-1565) overwrites the manual
  freelookEndDate with the server-computed one — the hand-entered exception is
  silently discarded (prior #6).
- **PASS:** manual freelook survives or an explicit override toggle is offered.
- **FAIL:** manual value silently replaced.

### P16 — rider premium raw input accepts negative on edit → corrupts life gross 🟠
- **Fixture:** F2 (life w/ rider).
- **Steps:** Open edit. In a rider row premium (raw `<input type=number>`,
  2704-2705, no `min`) type a negative (e.g. -3000). Observe mainPlusRiderTotal,
  annualPremium, and the life สูตร gross (runFormula folds riderPremiumTotal,
  1381-1382). Save → re-GET annual_premium.
- **HYPOTHESIS:** Negative rider premium flows through `riderPremiumTotal`
  (1062-1069 sums any finite number) → reduces gross/annual with no guard
  (prior #3). Persists a negative-contribution annual on edit.
- **PASS:** negative rejected/clamped.
- **FAIL:** negative accepted and lowers the stored annual_premium.

---

## Execution order (highest signal first)

P1 → P2 → P3 → P9 → P6 → P10 → P4 → P7 → P5 → P16 → P8 → P11 → P12 → P13 → P14 → P15

P1-P3 together prove or kill the core "edit freezes money fields" thesis; run
them first on F1. P9/P10 decide the status/lock guard story (need to know the
tenant's verify on/off state — ask the operator or infer from the first draft→
active attempt's 202-vs-200 response).
