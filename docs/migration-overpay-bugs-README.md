# Migration overpay bugs — affected policy lists

Generated 2026-11-18 from `insurehub_migrated_full` (local Docker `insurehub`) +
source `Application.xlsx` (Access export 25/10/2026) + importer code review.

Two distinct bugs produce "ชำระเกินยอด / overpay" where `SUM(policy_payments.amount) > policies.annual_premium`.

## Bug A — group policies wrongly collapsed as installment streams
- Where: `app/Console/Commands/CollapseInstallmentPolicies.php` ("keeper … no recompute")
  + `backend/database/migration-manifests/collapse_manifest.csv` (9 groups marked `collapse`, should be `leave-asis` or recompute).
- Effect: keeper policy keeps ONE member's `main_premium` but receives ALL members' payments.
- Count: 9 keeper policies (7 with real overpay; 2 net ~0 but still mis-modeled).
- Phantom overpay total ≈ ฿11.7M.
- List: `migration-bugA-affected-policies.csv`
- IDs: 21043, 20848, 19784, 19820, 20891, 21358, 20674, 20205, 18716

## Bug B — annual_premium = main_premium ignores rider/net premium
- Where: `app/Services/Import/InsureHubImporter.php:986`
  `'annual_premium' => (float)($row->main_premium ?? 0)`
- Effect: `annual_premium` takes only `Main_Premium`; the real premium lives in
  `net_premium` / `total_premium_paid` (main + riders). Paid total then reads as overpay.
- Count: 350 policies. Status: 202 expired / 100 active / 39 cancelled / 5 draft / 4 issued.
  Ratio buckets: 159 at ≥20x, 101 at 5–20x, 90 at 1.5–5x.
- List: `migration-bugB-affected-policies.csv`

## Notes
- Bug A keepers are EXCLUDED from Bug B to avoid double-counting.
- Both lists are read-only diagnostics; no DB writes performed.
- Full collapse audit (all 476 groups): `migration-bug-collapse-audit.csv`.

---

## FIX APPLIED (2026-11-18, LOCAL Docker DB only)

Three code changes + one backfill. Local `insurehub` DB corrected; Coolify/staging
NOT yet updated (promote separately per the migration plan).

### Code (source-of-truth, so a fresh re-import is correct)
1. `app/Services/Import/InsureHubImporter.php` — `annual_premium` (and the VAT
   reconciliation base) now = `main_premium + Σ Rider_Premium` (the true gross),
   via a new per-application `$riderSumByApp` map. Fixes Bug B at import time.
2. `app/Console/Commands/CollapseInstallmentPolicies.php` — new `collapse-group`
   action recomputes the keeper's `annual_premium = SUM(keeper payments)` (full
   group per-year premium). Fixes Bug A at collapse time.
3. `backend/database/migration-manifests/collapse_manifest.csv` — the 9 group
   rows (groups 108,148,256,430,473,474,475,476,477) changed `collapse` →
   `collapse-group`.

### Backfill (for the already-migrated local data)
`php artisan policies:backfill-premium-gross [--dry-run]` — new command
(`app/Console/Commands/BackfillPremiumGross.php`). Corrects annual_premium to the
per-period gross: group keepers → Σ payments; individuals with riders →
main+riders; rider-less single-pay → total_premium_paid. Writes ONLY
annual_premium (raw update, no observers, no money ledgers touched). Idempotent.

### Result
- 468 policies corrected (8 group keepers + 445 rider-gross + 15 total-paid).
- All 10 test cases now reconcile at ratio 1.00 (GM 65: 5,345,900 = 5,345,900).
- Payments/riders/commission rows unchanged (verified row counts stable).
- Rollback: `_annual_premium_backup` table holds every policy's pre-fix annual.
- Applied-fix list: `migration-premium-fix-applied.csv`.

### Remaining 16 single-pay "overpays" are NOT migration bugs
On these, the SOURCE xlsx itself has Main=gross=Total_Premium_Paid but a larger
Payment_Amount (e.g. policy 21138: premium ฿26, payment ฿14,619). The migration
carried both values faithfully — changing them would diverge from the xls intent.
These are original Access data-entry anomalies for the business to reconcile.

### To promote to Coolify/staging
Deploy the 3 code files + manifest, then run
`php artisan policies:backfill-premium-gross --force` against the Coolify DB
(or re-run the full import pipeline, which now produces correct values).
