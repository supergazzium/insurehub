# E2E Lifecycle Test — 2026-11-29 (internal QA, super_admin)

Testing policy lifecycle in the browser against local dev (frontend :5173, backend :8080),
on the migrated DB. New records start at id 21802 (beyond the 21,801 migrated).

## Step 1 — Create new policy: ✅ PASS (1 real bug + 1 minor)
- Created policy 21802 / A2611290001: customer ABINASH MAJHI (5332), agent เพชลดา (AG200002/id2),
  carrier BKI (12), product PDBKI0007 ประกันอัคคีภัย (180), coverage 29/11/2026–28/11/2027,
  net premium 8500. Draft auto-saves on field change (PATCH /policies/21802/draft → 200). Note saved.
- Tax formula auto-calc CORRECT: net 8500 → stamp 34, VAT 597.38, total 9131.38, WHT 1% 85.34, net-to-pay 9046.04.
- Customer + product + carrier autocompletes/dropdowns work; product list filters by carrier.

### 🔴 BUG 1 — annual_premium saved as 8.00 (should be ~gross or net 8500)
- DB after save: net_premium=8500 ✓ but annual_premium=8.00. The annual field did not derive from net.
- Likely the "เบี้ยรวม" (total premium) field default/binding, or my stray input; needs confirmation it's a form bug.
- This is the exact field class the migration audit cared about (annual_premium correctness).

### 🟡 MINOR 2 — bare /policies/{id} detail URL renders blank
- Navigating directly to /insurehub/policies/21802 (or any id, incl active 18817) shows a blank page,
  no API fetch of the policy, no console error. The app's real detail/view route is /policies/{id}/edit-draft
  (opened by clicking a list row), which works. So direct-URL deep-link to a policy is broken; in-app nav OK.

## Agent autocomplete note (NOT a bug)
- Dropdown didn't visually render on programmatic typing, but ArrowDown+Enter selected correctly and the
  API (GET /agents?q=...) returns the match. Harness interaction quirk, not an app defect.

## Step 3 — Edit policy: ✅ PASS (confirms BUG 1 root cause)
- Edited เบี้ยรวม 8500→9000 in UI, saved. updated_at changed (edit persisted generally).
- ROOT CAUSE of BUG 1 found (frontend PolicyApplicationWizard.vue):
  - เบี้ยรวม field is bound to `grossPremiumInput` → persists to `main_premium` (NOT annual_premium).
  - `annualPremium` is a SEPARATE form field (line 311), with NO visible UI input.
  - Line 966: `if (!form.annualPremium) form.annualPremium = net` — only defaults annual to net when falsy.
  - My early stray keystrokes set form.annualPremium=8 (truthy), so line 966 never set it to net(8500),
    and there's no UI field to correct it. Draft payload sends annualPremium as-is (line 1587).
  - Net effect: annual_premium decoupled from the operator-visible premium; can hold a stray value
    with no UI remedy. Backend accepts annualPremium correctly (SECTION_MAPS premium), so it's a FE bug.
  - Impact: annual_premium feeds reports/payout eligibility — a wrong value (8 vs 8500) is material.
    This is the same annual_premium-correctness class the migration audit hardened.
- RECOMMENDATION: either (a) surface annualPremium as an editable field, or (b) always derive
  annual_premium = main_premium (or the chosen gross) on save rather than a one-time falsy-guarded default.

## Step 6 — Add payment: ✅ PASS
- Payment modal: pay-to (InsureHub/carrier), type (full/comm-deduct/discount/split/installment), amount, date, channel, slip.
- Recorded full ฿9,000 bank transfer. Persisted: policy_payments id 21497 (amount 9000, bankTransfer),
  policy_installments #1 marked paid. BUSINESS LOGIC: paying in full auto-advanced status issued→active. ✓
- (A transient empty SELECT was a timing glitch; re-query confirmed the row exists.)

## Step 7 — Add endorsement: ✅ PASS (and it FIXES annual_premium)
- Endorsement modal "ทำสลักหลัง $1": types (add-premium/change-coverage/change-dates/cancel-reissue/other),
  effective date, reason, old→new annual premium, old→new sum insured, pro-rata auto-calc ("เบี้ยเพิ่มโดยประมาณ").
- Created เบี้ยเพิ่ม endorsement: 8.00→9,500, +500 this period. Persisted: policy_events id 23086
  (endorsement.premium_change, seq 1, payload before/after), endorsement_count=1.
- NOTE on BUG 1: the endorsement baseline showed เบี้ยเดิม=8.00 (the buggy value) and pro-rata diff computed
  from 8 (inflated). BUT saving the endorsement SET annual_premium=9500 correctly. So the endorsement flow
  writes annual_premium properly — only the create/draft flow has the decoupling bug. Reinforces the fix rec:
  make create/draft derive annual_premium the same way (or surface the field).

