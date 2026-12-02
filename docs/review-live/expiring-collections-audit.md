# Live audit — คิวต่ออายุ (expiring) & ติดตามเงินค้างชำระ (collections)

Date: 2026-12-03 · Auditor: Opus · DB snapshot date (container `CURDATE()`): 2026-12-02 · tenant_id=1.
All counts below are proven with the DB query shown. Ranked most-impactful first per page.

Shared method note: `docker exec insurehub-mysql-1 mysql -uroot -prootpw insurehub -N -e "SQL"`.

---

## PAGE B — ติดตามเงิน (ค้างชำระ) — `/policies/collections`

Backend `CollectionsController.php`, frontend `Collections.vue`, math in `PremiumDue.php`.

### B1 — BUG · "เกินกำหนด N" undercounts overdue policies ~100× (12 shown vs ~1,157 real)
- **WHERE:** `backend/app/Http/Controllers/Api/CollectionsController.php:245-262` (`buildRow`, the `if ($installments->count() > 1)` branch) → `meta.overduePolicies` (`:110-112, :145`); header renders at `Collections.vue` summary line.
- **WHAT:** `overdueCount` is computed **only** when a policy has **more than one** `policy_installments` row. Single-row policies never get an overdue count even when a งวด is years past due.
- **WHY IT MATTERS:** The whole point of this page is "which policies are overdue". The header tells the collections team **12** policies are overdue; the true number is **~1,157**. A ฿585-outstanding policy 2.5 years past due (policy 12940, due 2024-04-26) shows **เกิน 0 งวด** — no red badge, no signal to chase it. The team will systematically ignore ~1,145 genuinely overdue debtors.
- **PROOF:**
  ```
  -- installment-row-count distribution among the 2,944 candidates:
  -- n_inst=0:210  n_inst=1:2714  n_inst=2:4  n_inst=4:3  n_inst=11:1  n_inst=12:12
  -- Only the 16 policies with >1 row can EVER get an overdueCount.
  -- Single-row policies that are past-due AND outstanding>=฿1:
  SELECT COUNT(*) FROM ( SELECT p.id,
    (SELECT COUNT(*) FROM policy_installments pi WHERE pi.policy_id=p.id) n,
    (SELECT MIN(pi.due_date) FROM policy_installments pi WHERE pi.policy_id=p.id AND pi.status<>'paid') min_unpaid_due,
    GREATEST((SELECT COALESCE(SUM(amount_due),0) FROM policy_installments pi WHERE pi.policy_id=p.id), p.main_premium+COALESCE(p.compulsory_premium,0)) due_floor,
    (SELECT COALESCE(SUM(amount+adjustment_amount),0) FROM policy_payments pp WHERE pp.policy_id=p.id AND pp.voided_at IS NULL) paid
    FROM policies p WHERE p.tenant_id=1 AND p.deleted_at IS NULL AND p.status IN ('active','issued')
      AND (p.imported_from_legacy=0 OR EXISTS(SELECT 1 FROM policy_payments px WHERE px.policy_id=p.id AND px.voided_at IS NULL))
    HAVING n=1 AND min_unpaid_due IS NOT NULL AND min_unpaid_due<=CURDATE() AND (due_floor-paid)>=1 ) t;
  -- => 1145   (plus 12 multi-row = ~1157 total; header shows 12)
  ```
- **FIX:** In `buildRow`, compute an overdue signal for **every** kind, not just `count()>1`. When there is exactly 1 installment row (or none), derive overdue from the single `nextDue`/schedule line: if the policy has `dueToDate > 0` it is overdue-to-date; set `overdueCount = 1` (or expose a boolean `isOverdue`) when the next unpaid งวด's `due_date <= today`. Concretely: after the existing branches, add `if ($overdueCount === 0 && $nextDue !== null && ($nextDue['dueDate'] ?? null) !== null && Carbon::parse($nextDue['dueDate'])->lte($today) && $outstanding >= 1) { $overdueCount = max(1, $overdueCount); }`. Re-check that `overduePolicies` in `index()` then reconciles to the DB proof above.

