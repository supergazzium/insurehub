# Commission + Payout flow bug hunt — 2026-11-30

## COMM-4 [FIXED] — reversal nulls the rebate status instead of restoring the original

- **Where:** `CommissionPayoutService::markPaid` (capture) ↔ `reverseBatch`/`reverseAgent`
  (restore).
- **Defect:** `reverseBatch`/`reverseAgent` restore
  `PolicyRebate.agent_rebate_status = $item->original_agent_rebate_status` on reversal,
  but NOTHING ever wrote `original_agent_rebate_status` — grep found only the two READS,
  no write. So it was always NULL, and reversing a paid batch wiped the policy's prior
  `agent_rebate_status` (a legacy/migrated code like '5','11', present on ~1,860 policies)
  to NULL.
- **Impact:** eligibility outcome stays correct (NULL → eligible → re-payable, no
  double-pay or money loss), but the original status CODE is destroyed on reversal — a
  data-integrity loss for any reporting/filtering that keys on those codes.
- **Fix:** in `markPaid`, before overwriting with PAID_STATUS, snapshot the current
  status into `item.original_agent_rebate_status` (only the first time the item is paid,
  and never capture 'paid' itself). Reversal then restores the EXACT prior value.
- **Verified live (rolled-back tx):** seeded policy 518 status='11' → pay → item.original
  captured '11', rebate='paid' → reverse → rebate restored to **'11'** (was NULL before
  the fix). Full create→approve→pay→reverse lifecycle runs clean.
- **Tests:** CommissionPayoutV2Test — reversal restores original status (not null); and
  reversal restores NULL when there was no prior status. php -l clean.

## CONFIRMED-OK (no bugs) — strong money-safety posture
- **Display ⇄ batch reconcile exactly:** byAgent ฿6,500 = agentDetail totals.totalAmount
  ฿6,500 = createBatch snapshot sum ฿6,500 (agent 421, 2 policies). Preview = what gets
  paid. No divergence.
- **Double-queue guard:** a policy whose items sit in a LIVE batch (even a DRAFT)
  disappears from byAgent eligibility — can't be queued into a second batch.
- **Double-pay guard (two layers):** (1) eligibleQuery excludes policies with a PAID
  agent_rebate_status AND policies in any non-cancelled/non-reversed batch (policy_rebates
  is 1:1 — unique index policy_rebates_policy_id_unique — so no row-multiplication); (2)
  markPaid re-checks at pay time that no OTHER live batch already paid this ledger/policy
  (scoped by ledger_id for installment slices, policy_id for legacy).
- **Partial / re-pay-the-gap:** payableNow = full − alreadyPaid, where alreadyPaid sums
  only LIVE-batch snapshots (cancelled/reversed/excluded excluded) → reversed batches
  correctly free the gap for re-pay without double-counting.
- **Reversal → reissue:** reverseBatch sets items PENDING + restores status (now correct)
  → policies eligible again; reissueBatch builds a fresh DRAFT for the same agents.
- **Maker-checker + money-safety gates enforced:** payAgent (self create→approve→pay)
  requires payouts.self_approve (admin lacks it → blocked); markPaid refuses agents with
  no bank account; payBatch test approves as a different user than the creator.

## HUNT SUMMARY
- 1 data-integrity bug found + fixed (COMM-4) with 2 regression tests.
- Core payout money integrity (display↔pay reconciliation, double-pay/double-queue
  guards, partial-pay, reversal, maker-checker, bank-account gate) all verified sound.
