# Review: expiring / collections / follow-ups — 2026-11-29 (internal QA)

Verified each page's "should appear" rule against the backend query + DB, spot-checked rows
against policy detail. Today = 2026-11-29.

## 1) EXPIRING (/policies/expiring → คิวต่ออายุกรมธรรม์)
Backend rule (ReportController::expiringSoonBaseQuery): status='active', deleted_at NULL,
expiry_date BETWEEN from..to. Empty from/to → backend default today..today+60.

### ✅ CORRECTNESS VERIFIED
- "60 วัน" preset → window 29/11/2026→28/01/2027, total = 481 — EXACTLY matches DB
  (active + expiry in next 60d = 481). Sorted by expiry asc; ด่วน(≤7d)=71 badge correct.
- Row data matches DB (A2511190006/3262175 นิติ ฿15,423 exp 29/11/2026 etc.).
- Row click → /policies/{id}/renewal (correct policy, full renewal workflow). Verify-with-detail PASS.

### 🟡 UX-1 — default view shows a stale/past-starting window (persisted filter)
- On load the page showed total 1,101 with window 12/10/2026→10/04/2027 — a ~180-day window
  STARTING IN THE PAST (today is 29/11). Root cause: ExpiringSoon.vue persists filters to
  localStorage ('renewal-pipeline:v2'); the loaded state was a prior session's 180d preset, not
  the empty-default (which the backend would resolve to today..+60 = 481).
- Effect: a returning user sees a different count than the "default", and a renewal QUEUE can
  show policies whose expiry window started weeks ago (past-start) — confusing for "expiring soon".
- Suggest: (a) clamp fromDate to >= today for the renewal queue (past expiries belong in a
  lapsed/overdue view, not the renewal queue), or (b) show a clear "คุณกำลังดูช่วง X (ไม่ใช่ค่าเริ่มต้น)"
  hint + a one-click "รีเซ็ตเป็น 60 วัน" when the persisted window differs from the default.

### 🟡 UX-2 — applyPreset uses UTC date (toISOString) → possible off-by-one in UTC+7
- applyPreset/applyUrgent/iso() use `new Date().toISOString().slice(0,10)` — that's UTC.
  In Thailand (UTC+7), before 07:00 local the UTC date is the previous day, so fromDate/toDate
  can be one day early. Low impact but a real tz bug for a date-window feature.
  Suggest a local-date formatter (e.g. format YYYY-MM-DD from local y/m/d), consistent with
  applyThisMonth which DOES use local getFullYear/getMonth.

## 2) COLLECTIONS (/policies/collections → ติดตามเงิน ค้างชำระ)
Backend rule (CollectionsController::index): status IN (active,issued), legacy-with-nonvoided-payment OR
non-legacy, outstanding = PremiumDue::due − paid, shown only when outstanding >= ฿1.

### ✅ PER-ROW CORRECTNESS VERIFIED
- Spot row policy 21776 / CTP-3206024079-26N10 / รักษิณา: UI due 645.21 / paid 529.00 / outstanding 116.21
  — EXACTLY matches DB (annual 645.21, payments 529.00, installment 1/1 partial). Computation correct.
- Row click → /policies/collections/{id} detail with matching numbers + payment history. Verify-with-detail PASS.

### 🔴 COL-1 — 500-row hard cap silently hides outstanding policies + understates total — HIGH
- CollectionsController has `const MAX_ROWS = 500` and chunkByIdDesc(500) with NO pagination.
  API returns exactly 500 rows, meta {count:500}. The UI header "ทั้งหมด 500 กรมธรรม์ · ค้างชำระรวม ฿888,277.45"
  reflects ONLY those 500.
- True outstanding count estimate ≈ 1,170 policies (SQL: active/issued with due−paid >= 1). So ~670 outstanding
  policies are HIDDEN from the collections (debt-chasing) queue, and ค้างชำระรวม understates the real total owed.
- Worse: the cap is id DESC (newest first) → the OLDEST / most-overdue outstanding policies are the ones dropped —
  the exact ones collections should prioritize.
- Suggest: real pagination (or server-side aggregate for the summary totals so the header is the TRUE total even
  if the list is paged), and default-sort by most-overdue (oldest due_date) not newest id. At minimum, show
  "แสดง 500 จาก N" so staff know the list is truncated.

### 🟡 COL-2 — row click opens a duplicate tab
- Clicking a collections row navigated the current tab AND opened a second tab to the same detail URL
  (/policies/collections/21776 appeared on two tabIds). Likely a target=_blank + router.push double-nav.
  Minor UX: leaves an extra tab per click.

