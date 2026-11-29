# Payment + Endorsement flow bug hunt — 2026-11-30

Probed the payment (`POST .../payments`, `/void`) and endorsement
(`store`, `storePremiumChange`, `update*`, `void`) server logic + their money math.

## BUG PAY-2 [FIXED] — premium-change endorsement dropped from `due` when total_premium_paid=0

- **Where:** `PremiumDue::due()`. Old: `$gross = $totalPremiumPaid > 0 ? $totalPremiumPaid + $endorsementTotal : 0.0;`
- **Defect:** when `total_premium_paid == 0` the endorsement additionalTotal was
  dropped entirely → `due` fell back to `base = main + compulsory`, understating
  the balance and wrongly flagging the policy as overpaid.
- **Confirmed on real data:**
  - Policy 6273 (P1755874): main 3,515, total_prem 0, endorse +4,133. Old due=3,515,
    paid 6,877 → outstanding **−3,362 "overpaid"**. Fixed due=7,648 → outstanding
    **+771 "partial"** (customer actually still owes ฿771).
  - Policy 14935: old due 127,676 → fixed 252,328 (now includes +124,651.76 endorse).
  - 5 policies total match `total_premium_paid=0 AND main>0`; 2 have a premium endorsement.
- **Fix:** `$gross = ($totalPremiumPaid > 0 ? $totalPremiumPaid : $base) + $endorsementTotal;`
  — falls back to base as the pre-endorsement gross so the endorsement is always counted.
  Common case (total>0) is unchanged: gross = total + endorse = after_annual = main = base.
- **Verified:** recomputed both policies live (correct). New unit test
  `tests/Unit/Policy/PremiumDueCalcTest.php` (4 cases) green. `php -l` clean.

## CONFIRMED-OK (no bugs)
- **Payment record/void:** lockForUpdate, double-void guard (409), commission-paid
  guard (can't void if comm already in a payout batch), commission reversal on void.
  Overpay guard math `adding = Σamounts + adjustment` is consistent with
  `creditSql = amount + adjustment_amount`. Duplicate guard (10-min window + in-batch
  dedup) reasonable. Sound.
- **Premium endorsement double-count hypothesis — DISPROVEN:** `after_annual =
  before + additionalTotal` by construction, and `due = max(main, total+addlTotal)`
  collapses to the same number (idempotent). Verified on 3 live active policies
  (14299, 20978, 20281) — all reconcile exactly.
- **Endorsement void reversal:** `resyncPremium` restores premium to the last active
  endorsement's `after`, or the first endorsement's `before` when all voided. Correct.
  (Covered by existing `test_voiding_a_premium_endorsement_restores_the_previous_premium`.)

## INVESTIGATED, NOT A BUG (design decision) — endorsement create not gated on policies.update
- `store` / `storePremiumChange` only check tenant, not `Gate::authorize('policies.update')`,
  while `update*`/`void` do. Looked like a privilege gap (storePremiumChange mutates
  premium/coverage), but the EXISTING test
  `test_edit_and_void_need_policies_update_but_recording_stays_open` ASSERTS this is
  intentional: 'operations' role (no policies.update) CAN record but CANNOT edit/void.
  "Recording stays open" is deliberate. Reverted the speculative gate + its tests.
- **Open design question for the user (not fixed):** should `storePremiumChange`
  specifically require `policies.update` since it mutates policy premium/coverage,
  even though plain metadata `store` stays open? Judgment call, left to the user.

## HUNT SUMMARY
- 1 real money bug found + fixed (PAY-2) with a regression test.
- 1 double-count hypothesis disproven on live data.
- 1 authorization "gap" investigated and confirmed intentional (reverted).
- Payment + endorsement money/state engine otherwise sound.
