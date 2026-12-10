# Installment rider-split — edge cases, resolved

Follow-up to `docs/migration-installment-rider-split.md`. The 15 edge cases
that `policies:backfill-installment-rider-split` skipped (riders×term > total)
were reviewed one by one with the operator and resolved.

## Basis correction (operator)

The correct multiplier is **Σ of the actual source installment records** for the
policy's `policy_no + policy_year` — NOT a naive × term. A year can have 12
monthly / 4 quarterly / 2 semiannual records, and a record can be short (a
pro-rated month). Summing the real `stg_application` rows is exact and
frequency-agnostic, and matches how fully-paid keepers were set (e.g. 18769:
total = full-year 21,144 even though only 8/12 installments were paid).

## Group 1 — 11 partially-paid installment keepers → full source-year sum

Command `policies:fix-partial-pay-rider-split`. For each: `total_premium_paid`,
`main_premium`, and each `rider.premium` (both policy_riders + risk_data, matched
to source rider column by product_code) set to the Σ of that policy_no+year's
source records. All reconcile exactly (Σmain + Σriders = Σtotal):

| id | policy_no | recs | main | ΣridersΣ | total |
|---|---|---|---|---|---|
| 6473 | 15550026 | 12 | 3,468 | 37,884 | 41,352 |
| 6594 | 15582321 | 12 | 3,468 | 25,032 | 28,500 |
| 6719 | 509-5759915 | 12 | 1,356.48 | 32,739.12 | 34,095.60 |
| 8430 | 509-1037134 | 4 | 1,356.48 | 42,556.32 | 43,912.80 |
| 9157 | 16727211 | 12 | 3,252 | 23,328 | 26,580 |
| 9245 | 5091037464 | 12 | 667.44 | 19,494 | 20,161.44 |
| 9406 | 16778893 | 12 | 2,832 | 23,892 | 26,724 |
| 9650 | 14791613 | 12 | 3,156 | 63,756 | 66,912 |
| 11024 | 16393859 | 12 | 1,680 | 27,576 | 29,256 |
| 13434 | 16312627 | 12 | 3,156 | 73,560 | 76,716 |
| 14894 | 22828854 | 12 | 34,320 | 43,128 | 77,448 |

These now carry the FULL-YEAR premium; partially-paid ones show a real
outstanding balance (เบี้ยที่ต้องชำระ = full year, ชำระแล้ว = collected).

## Group 2 — 4 individually-decided cases

Command `policies:fix-group2-rider-edge-cases` (except 10922).

| id | policy_no | decision | result |
|---|---|---|---|
| 6839 | 5091037464 | Σ year-1 source records (short month handled) | main 667.44, rider 18,510.40, total 19,177.84 (reconciles) |
| 9050 | 5091036565 | mislabeled annual → reset to source yr3 | term 1/annual, main 373.88, riders 13,120.12/676, total 14,170; schedule cleared. 2 collected payments kept as history |
| 10350 | 509-1037423 | mislabeled annual → reset to source | term 1/annual, main 801.84, rider 17,817.12, total 18,619.12; schedule cleared. **Stray payment 8,319.27 (id 10115) left for manual review** |
| 10922 | 15332809 | cancelled, ฿0 collected | **left as-is** (total 0 faithful) |

### Known tiny gap
10350: rider 17,817.12 (source rider_premium) vs total−main 17,817.28 → a 0.16
baht source rounding artifact. Harmless.

### Manual follow-up
- 10350 payment id 10115 (฿8,319.27, same day as the real 18,619.12) looks
  mis-attributed — belongs to another year/policy. Needs human judgement; NOT
  deleted.