### B2 — CONFUSING · three money columns (ยอดที่ต้องจ่าย / จ่ายแล้ว / ถึงกำหนดแล้ว / ค้างทั้งหมด) are 4 numbers that look interchangeable
- **WHERE:** `Collections.vue` table header (`ยอดที่ต้องจ่าย`, `จ่ายแล้ว`, `ถึงกำหนดแล้ว`, `ค้างทั้งหมด`) + header summary "ถึงกำหนดแล้ว ฿854k · ค้างชำระรวม ฿1.43M".
- **WHAT:** `totalDue` (full contract premium), `paid`, `dueToDate` (overdue-as-of-today), `outstanding` (= totalDue − paid) are four distinct amounts with no inline explanation of which is "chase this now" vs "total still owed". The header's "ถึงกำหนดแล้ว ฿854,079" is Σ`dueToDate`; "ค้างชำระรวม ฿1,436,301" is Σ`outstanding` — but a reader can't tell that from the labels.
- **WHY IT MATTERS:** Staff cannot tell at a glance how much to actually collect **today** (dueToDate) vs the lifetime remaining balance (outstanding). The two header totals differ by ฿582k and look like a reconciliation error to a lay employee.
- **FIX:** Add one-line helper text / tooltips: `ถึงกำหนดแล้ว = ยอดที่เลยกำหนดชำระและควรทวงตอนนี้`, `ค้างทั้งหมด = ยอดคงเหลือทั้งสัญญา (รวมงวดอนาคต)`. Visually de-emphasise `ยอดที่ต้องจ่าย` (full contract) — it is rarely the actionable number — and lead with `ถึงกำหนดแล้ว`.