## Status machine: draft→issued (manual) → active (auto on full payment). Works.

## Step 2 — Renew policy: ✅ PASS (1 minor FE finding)
- /policies/new?renewFrom=21802 opens create form in renew mode: toggle=ต่ออายุ, badge "ต่ออายุจาก A2611290001",
  policy year 2, customer/product/coverage/premium carried over, coverage dates auto-advanced a year
  (28/11/2027→28/11/2028). Saving auto-created renewal policy 21803 / A2611290002.
- DB verified renewal chain: 21803 new_or_renew=renew, ref_app_to_id=21802 (links to original), annual 9500
  (carried from endorsed value — correct here). Original 21802 stays active. ✓

### 🟡 MINOR 3 — renewal doesn't carry the writing agent cleanly
- On the renewal form, ตัวแทนที่ทำสัญญา showed "อินชัวร์รับ" (a truncated/placeholder string), not the
  original agent "เพชลดา อินทภูมิ". Had to re-select the agent manually. Customer carried fine; agent did not.
  (Same "อินชัวร์รับ" stale text seen once on fresh create too — likely a default/placeholder leak into the field.)

## Step 5 — Cancel policy: ✅ PASS (two-stage design)
- Set status dropdown active→cancelled, saved. Policy status=cancelled. NOTE: this "soft" step does NOT
  stamp cancel_date or compute refund — those come from the cancellation-review (Step 9). By design.
- Cancelled policy auto-appeared in งานค้าง → ตรวจสอบรายการยกเลิก queue with คืนเบี้ย/ค่าคอมคืน/บ.ประกันหัก checks.

## Step 9 — Refund (cancellation review): ✅ PASS
- งานค้าง → ตรวจสอบรายการยกเลิก → ตรวจสอบ opened CancellationReviewPanel for A2611290001.
- Filled: cancel date 01/12/2026, customer refund 9000, agent clawback 950, all 3 checks=done, note.
- Marked ตรวจแล้ว. Queue 737→736 unreviewed, reviewed 0→1, row left the pending list.
- DB verified: cancel_date=2026-12-01, cancellation_reviewed_at set, refund_amount=9000,
  commission_clawback_amount=950, cancel_check_refund/clawback/carrier_deduct all 'done', note saved. ✓
- GOOD: cancel+refund is a clean two-stage workflow (status change → structured review with checklist).

## Step 4 — Delete policy: ⚠️ works at API, NO UI PATH when verify is off
- Delete is a MAKER-CHECKER flow: the "ขอลบ" (request-deletion) button (PolicyApplicationWizard.vue:2185)
  is gated behind `v-if="verifyOn && !pendingChange"` AND wrapped in `!isDraftMode`.