### Not yet checked: รายงวด (by-installment) tab, the filter chips (เงินสด/ผ่อน/แบ่งชำระ), เกินกำหนด 4.

## 3) FOLLOW-UPS (/policies/follow-ups → ติดตามงานค้าง)
Backend rule (FollowUpController): 9 categories (approval/no_policy_no/not_delivered/freelook/unpaid/
premium_due/no_commission/cancelled/verify), each with its own criteria. Default category = approval.

### ✅ CORRECTNESS VERIFIED
- Category COUNTS are true totals (computed by separate count queries in meta.counts), and match DB:
  approval 2497 (=submitted 2497), no_policy_no 0, cancelled 736 (=737 − 1 I reviewed in the E2E test),
  no_commission 0. Aging bands sum to the category total.
- Row ordering = aging DESC (oldest/most-overdue first) → correct priority.
- Row click → correct policy edit-draft (approval row ทองดำ/A2001030002 → policy 2, status ส่งพิจารณา).
  Verify-with-detail PASS. (Cancelled→review flow already verified in the E2E lifecycle test.)

### 🟠 FU-1 — list capped at 500, no pagination → items 501..N unreachable
- FollowUpController does `->limit(500)->get()` with no pagination. Approval has 2,497 items (2,432 aged >30d)
  but only 500 are listed. BETTER than collections because (a) the header COUNTS are the true totals, and
  (b) ordering is oldest-first so the most-urgent 500 are the visible ones. Still: items 501..2497 can only be
  reached via search, not by scrolling/paging.
- Suggest: add pagination (or infinite scroll). Keep the aging-DESC order.

### 🟡 FU-2 — duplicate tab on row click (same as COL-2)
- Clicking a follow-up row navigated the current tab AND opened a second tab to the same URL. Shared row-click
  behavior across the list pages (likely a target=_blank anchor + router.push). Fix once, applies to all.

### 🟡 DATA-1 (observation, not a bug) — stale migrated pending-approvals dominate the approval queue
- 2,497 "สถานะรออนุมัติ" (submitted), 2,432 aged >30 days, many from 2020 (policy 2 effective 2020-01-03,
  still 'submitted'). Source-faithful from the Access migration (they were pending at source). Not a migration
  bug, but the approval work-queue is swamped by 6-year-old never-resolved applications.
- Suggest a business decision: bulk-resolve/close ancient submitted policies (e.g. auto-expire submitted >N days),
  or add a default aging filter so the queue shows actionable-recent items first.

========================================================================
# SUMMARY — correctness & UX
========================================================================
All three pages: PER-ROW DATA IS CORRECT and row→detail navigation is correct (verify-with-detail PASS on each).
The real issues are LIST-TRUNCATION and a shared duplicate-tab bug:

Ranked:
1. 🔴 COL-1 (HIGH) — collections caps at 500 (no paging), hides ~670 of ~1,170 outstanding policies, understates
   ค้างชำระรวม, AND caps by NEWEST id so the oldest/most-overdue are dropped. A collections queue that omits
   over half the debtors (and the most overdue ones) is a correctness problem, not just UX.
2. 🟠 FU-1 (MED) — follow-ups caps at 500 (no paging); counts are true but items 501..N unreachable except via
   search. Mitigated by correct oldest-first order.
3. 🟡 COL-2 / FU-2 — duplicate tab on every row click across the list pages (one shared fix).
4. 🟡 UX-1 — expiring default view uses a persisted (possibly past-starting) window → confusing count vs default.
5. 🟡 UX-2 — expiring applyPreset uses UTC toISOString → off-by-one near midnight in UTC+7.
6. 🟡 DATA-1 — stale migrated submitted policies swamp the approval queue (business cleanup, not a bug).

Flow-improvement themes:
- Replace the 500-caps with real pagination; compute summary TOTALS server-side independent of the page window
  so headers never lie.
- Collections: default-sort by most-overdue (oldest due_date), not newest id.
- Standardize row-click nav (kill the duplicate tab) across expiring/collections/follow-ups.
- Expiring: clamp the renewal-queue window start to >= today (past expiries belong in a lapsed view), and use
  local-date (not UTC) for presets.

========================================================================
# FIXES APPLIED — 2026-11-29 (in priority order)
========================================================================

