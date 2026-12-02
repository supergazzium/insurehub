# Live Review — Confirmed Findings (Opus-brain directed)
_Orchestrator-verified against code + (where noted) live. Rolling list._

## 🔴 F-ENDO-1 — Endorsement additional premium is LOST on installment (ผ่อน) policies
**Severity: HIGH (money uncollectable).** Confirmed via code (live confirmation pending).
- `PremiumDue::due()` (backend/app/Services/Policy/PremiumDue.php:36-41): for an installment policy
  (`$installments->isNotEmpty()`), due = Σ `amount_due` and **`$endorsementTotal` is ignored**.
  The non-installment branch (line 50) correctly folds `endorsementTotal` into gross.
- `InstallmentSchedule` (line 56) builds `amount_due` only from main/net/annual/compulsory premium —
  it never reads endorsement `additionalTotal`.
- **Effect:** a premium-change endorsement on a ผ่อน policy increases NEITHER the งวด schedule NOR the
  outstanding. The additional premium is silently uncollectable. On a non-installment policy the same
  endorsement correctly raises `due`.
- **Fix direction:** either (a) fold `endorsementTotal` into the installment due (add it as an extra due,
  e.g. onto the next unpaid งวด or as a schedule top-up), or (b) block premium-change endorsements on
  installment policies with a clear message. (a) is correct.

## Candidate findings queued for live confirmation (from Opus brains)
- F-ENDO-2 (P8): non-premium endorsement types (coverage_change, cancel_reissue, other) are AUDIT-ONLY —
  the type names imply actions (change coverage, cancel+reissue) the system never performs. Clarity/trust bug.
- F-ENDO-3 (P9 API): endorsement API lacks the UI's `new>base` guard — may accept Δ=0 premium change with
  a positive additionalPremium (charge for a no-op). API-only.
- F-PAY-1 (P7): installment payment reallocates oldest-first — paying งวด 2 can settle งวด 1; what the
  employee paid ≠ what shows paid.
- F-PAY-2 (P12): duplicate guard only spans 10 min + no idempotency key — doubles >10 min apart create two
  payments silently.
- F-CREATE-1 (P4): discount can drive ยอดสุทธิที่ต้องชำระ negative (recomputeNetCustomerPaid has no max(0,…)).
- F-CREATE-2 (P19): navigating away mid-entry triggers location.reload() with no unsaved-changes guard → data loss.

## 🔴 F-EDIT-1 — Editing เบี้ยสุทธิ on an existing policy saves the OLD main/annual premium (LIVE-CONFIRMED)
**Severity: HIGH (wrong premium + commission persisted on edit).**
**Live proof (policy 11638, save intercepted — NOT persisted):** hydrated net=2,005 gross=2,014. Edited net→5,000.
On screen: total correctly recomputed to 5,371.4, but เบี้ยรวม(gross) stayed 2,014. The autosave PATCH body was:
`{ netPremium:5000, totalPremiumPaid:5371.4, mainPremium:2014, annualPremium:2014 }`
→ **main_premium and annual_premium persisted as the STALE old value (2014), not the edited premium.**

**Root cause:** payload line 1730 `mainPremium: form.grossPremiumInput || form.mainPremium`. On edit, `grossPremiumInput`
is hydrated to the old gross and the Tier-1 #1 mirror only fills it when it's 0/untouched — so on an edit it stays
stale. `annualPremium` = `mainPlusRiderTotal` = grossPremiumInput + riders → also stale. The Tier-1 #2 fix cleared
`touched.mainPremium` (fixing `form.mainPremium`) but the SAVE prefers `grossPremiumInput`, which #2 doesn't re-sync.

**Impact:** on the EDIT screen, raising/lowering the net premium persists the OLD main_premium + annual_premium.
annual_premium drives commission and in-force-premium reporting → wrong commission + wrong premium on any edited policy.

**Fix direction:** on an operator net-edit in edit mode, also re-sync `grossPremiumInput` (mirror the computed gross)
so the payload's mainPremium/annualPremium follow the edited net — OR change the payload to prefer the freshly-derived
`mainPremium` over the stale `grossPremiumInput`. Must preserve the deliberate-gross-entry path (don't clobber a
grossPremiumInput the operator typed directly).

---
## FIXES APPLIED (2026-12-02)
- **F-EDIT-1 FIXED** (frontend PolicyApplicationWizard.vue): added syncingGross flag + onGrossInput handler;
  the net→gross mirror now re-syncs grossPremiumInput on EDIT too (dropped the `>0` guard), guarding
  programmatic writes so only a real keystroke marks gross "touched". LIVE-VERIFIED on policy 11638: net
  2005→5000 now sends mainPremium/annualPremium 5371.4 (was stale 2014). Build green, no data persisted.
- **F-ENDO-1 FIXED** (backend PremiumDue.php): installment branch of due() now adds $endorsementTotal on top
  of Σ amount_due, so a premium-change endorsement raises outstanding on ผ่อน policies too. Added 2 unit
  tests (test_installment_due_folds_in_endorsement_total + _without_endorsement); all 6 PremiumDue tests pass.
  Deployed to container + restarted.
  NOTE: the SQL due path (FollowUpController overdueSub / CollectionsController installment branch) has the
  SAME gap for installment policies in the list/collections views — flagged as F-ENDO-1b follow-up (the
  per-policy authority PremiumDue::due() is now correct; the bulk SQL still sums amount_due only).

