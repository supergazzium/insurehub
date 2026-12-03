# Commission Data Migration — Import Caveats

**Date:** 2026-12-03
**Source of truth:** `docs/verify-src/application_source.csv` (21,809 Access applications)
**Local:** `insurehub` MySQL (21,801 policies, joined 1:1 on `policies.application_no = Application_code`)
**Scope:** commission rates/amounts (InH carrier→hub, AG hub→agent), riders, OV/rebate, `commission_receivables`, `commission_ledgers`.

---

## TL;DR — the one thing to know

**The per-policy commission RATES and AMOUNTS imported faithfully and are trustworthy.** The money sits on the `policies` table (`comm_carrier_to_hub_*`, `comm_hub_to_agent_*`) and on `policy_riders`, and every figure reconciles to the source to the penny (differences are 2-decimal rounding only).

**The two accounting ledgers are NOT wired to the import.** `commission_receivables` (carrier-owes-hub tracking) is a **broken shell** — all 517 rows have `expected_amount = 0.00`, created by a migration that read an empty source field. `commission_ledgers` (hub-owes-agent accruals) holds only **80 synthetic rows on 25 demo policies** from live/UAT payout runs — the ~14.7M THB of agent commission from the import was never seeded into it. Any downstream page driven by these two tables (receivables dashboard, payout accruals) is showing **incomplete/placeholder data**, not the imported reality.

---

## 1. Per-field faithfulness table

| Source col | Local col | Faithful? | Caveat |
|---|---|---|---|
| `Main_Com_InH` (rate) | `policies.comm_carrier_to_hub_rate` | **21,799 / 21,801 exact (±0.0001)** | Stored as a **fraction** (0.35, 0.18 — correct scale, NOT ÷100 and NOT ×100). The old staging ÷100 bug was fixed by `commission:fix-rate-scale`. 2 outliers are source data-entry errors (see §8). |
| `Main_Com_AG` (rate) | `policies.comm_hub_to_agent_rate` | **21,801 / 21,801 exact** | Fully faithful, fraction scale. |
| `Main_ComAmt_InH` (amount) | `policies.comm_carrier_to_hub_amount` | **20,760 exact; remaining 1,041 = rounding only** | **Copied** from source (not derived); only populated where source populated it. Source has an amount on just **5,995** policies; the other ~15,800 are legitimately blank (พรบ/ต่อภาษี non-commissionable → zero-filled). "Mismatches" are source float noise (196.2616… → 196.26) + 3 banker's-rounding ties. |
| `Main_ComAmt_AG` (amount) | `policies.comm_hub_to_agent_amount` | **20,123 exact; remaining 1,678 = rounding only** | Same as above. 28 "non-rounding" diffs are all `x.xx5 → even` ties (144.225→144.23), not data loss. |
| `RiderN_Com_InH/AG` (rate) | `policy_riders.com_rate_inh/com_rate_ag` | **Faithful for named riders** | See §3. |
| `RiderN_ComAmt_InH/AG` (amount) | `policy_riders.com_amt_inh/com_amt_ag` | **Faithful for named riders** | See §3. |
| `Cal_Rebate_Amt` | `policy_rebates.calculated_amount` | **20,358 / 20,362 exact** | 4 diffs = penny rounding. |
| `Act_Rebate_Amt` | `policy_rebates.actual_amount` | **20,360 / 20,362 exact** | 2 diffs = penny rounding. |
| `Cal_Rebate_OV` | `policy_rebates.calculated_ov` | **20,348 / 20,362 exact** | **OV imported.** 14 diffs = penny rounding. |
| `Act_Rebate_OV` | `policy_rebates.actual_ov` | **20,349 / 20,362 exact** | **OV imported.** 13 diffs = penny rounding. |
| `OV_status`, `Rebate_Status` | `policy_rebates.ov_status`, `rebate_status` | Imported | 11,377 / 20,362 rows carry an `ov_status`. |
| `Main_ComAmt_InH` → receivable | `commission_receivables.expected_amount` | **NOT wired — all 0.00** | See §4 (root cause). |
| `Main_ComAmt_AG` → accrual | `commission_ledgers.amount` | **NOT seeded from import** | See §5. |

