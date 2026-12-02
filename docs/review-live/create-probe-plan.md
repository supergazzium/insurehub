# Live Probe Plan — Policy CREATE (PolicyApplicationWizard.vue)

Round 2 deep-dive. Prior fixes #1-#18 are in `docs/review-policy-wizard.md`. This battery
(a) tries to BREAK the prior fixes and (b) targets watcher-race / money-math / data-loss bugs
a first pass misses. Orchestrator drives Chrome; brain designs. Values are concrete.

Conventions used below:
- "net" = เบี้ยสุทธิ (Section 4 `netPremium`), "gross" = เบี้ยรวม (Section 2 `grossPremiumInput`),
  "total" = รวมเบี้ยที่ต้องชำระ (`totalPremiumPaid`, disabled), "netPaid" = ยอดสุทธิที่ต้องชำระ
  (`netCustomerPaid`).
- To read internal state, use the network tab: each 800ms-debounced autosave PATCH/POST body
  (`buildDraftPayload`) carries `mainPremium`, `annualPremium`, `netPremium`, `totalPremiumPaid`,
  `netCustomerPaid`, `installmentTerm`, `commHubToAgentAmount`, `coverage`, dates. That payload
  is the ground truth of what will be SAVED — compare it to on-screen values.
- Prefer a Non-Life product for simple (no-rider) probes; a Life product for rider/commission probes.

---

## TIER 1 — Money corruption on save (highest priority; these persist wrong ฿)

### P1. GROSS-STALE-ON-NET-EDIT  *(breaks prior fix #1 / root of the triangle)*
Steps:
1. New policy, pick customer + Non-Life carrier + product.
2. In Section 2 เบี้ยรวม (gross) type `10000`. Observe net/total fill via formula OR leave; note annualPremium in next autosave PATCH body.
3. Now go to Section 4 เบี้ยสุทธิ (net) and type `8000` directly (do NOT touch gross again).
4. Wait for autosave PATCH. Inspect body.
HYPOTHESIS: `mainPremium` in payload = `grossPremiumInput || mainPremium` (line 1669) = still `10000`
(the stale Section-2 value), even though the operator's net-derived main is `8000`. AND
`annualPremium` = `mainPlusRiderTotal` = `grossPremiumInput + riders` = `10000` — so the stored
annual premium reflects the ABANDONED gross, not the net the operator just keyed. Commission
amount (rate × net) will be off too because net=8000 but annual=10000.
PASS: payload `mainPremium` == on-screen main-derivation (8000) AND `annualPremium` tracks the
net-edit. FAIL: payload still carries 10000 for either field → silent money desync persists.

### P2. NET-EDIT-DOESNT-TOUCH-GROSS → annualPremium frozen  *(sibling of P1)*
Steps: same setup; type gross `12000`, then net `5000`. Watch the `annualPremium` field value AND
the autosave body across the net edit.
HYPOTHESIS: `watch(mainPlusRiderTotal)` only re-fires when `grossPremiumInput` or riders change
(line 1093). Editing net never changes `grossPremiumInput`, so `annualPremium` stays `12000`
regardless of the net value. The payment schedule & commission then price off 12000 while the
"actual" premium the operator sees is 5000.
PASS: annualPremium updates when the operator changes the premium they're actually entering.
FAIL: annualPremium stuck at the gross value.

### P3. EDIT-MODE MAIN FROZEN  *(breaks prior fix #2 on the EDIT round-trip)*
Requires edit round-trip. Save P1's draft, reload via `/policies/:id/edit-draft`, click แก้ไข.
1. Change net from the loaded value to something new, e.g. `7777`.
2. Watch autosave body `mainPremium`.
HYPOTHESIS: hydrate sets `touched.mainPremium = true` (line 2035) AND `grossPremiumInput = mainPremium`
(line 1972). On a net edit, the net watcher at line 992 only sets `form.mainPremium = net` when
`!touched.mainPremium` — which is false on edit — so `mainPremium` never follows the net. Payload
sends `grossPremiumInput || mainPremium` = the OLD main. Prior fix #2 ("net-edit clears touched.mainPremium on edit") must clear it — verify it actually does on a hydrated policy.
PASS: editing net on a saved policy updates `mainPremium` in the payload. FAIL: old main persists.