## 🟡 F-CREATE-1 (P4) — Discount can drive ยอดสุทธิที่ต้องชำระ negative (LIVE-CONFIRMED)
**Severity: MEDIUM.** net=1,000 + discount=99,999 → ยอดสุทธิที่ต้องชำระ = **−98,934.76**. No clamp/warning.
recomputeNetCustomerPaid() = total − discount − wht with no Math.max(0,…). A mistyped discount records a
negative net_customer_paid (customer "owes" negative). Fix: clamp ≥0 or warn when discount > total.

## 🟡 F-ENDO-2 (P8) — 4 of 5 endorsement types are audit-only; names imply actions never performed (CONFIRMED code)
**Severity: MEDIUM (trust/correctness).** The modal (frontend/src/api/endorsements.ts) offers 5 types:
premium_change, coverage_change, date_change, cancel_reissue, other. Per EndorsementController.php:22 the
legacy store() is "pure audit record; DOES NOT mutate the policy row" — only premium_change actually changes
the policy. So selecting "coverage_change" does NOT change coverage; "cancel_reissue" does NOT cancel. An
employee thinks they performed the action; nothing changed. Fix: either implement the mutations, or relabel
these as "บันทึกหมายเหตุ (ไม่เปลี่ยนกรมธรรม์)" and make clear they are log-only.

- **F-CREATE-1 FIXED** (frontend): recomputeNetCustomerPaid clamps ยอดสุทธิ ≥0 via Math.max(0,…); added
  discountExceedsTotal warning in the discount field. LIVE-VERIFIED: discount 99999 on net 1000 → ยอดสุทธิ 0 + warning.
- **F-ENDO-2 FIXED** (frontend): added an amber audit-only notice when a non-premium endorsement type is
  selected (auditOnlyNote i18n th+en) so operators know coverage_change/cancel_reissue/date_change/other are log-only.
- **F-ENDO-1b FIXED** (backend FollowUpController): installment branch of the follow-up outstanding now folds in
  ENDORSEMENT_TOTAL_SQL so collections/follow-up matches PremiumDue::due(). CollectionsController already used
  PremiumDue::due() so it was fixed by F-ENDO-1 automatically. SQL smoke-tested valid against MySQL.

---
## ⚠️ F-ENDO-1 CORRECTED (live end-to-end testing overturned the first fix)
The original F-ENDO-1 fix (blanket `due = Σ amount_due + endorsementTotal`) was WRONG — live test on
policy 21810 showed it DOUBLE-COUNTS: a premium endorsement rebuilds the งวด schedule (while unbilled),
so the schedule already includes it; adding endorsementTotal gave 16,000 vs correct 14,000.

TRUE bug (narrower): the schedule is frozen once any งวด is billed (InstallmentSchedule::sync skips rebuild
when a payment exists). So a premium endorsement on an ALREADY-BILLED ผ่อน policy is lost from due.
LIVE-PROVEN on 21810: billed งวด1, endorsed +3,000 → main rose 14,000→17,000 but schedule stayed 14,000
and due wrongly stayed 14,000 (the +3,000 uncollectable).

CORRECT fix (deployed, 7/7 tests): installment due = max(Σ amount_due, main_premium + compulsory). main
always reflects applied endorsements, so this collects the frozen delta (→ due 17,000, verified) and is a
no-op when the schedule was rebuilt (no double-count). F-ENDO-1b (FollowUpController SQL) reverted to the
plain งวด sum to match — the SQL list view still has the frozen-schedule gap and is flagged as F-ENDO-1c
(needs the same max() applied in SQL), lower priority since the authoritative per-policy due is now correct.

---
## RENEWAL TIER-2 FIXES (2026-12-02)
- **R-T2-1 FIXED** (ReportController::renewalStage): "renewed" now requires a LIVE child
  (renewed_policy_id OR renewal_children>0), not the append-only renewalStarted event. A renewal draft
  started then DELETED no longer leaves the source stuck "renewed"/gone from the queue — it falls back to
  "contacted" (renewal in progress, stays actionable).
- **R-T2-3 FIXED** (ReportController queue): renewal queue now includes status='expired'
  (Policy::RENEWABLE_STATUSES) + a 30-day grace window (resolveExpiryWindow from = today-30), so recently-
  lapsed policies are renewable. LIVE-VERIFIED: 187 expired-within-30d now appear; total queue 711.
  Also fixed the ORDERING regression this caused — default sort now ranks upcoming-or-today (days>=0)
  ahead of lapsed, so the first page shows actionable upcoming renewals (74 soon + 126 upcoming) not the
  most-expired. Explicit sortBy from the UI still honoured.
- **R-T2-6 FIXED** (useRenewalActions::submitNotice): ส่งแจ้งเตือน now shows a window.confirm before
  sending a real customer renewal-notice email (was one-click, no confirm/preview/undo).
- **R-T2-7 FIXED** (RenewalBlueprint already set agentFromCaretaker in meta; now surfaced): the renewal
  wizard shows an amber notice when the writing agent was reassigned to the customer's caretaker (changes
  who earns the renewal commission), so the reassignment is no longer silent. i18n th+en.
- **R-T2-5 ASSESSED (no change)**: ต่ออายุทันที and the full ต่ออายุ both route through goRenew→the
  renewal wizard, which hydrates from RenewalBlueprint — it uses a prepared quote IF one exists, else last-
  year premium, and surfaces that via the existing quoteUsed/copiedFromSource notice. So the premium source
  IS correct and IS surfaced; the shortcut is not a bug. Noted, not changed.
- **R-T2-4 (date overlap) — DEFERRED**: new effective = old expiry (same-day overlap) + the PDF uses a
  different overflow helper than the backend. Lower-risk cosmetic/convention issue; needs a product decision
  on the overlap convention before changing. Flagged for follow-up.