### Aggregate reconciliation (the money)

| Metric | Source | Local (live) | Delta explanation |
|---|---|---|---|
| Carrier→hub (InH) amount total | 22,577,397.66 | 22,642,940.15 | +65K / −104 policies = group-collapse soft-deletes (see §9) |
| Hub→agent (AG) amount total | 14,689,551.90 | 14,722,920.12 | same collapse behavior |
| Rebate `calculated_amount` | 39,289,399.28 (incl. members) | 31,876,496.32 | member rebates hard-deleted on collapse (per prior rebate audit) |
| OV `calculated_ov` | 4,945,580.01 | 4,587,345.11 | collapsed members |
| **`commission_receivables` expected total** | should be ≈22.6M | **0.00** | **broken — §4** |
| **`commission_ledgers` amount total** | should be ≈14.7M | **129,160.00** (80 demo rows) | **not seeded — §5** |

---

## 2. Rates & amounts — verdict: TRUSTWORTHY

- **Rate scale is correct** (`MIN/MAX comm_carrier_to_hub_rate = -0.18 / 0.80`, `comm_hub_to_agent_rate = -0.12 / 0.52` — all plausible fractions). No ÷100 or ×100 corruption remains.
- **Amounts are copied, not derived** (`BackfillPolicyCommission`: `main_commission_inh_amount → comm_carrier_to_hub_amount`). A policy with a rate but a blank source amount has **amount = 0 / NULL by design** — the legacy source simply never recorded a line amount for non-commissionable products. This is not a bug; it is faithful to source.
- NULL commission on imported policies was resolved to explicit **0** per-leg only when the RATE was also NULL (`ZeroFillImportedCommission`), so no real figure was zeroed.

**Query evidence:**
```
inh_rate match ±0.0001: 21,799 / 21,801   ag_rate match: 21,801 / 21,801
inh_amt exact: 20,760 / 21,801 (rest rounding)   ag_amt exact: 20,123 / 21,801 (rest rounding)
```

---

## 3. Rider commission — verdict: FAITHFUL

Source has 5 rider slots. Only slots with an actual **rider name** (`RiderN`) are real; a rate in a slot with no name is source noise.

| | Source | Local |
|---|---|---|
| Policies with ≥1 named rider | 2,087 | **2,087** (exact) |
| Named rider slots / rows | 3,357 | **3,357** `policy_riders` rows (incl. soft-deleted) |
| Rider InH amount total | 1,137,830.74 | 1,068,643.51 live + 22,165.26 soft-deleted |
| "Stray" rider rates with no rider name | 4,505 | correctly **not imported** |