### P4. DISCOUNT-DRIVES-NEGATIVE-NETPAID
Steps: net `1000` (total ≈ 1075 with duty+vat+wht), then ส่วนลด (discount) `99999`.
HYPOTHESIS: `recomputeNetCustomerPaid` (line 1042) = `total − discount − wht`, no `Math.max(0,…)`.
A discount larger than the total yields a NEGATIVE ยอดสุทธิที่ต้องชำระ, saved as-is and fed to the
payment modal's `expectedPremium`.
PASS: netPaid floored at 0 or a validation blocks save. FAIL: negative amount shown + saved.

### P5. NEGATIVE-RIDER-PREMIUM  *(breaks prior fix #4 — rider clamp ≥0)*
Life product. Add a rider row. In the premium cell (raw `<input type=number step=0.01>`, line 2704)
type `-5000` (prior fix clamps ≥0 — try typing the minus then digits, and also PASTE `-5000`).
HYPOTHESIS: `setRiderField` (line 1322) does `Number(raw)` with no clamp. If fix #4 added a clamp
in `setRiderField`, paste/keyboard `-5000` should coerce to 0. If the clamp is only a `min=0`
attribute, keyboard/paste bypasses it. A negative rider reduces `riderPremiumTotal` →
`mainPlusRiderTotal` → `annualPremium`, and the Life สูตร2 gross (line 1382) shrinks.
PASS: rider premium coerced to ≥0 everywhere (field + annualPremium + formula gross). FAIL: negative
flows into annualPremium / gross.

### P6. HUGE-COVERAGE / HUGE-PREMIUM (no max)
Steps: coverage `999999999999` (12 nines); net `999999999999`.
HYPOTHESIS: MoneyInput has no max; duty=0.4%, vat=7% compute on absurd values; total overflows
display but is still a finite number saved. Commission amount = rate×net could exceed column
precision. Check the autosave body echoes the full number and no NaN appears downstream.
PASS: either a sane max/validation, or at least no NaN / no silent truncation mismatch between
display and payload. FAIL: NaN appears, or payload value ≠ displayed value.

---

## TIER 2 — Watcher race / feedback-loop

### P7. FORMULA-THEN-NET-EDIT-THEN-PRODUCT-SWAP  *(the applyingFormula guard window)*
Steps:
1. Non-Life product, gross `10700`. Click สูตร 2 (net ≈ 10000, total 10700).
2. Immediately (within ~1s) edit net to `9000`.
3. Immediately change the product to a different one in the same carrier.
HYPOTHESIS: `applyFormula` releases `applyingFormula` only on `nextTick` (line 1373). A net edit
during that tick is partially guarded; then product swap fires `seedCommission`/`seedVector`
watchers (lines 517, 680) + `kind` duration watcher. Race may leave net=9000 but duty/vat/total
from the 10700 formula → inconsistent breakdown; OR re-seed commission off stale net.
PASS: after settle, net+duty+vat+total are internally consistent (total == net+duty+vat) and
commission amount == rate×current-net. FAIL: total ≠ net+duty+vat, or commission off.

### P8. RAPID-NET-KEYSTROKES (MoneyInput @input per keystroke)
Steps: clear net, type `1`,`0`,`0`,`0`,`0` quickly (so five @input emits fire). Watch duty/vat/total
settle and the autosave body.
HYPOTHESIS: net watcher (line 971) recomputes duty/vat on every emit and the total watcher (1005)
re-sums; with the 800ms debounce only the last state autosaves, but transient `touched` clearing
(lines 983-985) could interact if a keystroke pauses >800ms mid-number (e.g. "100" autosaves, then
"10000"). Verify the final saved total corresponds to the final net, not an intermediate.
PASS: final total = net×1.0748-ish, consistent. FAIL: saved total corresponds to a partial number.

