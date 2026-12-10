# Installment rider-split migration fix

**Date:** 2026-12-10
**Trigger:** On a life installment policy (e.g. 18769 / A2602230023, policy_no
12240006366), the การชำระเงิน / สินค้า+ความคุ้มครอง section showed the premium
split wrong:
- ค่าเบี้ยสัญญาหลัก (main) = 21,144 — should be the main-only annual (4,824)
- Rider เบี้ยประกัน = 1,195 / 165 (per-month) — should be ×12 (14,340 / 1,980)
- ยอดสุทธิที่ต้องชำระ = 1,762 (per-month) — should be 21,144

**Rules (from the user):**
1. Rider เบี้ยประกัน = Σ of that rider's `rider_premium` across its installments.
2. ค่าเบี้ยสัญญาหลัก = Σ of `main_premium` across installments.
3. ยอดสุทธิที่ต้องชำระ = รวมเบี้ยที่ต้องชำระ − ส่วนลด − หัก ณ ที่จ่าย.

## Root cause

Legacy splits an installment year into N application rows carrying PER-INSTALLMENT
figures (per-installment total = Main + ΣRider). `BackfillInstallmentPremium`
annualised the policy TOTAL (`total_premium_paid = per_inst_total × term`) but
wrote the whole annual figure into `main_premium` and **never annualised the
riders**. There are TWO rider stores and both stayed per-installment:
- `policy_riders.premium`
- `risk_data['riders.rows'][].premium` (the wizard's editable Rider section)

Verified against source (`stg_application`, policy 12240006366 year 3):
per-month main=402, rider1=1195, rider2=165, total=1762, term=12 →
annual main 4,824, riders 14,340 / 1,980, which sum to total 21,144.

## Fix

`php artisan policies:backfill-installment-rider-split` (new command,
`BackfillInstallmentRiderSplit`). For each installment keeper (numeric
`installment_term > 1`) with riders, it:
- derives the per-installment rider base (dividing back by term when a prior run
  already annualised `policy_riders`),
- sets **both** rider stores' premium = per_installment × term,
- `main_premium = total_premium_paid − Σ(rider annual)`,
- `net_customer_paid = total_premium_paid − discount − wht`,
- `premium_check = 'ok'`.
Idempotent; converged rows are skipped. Only installment keepers with riders are
touched.

## Result

- **93 policies fixed** (both rider stores + main + net reconciled).
- **15 edge cases SKIPPED** (riders × term exceed the policy total → `main` would
  go negative; bundled/group-style anomalies or a mis-set term, incl. one with
  `total_premium_paid = 0`). Listed in
  `docs/migration-installment-rider-edgecases.csv` for individual review — NOT
  auto-fixed.
- **51 rider-free** installment policies untouched.
- Verified in-browser on 18769: main 4,824, riders 14,340 / 1,980,
  "เบี้ยหลัก 4,824 + เบี้ยสัญญาเพิ่มเติม 16,320 = 21,144",
  ยอดสุทธิที่ต้องชำระ 21,144 (= total − 0 − 0). All three rules satisfied.

## Deploy note

Code-only (new artisan command). To apply on another environment:
`docker cp` the command + restart backend (OPcache validate_timestamps=Off),
then run `php artisan policies:backfill-installment-rider-split --dry-run`
to confirm scope, then without `--dry-run`. The 15 edge cases need manual review
before any fix.
