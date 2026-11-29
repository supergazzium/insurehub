# Cancel / Refund / ต่ออายุ / ติดตามเงิน / งานค้าง bug hunt — 2026-11-30

## FU-1 [FLAGGED — design question, not fixed] — fully-unpaid annual policy invisible in งานค้าง→unpaid

- **Where:** `FollowUpController::baseQuery`, `unpaid` category:
  `whereIn('p.status',['active','issued'])->whereNotNull('ov.policy_id')`, where
  `ov` = `overdueSub` = `policy_installments` with status!=paid AND due_date<=today.
- **Behaviour:** the `unpaid` category ONLY surfaces policies that have an OVERDUE
  INSTALLMENT row. An active/issued policy with a real outstanding balance but NO
  installment rows (annual/cash, never paid) has `ov.policy_id = NULL` → never
  appears in งานค้าง→unpaid.
- **Contrast:** ติดตามเงิน (CollectionsController) uses `PremiumDue::due/paid` and
  surfaces ANY active/issued policy with outstanding >= ฿1 — installment or not.
  So such a policy shows in collections but is missing from the งานค้าง unpaid queue.
- **Live impact:** 2 policies fleet-wide (17872 ฿409, 19158 ฿1,100 — both legacy)
  show in collections but are absent from งานค้าง→unpaid. Of 2,946 active/issued
  policies, 211 have no installments; only these 2 have outstanding >= ฿1.
- **Why not auto-fixed:** the entire `unpaid` category is built on the installment
  overdue subquery (it displays overdueAmount / overdueCount / oldestDueDate and
  ages/sorts by `ov.oldest_due`). Broadening it to "any outstanding" would change
  those per-งวด semantics. And no debtor is truly invisible system-wide —
  ติดตามเงิน already covers these 2. This is a design-intent call (per-งวด chase
  queue vs all-unpaid list), so FLAGGED for the user rather than rewired.

## CONFIRMED-OK (no bugs)
- **Collections ⇄ payment-panel consistency:** CollectionsController uses the SAME
  `PremiumDue::ENDORSEMENT_TOTAL_SQL / PAID_TOTAL_SQL / PAID_COUNT_SQL` constants and
  `PremiumDue::due/paid` as `forPolicy`. Verified live: collections API for policy
  20978 returns totalDue 453,914.14 / paid 449,672.12 / outstanding 4,242.02 —
  identical to the panel. The #79 due-fix flows through to collections automatically.
- **Cancellation clawback (`cancellationReview` + `syncClawback`/`syncAgentClawback`):**
  idempotent — `remaining = target - appliedTotal`, reuses one pending row, deletes
  extras; `strict=true` for the seller prevents reducing below already-applied;
  markReviewed blocked while any check is 'pending'; audit entry written. Sound.
  (Thin live coverage: of 737 cancelled policies only 1 is reviewed with clawback.)
- **Freelook date ordering:** signedAt >= sentAt, returnedAt >= signedAt validated;
  all dates before_or_equal today. Event logged. Sound.
- **Renewal (ต่ออายุ) double-renewal guard:** `assertCanLink` lockForUpdate on the
  source row + `assertRenewable(lock:true)` → `liveRenewalOf` lockForUpdate finds any
  non-dead policy referencing the source via ref_app_to_id. Two concurrent renewals
  serialize on the source lock; second gets `already_renewed`. Self-renewal +
  renewal-cycle guards present. Runs inside storeDraft's transaction. Race-safe.
  (UI carryover — year +1, premium, dates roll forward — verified in the prior hunt.)

## MINOR NOTE (edge, not fixed)
- `syncAgentClawback` with `strict=false` (uplines): if a re-saved review LOWERS an
  upline's clawback target below what's already APPLIED (remaining<0), it deletes
  pending rows and returns without reversing the over-applied amount. Can't un-apply
  an already-paid-back clawback anyway; acceptable, but the upline keeps the delta.
  Edge case; left as-is.

## HUNT SUMMARY
- 1 design-gap flagged (FU-1) — 2 live legacy policies, both covered by collections.
- Cancel/refund/clawback, freelook, renewal guards, collections↔panel consistency all
  verified sound. No clear code bug warranting a fix without a design decision.

---

## FU-1 [FIXED per user request] — งานค้าง→unpaid now shows all unpaid, not just overdue installments

- **Change:** added `PremiumDue::dueNonInstallmentSql()` (SQL mirror of the
  non-installment due branch, incl. the #79 endorsement fallback) and a new
  `FollowUpController::unpaidOutstandingSub()` (alias `os`): active/issued policies
  with NO installment rows, not legacy-settled, and `due − paid >= ฿1`, anchored on
  effective_date. The `unpaid` filter is now `ov.policy_id IS NOT NULL OR
  os.policy_id IS NOT NULL`; display/aging COALESCE ov→os.
- **Verified live:** unpaid count 1,278 → 1,280 (exactly +2 — the previously-missing
  17872 ฿409 and 19158 ฿1,100, now shown with overdueCount=1, their effective date,
  and aging 365/274 days into the 30+ bucket). Aging buckets sum to the count (coherent).
  Installment rows unaffected. Legacy-zero-payment policies correctly excluded.
- **Test:** `FollowUpModeTest::test_unpaid_category_also_lists_fully_unpaid_non_installment_policies`
  (annual unpaid shows; fully-paid excluded; legacy-zero-payment excluded). Existing
  overdue-installment test unchanged (its paid policy still excluded — it has an
  installment row so `whereNotExists` filters it out of `os`).
