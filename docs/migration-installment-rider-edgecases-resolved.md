# Installment rider-split — edge cases, resolved

Follow-up to `docs/migration-installment-rider-split.md`. The 15 edge cases
skipped by `policies:backfill-installment-rider-split` (riders×term > total)
were reviewed one by one with the operator.

## Governing principle (operator)

1. The premium split is the **Σ of the actual source installment records** for
   the policy's `policy_no + policy_year` — frequency-agnostic (12 monthly /
   4 quarterly / 2 semiannual records; handles short / pro-rated months).
2. The payment records mirror the source **as-is**, even apparent mistakes —
   **ชำระแล้ว (collected) = Σ `payment_amount` of that year**; a record that
   looks odd is still a real source record, never deleted.

This matches how fully-paid keepers were set (18769: total = full-year 21,144
even though only 8/12 installments were paid).

## Group 1 — 11 partially-paid keepers → full source-year sum

Command `policies:fix-partial-pay-rider-split`. Each `total_premium_paid`,
`main_premium`, and rider (both stores, matched to source rider column by
product_code) = Σ of that policy_no+year's source records. All reconcile
Σmain + Σriders = Σtotal, and migrated Σpayments = source Σpayment_amount.

| id | policy_no | recs | main | ΣridersΣ | total | ชำระแล้ว=Σpayment |
|---|---|---|---|---|---|---|
| 6473 | 15550026 | 12 | 3,468 | 37,884 | 41,352 | 6,892 |
| 6594 | 15582321 | 12 | 3,468 | 25,032 | 28,500 | 4,750 |
| 6719 | 509-5759915 | 12 | 1,356.48 | 32,739.12 | 34,095.60 | 28,413 |
| 8430 | 509-1037134 | 4 | 1,356.48 | 42,556.32 | 43,912.80 | 32,934.60 |
| 9157 | 16727211 | 12 | 3,252 | 23,328 | 26,580 | 8,860 |
| 9245 | 5091037464 | 12 | 667.44 | 19,494 | 20,161.44 | 10,080.72 |
| 9406 | 16778893 | 12 | 2,832 | 23,892 | 26,724 | 4,454 |
| 9650 | 14791613 | 12 | 3,156 | 63,756 | 66,912 | 22,304 |
| 11024 | 16393859 | 12 | 1,680 | 27,576 | 29,256 | 7,314 |
| 13434 | 16312627 | 12 | 3,156 | 73,560 | 76,716 | 12,786 |
| 14894 | 22828854 | 12 | 34,320 | 43,128 | 77,448 | 12,908 |

## Group 2 — 3 individually-decided (command `fix-group2-rider-edge-cases`)

| id | policy_no | decision | result |
|---|---|---|---|
| 6839 | 5091037464 | Σ 12 year-1 source records (short month) | main 667.44, rider 18,510.40, total 19,177.84 = ชำระแล้ว |
| 9050 | 5091036565 | Σ 2 source yr3 records (both term=1) | main 747.76, riders 26,240.24/1,352, total 28,340; ชำระแล้ว 24,917.36 = Σ payment_amount (outstanding 3,422.64) |
| 10350 | 509-1037423 | Σ 2 source yr2 records (both term=1) | main 1,603.68, rider 25,334.55, total 26,938.39 = ชำระแล้ว = Σ payment_amount |

### Correction note
An earlier pass wrongly reset 9050 & 10350 to a SINGLE annual record (treating
the second record / the 8,319.27 payment as a stray). Per principle (2), both
are genuine source records for the year and are SUMMED — the "stray" payment on
10350 (A2306030001, 8,319.27) is real and the policy is fully paid
(26,938.39 = Σ payment_amount). Corrected.

### 10922
Cancelled, ฿0 collected — left as-is (total 0 faithful).

### Known tiny gap
10350: rider 25,334.55 (= 7,517.43 + 17,817.12 source) vs total−main 25,334.71 →
a 0.16 baht source rounding artifact. Harmless.