### P9. WHT-TOGGLE INTERACTIONS  *(breaks prior behavior; default-on #14)*
Steps:
1. New policy, net `10000` — observe หัก ณ ที่จ่าย auto-fills ~110.4 (checkbox ON by default).
2. Uncheck WHT → expect whtAmt 0 + field locked. Observe netPaid rises.
3. Re-check WHT → expect whtAmt auto-returns.
4. Now type a custom whtAmt `50` (touched), then edit net to `20000`.
HYPOTHESIS (a): default-on WHT silently deducts 1% on every new policy (prior #14). HYPOTHESIS (b):
after a custom whtAmt (touched.whtAmt=true), the net edit's `recomputeWht` (line 1018) returns early
on `touched.whtAmt` so WHT stays `50` while net doubled — stale WHT. HYPOTHESIS (c): toggling OFF
then ON clears touched and recomputes, discarding the custom 50 silently.
PASS: behavior is predictable and the operator can tell whether WHT is auto or manual. FAIL: custom
WHT silently stale after net change, or silently wiped on toggle.

### P10. USERKEYED-DUTY-STICKS-THEN-FORMULA  *(the userKeyed vs touched web)*
Steps:
1. net `10000` (duty auto ≈ 40).
2. Hand-key อากร (duty) = `0` (userKeyed.dutyStamp=true).
3. Edit net to `20000` → per line 983, `userKeyed.dutyStamp` blocks the auto-recalc, duty stays 0. Confirm.
4. Now click a สูตร button.
HYPOTHESIS: `applyFormula` sets `userKeyed.dutyStamp=false` (line 1365) and overwrites duty. So a
hand-keyed "duty 0" survives a net edit (good) but is silently discarded by any formula click. Verify
the operator isn't surprised that สูตร wipes their manual 0.
PASS: documented/visible. FAIL: silent loss of a deliberate manual override.

### P11. COVERAGE-CHANGE RE-SEEDS COMMISSION MID-ENTRY (life banded)
Steps: Life banded product. net `10000`. Note commHubToAgent amount. Change coverage from (band A)
to a value in a different SA band.
HYPOTHESIS: `watch([productId, coverage, productDetail, policyYear])` (line 517) re-runs
`seedCommission`/`seedVector` on coverage change (create mode, untouched). The commission rate flips
to the new band's rate WITHOUT the operator touching commission — a money figure moving on a
coverage edit. If coverage lands OUTSIDE all rated bands, `commissionBandWarning` (line 576) should
fire.
PASS: rate change is expected (banded by SA) AND the warning shows when outside bands. FAIL: rate
changes with no indication, or warning fails to fire when SA is out of band.

---

## TIER 3 — Dependent-dropdown integrity

### P12. CARRIER-SWAP-AFTER-PRODUCT+RISK-FILLED
Steps: insureType Non-Life → carrier A → product → fill several risk fields (Section 3) + coverage.
Then change carrier to B.
HYPOTHESIS: `watch(form.carrierId)` (line 770) clears `products`, `productId`, `productDetail` — but
does NOT clear `form.risk` or `form.coverage`. The stale risk bag (keyed by old product's schema)
persists; when you pick a new product with a different schema, `splitSchemaPayload` only maps keys in
the new schema, but orphan risk keys from product A may still ride in `form.risk` and get saved into
`risk_data` or leak. Also `form.risk['riders.rows']` persists across a carrier change.
PASS: risk bag cleared/ignored for keys not in the new schema; no orphan data saved. FAIL: orphan
risk keys appear in the autosave body's `risk.data`.

### P13. INSURETYPE-SWAP-AFTER-EVERYTHING-FILLED
Steps: Build a complete Life policy (riders, commission vector, premium). Then click วินาศภัย
(Non-Life) insureType button.
HYPOTHESIS: `watch(form.insureType)` (line 759) clears carriers/products/productId/productDetail but
NOT premium, NOT `form.risk['riders.rows']`, NOT `commOverride`. Riders are a Life concept; after
switching to Non-Life the rider block hides (`v-if insureType==='Life'`, line 2663) but
`riderRows`/`commOverride` remain in `form` and still save. `premiumModeOptions` recomputes to
`['annual']` and the premiumMode watcher snaps mode → annual, resetting installmentCount.
PASS: Life-only data (riders, vector) cleared or excluded from save after switch to Non-Life. FAIL:
hidden rider rows persist in payload; or premiumMode/installment silently reset without notice.

### P14. PRODUCT-SWAP SNAPS premiumMode → resets installmentCount  *(chains to #7/#2)*
Steps: Life product, premiumMode รายเดือน (count 12). Manually set installmentCount `6`
(installmentTerm still "12" per prior #3 unless fixed). Then swap to a product that only offers annual.
HYPOTHESIS: `premiumModeOptions` recompute → `watch(premiumModeOptions)` (935) snaps mode to annual
→ `watch(premiumMode)` (948) resets installmentCount=1, installmentTerm=''. The manually-set 6 is
lost on an unrelated product change. Verify prior fix #3 (count↔term sync) survives a product swap.
PASS: count/term consistent and manual intent preserved or clearly reset. FAIL: silent loss.

---

## TIER 4 — Dates / coverage cascade

### P15. BUDDHIST-YEAR TEXT ENTRY (2567)  *(prior #5 — likely still open)*
Steps: Click เริ่มคุ้มครอง (effectiveDate) DateInput, TYPE `01/01/2567` in the text input (don't use
the overlay). Blur. Repeat typing `1/1/68` (2-digit BE).
HYPOTHESIS: DateInput parses `dd/MM/yyyy` as Gregorian (DateInput line 79). `2567` is accepted as CE
2567 (far future) but `yearRange` upper = now+5 so the overlay can't reach it — text input may accept
or silently reject/reset. No BE↔CE conversion, no label. Then set expiry a few days later and watch
the policy-period / freelook math.
PASS: BE input converted or rejected with a clear message; period math sane. FAIL: 543-year-off date
accepted, or inconsistent accept/reset between typed and picked.

### P16. EXPIRY-BEFORE-EFFECTIVE via chip vs manual
Steps:
1. Set effectiveDate `2026-06-01`. Set expiry `2026-01-01` by TYPING (expiry has `:min="effective"`
   — test whether text-input honors min).
2. Separately: pick a DurationChip preset, THEN change effectiveDate to AFTER the chip-derived expiry.
HYPOTHESIS: `:min` on DateInput constrains the overlay but text-input parse may bypass it. The
expiry watcher (866) only clears the chip if `touched.expiryDate`. Changing effective after a chip
pick does NOT re-derive expiry (chip watcher is in DurationChip, keyed off effective) — verify the
chip actually recomputes expiry when effective moves, or leaves a now-invalid expiry<effective.
PASS: expiry always ≥ effective, chip re-derives on effective change. FAIL: expiry<effective saved.

### P17. COVERAGE-END PREVIEW (age basis) WITHOUT BIRTHDATE
Steps: Life/health product, coverageBasis = "ถึงอายุ", coverageToAge `90`, but leave the insured
birth_date (risk Section 3) EMPTY. Then fill birth_date = `2500-01-01` (BE-looking year).
HYPOTHESIS: `coverageEndPreview` (827) reads `form.risk['insured_person.birth_date']`; with no birth
it returns null (preview hidden) — operator sees nothing and may assume coverage end is set. With a
BE-year birth (2500) the preview computes birthday+90 = year 2590 — nonsense, shown confidently in
the indigo box. Cross-checks the #16 coverage model.
PASS: preview guards against absurd years / prompts for birth. FAIL: silently hides or shows nonsense.

### P18. EFFECTIVE-DATE DEFAULT / EMPTY SAVE
Steps: New policy, pick customer ONLY (no product, no dates). Trigger save-draft.
HYPOTHESIS: draft gate is only `!form.customerId` (line 3344). effectiveDate/expiry/net all empty →
draft saves blank (payload sends nulls). Required asterisks are decorative (prior #4). Confirm the
draft persists with null effectiveDate and reopens with empty dates (data-gap trap).
PASS: at least effectiveDate enforced before a meaningful save, or a clear "incomplete" marker. FAIL:
fully blank policy draft saved silently.

---

## TIER 5 — Save-gating & data-loss traps

### P19. NAVIGATE-AWAY MID-ENTRY (new→renew reload wipes form)
Steps: Start a NEW policy, fill customer+product+premium but DON'T wait for autosave (or before it
fires — type fast and within <800ms click a "ต่ออายุ"/renew path or change the route to add
`?renewFrom=`).
HYPOTHESIS: `watch([props.id, route.query.renewFrom])` (line 2168) calls `window.location.reload()`
on any id/renewFrom change where id != draftId. A full reload discards unsaved in-memory form state.
Combined with the 800ms debounce, fast entry + navigation loses data with no "unsaved changes"
guard. Also: there is NO `beforeRouteLeave` / `beforeunload` handler anywhere.
PASS: unsaved-changes warning, or autosave flushes before nav. FAIL: silent data loss on reload/nav.

### P20. PARTIAL-DRAFT RELOAD ROUND-TRIP (hydration fidelity)
Steps: Save a draft with: net typed directly (not via formula), custom WHT off, discount set,
installmentCount manually `3` on an annual product, commission rate overridden. Reload edit-draft.
HYPOTHESIS: hydrate reconstructs `installmentCount = Number(installmentTerm) || INSTALLMENTS_BY_MODE`
(line 1992). If prior #3 didn't persist count (only term), the manual 3 reverts. `grossPremiumInput`
is restored from `mainPremium` (1972) — if P1/P3 saved a stale main, the reloaded gross is wrong.
whtEnabled restored from `wht.status` — verify "off" survives. Commission touched=true so it sticks.
PASS: every field round-trips to what was saved and shown. FAIL: any silent drift (count, gross, WHT).

### P21. AUTOSAVE-DURING-CASCADE (risk wipe race)
Steps: On a hydrated draft with risk data, change insureType (forces cascade) and watch network for a
PATCH that fires mid-cascade.
HYPOTHESIS: `scheduleAutosave` short-circuits on `hydrating` (line 1508) but NOT during a normal
operator-initiated cascade. The deep `watch(form, …)` (1636) fires on the cascade's intermediate
mutations (carrierId='' , productId='' , productDetail=null). An autosave landing while
productDetail=null means `splitSchemaPayload` is skipped (line 1717) → risk data NOT split into
columns and possibly dropped from the payload. Verify a cascade-triggered autosave doesn't ship a
risk-less body that wipes saved columns.
PASS: no autosave ships an empty/partial risk during a cascade. FAIL: a PATCH with missing risk lands.

### P22. STATUS-DROPDOWN ILLEGAL JUMP  *(prior #8)*
Steps: On a saved draft, open สถานะกรมธรรม์ and pick "active" (or "expired"/"cancelled") directly.
HYPOTHESIS: `statusOptions` lists all code-bearing statuses with no transition guard (line 155). The
header badge optimistically shows the new status (line 2213); the payload sends `status` (line 1652).
Verify whether the backend 422s (and how the error surfaces — generic red banner, no field map) or
silently accepts a draft→active jump bypassing quotation/payment.
PASS: illegal transitions blocked client-side with a clear reason. FAIL: accepted silently, or opaque
422 with the badge already flipped.

---

## TIER 6 — NEW average-employee confusion (not in prior list)

### P23. THREE-TOTALS MISENTRY (เบี้ยรวม vs รวมเบี้ยที่ต้องชำระ vs ยอดสุทธิ) — prior #10, verify live
Probe: give an operator-style value — type the carrier's quoted grand total `10,700` into เบี้ยรวม
(Section 2). Observe that สูตร2 back-solves net=10000. Then type the SAME `10700` into เบี้ยสุทธิ
(Section 4) as a naive user would.
HYPOTHESIS: the two fields look interchangeable; net=10700 then recomputes total=11503 (adds tax on
top), inflating the policy by ~7.5%. No guard warns that net should be < gross.
PASS: a breakdown/warning makes the relationship obvious. FAIL: double-taxed total accepted.

### P24. KIND BADGE RAW VALUE  *(breaks prior fix #18 — Thai kind badge)*
Steps: pick products of kinds motor / life / health / misc; read the "ประเภทสินค้า:" caption
(line 2561 renders `{{ kind }}`).
HYPOTHESIS: prior fix #18 claims the kind badge is Thai-ified. Line 2561 still renders raw `kind`.
Verify whether fix #18 actually reached THIS caption or only a different badge.
PASS: Thai label shown. FAIL: raw "motor"/"life"/"misc" visible.

### P25. AUTO-NUMBER HINT-AS-VALUE  *(breaks prior fix #14 — hint→placeholder; dev-build caveat)*
Steps: fresh load, before any save, read เลขที่ใบสมัคร / เลขงาน fields (lines 2438/2445).
HYPOTHESIS: they bind `:value="form.applicationNo || t('autoRunPending')"` — the pending hint is the
VALUE of a readonly input, not a placeholder. Prior fix #14 aimed to make it a placeholder; verify.
If still value-bound, a copy/select of the field yields the hint text, and it reads as data.
PASS: real placeholder (grey, not selectable as value). FAIL: hint is the field value.

---

## Execution notes / groupings
- **Two-policy / round-trip required:** P3, P20 (save → reload edit-draft). P19 (nav). 
- **Life product required:** P5, P11, P13, P14, P17.
- **Banded-commission product:** P11 (and P13 for the vector).
- **Network-tab reading is the oracle** for P1, P2, P3, P8, P12, P13, P21 — compare autosave body to screen.
- Run Tier 1 first (money corruption is the payable class); Tier 5 second (data loss).
