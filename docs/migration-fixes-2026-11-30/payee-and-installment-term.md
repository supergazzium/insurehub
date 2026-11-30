# Migration fixes — payment payee + installment term (2026-11-30)

Two source-faithfulness bugs reported by Tae, both fixed. Ground truth read
from the raw Access export (`the latest database/Access database 25112026/
Application.xlsx`) + staging `insurehub_legacy.stg_application`.

## Issue 1 — payment payee migrated wrong on some policies

- **Source field:** `Payment_InsComp_To` — 1/ISH = InsureHub, 2/IC = บริษัทประกัน (carrier).
- **Defect:** the earlier `BackfillPaymentPayee` mapped payee PER payment row
  (`policy_payments.id == payments.id`) and skipped `method='legacyImport'`. That
  missed every SYNTHESIZED payment (no source id) and legacyImport rows on carrier
  policies — they kept the default `payee='insurehub'`. 104 payments on 44 policies
  had the wrong payee despite the source saying otherwise.
- **Key fact:** payee is PER-POLICY — 0 applications have mixed `to_company` across
  their payments. So every payment on a policy must follow that policy's
  `Payment_InsComp_To`.
- **Fix:** `php artisan payments:fix-payee-by-policy` — reads
  `stg_application.payment_inscomp_to` once per policy and sets EVERY live payment's
  `payee` + `payment_inscomp_to_id` to match (1/ISH/ISH-SBJ → insurehub, 2/IC →
  carrier). SBJ/Special/blank left untouched (ambiguous — pending a mapping decision).
  Result: carrier 81, insurehub 23, across 44 policies. Mismatches now 0.

## Issue 2 — installment count wrong (e.g. A2511240012: 11 งวด, should be 12)

- **Source:** `Note_Type_of_paid` carries the authoritative count as `#N/M`
  (A2511240012 = `6#12/12` → a 12-installment plan). Raw Access confirms:
  Coverage_start serial 46331 = **2026-11-05**, Coverage_End 46361 = 2026-12-05.
- **Defect:** 29 policies had a stored `installment_term` that disagreed with the
  note's M (A2511240012: stored 11, so งวด 12 @ 2026-11-05 was missing; the policy
  expires 2026-12-05 and should flip to renew then).
- **Fix:** `php artisan policies:fix-installment-term-from-note` (per user decision:
  the #N/M note is authoritative). Sets `installment_term = M` + premium_mode, and
  for policies with an existing schedule extends/trims it to M rows PRESERVING paid
  งวด (never deletes a paid row).
  - Safety guard: if a policy already has MORE paid งวด than the note's M, the note
    conflicts with recorded payments → SKIPPED for human review:
      - A2602230008 (note M=1 < 2 paid)
      - A2608240025 (note M=2 < 4 paid)
  - Applied: 27 policies (9 schedules extended, 1 trimmed). Mismatches now 0.
- **A2511240012 verified:** installment_term 11→12; schedule now 12 rows; งวด 1-11
  paid (preserved), งวด 12 = 2026-11-05 pending. ✓

## Still open (flagged, not changed)
- SBJ / Special / blank `Payment_InsComp_To` (1,360 payments) — mapping undecided.
- 2 note-vs-paid installment conflicts (above) — the source note disagrees with the
  recorded paid installments; need a human call on which is right.
- Separate observation: A2511240012 effective_date is 2025-12-05 but raw Access
  Coverage_start = 2026-11-05 — a possible date-mapping discrepancy, NOT touched here
  (out of scope for "the clear parts"); worth a follow-up.

## Dump
Data changed → dump re-cut: `insurehub_migrated_full_20261130.sql.gz`
sha256 `28db9014bac4ff08cd2dd6b45ddf4a83ad697d9e7127631c715bb602aa31d891` (runbook updated).

## Issue 3 — effective_date not matching source Coverage_start

- **Per Tae:** App_date = วันที่อนุมัติ (approval, separate). The coverage period is
  Coverage_start → Coverage_end, and effective_date MUST equal Coverage_start —
  kept source-faithful even when it looks odd (likely human error in source; keep
  as-is). A short coverage window on an installment policy is correct: non-payment
  cancels coverage, so e.g. A2511240012 is genuinely 5 Nov → 5 Dec 2026 while the
  installment plan is still 12 งวด.
- **Root cause:** FixRenewalCoverageDates (D8) recomputed effective_date for
  renewal-chain sequencing and also touched 16 STANDALONE policies (single live
  record per policy_no), pulling their effective off Coverage_start (A2511240012:
  source 2026-11-05 but stored 2025-12-05 = expiry − 1yr).
- **Fix:** `php artisan policies:fix-effective-from-source [--dry-run] [--resync-schedule]`
  — for standalone policies whose effective_date disagrees with source
  Coverage_start (DD/MM/YYYY), set effective = Coverage_start and re-anchor the
  installment schedule cleanly (งวด N = effective + N·step months; count/amounts/
  paid status unchanged). Guards: skip renewal CHAINS (left to D8 — resetting them
  re-introduces the overlaps D8 fixes), skip source sentinel dates (1/1/9000),
  skip when target >= expiry. `--resync-schedule` re-anchors a drifted schedule on
  an already-correct effective (used to repair an earlier delta-shift).
- **Applied:** 16 standalone policies; 61 installment rows (16 schedules) re-dated
  (verified by diff against the pre-change dump). Fleet effective-vs-source match
  21,399 → 21,415. Chains (68) left for D8.
- **A2511240012 verified:** effective 2026-11-05 (= source); clean monthly schedule
  งวด1 2026-11-05 … งวด12 2027-10-05; 11 paid + งวด12 pending.
