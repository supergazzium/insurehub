# FINDING R-2 — GM group-masters show false "ชำระเกิน" (overpaid)

**Severity: MEDIUM (5 policies; display/due wrong, no data loss).** Surfaced from policy 21780 (GM64).

## What
5 group-master policies show outstanding < 0 ("ชำระเกิน" / overpaid) that is FALSE:

| id | app_no | policy_no | main_premium (stale) | total_premium_paid | source SUM(Main) |
|----|--------|-----------|----------------------|--------------------|------------------|
| 21780 | A2611240003 | GM64 | 1,388,270 | 2,486,927 | 2,486,927 ✓ |
| 21485 | A2610300023 | GM 65 | 5,200 | 5,407,806 | 5,407,806 ✓ |
| 20848 | A2609040013 | GM 64 | 1,003,589 | 4,376,742 | 4,376,742 ✓ |
| 19784 | A2605220024 | GM 62 | 966,507 | 3,375,695 | 3,375,695 ✓ |
| 19820 | A2605270015 | GM 63 | 500 | 605,600 | 605,600 ✓ |

## Root cause
These are GROUP policies (multiple members sharing one Policy_Number, different premiums) but the
migration processed them via `installmentCollapse` (group 483) — treating the group as one policy's
INSTALLMENTS rather than the group-endorsement fold. The collapse:
- correctly MOVED all member payments onto the base → total_premium_paid = the group sum (reconciles to
  the baht vs source SUM(Main_Premium) for every one — verified)
- but left `main_premium` (and net_premium, and for GM64 also annual_premium) at the BASE ROW value only,
  not the group sum.

So PremiumDue computes due = main_premium (base only) but paid = total (group sum) → outstanding negative
→ false "ชำระเกิน". Example 21780: due 1,388,270, paid 2,486,927, outstanding −1,098,657.

The DATA is complete and correct; only the premium columns on the keeper are stale. 4 of 5 already have
annual_premium = the group sum (only main/net stale); 21780 has all three stale.

## Fix (one-time backfill — set the keeper's premium to the group sum)
Values (source-reconciled):
| id | main → | net → | annual → |
|----|--------|-------|----------|
| 19784 | 3,375,695.00 | 3,154,855.14 | 3,375,695.00 |
| 19820 | 605,600.00 | 565,981.31 | 605,600.00 |
| 20848 | 4,376,742.00 | 4,090,413.08 | 4,376,742.00 |
| 21485 | 5,407,806.00 | 5,054,024.31 | 5,407,806.00 |
| 21780 | 2,486,927.00 | 2,324,230.84 | 2,486,927.00 |

After this, due = group sum = paid → outstanding 0 (not overpaid).

NOTE: also worth checking the installment schedule row on these (21780 has a bogus 1-row งวด of 694,135)
— once main_premium is corrected and the schedule resyncs, or it should be cleared since these are not
actually installment policies. Flagged as R-2b.

## Broader: 225 policies have total_premium_paid > main_premium
Only these 5 are GM group-masters. The other ~203 include legitimate cases (e.g. 20765 = main 18,800 +
riders = 336,797, correct by design since main excludes riders). R-2 scope is the 5 GM masters; the
others need separate per-case review before any change.

---
## Importer root cause (investigated + fixed so a re-run won't reintroduce it)
TWO bugs combined:

1. **Manifest classification (GM64 slipped through).** `build_collapse_manifest.py` has a
   `GROUP_COLLAPSE_POLICY_NOS` set listing `'GM 62','GM 63','GM 64','GM 65'` (WITH a space). The source
   writes the GM64 master both as `GM 64` AND `GM64` (no space); the no-space variant (group 483) did not
   match the set, so it stayed `action='collapse'` instead of `collapse-group`. The other 4 (GM 62/63/65
   + the spaced GM 64) matched and were tagged `collapse-group`.
   FIX: the reclassification now matches SPACE-INSENSITIVELY (`replace(' ','').upper()`). Verified: GM64,
   GM 64, GM 62, GM 65 all → collapse-group; a non-group GM 99 stays collapse.

2. **collapse-group code set annual_premium but NOT main_premium.** Even the 4 correctly-tagged
   `collapse-group` masters still showed overpaid, because the command (CollapseInstallmentPolicies.php)
   summed the group payments into `annual_premium` only. `PremiumDue::due()` for a non-installment policy
   is based on `main_premium` (+compulsory), NOT annual_premium — so due stayed at the base member's
   premium while paid = the full group sum → false ชำระเกิน.
   FIX: the collapse-group branch now also sets `main_premium` = group sum and `net_premium` scaled by the
   keeper's base net/main ratio; livePolicy() now selects main_premium/net_premium so the keeper object
   carries them.

Both fixes deployed to the container. The 5 affected policies were already corrected directly via
docs/verify-src/R2-fix.sql (+ the bogus 21780 installment row cleared). A future migration rebuild will now
tag GM64 as collapse-group and set main_premium correctly — no recurrence.
