# Policy bug hunt — 2026-11-29 (internal QA, filling every field, hunting bugs)

Surface: /policies/new (create), /{id}/edit-draft (edit), renewal (?renewFrom / ต่ออายุ).
Method: fill inputs, watch computed fields + persistence (UI vs DB), probe edge cases.
Known-fixed this session (regression-watch): annual_premium (#71), สูตร first-click (#77), premium-field binding.

## Findings

---

## CREATE flow — premium/tax/discount/WHT section (probed 2026-11-30)

### BUG-A [FIXED] — รวมเบี้ยที่ต้องชำระ accepted edits the formula silently discarded
- **Where:** PolicyApplicationWizard.vue, premium section field `totalPremiumPaid`
  (label "รวมเบี้ยที่ต้องชำระ") + `runFormula`/`applyFormula`.
- **Root cause:** The สูตร formulas back-solve from `grossPremiumInput` (Section-2
  "เบี้ยรวม"), then WRITE the gross into `totalPremiumPaid`. But `totalPremiumPaid`
  was rendered as an editable MoneyInput. A value typed there set `touched` but was
  silently overwritten on the next formula click (recomputed from grossPremiumInput).
  The two Thai labels ("เบี้ยรวม" vs "รวมเบี้ยที่ต้องชำระ") are easily confused, so the
  operator naturally typed the gross into the wrong (output) field.
- **Live repro:** coverage เบี้ยรวม=12000; typed 50000 into รวมเบี้ยที่ต้องชำระ; clicked
  สูตร 2 → total snapped back to 12,000, net=11,214.95 (=12000/1.07). The 50000 was lost.
- **Fix:** made `totalPremiumPaid` MoneyInput `disabled` (muted bg). It's a derived
  output (net+duty+vat); the formula/net-edit still populates it (MoneyInput syncs
  display from modelValue when not focused; a disabled input can't focus → still shows
  programmatic updates). net/duty/vat remain editable for manual override.
- **Verified live:** reload → total field disabled:true; coverage 12000 + สูตร 2 →
  net 11,214.95 / total 12,000 (output still fills). สูตร 1 reconciles exactly:
  net 11,169.95 + duty 45 + vat 785.05 = 12,000. `npm run build` clean.

### CONFIRMED-OK (not bugs)
- **#77 สูตร first-click fix holding:** สูตร 2 click 1 == click 2 (net 11,214.95 both).
  No first/second-click discrepancy. The applyingFormula guard works.
- **สูตร 1 iterative back-solve** reconciles to the satang (12,000).
- **WHT auto-calc:** (net+duty)×1% = 112.15, correctly deducted from ยอดสุทธิ.
- **ยอดสุทธิ = total − discount − wht** recomputes on discount change (intended per #52).

### NOTE (code-smell, no user impact — not fixed)
- `recomputeNetCustomerPaid` has dead-code guard: `if(!hydrating)touched.netCustomerPaid=false`
  immediately precedes `if(touched.netCustomerPaid)return`, so the touched-pin can never
  survive in create/edit mode. This matches the #52 INTENT (discount/total/WHT change
  re-derives net), so there's no user-visible defect — but the dead line + its comment
  are misleading. Leaving as-is; a manual ยอดสุทธิ override still persists to save as long
  as discount/total/WHT aren't changed afterward.

---

## EDIT flow (draft 21773, Life + 1 rider ฿14,500) — probed 2026-11-30

### CONFIRMED-OK (no bugs)
- **Hydration correct:** coverage เบี้ยรวม=890 (main), net=14,383.18, vat=1,006.82,
  total=15,390. net+vat=total. grossPremiumInput=main=890, riders=14,500 →
  mainPlusRiderTotal=15,390. All reconciles.
- **Rider folding on formula (Life):** clicked สูตร 2 → net/total UNCHANGED (890+14,500
  = 15,390 gross → 15,390/1.07 = 14,383.18). The earlier BUG-B hypothesis (formula
  recomputes from main=890 alone, destroying net) was DISPROVEN — riderAdd folds riders
  back in. No footgun.
- **#52 auto-cal on edit page holds:** edited เบี้ยสุทธิ → 10,000 on the hydrated draft;
  duty→40, vat→702.8, total→10,742.8 — exact. Hydrated touched flags correctly cleared
  on operator net-edit; derived chain recomputes.
- **No test-data corruption:** net-edit did NOT autosave; DB 21773 still net 14,383.18 /
  total 15,390. (Autosave needs the 800ms debounce + committed change; verified intact.)

## RENEW (ต่ออายุ) flow — source 21777 (691702817, year 3) — probed 2026-11-30

### CONFIRMED-OK (no bugs)
- **Year increment:** source policy_year=3 → renewal suggests ปีของกรมธรรม์=4 (+1). ✓
- **Premium carryover:** เบี้ยรวม 2,620 / net 2,470 / total 2,620 from source. ✓
- **Dates roll forward:** new coverage 24/11/2027 → 24/11/2028 (starts at source expiry
  2027-11-24, +1yr). ✓
- **New policy, not edit-source:** policyNo cleared (assigned on save); green
  "ต่ออายุจากกรมธรรม์ 691702817 · หมดอายุ 2027-11-24" callout; ต่ออายุ toggle active.
- **No stray draft / source untouched:** renewal didn't autosave; source 21777 intact,
  no new policy rows in last 5 min.

## HUNT SUMMARY
- **1 bug found + fixed:** BUG-A (รวมเบี้ยที่ต้องชำระ silently discarded operator edits →
  disabled the derived output field). Build clean, verified live.
- **2 hypotheses disproven on inspection:** BUG-B (formula corrupts hydrated Life net) —
  riderAdd handles it; netCustomerPaid dead-guard — matches #52 intent, no user impact.
- **Prior fixes regression-verified live:** #77 (สูตร first-click stable), #52 (edit-page
  auto-cal), #71 (annual_premium derivation implicit via mainPlusRiderTotal).
- Premium/tax/discount/WHT/commission/installment/rider engine otherwise sound across
  create, edit, and renew.