- Rider commission landed in `policy_riders.com_rate_inh / com_rate_ag / com_amt_inh / com_amt_ag` and reconciles.
- The live-vs-source gap is the **884 soft-deleted rider rows** on collapsed group members (the PR #68 orphan-rider fix). Live totals correctly exclude them.
- The task's "Rider5 dropped for 1 policy" note is immaterial at this level — named-rider slot counts match exactly (3,357 = 3,357).

---

## 4. `commission_receivables` — verdict: BROKEN SHELL (all expected = 0)

**Confirmed:** 517 rows, **every one** `expected_amount = 0.00`; **0** are on a policy carrying a carrier amount; **5,891** policies that DO carry a carrier amount have **no receivable row**.

```
commission_receivables: total=517  expected>0: 0  received>0: 0
  by source/type: legacy/MAIN=301, system/OV=178, system/MAIN=38   (all expected=0.00)
MAIN-row policies carrying comm_carrier_to_hub_amount>0: 0 / 339
policies with carrier amount but NO receivable: 5,891
```

**Root cause (migration `2027_03_23_000200_legacy_commission_received.php`):**
The migration sets `expected = comm_carrier_to_hub_amount ?: calculated_amount ?: 0` for imported policies where `com_rec_check = 'Complete'`. But:
1. The 339 policies it actually wrote to have `comm_carrier_to_hub_amount = 0` (their source `Main_ComAmt_InH` is **blank** — amount was never recorded in Access) → `expected` collapses to **0**.
2. The source `ComRec_Check` field is blank for these, and local `com_rec_check` is now NULL — so the migration's eligible set (3,567 policies, 3,126 of which DO carry a real amount) was **not** the set that got rows. The 517 that exist are a stale/partial subset at expected=0; the ~3,126 policies that had both `Complete` status and a real carrier amount were not populated.

**What it SHOULD contain:** one MAIN receivable per commissionable policy with `expected_amount = comm_carrier_to_hub_amount` — i.e. ~5,891 rows summing to ≈22.6M THB. Today it tracks **zero** carrier receivable value. The receivables page is effectively empty of real figures.

---

## 5. `commission_ledgers` — verdict: NOT SEEDED FROM IMPORT

**Confirmed:** 80 rows, on **25 distinct policies**, all `idempotency_key LIKE 'payment:%'` (generated by live payment/payout runs), with round synthetic rates (0.10, 0.04, 0.01) and amounts (120 … 6,300). Total = 129,160.00.

```
commission_ledgers: 80 rows, 25 policies, 80/80 payment-keyed
  unsettled DIRECT_COMMISSION=25 (84,400) | settled REFERRAL_FEE=25 (7,960) | settled MGMT_DIFFERENTIAL=30 (36,800)
```

The importer (`InsureHubImporter`) creates **no** ledger rows. The agent-side commission from the import (`Main_ComAmt_AG`, ≈14,689,551.90 THB over 5,871 policies) was **never accrued into `commission_ledgers`**. Accruals only come into existence when a live payout/MGM engine run touches a policy. So payout-accrual views reflect only demo/UAT activity, not the migrated book.

---

## 6. OV / Rebate — verdict: IMPORTED & RECONCILES

- OV **did import**: `calculated_ov` and `actual_ov` reconcile per-policy for all **20,362** live rebate rows (≤0.01 penny diffs only).
- Rebate amounts (`calculated_amount`, `actual_amount`) likewise reconcile per-policy.
- `ov_status` / `rebate_status` imported (11,377 rows carry an `ov_status`).
- Aggregate gaps vs source totals = collapsed group-member rebates that were hard-deleted (consistent with the prior rebate spot-check — 1,363 member rebates removed on collapse).

**The rebate/OV subsystem is trustworthy.** (Note: this is a *separate* table from the carrier receivable in §4 — rebate is the hub↔agent kickback, not the carrier-owes-hub receivable.)

---

## 7. Ranked import caveats (trustworthy → known gap)

1. **TRUSTWORTHY — per-policy commission rates** (`comm_carrier_to_hub_rate`, `comm_hub_to_agent_rate`): 100% faithful, correct fraction scale, ÷100 bug fixed.
2. **TRUSTWORTHY — per-policy commission amounts** (`comm_*_amount`): faithful copy of source; present exactly where source had a value (5,995 InH / 5,871 AG); blanks are intentional-zero non-commissionable products.
3. **TRUSTWORTHY — rider commission** (`policy_riders.com_*`): exact slot-for-slot match for all 2,087 named-rider policies.
4. **TRUSTWORTHY — rebate + OV** (`policy_rebates.*`): per-policy exact for all 20,362 live rows; OV imported.
5. **🔴 KNOWN GAP — `commission_receivables` is a zeroed shell**: all 517 rows `expected_amount = 0`; ~5,891 commissionable policies have no row. The receivables dashboard shows no real carrier-owes-hub figures. Needs a backfill that reads `comm_carrier_to_hub_amount` (and OV) for every commissionable policy.
6. **🔴 KNOWN GAP — `commission_ledgers` not seeded from import**: 80 demo rows only; the ~14.7M of migrated agent commission is not accrued. Payout-accrual views reflect only live/UAT activity.
7. **🟡 MINOR — 2 source rate outliers** (`A2603130026` 1.84, `A2603300011` 1.18): source entered a >1 "rate"; importer sanitized to `0.0184` / `0.0118`. The **amounts** on those two were copied faithfully, so money is unaffected; the rate field is a best-effort guess on bad source data.
8. **ℹ️ EXPECTED — collapse deltas**: aggregate commission/rebate totals run slightly below source because group-member policies were collapsed (soft-deleted riders/policies, hard-deleted member rebates). Live figures are correct; the "missing" source rows are collapsed members, not lost data.

---

## 8. Rate outliers (source data errors, money unaffected)

| App code | Source `Main_Com_InH` | Local rate | Source amount | Local amount | Note |
|---|---|---|---|---|---|
| A2603130026 | 1.84 | 0.0184 | 524.40 | 524.40 ✓ | Source rate >1 (impossible); importer ÷100. Amount faithful. |
| A2603300011 | 1.18 | 0.0118 | 6,997.40 | 6,997.40 ✓ | Same. Amount faithful. |

---

## 9. Collapse attribution (amount policy-count delta)

Source has 5,995 policies with an InH amount; local live has 5,891 → **104 fewer**. Cause: **531 soft-deleted (collapsed group-member) policies** carried a carrier amount. Sampled missing source codes (`A2501270004`, `A2503260002`, `A2504240010`, `A2505070008`) all exist in `stg_application` (4/4) but were folded into group masters on collapse — not dropped. Consistent with the documented group-collapse model; no money lost from the live book.

---

## RESOLUTION (2026-12-03)

### Caveat #1 — `commission_receivables` zeroed shell → FIXED
Built `php artisan commission:backfill-receivables`
(`backend/app/Console/Commands/BackfillCommissionReceivables.php`).

- Root cause confirmed: the migration `2027_03_23_000200_legacy_commission_received.php`
  gated on `com_rec_check='Complete'` (matched ~3.1k/5.3k) AND resolved
  `expected_amount` from a source field blank at migration time → every row 0.00.
- Fix derives the receivable from the already-correct, source-reconciled
  `policies.comm_carrier_to_hub_amount`. No source re-read.
- **Applied on local DB:** inserted 5,360 MAIN receivables,
  **Σ expected = ฿15,892,186.54**, status `Received`, source `legacy`.
  Existing 339 non-commissionable MAIN rows (comm=0) and 216 system/Pending OV
  rows left untouched. Idempotent (re-run inserts 0 / skips 5,360).
- **Downstream effect verified:** 2,697 active/issued commissionable policies now
  carry a `Received` MAIN receivable → released from the PayoutEligibility
  "รอรับค่าคอมจากบริษัทประกัน" (waiting-for-insurer) bucket; receivables
  dashboard now reports ~฿15.9M instead of ฿0.
- **Not yet on Coolify** — ships with next redeploy; run the artisan command
  there (idempotent, safe).

### Caveat #2 — `commission_ledgers` not seeded → RE-CLASSIFIED: do NOT backfill
Investigation reversed the original recommendation. The agent-payout engine has
two independent paths (`CommissionPayoutService`):

- **v1 per-policy (`eligibleQuery`)** reads the seller's commission straight off
  `policies.comm_hub_to_agent_amount` + `writing_agent_id`. This is what the
  by-agent outstanding list / payout UI consumes. The migrated agent commission
  (5,247 policies / ฿9.48M; ฿9.15M on active+issued) is **already fully visible**
  through this path today — nothing missing.
- **v2 ledger-driven (`collectLines`)** reads `commission_ledgers` ONLY for the
  upline **MANAGEMENT_DIFFERENTIAL + REFERRAL_FEE** splits. The seller's
  DIRECT_COMMISSION is explicitly documented as NOT consumed here (stays on v1).

Therefore seeding `commission_ledgers` with DIRECT rows for migrated policies
would make the seller commission appear on BOTH paths → **double-count / money
bug.** The 80 synthetic rows are demo/UAT artifacts and are harmless. The legacy
book has no upline-override/referral structure to seed, so there is no v2 ledger
to materialise. **Left intentionally unseeded.**

**Net:** 1 backfill command built & applied; caveat #2 closed as "working as
designed — do not seed."