## 🔴 COL-1 — FIXED (backend CollectionsController + frontend Collections.vue + api)
- Backend: removed the 500-row hard cap (MAX_ROWS). Now streams EVERY qualifying policy through buildRow,
  computes TRUE aggregates (total, totalOutstanding, totalDueToDate, overduePolicies), sorts MOST-OVERDUE
  first (overdue งวด → oldest due date → largest outstanding), and paginates (page/perPage, default 100).
  meta now returns total/page/perPage/lastPage + the true money totals.
- Frontend: fetchCollections takes page/perPage; summary header reads TRUE totals from meta (not a client-sum
  of the loaded page); added a pagination bar (ก่อนหน้า / หน้า x/y / ถัดไป, "แสดง a–b จาก N").
- VERIFIED via API: total 1,170 (was capped 500), totalOutstanding ฿1,345,799.33 (was ฿888,277.45 — +฿457k),
  lastPage 12, top row overdueCount=2 nextDue 2026-09-30 (overdue-first sort works).

## ❌ COL-2 / FU-2 — RETRACTED (not a bug; automation artifact)
- The "duplicate tab" is openInNewTab() (utils/openInNewTab.ts): row click intentionally opens the detail in a
  NEW tab (window.open _blank) so the operator keeps the work-queue list open — a deliberate, good UX choice.
  It only falls back to router.push (same tab) when window.open returns null (popup blocked / untrusted gesture).
  My browser-automation click isn't a trusted user gesture, so BOTH the new tab and the fallback fired → the
  "two tabs". A real user click produces exactly one new tab. No fix needed.

## 🟠 FU-1 — FIXED (backend FollowUpController + frontend FollowUps.vue + api)
- Backend: replaced ->limit(500)->get() with ->paginate(perPage, page). meta now returns page/perPage/total/
  lastPage. Order unchanged (aging DESC → oldest-first), so paging walks the queue in priority order.
- Frontend: page state, passed to fetchFollowUps; pagination bar; filter/category changes reset to page 1.
- VERIFIED: approval total 2,497, lastPage 25 (was 500 cap). UI shows "หน้า 1 / 25".

## 🟡 UX-1 + UX-2 — FIXED (frontend ExpiringSoon.vue)
- UX-2 (UTC off-by-one): added localIso() (local YYYY-MM-DD) and replaced toISOString().slice(0,10) in
  applyPreset / applyUrgent / iso / the preset-detection watch. (Left the 2 CSV/PDF *filename* usages — cosmetic.)
- UX-1 (stale past-starting window): restoreState now clamps a persisted fromDate that is < today forward to
  today (the renewal queue is forward-looking; past expiries belong in a lapsed view).
- VERIFIED: expiring now defaults to 29/11→28/01 (today+60), total 481 — was a stale 12/10→10/04 (1,101) before.

## DATA-1 — NOT CHANGED (business decision, out of code-fix scope)
- Stale migrated 'submitted' policies (2,432 aged >30d) remain. Flagged for a business call (bulk-resolve /
  auto-expire). Not touched — that's a data/policy decision, not a page bug.

========================================================================
# FINAL STATUS
========================================================================
Fixed: COL-1 (HIGH), FU-1 (MED), UX-1, UX-2.  Retracted: COL-2/FU-2 (intentional new-tab).  Deferred: DATA-1.
Files: CollectionsController.php, FollowUpController.php (backend); collections.ts, followups.ts,
Collections.vue, FollowUps.vue, ExpiringSoon.vue (frontend). php -l + npm run build clean. All verified live.

========================================================================
# FOLLOW-UP: duplicate-tab UX improvement — 2026-11-29
========================================================================
COL-2/FU-2 was retracted as "intentional new-tab," but the always-new-tab behavior is still a UX surprise
(every row click spawns a tab). PolicyListV2 already solved this; applied the same pattern to the two review
pages so it's consistent across the app:

- Collections.vue openPolicy + FollowUps.vue openRow now take the MouseEvent. Plain left-click → SAME TAB
  (router.push; predictable, back button returns to the queue). ⌘/Ctrl-click or middle-click → NEW TAB
  (openInNewTab) — the universal browser-link convention, so power users can still fan rows out deliberately.
- Templates pass $event on @click and add @auxclick (middle-click).
- VERIFIED live: plain-click on a collections row AND a follow-up row each navigate in the SAME tab (one tab,
  correct detail). No duplicate/extra tab. (This also removes the browser-automation "duplicate" artifact.)
STATUS: ✅ applied + verified. Files: Collections.vue, FollowUps.vue.
