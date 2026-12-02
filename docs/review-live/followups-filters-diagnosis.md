# ติดตามงานค้าง (Follow-ups) — Filter/Category Diagnosis

Page: `/insurehub/policies/follow-ups`
Controller: `backend/app/Http/Controllers/Api/FollowUpController.php`
Component: `frontend/src/pages/policies/FollowUps.vue`
DB verified: `insurehub` (docker `insurehub-mysql-1`), as of 2026-12-03.

## Executive summary

- **1 real BUG found: `no_policy_no`** — it excludes the `approved` status, which is
  the single status that this category is defined to surface. Shows **0**; true count is **2,438**.
- Root cause is a **status-enum drift**: the predicate uses `['active','issued']` but the
  migrated data parks "approved, awaiting policy number" work in status **`approved`**
  (migration `2027_02_15_000100_add_new_policy_statuses.php` → `approved` =
  `'อนุมัติ (รอเลขกรมธรรม์)'`, the state immediately BEFORE `issued`, see
  `docs/audit-2026-08-21/B1-state-machine.md`: `approved → issued: policy_no assigned`).
- **No count-vs-list predicate drift anywhere.** The chip counts (`index()` line 70) and the
  list rows (line 77) both call the SAME `baseQuery(...)` per category, so the count and the
  list can never disagree. (That is also *why* `no_policy_no` shows 0 AND the list is empty —
  except the page separately shows rows with "—" from OTHER categories whose row happens to
  have a null policy_no; the dedicated filter itself returns nothing.)
- A secondary, lower-severity consistency gap: the **`alsoIn` badge helper** (`otherCategories`,
  line 455-492) uses the same `['active','issued']` `$inForce` test, so even after the filter is
  fixed, an `approved` policy surfaced via another path would not get a `no_policy_no`/`not_delivered`
  badge. See "Secondary" below. Not the reported bug; flagged for completeness.

## Findings table

| category | definition (hint) | live count | true count | verdict | root cause (file:line) | exact predicate change |
|---|---|---|---|---|---|---|
| approval | ส่งบริษัทแล้ว รอบริษัทอนุมัติ (status submitted) | 59 | 59 | **OK** | `FollowUpController.php:407` `where('p.status','submitted')` | none |
| no_policy_no | อนุมัติ/มีผลแล้วแต่ยังไม่มีเลขกรมธรรม์ | 0 | **2,438** | **BUG** | `FollowUpController.php:408` `whereIn('p.status',['active','issued'])` — missing `'approved'` | change the status set to `['approved','active','issued']` (see fix §1) |
| not_delivered | ยังไม่มีวันจัดส่งกรมธรรม์ | 850 | 850 | **OK** | `FollowUpController.php:410-412` `whereIn(['issued','active'])` + shipped/mailing null | none (see note A) |
| freelook | ประกันชีวิต ติดตามใบ Freelook | 463 | 463 | **OK** | `FollowUpController.php:413-414` life-only + not-returned + end>=today-30 | none |
| unpaid | มีงวดถึงกำหนดแต่ยังไม่ชำระ | 1292 | ~1292 | **OK** | `FollowUpController.php:419-420` active/issued + (ov overdue งวด OR os non-installment outstanding) | none (ov=1290 + a few os-only = 1292; reconciles) |
| premium_due | ถึงวันนัดชำระเบี้ยปีถัดไป (ภายใน 30 วัน) | 265 | ~258-265 | **OK** | `FollowUpController.php:421` + `premiumDueBranch()` 302-315 | none (date-math matches within my SQL approximation) |
| no_commission | ค่าคอม บ.→ฮับ หรือ ฮับ→ตัวแทน ยังว่าง | 56 | 56 | **OK** | `FollowUpController.php:422-436` active + has policy_no + shipped + within window + rate NULL/<=0 | none |
| cancelled | กรมธรรม์ยกเลิกที่ยังไม่ได้ตรวจ | 736 | 736 | **OK** | `FollowUpController.php:437-439` status cancelled, reviewed split | none (736 unreviewed, 0 reviewed) |
| verify | คำขอ create/update/delete รอคนที่ 2 ตรวจ | n/a | 0 | **OK** | `verifyQuery()` 223-229 pending_changes status=pending | none (0 pending changes in DB) |

