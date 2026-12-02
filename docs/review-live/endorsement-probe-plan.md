# Endorsement (สลักหลัง) — Live Probe Battery

Target: PolicyEndorsementModal.vue (opened from PolicyApplicationWizard.vue on a saved policy)
Backend: EndorsementController (`store`, `storePremiumChange`, `updatePremiumChange`, `update`, `void`),
EndorsementRecorder, PremiumDue. Gated on `policies.update` for premium-change + all edits/voids.
Orchestrator drives Chrome; brain (this doc) designs the probes.

## Architecture facts established from source (read these first — they predetermine several PASS/FAILs)

1. **No signed delta / no refund path in the premium UI.** The premium-change form hard-blocks
   reductions: `canSubmit` requires `newAnnualPremium > baseAnnualPremium` (modal L154-155),
   `annualDelta = Math.max(0, new − base)` (L137), `additionalPremium` validated `min:0` client+server.
   So a "member leaves → refund / −premium" endorsement **cannot be entered via premium_change**.
   The task's "negative = refund" assumption does NOT hold for this type. This is a design gap to flag,
   not a runtime bug — probes 2 & 6b test what actually happens if you push a reduction through the API.
2. **`due` uses GREATEST(base, gross)** (PremiumDue::due / dueNonInstallmentSql). endorsementTotal is a
   SUM of `additionalTotal` where `voided_at IS NULL`. Always-positive, so due only ever rises.
3. **Non-premium types (coverage/date/cancel_reissue/other) do NOT mutate the policy** — `store()` is a
   pure audit record (coverage/date are NOT actually applied). Only `reason`/`effectiveDate`/`detail` saved.
4. **Void** → `resyncPremium`: premium re-targets to last ACTIVE premium_change `.after`, or (all voided)
   the earliest event's `.before`. Requires a `reason`. Double-void → 422 `endorsement_voided`.
5. **Draft blocked (422).** expired / cancelled / in-force all allowed (`canEndorse` only blocks draft/unsaved).
6. **Seq** from `endorsement_count`, bumped inside `lockForUpdate` txn (EndorsementRecorder::record L23-26).

Pick a dedicated **test policy per cluster** and reset between destructive probes (void everything / restore premium).
Recommended fixtures:
- **P-ACTIVE**: an in-force single-pay (non-installment) policy with a known annual_premium (note it: base = main+compulsory).
- **P-INST**: an in-force ผ่อน (installment) policy with ≥2 outstanding งวด.
- **P-GROUP**: an active group policy with members (for add/remove-member endorsement semantics).
- **P-DRAFT**, **P-CANCELLED**, **P-EXPIRED**: one each for state-gating.

---

## PROBES (ranked; execute top-down)

### P1 — Premium-add: due rises by exactly additionalTotal; count +1
STEPS: On **P-ACTIVE**, record current `due`/`outstanding`/`endorsement_count` (GET endorsements meta.nextSeq
and the payment summary). Open endorsement modal → type=เบี้ยเพิ่ม. Set newAnnualPremium = base+5000,
additionalPremium=1234.56, duty=0, vat=0. additionalTotal should display 1,234.56. Submit. Re-hydrate.
HYPOTHESIS: `due` increases by EXACTLY 1234.56 (GREATEST path adds additionalTotal); annual_premium now
base+5000; endorsement_count +1; a new premium_change event with before/after snapshot; outstanding +1234.56.
PASS/FAIL: PASS if due delta == additionalTotal to the satang AND count bumped by exactly 1. FAIL on any drift.

### P2 — Attempt a −premium / refund (member-leaves) via API, bypassing the UI guard
STEPS: On **P-ACTIVE** (after P1, base raised), POST /endorsements/premium with newAnnualPremium LOWER than
current, additionalPremium = -500 (and also a second try additionalPremium=0, newAnnualPremium lower).
HYPOTHESIS: Server rejects negative additionalPremium (validation `min:0` → 422). With additionalPremium=0 +
lower newAnnualPremium it ACCEPTS: annual_premium drops, but `due` does NOT drop (GREATEST(base,gross) and
endorsementTotal only counts positive additionalTotal) → the recorded reduction has no effect on outstanding,
and base used in GREATEST is the NEW lower main_premium, so due can silently fall. **Confirm which.**
PASS/FAIL: PASS = system has a coherent, documented refund story. FAIL (expected) = no refund path exists;
reduction either rejected or recorded-but-ignored by due. This is the migration bug class (positive-amount /
negative-premium confusion) surfacing as a missing capability — flag severity by what due actually does.

### P3 — Void reverses the premium exactly and restores prior due
STEPS: On **P-ACTIVE**, note due/annual_premium. Add a premium_change (+Δ, additionalTotal=A). Confirm due=+A.
Void that endorsement with a reason. Re-hydrate.
HYPOTHESIS: annual_premium/coverage resync to the pre-endorsement `before` (resyncPremium: all-voided →
first.before); `due` returns to the exact pre-endorsement value; endorsementTotal drops A (voided excluded
from SUM). endorsement_count is NOT decremented (seq is monotonic by design).
PASS/FAIL: PASS if due returns to baseline to the satang and the voided row is excluded from due. FAIL on residue.