### B3 — INEFFICIENT · no bulk action; every reminder is a per-row modal, and 1,180 rows paginate 100/page (12 pages) with no bulk-remind / bulk-export
- **WHERE:** `Collections.vue` — `perPage: 100` hardcoded in `load()`; no select-all, no page-size control, no Export. Each row's only action is `บันทึกการทวง` opening a modal (`openReminder`).
- **WHAT:** To work the backlog the clerk must open 1,180 modals across 12 manual page flips. There is no "mark this batch reminded", no CSV export, no page-size selector (the sister Expiring page has all three).
- **WHY IT MATTERS:** A real dunning session on ~1,157 overdue policies is physically unmanageable one modal at a time. Contrast Page A which has select-all + bulk email + CSV/PDF.
- **FIX:** (1) Add a page-size `<select>` (50/100/200) bound to the `perPage` the API already accepts (cap 500). (2) Add row checkboxes + a sticky bulk bar (mirror Expiring's `selected` Set pattern) with "บันทึกการทวงหลายรายการ" (loop `createReminder`) and "Export CSV". (3) Add an Export CSV button that pulls all pages like `fetchAllRows()` on the Expiring page.

### B4 — CONFUSING · "เฉพาะที่ถึงกำหนดแล้ว" filters client-side on the current page only, silently shrinking a server page
- **WHERE:** `Collections.vue` `visibleRows = computed(() => dueOnly ? rows.filter(r => r.dueToDate > 0) : rows)`; `dueOnly` is never sent to the API.
- **WHAT:** The checkbox hides rows from the 100 already loaded. With most overdue policies spread across 12 server pages, ticking it on page 1 may leave only a handful of rows visible while thousands of due rows sit on later pages — and the header totals (server-wide) don't change, so the page looks contradictory ("ถึงกำหนดแล้ว ฿854k" but 3 rows shown).
- **WHY IT MATTERS:** The operator believes they are seeing "all due policies" but are seeing "due policies that happened to be on this page". Decisions get made on an accidental subset.
- **FIX:** Push `dueOnly` to the server as a filter (`index()` already sorts most-overdue-first; add `->when($request->boolean('dueOnly'), fn => only rows with dueToDate>0)` by filtering inside the chunk loop before pagination), so pagination + header + visible rows all agree. Alternatively, make the list default to due-first (it already sorts that way) and relabel the checkbox "ซ่อนที่ยังไม่ถึงกำหนด".

### B5 — MINOR · `classify()` fires a per-row sub-query (N+1) for every installment/split policy
- **WHERE:** `CollectionsController.php:315-329` — `classify()` runs a `policy_events` query per row to find the latest `premiumPaid` payee.
- **WHAT:** Streaming 2,944 candidates through `buildRow` → up to 2,944 extra single-row queries (only skipped for pure cash). Plus `rowColumns()` already embeds 4 correlated sub-selects per row.
- **WHY IT MATTERS:** Page load does thousands of round-trips; noticeable latency as the book grows.
- **FIX:** Pre-fetch the latest `premiumPaid` payee for the whole chunk in one grouped query (like the `$installments` group-by already done at `:94-98`) and pass the map into `classify()`.

### B6 — MINOR · per-row `paid` comes from `policy_payments` sum while `paidCount`/schedule come from `policy_installments` — they can disagree
- **WHERE:** `buildRow` — `$paid = PremiumDue::paid($r->paid_total,...)` (payments table) vs `$paidCount = $installments->where('status','paid')->count()` (installment table).
- **WHAT:** On the sampled policies they agree (e.g. 17857: 11×1169 = 12,859 = payments sum). But the two sources are independent; a payment recorded without updating the installment `status`, or vice-versa, would show a paid amount that doesn't match the paid-งวด count. Not reproduced as a live mismatch here — flag as a consistency risk, label UNCONFIRMED.
- **FIX:** Add an invariant check / reconcile job, or derive `paid` from the installment `amount_paid` sum for installment policies so one source of truth drives both the amount and the count.

---

## PAGE A — คิวต่ออายุกรมธรรม์ (expiring/renewal queue) — `/policies/expiring`

Backend `ReportController::expiringSoon()` et al., frontend `ExpiringSoon.vue`.

### A1 — BUG · "ด่วน (≤7 วัน)" counts already-lapsed policies as urgent in the default grace window (56 shown vs 303 if grace applied)
- **WHERE:** `ReportController.php:66` — `SUM(CASE WHEN DATEDIFF(p.expiry_date, CURDATE()) <= 7 THEN 1 ELSE 0 END)`. Same no-lower-bound test drives the "ด่วน (7 วัน)" chip. `resolveExpiryWindow():448-452` widens the default `from` to **today − 30 (grace)**.
- **WHAT:** The urgent test has **no lower bound**: `DATEDIFF <= 7` is true for every lapsed policy (daysRemaining = −1, −500, …). When the window includes the 30-day grace tail (the documented R-T2-3 default), the urgent count balloons to include hundreds of long-expired policies.
- **WHY IT MATTERS:** "ด่วน ≤7 วัน" is supposed to mean "expires within a week — call today". Counting policies that lapsed months ago makes the KPI and the chip filter useless.
- **PROOF:**
  ```
  -- Default grace window (from=today-30=2026-11-02, to=today+60=2027-01-31):
  SELECT SUM(CASE WHEN DATEDIFF(p.expiry_date,CURDATE())<=7 THEN 1 ELSE 0 END)
   FROM policies p WHERE p.tenant_id=1 AND p.deleted_at IS NULL AND p.status IN ('active','expired')
     AND p.expiry_date BETWEEN '2026-11-02' AND '2027-01-31';        -- => 303
  SELECT COUNT(*) FROM policies p WHERE p.tenant_id=1 AND p.deleted_at IS NULL AND p.status IN ('active','expired')
     AND p.expiry_date BETWEEN '2026-11-02' AND '2027-01-31' AND p.expiry_date < CURDATE();  -- => 229 already lapsed, all counted "urgent"
  ```
  The live screen showed **56** only because the frontend pins `fromDate = today` (grace path unreachable from the UI — see A2), masking the bug. Any explicit `from` in the past re-exposes it.
- **FIX:** Bound the urgent test to upcoming-only: `SUM(CASE WHEN DATEDIFF(p.expiry_date, CURDATE()) BETWEEN 0 AND 7 THEN 1 ELSE 0 END)`. The `applyUrgent()` chip on the client already uses `from=today`, so this aligns both. Consider a separate "เลยกำหนด (ค้าง)" KPI for the lapsed tail instead of folding it into urgent.

### A2 — CONFUSING · the 30-day grace window (R-T2-3) is dead on arrival — the frontend always pins `fromDate = today`, so lapsed policies never appear via the UI default
- **WHERE:** backend `resolveExpiryWindow():448-452` sets `from = today − 30` **only when `from` is empty**; frontend `ExpiringSoon.vue` `applyPreset(60)` runs on init and `restoreState()` force-pulls any past `fromDate` forward to today ("never restore a window that starts in the past"). So `from` is always ≥ today.
- **WHAT:** The backend change to include `status='expired'` + a 30-day grace tail (so recently-lapsed renewable policies resurface) can never fire from the UI — the client always sends `from = today`, giving the backend an explicit bound that suppresses the grace. Live window was 03/12→28/01: **0 expired rows** (DB confirms all 438 in-window are `active`).
- **WHY IT MATTERS:** The stated R-T2-3 goal ("recently-lapsed policies still surface in the renewal queue") is not achieved through the normal UI. A policy that lapsed 5 days ago — exactly the renewal the change was meant to rescue — is invisible unless the user manually back-dates the From field.
- **PROOF:**
  ```
  SELECT p.status, COUNT(*) FROM policies p WHERE p.tenant_id=1 AND p.deleted_at IS NULL
    AND p.status IN ('active','expired') AND p.expiry_date BETWEEN '2026-12-03' AND '2027-01-28' GROUP BY p.status;
  -- => active 438   (expired: 0)
  ```
- **FIX:** Decide the intended behaviour and make client + server agree. Simplest: let the client send `fromDate = today − 30` by default (or send no `from` and let the backend grace apply), and relax `restoreState()`'s "pull forward to today" so it pulls forward only to `today − 30`. Then surface those lapsed rows with the existing `expired` stage pill. Also note the summary-card label "รวมทั้งหมด (ตามฟิลเตอร์)" would then legitimately include the grace tail.

### A3 — BUG/CONFUSING · stage filter + "ซ่อนที่ต่ออายุแล้ว" filter the current page only, but summary + pagination are server-wide
- **WHERE:** `ExpiringSoon.vue` `displayRows = rows.filter(... renewalStage / hideRenewed ...)` (client-side on the loaded page); `summary.totalInWindow` + `lastPage`/`rangeText` come from server `meta`.
- **WHAT:** `renewalStage` is derived server-side per row but **filtered client-side** over only the `perPage` rows currently loaded. Picking a stage (e.g. "ติดต่อลูกค้าแล้ว") filters 50 loaded rows, while the summary card still shows the full 438 and pagination still shows 9 pages. The small "แสดง N รายการ (กรองตามสถานะ)" hint partially mitigates but the page/total counters stay wrong.
- **WHY IT MATTERS:** Filtering by stage looks broken: "I filtered to contacted, it says 438 total and 9 pages but shows 6 rows." Paging forward re-filters a different 50, so the user can't reliably see all policies in a given stage.
- **FIX:** Either (a) push stage/hideRenewed to the server (compute the stage in SQL via the same event sub-selects already joined, then `HAVING`/`WHERE` on it + paginate on the filtered set), or (b) when any client-side stage filter is active, switch to loading all rows (`fetchAllRows()`) and paginate client-side so counts reconcile. Default-hide-renewed (`hideRenewed=true`) especially should be a server predicate so the "438" headline excludes renewed from the start.

### A4 — CONFUSING · "สถานะต่ออายุ" has 10 options but two (`declined`, `expired`) can select stages that the default `hideRenewed`/window rarely produces; `expired` stage is unreachable in the pinned-today window
- **WHERE:** `ExpiringSoon.vue` stage `<select>` offers `RENEWAL_PIPELINE` (7) + `declined` + `expired`; `ReportController::renewalStage():366` returns `expired` only when `days_remaining < 0`.
- **WHAT:** Because the UI pins `from = today` (A2), no in-window row has `days_remaining < 0`, so the `expired` stage is empty for the default view — selecting "หมดอายุ (ค้าง)" yields nothing, looking like a dead filter. It only works if the user back-dates From (which they can't easily, A2).
- **WHY IT MATTERS:** A filter option that always returns zero reads as broken.
- **FIX:** Tie to the A2 fix (make the grace tail reachable). Until then, hide/disable the `expired` option when `fromDate >= today`, or label it "(ต้องเลือกช่วงวันย้อนหลัง)".

### A5 — INEFFICIENT/CONFUSING · the renewal-stage pipeline strip is a static legend, not a filter — but it looks clickable next to a real stage filter
- **WHERE:** `ExpiringSoon.vue` "Workflow legend" block (`v-for stage in RENEWAL_PIPELINE`) — pills with icons, no `@click`.
- **WHAT:** The strip `ยังไม่ดำเนินการ → ติดต่อแล้ว → … → ต่ออายุแล้ว` is purely decorative. Users will try to click a stage to filter (there IS a stage filter elsewhere), and nothing happens.
- **WHY IT MATTERS:** Wasted clicks + confusion about where the filter lives.
- **FIX:** Either make each legend pill a shortcut that sets `filters.renewalStage` (and ideally shows a per-stage count), or visually flatten it so it clearly reads as a "how the flow works" legend (smaller, grey, labelled "ขั้นตอน (ดูอย่างเดียว)").

### A6 — MINOR · dependent dropdowns ("แผน: เลือกบริษัทก่อน", "หมวดย่อย: เลือกหมวดก่อน") reset correctly but the lock isn't obvious until you try
- **WHERE:** `ExpiringSoon.vue` `productOptions` returns `[]` until `carrierId` set; `watch(carrierId)` clears `productId` + reloads; `watch(productCategory)` clears `productSubCategory`. All correct.
- **WHAT:** Resetting the parent DOES clear the child (verified in code: the watchers fire). The only issue is discoverability — the disabled child shows "(เลือกบริษัทก่อน)" which is good, so this is minor.
- **WHY IT MATTERS:** Low — behaviour is correct; just confirm the hint text stays visible.
- **FIX:** None required; optionally grey the disabled select more strongly.

### A7 — MINOR · CSV/PDF export honours server-side filters but NOT the client-side stage/hideRenewed filters
- **WHERE:** `exportCsv()`/`fetchAllRows()` send only `queryParams()` (no `renewalStage`, no `hideRenewed`); `exportPdf()` builds `qs` from the same server params only.
- **WHAT:** If the user filters to a stage on screen then exports, the export contains all stages (and all renewed rows), not what they see. The bulk "Export CSV" (selected rows) is correct; the top-bar Export CSV/PDF is not stage-aware.
- **WHY IT MATTERS:** "Export what I'm looking at" is violated when a stage filter is active — the file won't match the screen.
- **FIX:** After `fetchAllRows()`, apply the same `displayRows` predicate (stage + hideRenewed) before building the CSV; for PDF, once A3 moves stage filtering server-side, pass `renewalStage`/`hideRenewed` in `qs` too.

---

## Cross-page note
Both pages share the **unbounded-DATEDIFF / single-row-schedule** family of issues: a lower-bound-less "≤N days" test (A1) and a "count>1 only" overdue gate (B1). Both make the headline KPI wrong in the direction of *under-alerting* staff about work that needs doing — the highest-value fixes.

---
## FIXES APPLIED (2026-12-03)
- **B1 FIXED** (CollectionsController::buildRow): overdueCount now derives from dueToDate for EVERY policy
  kind (not just multi-row installments). LIVE-VERIFIED: header "เกินกำหนด" 12 → 1,159 (matches the ~1,157
  DB proof). The collections team now sees all overdue debtors.
- **A1 FIXED** (ReportController urgent SQL): "ด่วน ≤7 วัน" bounded to DATEDIFF BETWEEN 0 AND 7 (was ≤7, no
  lower bound). DB-VERIFIED in the grace window: fixed=74 vs old=303 (229 lapsed wrongly counted). Live=74.
- **A2 FIXED** (ExpiringSoon.vue): rolling presets + restore clamp now start the window RENEWAL_GRACE_DAYS=30
  in the past, so recently-lapsed renewable policies surface (R-T2-3 was dead via the UI). LIVE-VERIFIED:
  total 438 → 707, 103 lapsed rows now visible in the queue.

## DEFERRED (documented, larger-scope — next batch)
- **A3** (BUG): stage filter + hideRenewed filter the current page only while summary/pagination are
  server-wide. Fix needs the renewal stage pushed to server SQL (6 event sub-selects → HAVING) OR load-all +
  client-paginate. Higher-risk change to the queue query — scoped separately.
- **B2/B3/B4, A5, A7** (UX/INEFFICIENT): collections bulk-action + page-size + export (B3), dueOnly
  server-side (B4), money-column tooltips (B2), expiring pipeline-strip as legend-or-shortcut (A5),
  export honours client filters (A7). All UX improvements, no data-wrong — batch after the bug fixes.

---
## FOLLOW-UP BATCH FIXED (2026-12-03) — A3 + UX
- **A3 FIXED** (ReportController + ExpiringSoon.vue): renewalStage + hideRenewed now filter SERVER-SIDE via
  renewalStageSql() (a CASE mirror of renewalStage() over the joined event cols). Sent in queryParams +
  watched for reload; displayRows is now pass-through. VERIFIED: stage=contacted → total 707→2, all rows
  match; hideRenewed → 0 renewed rows. Summary/pagination/view now agree.
- **A5 FIXED** (ExpiringSoon.vue): the pipeline strip is now a real stage FILTER (click a pill to filter,
  ring shows selection), not a dead legend. VERIFIED live: clicking ติดต่อแล้ว → 707→2.
- **A7 FIXED** (auto): exports now honour stage/hideRenewed since they go through queryParams (server-side).
- **B4 FIXED** (CollectionsController + Collections.vue): "เฉพาะที่ถึงกำหนดแล้ว" filters server-side (dueOnly
  param). VERIFIED: total 1,180→1,159, all rows dueToDate≥1. No more page-only contradiction.
- **B3 FIXED** (partial — page-size): added a 50/100/200 ต่อหน้า selector (server already capped perPage 500).
  VERIFIED: perPage=200 returns 200. (Bulk multi-row reminder deferred — needs a modal redesign; single-row
  บันทึกการทวง + the new page-size + dueOnly cover the main workflow pain.)
- **B2 FIXED** (Collections.vue): the four money columns now carry tooltips + emphasis — ถึงกำหนดแล้ว (red,
  "collect now") vs ค้างทั้งหมด ("lifetime balance incl. future งวด"); ยอดที่ต้องจ่าย de-emphasised.

## Still deferred (lowest priority)
- B3 bulk multi-row reminder + bulk CSV export for Collections (Expiring already has select-all+bulk+export).
- B5 (N+1 classify query), B6 (paid-source consistency check) — perf/robustness, no user-visible bug.