Note A (`not_delivered`): this category *intentionally* stays `['issued','active']` and must
NOT get `approved` added. An `approved` policy has no policy_no yet, so it has not been issued
and cannot be "delivered." Adding `approved` here would be wrong (it would jump 850→3278 and
flag pre-issue policies as "undelivered"). The migration-era answer for these 2,438 is that they
need a policy number first — which is exactly what `no_policy_no` is for.

## THE FIX (precise, mechanical)

### §1 — `no_policy_no` filter (REQUIRED — this is the reported bug)

File: `backend/app/Http/Controllers/Api/FollowUpController.php`
Method: `baseQuery()`, the `'no_policy_no'` match arm.

Current (line 408-409):
```php
            'no_policy_no' => $q->whereIn('p.status', ['active', 'issued'])
                ->where(fn ($w) => $w->whereNull('p.policy_no')->orWhere('p.policy_no', '')),
```

Change to (add `'approved'` to the status set):
```php
            'no_policy_no' => $q->whereIn('p.status', ['approved', 'active', 'issued'])
                ->where(fn ($w) => $w->whereNull('p.policy_no')->orWhere('p.policy_no', '')),
```

That single edit fixes both the chip count AND the list, because both derive from this one
predicate (counts: `index()` line 70; list: line 77). No separate count query to touch.

Verification after fix (expected `no_policy_no` count = **2,438**):
```sql
SELECT COUNT(*) FROM policies p
 WHERE p.deleted_at IS NULL
   AND p.status IN ('approved','active','issued')
   AND (p.policy_no IS NULL OR p.policy_no = '');
-- => 2438
```

### §2 — `alsoIn` badge helper (SECONDARY — optional, for consistency only)

File: `backend/app/Http/Controllers/Api/FollowUpController.php`
Method: `otherCategories()`, line 459.

Current:
```php
        $inForce = in_array($status, ['active', 'issued'], true);
```

The `no_policy_no` badge test at line 469 (`if ($inForce && $noPolicyNo)`) will not fire for an
`approved` row because `$inForce` excludes `approved`. To keep the cross-category "alsoIn" badges
consistent with the fixed filter, introduce a separate flag that includes `approved` **only for
the no_policy_no badge** (do NOT widen `$inForce` itself — `$inForce` also gates `not_delivered`,
`freelook`, `unpaid`, `no_commission` badges, which must stay issued/active-only per Note A):

```php
        $inForce = in_array($status, ['active', 'issued'], true);
        $awaitingNumber = in_array($status, ['approved', 'active', 'issued'], true);
```
then change line 469 from:
```php
        if ($inForce && $noPolicyNo) {
            $hits['no_policy_no'] = true;
        }
```
to:
```php
        if ($awaitingNumber && $noPolicyNo) {
            $hits['no_policy_no'] = true;
        }
```
Leave every other `$inForce` test (not_delivered line 472, freelook 475, unpaid 478,
no_commission 481) unchanged. This §2 edit is cosmetic (badge accuracy on the row) and can be
skipped if only the reported count bug is in scope.

## Why `approved` is the correct status to add (evidence)

- Canonical lifecycle (`docs/audit-2026-08-21/B1-state-machine.md` §1 & transition table):
  `submitted → approved → issued → active`. Transition `approved → issued` is literally
  **"policy_no assigned"**. So `approved` = approved-but-no-policy_no-yet by definition.
- Migration label (`2027_02_15_000100_add_new_policy_statuses.php:40`):
  `approved` → `'อนุมัติ (รอเลขกรมธรรม์)'` = "Approved (awaiting policy number)".
- Data: all 2,438 `approved` rows are `imported_from_legacy=1`, `legacy_policy_status_id=5`,
  **0** of them have a policy_no, **2,438** have an application_no — i.e. the exact migration
  backlog this category must surface. Zero false positives from the fix.
- The category hint in the UI (`FollowUps.vue:40`) literally reads
  `'อนุมัติ/มีผลแล้วแต่ยังไม่มีเลขกรมธรรม์'` — อนุมัติ = approved — yet the predicate omits it.