### P4 — Void chain correctness: two stacked premium endorsements, void the middle/first
STEPS: On a fresh **P-ACTIVE**, add premium EP1 (base→X, addl A1) then EP2 (X→Y, addl A2). due should be
baseline+A1+A2, annual=Y. Now void **EP1** (the earlier). Re-hydrate. Then separately void EP2 too.
HYPOTHESIS: After voiding EP1, resyncPremium picks last ACTIVE `.after` = EP2.after = Y → annual stays Y
(correct, latest wins) but due = baseline+A2 (EP1's A1 removed from SUM). After voiding EP2 as well →
annual resets to earliest.before = original base; due = baseline. Watch for the subtle case: voiding the
FIRST but keeping a later one must NOT revert premium to `before` (bug would be reverting to EP1.before).
PASS/FAIL: PASS if premium always tracks the latest active `.after` and due = baseline + Σ(active additionalTotal).

### P5 — Double-void and void-then-edit are blocked
STEPS: Void an endorsement (reason). Immediately try to void it again; try PATCH premium edit on it;
try PATCH general update on it. Also try to void with an EMPTY reason.
HYPOTHESIS: Second void → 422 `endorsement_voided`; edit on voided → 422 `endorsement_voided`; empty reason
→ 422 validation (reason required). Voided row visibly marked in history (voidedAt/voidedByName/voidReason).
PASS/FAIL: PASS if all three mutations 422 and the UI shows the voided badge + reason. FAIL if any succeeds.

### P6 — Fractional-baht rounding end-to-end
STEPS: Add premium_change with additionalPremium=100.005, duty=0.005, vat=0.004 (sub-satang). Note the
displayed additionalTotal and the due delta. Also test additionalPremium=0.1+0.2 style (float) values.
HYPOTHESIS: Backend rounds each component to 2dp then additionalTotal=round(sum,2); due SUM uses
CAST(... AS DECIMAL(15,2)). Expect additionalTotal=100.01 (0.005+0.005→rounded) — confirm banker's vs
half-up consistency between the JS `Math.round(x*100)/100` preview (modal L176-178) and PHP `round()`.
PASS/FAIL: PASS if the modal preview, the stored additionalTotal, and the due delta all agree to the satang.
FAIL if JS preview ≠ server total (half-even vs half-up divergence) — a classic money-display mismatch.

### P7 — endorsement_count race / double-submit → no dup or gap in seq
STEPS: On **P-ACTIVE**, fire 3 premium_change creates as fast as possible (orchestrator: 3 near-parallel
POSTs, or click submit then rapidly reopen+submit x3). Also test the double-click guard (`saving` disables
the submit button, modal L310).
HYPOTHESIS: `record()` locks the policy row (lockForUpdate) and bumps endorsement_count atomically → seqs
are unique and consecutive (nextSeq, nextSeq+1, nextSeq+2), no dup, no gap. Double-click guarded client-side
by `:disabled="!canSubmit"` + `saving`.
PASS/FAIL: PASS if 3 distinct consecutive seqs and exactly 3 events. FAIL on duplicate seq or a skipped number.

### P8 — Non-premium types: right fields, and do they actually DO anything?
STEPS: For each of coverage_change / date_change / cancel_reissue / other: open modal, pick type. Verify the
premium block is hidden and a free-text `detail` textarea shown (modal `v-if="!isPremium"`). Submit with
reason+effectiveDate+detail. Inspect: does the policy's coverage/dates/status change? Check the saved event.
HYPOTHESIS: All four render only reason/effectiveDate/detail; `store()` records an audit event and does NOT
mutate the policy (coverage_change does NOT change coverage; date_change does NOT change dates; cancel_reissue
does NOT cancel). This is by-design-but-misleading: the type names imply an action the system never performs.
PASS/FAIL: PASS if that's acceptable audit-only behavior AND the UI makes clear no change is applied.
FAIL (clarity) if an average employee would reasonably expect "coverage_change" to change coverage.

### P9 — Blank required-field submit on each path
STEPS: Premium type: try submit with reason blank / effectiveDate blank / newAnnualPremium blank or ≤ base /
additionalPremium blank. General type: reason blank / effectiveDate blank. Try both via UI (button disabled?)
and via direct API (bypass the disabled button).
HYPOTHESIS: UI `canSubmit` blocks all blanks client-side. API enforces: premium path requires reason,
effectiveDate, newAnnualPremium≥0, additionalPremium≥0 (422 otherwise). NOTE: server `newAnnualPremium` only
requires `min:0` — it does NOT require new>base, unlike the UI. So API accepts newAnnualPremium == base (Δ=0,
additionalPremium can be >0) → an endorsement that raises due without raising the premium. Confirm.
PASS/FAIL: PASS if no blank-required write persists. FAIL if API accepts a premium endorsement with Δ=0 but
positive additionalTotal (charges money for a no-op premium change) or any blank required field.

### P10 — Installment (ผ่อน) interaction: does an endorsement touch the งวด?
STEPS: On **P-INST** (due = Σ amount_due of installments, per PremiumDue::due installment branch), note the
schedule and total due. Add a premium_change (+Δ, additionalTotal=A). Re-hydrate.
HYPOTHESIS: For installment policies `due` = Σ installment.amount_due and IGNORES endorsementTotal entirely
(the endorsement branch is only in the non-installment path). So the additional premium A is recorded on the
event but **does not appear in `due`/outstanding** for a ผ่อน policy — it neither adds a new งวด nor adjusts
the remaining งวด. annual_premium/main_premium still get mutated though.
PASS/FAIL: PASS only if the product intends endorsements on installment policies to be premium-neutral AND
that's shown to the operator. FAIL (likely) = additional premium silently lost from outstanding on ผ่อน policies.

### P11 — State gating: draft / cancelled / expired
STEPS: Try to open/submit an endorsement on **P-DRAFT** (should be hidden by `canEndorse`), then force the
API POST on the draft directly. Repeat the API POST on **P-CANCELLED** and **P-EXPIRED**.
HYPOTHESIS: Draft → 422 "not allowed on a draft policy" (rejectDraft, both store paths). Cancelled & expired →
ALLOWED (only draft is blocked). So you CAN add a premium-raising endorsement to a cancelled/expired policy,
mutating its annual_premium and raising its due after it's dead.
PASS/FAIL: PASS if draft blocked. FLAG = cancelled/expired accept premium mutations — judge whether endorsing
a cancelled policy (raising due on a terminated contract) is desired; likely should be blocked or warned.

### P12 — Permission gate (policies.update) on premium create + all edits/voids
STEPS: As a user WITHOUT `policies.update` (but with read), try: premium create, premium edit, general edit,
void. Also confirm plain `store()` (general create) is NOT gated on policies.update — only tenant auth.
HYPOTHESIS: premium create/edit + general edit + void → 403 (Gate::authorize). General `store()` create is
only tenant-gated (no Gate::authorize in store()) → a user lacking policies.update can still create audit-only
endorsements. Confirm the asymmetry.
PASS/FAIL: PASS if money-mutating paths 403 for unprivileged user. FLAG if general create being ungated is a gap.

### P13 — Edit premium endorsement preserves `before`; resync stays correct
STEPS: Create premium EP1 (before snapshot B). Edit EP1: change newAnnualPremium and additionalPremium. Re-hydrate.
HYPOTHESIS: Event payload keeps original `before` (B, immutable audit anchor, controller L187-193); `after`
and additionalTotal recomputed; resyncPremium re-points annual to the (edited) latest active after; due
reflects the NEW additionalTotal. endorsement_count unchanged.
PASS/FAIL: PASS if before==B unchanged, due tracks edited additionalTotal, annual==edited after. FAIL on lost anchor.

### P14 — Tenant isolation on endorsement event id
STEPS: As tenant A, take a premium endorsement event id from tenant A. Call the void/edit endpoints with a
policy id from tenant A but an event id belonging to tenant B's policy (and vice-versa).
HYPOTHESIS: `authorizeEvent` aborts 404 when `event.policy_id != policy.id` or type not `endorsement.*`;
`authorizeTenant` aborts 404 on cross-tenant policy. Expect 404, no cross-tenant read/mutate.
PASS/FAIL: PASS if 404 on every cross-binding. FAIL if any cross-tenant event is editable/voidable.

### P15 — Clarity: can an average employee predict the premium impact BEFORE saving?
STEPS: Walk the premium modal as a non-expert. Observe: is additionalTotal shown live? Is it clear that
additionalPremium is a MANUAL pro-rata figure (not auto-applied)? Is the "ส่วนต่างเบี้ยรายปี / suggested
pro-rata / use suggestion" reference block understandable? Does anything tell the user that `due` will rise by
additionalTotal (not by the annual delta)?
HYPOTHESIS: The modal shows annualDelta + suggested pro-rata + additionalTotal, but it is NOT stated that the
outstanding/due increases by additionalTotal only, nor that the full annual delta is otherwise uncollected.
An average operator may conflate "new annual premium" with "amount to collect now."
PASS/FAIL: PASS if impact-on-due is explicit pre-save. FAIL (clarity) if the collect-now amount vs annual
figure is ambiguous.

### P16 — Does raising annual_premium via endorsement corrupt the renewal / commission base?
STEPS: After a premium_change on **P-ACTIVE**, inspect the renewal flow (ต่ออายุ pulls annual_premium) and any
commission recompute. Controller comment says it deliberately does NOT insert a policy_payments row (to avoid
firing MGM commission on uncollected amount).
HYPOTHESIS: Renewal now quotes the NEW (higher) annual_premium — intended. No commission fires on the
endorsement additional (no payment row). Confirm no phantom commission and that renewal base == after.annualPremium.
PASS/FAIL: PASS if renewal uses new premium and no commission side-effect. FAIL if a commission/payment is
triggered by the endorsement or renewal still uses the stale premium.
