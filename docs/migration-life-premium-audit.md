# Life-product migration audit — เบี้ยที่ต้องชำระ / total_premium_paid

**Date:** 2026-12-10
**Trigger:** Report that `เบี้ยที่ต้องชำระ` on the การชำระเงิน section is wrong for life
products — specifically that a life policy spanning multiple years / installments
("ผ่อนรายเดือน, ราย 3–4 ปี") has **multiple source records per policy**, and the
migration may have imported only one record's premium, so `total_premium_paid`
should have been summed across all the records (e.g. `(Main_Premium + ΣRider_Premium) × N`).

**Rule under test:** `เบี้ยที่ต้องชำระ = total_premium_paid + endorsement`.

**Verdict: 0 real migration bugs.** The installment-×N summation the report
describes is already correctly implemented; the rest faithfully match source.
No data was edited.

---

## Source structure (confirmed)

Legacy Access `Application` (→ `insurehub_legacy.stg_application`, 21,809 rows):

- **One row = one application_code = one period/installment payment record.**
  `application_code` is globally unique (21,809 distinct / 21,809 rows).
- A **policy** (same `policy_number`) spans **many application rows** — 1,242
  policy_numbers have >1 row. Keyed by `policy_year` (1..7) and, within a year,
  by installment (`installment_term`: `12`=monthly, `1`=annual).
- Example `policy_number=50018621`: **73 source rows**, policy_years 1–7; year 2
  = 12 monthly rows of `main_premium=1109` (installment_term=12).

So a legacy "policy" is a **chain of per-period application rows**, each carrying
that period's `main_premium` / `rider*_premium` / `total_premium_paid`.

---

## How the migration handles it

1. `InsureHubImporter::stepPoliciesPass1` creates **one `policies` row per
   application_code**, copying `total_premium_paid` verbatim from the normalized
   `applications` table (per-period figure at this stage).
2. A **collapse step** then soft-deletes the intermediate installment stubs,
   keeping **one live keeper row per year**.
3. `BackfillInstallmentPremium` (artisan `policies:backfill-installment-premium`)
   sets the keeper's **annual** figures:
   `main_premium = annual_premium = total_premium_paid = per_installment_avg × term`,
   and folds all N payments onto the keeper.

Verified on `50018621` year 2: 11 stubs soft-deleted (deleted_at 2026-11-26),
keeper `A2108270012` carries `total_premium_paid=13,308` (= 1,109 × 12) and all 12
payments. **The ×N summation the report asks for is already done.**

---

## Reconciliation results (live life policies, kind='life', 5,853 rows)

| Check | Result |
|---|---|
| Life installment keepers (term>1 numeric) | 123; `total_premium_paid` **understated vs payments: 0** |
| Live life policies where `total_premium_paid < Σpayments − 2` (the symptom) | **5** of 5,853 |
| …of those, premium faithfully equals source `total_premium_paid` | **4 of 5** (gap is extra attached payments, not under-migration) |
| Multi-year life policy_nos kept as separate live rows | 429 policy_nos / 1,511 rows — **group certificates (e.g. 16848569), must NOT be summed** |

### The 5 "understated" candidates, case by case (vs raw `stg_application`)

| id | policy_no | yr | source total | migrated total | main | Σpaid (n) | finding |
|---|---|---|---|---|---|---|---|
| 14935 | 83002286 | 1 | **blank** (status=Cancel) | 0 | 127,676 | 124,651 (6) | **Not a bug** — all 6 payments are `adjustment_kind=endorsement` (2020–24, one/yr). Base total faithfully 0; real premium is in the endorsement track and surfaces via PremiumDue (#181). Policy is cancelled. **Left as-is per decision.** |
| 17268 | …832088 | 3 | 27,132 | 27,132 ✓ | 35,043 | 35,043 (2) | Premium **matches source exactly**; apparent gap = a 2nd payment from a sibling app row. Not a premium-migration bug. |
| 17267 | …046088 | 3 | 41,888 | 41,888 ✓ | 46,427 | 46,427 (2) | same — faithful to source |
| 17266 | …832088 | 3 | 11,084 | 11,084 ✓ | 11,767 | 11,767 (2) | same — faithful to source |
| 21740 | 16551275 | 5 | 88,589 (main 5,680 + rider1 82,909) | 88,589 ✓ | 5,680 | 89,663 (2) | Premium **matches source**; `main_premium` 5,680 is only the base component (rider carries the rest), `total` is right. Not understated. |

**None of the 5 is a premium-migration defect.** 14935's 0 is a faithful
base-vs-endorsement split; the other 4 carry the source `total_premium_paid`
to the baht.

---

## Why the ×N bug does NOT appear

- Installment years are annualized (`×term`) on the keeper and the stubs are
  collapsed — so `เบี้ยที่ต้องชำระ` already reflects the full annual gross.
- Non-installment (annual) life rows carry the source `total_premium_paid`
  verbatim; the source already stores the per-year gross there.
- Multi-year / multi-member rows that stayed separate are **group certificates**,
  which are correctly NOT summed (summing would corrupt them — see the GM
  group-collapse handling).

## Decision

- **No edits.** 0 confirmed migration bugs in life `total_premium_paid`.
- **id 14935** left as-is (cancelled; ฿0 base is faithful, premium is in the
  endorsement track).
- If specific policy_nos are suspected, pull them case-by-case against
  `stg_application` using the queries in this doc before any edit.