- `verifyOn` = row.policyVerifyRequired (PolicyVerification::enabled(tenant)). It is OFF for this tenant,
  so the delete button NEVER renders → an operator CANNOT delete a policy through the UI in this config.
  (On a draft it's also hidden by !isDraftMode.)
- Verified the underlying delete works: DELETE /api/v1/policies/21803 → 200 "Deleted.", soft-delete
  (deleted_at set, recoverable). Renewal chain stayed consistent (original 21802's live renewal count = 0).

### 🟡 FINDING 4 — no UI delete path with verify disabled
- With maker-checker verification off (default here), there is no way to delete/request-delete a policy
  from the UI. If delete is meant to be operator-accessible without verify, the button needs an
  alternate (confirm-dialog) path; if delete is intentionally verify-only, that's by design but means
  "delete a policy" is unavailable in a plain install.

## SUMMARY — lifecycle coverage
Create ✅ | Edit ✅ | Renew ✅ | Payment ✅ | Endorsement ✅ | Cancel ✅ | Refund ✅ | Note ✅ | Delete ⚠️(API only)
Bugs: 🔴 BUG 1 annual_premium decoupled in create/draft (fixed by endorsement, not by create).
Minor: blank /policies/{id} deep-link; renewal doesn't carry agent; no UI delete when verify off.

========================================================================
# DEEP-DIVE (root causes + severity) — 2026-11-29
========================================================================

## 🔴 BUG 1 — annual_premium wrong on all UI-created policies — HIGH SEVERITY
Root cause is TWO compounded defects in PolicyApplicationWizard.vue + the netPremium watcher:

### Defect 1a — falsy-guard freezes annual_premium at the first keystroke
- Line 966 (inside `watch(() => form.netPremium, (net) => {...})`): `if (!form.annualPremium) form.annualPremium = net`
- MoneyInput (components/MoneyInput.vue) emits `update:modelValue` on EVERY keystroke (@input, not @blur).
- So typing "8500" fires the watcher per-digit: net=8 → annualPremium falsy → set to 8; net=85/850/8500 →
  annualPremium=8 truthy → guard SKIPS. Result: annual_premium permanently = 8. DETERMINISTIC for any
  multi-digit net entered via the UI. Confirmed live: policy 21802 net=8500, annual=8.
- The only other writers: line 1830 (hydrate from server) — so editing an existing policy can't fix it
  (hydration sets annual from the stored wrong value; the watcher's guard then protects it).

### Defect 1b — wrong SOURCE even when the default fires
- Authoritative definition (migration BackfillPremiumGross, verified in the audit):
  annual_premium = main_premium + Σ policy_riders.premium  (the per-period GROSS, pre-tax).
- Line 966 defaults annualPremium = NET, which excludes riders and ≠ main. So even a non-frozen value is wrong
  (would be net 8500 instead of gross 9000).

### Why 0 existing policies are affected
- All current policies are MIGRATED (API/importer-set, whole-value) → not affected. The bug only triggers on
  UI create/typing. 21802 (my test) is the first UI-created policy and it hit it. => latent, fires on first real use.

### Severity — annual_premium is heavily consumed:
- Customer.php: customer total + this-year premium (dashboard "เบี้ยประกันรวม"); CustomerTier classification.
- RenewalNotice: the premium printed on customer-facing renewal PDFs.
- AgentHierarchyController: SUM per writing agent (agent production numbers).
- ReportController: premium_total, avg_premium (financial + operational reports).
- EndorsementController: before/after baseline.
=> A wrong annual_premium corrupts customer totals, tiers, agent production, renewal PDFs, and reports. HIGH.

### Fix recommendation
Replace line 966 with an always-recompute from the gross, mirroring the migration/endorsement semantics:
  form.annualPremium = round2((Number(form.grossPremiumInput) || 0) + riderPremiumTotal.value)
and recompute it in a watcher on grossPremiumInput + riders (not guarded by falsy, not sourced from net).
(Or surface annual_premium as an explicit field.) Keep hydration (line 1830) for existing policies.

## ❌ RETRACTED — "renewal doesn't carry the agent" was NOT a bug
- RenewalBlueprint.php:49-52 intentionally reassigns writing_agent_id to the customer's assigned_agent_id
  (caretaker) when it differs (`agentFromCaretaker`). Customer 5332's caretaker is agent 685 (code "Internal").
  The "อินชัวร์รับ" I saw was that caretaker agent's real (truncated) Thai name — working as designed, not garbled.

## 🟡 MINOR 2 (confirmed) — no route for bare /policies/:id
- router/index.ts has policies/:id/edit-draft, /:id/renewal, collections/:id — but NO bare policies/:id.
  So /policies/21802 matches nothing → blank. In-app nav never produces this URL (rows go to edit-draft), but a
  bookmarked/shared bare link blanks. Fix: redirect policies/:id → policies/:id/edit-draft, or add a 404.

## 🟡 FINDING 4 (confirmed) — no UI delete path when verify is off
- "ขอลบ" button gated behind `verifyOn && !pendingChange` and `!isDraftMode`. verifyOn=policyVerifyRequired is
  OFF for this tenant → button never renders. Delete works via API (soft-delete, verified on 21803) but is
  UI-unreachable without enabling maker-checker verification. By design if delete is meant verify-only;
  otherwise operators have no delete path.

========================================================================
# FIX APPLIED — BUG 1 (annual_premium) — 2026-11-29
========================================================================
File: frontend/src/pages/policies/PolicyApplicationWizard.vue (2 edits, no backend change)

1. Removed the broken default from the netPremium watcher:
   - `if (!form.annualPremium) form.annualPremium = net`  →  deleted (replaced with an explanatory comment).
   - This killed both defects: the falsy-guard freeze AND the wrong (net) source.

2. Added a dedicated watcher after the `mainPlusRiderTotal` computed:
   ```
   watch(mainPlusRiderTotal, (gross) => {
     if (hydrating.value) return
     form.annualPremium = gross
   })
   ```
   - annual_premium now = main_premium + Σ riders (the authoritative gross, matching BackfillPremiumGross
     + EndorsementController), recomputed whenever the operator edits เบี้ยรวม or a rider.
   - `hydrating` guard preserves an existing policy's stored annual on load until the operator edits premium.

## Verification
- `npm run build` (vue-tsc + vite) clean.
- UI create test: new policy 21804, typed เบี้ยรวม "7500" digit-by-digit → DB annual_premium=7500.00
  (was 8 for the identical pattern before the fix). main=7500, correct.
- Hydration safe: loaded existing 18817 (annual 4,078,666) → field shows 4,078,666, DB unchanged
  (updated_at still 2026-11-26). The guard prevents clobbering stored values on load.
- Cleanup: test draft 21804 deleted.

STATUS: ✅ fix applied + verified on code + live UI. Uncommitted. Not yet committed/PR'd.
