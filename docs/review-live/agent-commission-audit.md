# Agent-Management + Commission Surface — Live Audit

Auditor: Opus. Date: 2026-12-03. cwd `/Users/prachumchanman/Documents/insurehub`.
Scope: `/agents/*` + commission module (ทำจ่าย / ประวัติ / รับค่าคอม / Rebate / ระดับค่าคอม / WHT). All money/counts verified against `insurehub-mysql-1`.

Principle for every FIX: **simplest is best, intuitive is key.** Where two things do the same job, merge them; where a number appears twice, make one authority.

---

## Headline

The commission backend is actually **well-built** (robust double-pay guard, real maker-checker, clean status machine, full reversal/reissue, tenant-scoped, ledger carries full rate provenance). The damage is in **three places**:

1. **Three parallel payout data models coexist in prod** (`commission_ledgers` v2-ledger, `commission_payout_payees` v2-payee, `commission_payout_batch_items` v1). Every read path has to merge two of them, and the WHT/tax reports read *different* tables and **disagree by ฿698** (and even ฿30 within the same v2 batches). This is the #1 risk — it is a tax-filing correctness bug.
2. **The "รับค่าคอม" (carrier-owes-hub) receivable side is an unpopulated shell** — all 517 receivable rows have `expected_amount = 0.00`; the work table shows 0.00 while the dashboard shows a computed fallback → two pages, different numbers.
3. **UX: too many near-synonym surfaces + two pay paths with different governance.** A lay Thai operator cannot answer "how much do we owe agent Y / what did we pay agent Y last month" on one page, and the agent portal is missing rank-progress + a policy list.

---

## (A) The money-flow map — who owns each surface

```
                        ┌──────────────────────────────────────────────────────────────┐
  POLICY ISSUE /        │  the FOUR money surfaces an operator cares about             │
  PAYMENT RECORDED      └──────────────────────────────────────────────────────────────┘
        │
        │ (A1) carrier owes hub                (A2) carrier actually paid hub
        ▼                                            ▼
  commission_receivables  ───── รับค่าคอม ────►  commission_receivables.received_*
  expected_amount         (CommissionReceipts.vue   status=Received
  ❌ = 0.00 for ALL 517    ReceivablesTable/Drawer    receipt_batches=1 only)
  (source should be        StatementPasteModal→
  policies.comm_carrier_   bulkReview → BulkReceive
  to_hub_amount, never     → bulkReceive)
  backfilled)
        │  ← these two live ONLY on the "สรุปผล"/ReconDashboardPanel KPIs; the daily
        │    receivable table shows only expected+statement+diff, not payable/paid.
        ▼
        │ (A3) hub owes agent                  (A4) hub paid agent
        ▼                                            ▼
  commission_ledgers (UNSETTLED,  ── ทำจ่ายค่าคอม ─►  commission_ledgers (SETTLED,
  payout_batch_id NULL;            3-stage batch:      payout_batch_id stamped)
  DIRECT/REFERRAL/MGMT_DIFF;       DRAFT→(GENERATED)   + commission_payout_payees
  80 rows: 25 unsettled ฿84,400,   →APPROVED→PAID      (v2 frozen snapshot, cert_no,
  55 settled ฿44,760)              CommissionPayouts   wht) + commission_payout_
        │                          .vue / Detail.vue    batch_agents (per-agent paid)
        │                                                + legacy batch_items (v1)
        ▼
  WHT / ภาษีหัก ณ ที่จ่าย — TWO conflicting reports:
   • /wht-report  (WhtReport.vue, accounting) → commission_payout_batch_agents → ฿2,204.13 / 12 payees
   • payout PND3/PND53 export (route 177)     → commission_payout_payees       → ฿1,505.78 / 9 payees
   • even v1 batch_items alone holds ฿114.95 that neither fully owns
```

**Where the user loses the thread (verified):**
- *"How much does carrier X still owe us?"* → nowhere reliable. `commission_receivables.expected_amount` is 0 everywhere; only `ReconDashboardPanel` fakes it with a `potentialExpected` policy-fallback.
- *"How much do we owe agent Y?"* → `/commission-payout-batches/by-agent/{agent}` (AgentPayoutDetail.vue) — but shows **gross**, and the pay button says "ทำจ่ายค่าคอม ฿{gross}" while the actual transfer is **net of 3% WHT** (shown only after the batch exists, on CommissionPayoutDetail).
- *"What did we pay agent Y last month?"* → **no page answers this per-agent + per-month.** PayoutHistory is per-batch with no agent filter; AgentViewPage's ค่าคอม tab has a paid-history table but no month filter. ~2 clicks + manual eyeballing.

---

## (B) Agent self-service gaps (MeAgentController + portal)

The portal is richer than expected: `earnings` (summary + byMonth + ready/waiting/history), `downline`, `relations` (upline+downline), per-batch statement/certificate PDFs, profile/bank/license self-edit, email/password change. The merge of paidV2 (payees) + paidV1 (batch_items, filtered to `calc_version=CALC_V1`) is **correctly guarded — no double-count** (verified: v2 PAID batches have payees AND batch_items, but the v1 query filters calc_version so the same batch isn't counted twice).

Gaps, ranked by agent value:

| # | SEVERITY | WHERE | WHAT (missing) | FIX |
|---|---|---|---|---|
| B1 | MISSING-FUNCTION | MeAgentController — no route | **My rank progress** (ยอดสะสม / เหลืออีกเท่าไรเลื่อนระดับ). `relations` returns `level` but no target/progress. Admin has `LevelProgressBoard` but nothing self-scoped. | Add `GET /me/agent/rank-progress` reusing `LevelProgressController::board` logic scoped to self; render the same gradient bar the admin board uses. One number: "เหลือ ฿X ถึง <rank ถัดไป>". |
| B2 | MISSING-FUNCTION | MeAgentController — only `showPolicy` (single), no list | **My policies list.** Agent can open one policy by id but there's no `GET /me/agent/policies`. | Add a self-scoped paginated list (`writing_agent_id=self`) reusing PolicyResource. This is the agent's #1 daily need. |
| B3 | MISSING-FUNCTION | `earnings` → `downline` returns roster only | **Downline production + my override rollup.** Override earnings show only as raw REFERRAL_FEE/MGMT_DIFF ledger line-items; no "downline X sold ฿N → you earned ฿M override". | Add a per-downline rollup to `earnings` (group ledger by `source_agent_id`): one row per downline with their production and your override on them. |
| B4 | CONFUSING | MeAgentController `payoutCertificate` (:478) | **WHT certificate is per-batch only and gated on `cert_no`** — no annual 50-ทวิ summary; if a payee row lacks `cert_no`, the agent gets 404 with no explanation. | Add `GET /me/agent/wht-certificate?year=YYYY` aggregating the year; show "ยังไม่ออกเลขหนังสือรับรอง" instead of 404 when cert_no is null. |
| B5 | BUG (latent) | `earnings` (:430-454) | `summary.waitingAmount`/`pendingDeduction` silently fall to `0` when `agentDetail()` returns the lean `{itemCount,totalAmount}` shape → agent sees "รอดำเนินการ ฿0" even when they have blocked (freelook) commission. | Make `agentDetail()` always return the full totals shape, or compute waiting from the `waiting[]` array length/sum rather than a key that may be absent. |

---

## (C) Non-intuitive flows + the simplest fix each

Ranked by how often an operator/agent hits them.

| # | SEVERITY | WHERE | WHAT | SIMPLEST FIX |
|---|---|---|---|---|
| C1 | INEFFICIENT | PayoutHistory.vue + AgentViewPage ค่าคอม tab | **No "what we paid agent Y" view.** History is per-batch, no agent filter; agent page has no month filter. | Add an agent + month filter to PayoutHistory (it already joins payees/agentRows). ONE page answers "agent Y, month M, ฿net". This is the single highest-value UX add. |
| C2 | CONFUSING | AgentPayoutDetail.vue (:112,:168) vs CommissionPayoutDetail.vue (:418) | **Gross vs net for the same payment.** Pay button shows "ทำจ่ายค่าคอม ฿{gross}", batch detail then shows ยอดโอน = net (after 3% WHT) for the same agent. | Show net on the pay button: "โอน ฿{net} (ค่าคอม ฿{gross} − หัก 3% ฿{wht})". One consistent number across both pages. |
| C3 | CONFUSING | CommissionPayouts path vs AgentPayoutDetail path | **Two pay paths, different governance.** Single-agent path auto-approves+pays in 2 clicks, bypassing the approve step the batch path enforces. No maker-checker in either UI (backend enforces approver≠creator, but the fast path self-approves). | Keep the 2-click fast path but surface the maker-checker: if `payouts.self_approve` is off, the fast path must route to an "awaiting approval" state, not auto-pay. Make the governance identical regardless of entry point. |
| C4 | CONFUSING | CommissionPayoutDetail.vue (:343 vs :376) | **"จ่ายทั้งหมด" button contradicts the banner** that says pay per-agent (separate transfers). Two pay semantics live on one APPROVED batch. | Pick one. For a bank-transfer-per-agent reality, drop "จ่ายทั้งหมด" and keep per-agent "จ่าย" + a "จ่ายที่เหลือทั้งหมด" convenience that still writes one transfer-ref per agent. |
| C5 | CONFUSING | StatementPasteModal.vue (:72,:179) | **Two-phase receive is not signposted.** "บันทึกยอดตามบริษัท" only runs `bulkReview` (sets statement amount) — it does NOT receive money, but reads as "done". | Rename the button "บันทึกยอด (ยังไม่รับเงิน)" and show a next-step chip "➡ ไปยืนยันรับเงิน (N รายการ)". |
| C6 | CONFUSING | AdminAgentCommissionDetail.vue / AgentViewPage ค่าคอม | **Rate is a half-black-box.** Ledger shows `base × rate = amount` but NOT which tier (BLUE/YELLOW/RED) or rank-cell drove `rate`. The data exists — `commission_ledgers.tier_id` + `rank_id_at_accrual` are 100% populated (80/80 verified). | Surface the stored `tier_id`+`rank_id_at_accrual` as a chip per ledger row ("RED · Lv4 · 4%") linking to the tier matrix cell. Zero new computation — just display columns already in the DB. |
| C7 | CONFUSING | RebateReconciliation.vue (:91-135) | **Entire rebate UI is in English** (InH/OV/AG/calc/actual/Δ/Prev/Next) for a Thai office-staff audience. | Localize: InH→ในบ้าน/บริษัท, OV→ค่าแนะนำ, AG→ตัวแทน, calc→คำนวณ, actual→จริง, Δ→ส่วนต่าง. |
| C8 | CONFUSING | AgentListV2.vue (:39,:187) + AgentsSubnav.vue (:17) | **"รออนุมัติ 12" conflates 0 agents + 12 promotions** under one label (verified: 0 pending agents, 12 pending rank_promotions). Operator reads it as "12 new agents". | Split the chip: "รออนุมัติ: ตัวแทน 0 · เลื่อนระดับ 12", or two separate badges. |
| C9 | INEFFICIENT | CommissionPayoutDetail.vue (:390-397) | **VAT invisible in the money table.** Columns show ค่าคอม/หัก3%/ยอดโอน but no VAT, though `vat_amount`/`vat_expected_net` exist and net may include it → row math (ค่าคอม−หัก3%) won't reconcile to ยอดโอน. | Add a VAT column (or an expandable "+VAT ฿X" under the net) so the row arithmetic visibly reconciles. |
| C10 | CONFUSING | CommissionPayoutDetail.vue — `GENERATED` state | **`GENERATED` ("สร้างเอกสารแล้ว") is a labelled status with no transition button** — `generateAll()` only downloads a ZIP, never changes status; yet `canApprove` includes GENERATED. Dead/ghost state in the machine. | Either wire the PDF-generate action to set GENERATED, or drop GENERATED from the UI label set and go DRAFT→APPROVED→PAID (simpler = better). |

---

## (D) BUGS / CONFLICTS (with DB proof)

| # | SEVERITY | WHERE | WHAT + PROOF | FIX |
|---|---|---|---|---|
| D1 | **BUG (tax correctness)** | `WhtReportService.php:37` (reads `commission_payout_batch_agents`) vs `CommissionPayoutController::whtReport` :582 (reads `commission_payout_payees`) | **Two WHT reports, two totals, both wrong-ish.** `/wht-report` (the accounting WhtReport.vue page, verified `whtReport.ts:30`) → batch_agents → **฿2,204.13 / 12 payees**. Payout-module PND3/PND53 export (route 177) → payees → **฿1,505.78 / 9 payees**. **Even within the same 9 v2 batches they disagree: batch_agents=฿1,536.00 vs payees=฿1,505.78 (฿30.22 gap).** And a v1 PAID batch (#36, 2026-10-05) holds ฿668.13 (batch_agents) / ฿114.95 (batch_items) that the payee report never sees. A tax filing built from either page is wrong. | Make ONE WHT authority. Consolidate onto `commission_payout_payees` (it has `cert_no`/`wht_form`/`taxable_amount` — the fields a 50-ทวิ needs) and backfill payee rows for the 1 legacy v1 PAID batch, OR explicitly union both and reconcile the ฿30.22 (agent-level vs payee-level rounding). Delete the duplicate endpoint. |
| D2 | **BUG** | `commission_receivables` (all 517 rows) | **`expected_amount = 0.00` for 100% of receivables** (verified: `SUM(expected_amount=0)=517/517`). ReceivablesTable shows "ควรได้ 0.00" everywhere (`commissionReceipts.ts:267` reads the column raw); ReconDashboardPanel hides it with a `potentialExpected` fallback (`ReconDashboardPanel.vue:46`). → **same number, two pages, two values.** Worse: the receivable rows can't even be backfilled — **0 of 517 have a policy with `comm_carrier_to_hub_amount>0`** (verified), so the receivable table is effectively disconnected from policy issuance (5,360 policies DO carry a carrier amount but have no receivable row). | Decide the receivable model: either (a) generate receivables from policy issuance so `expected_amount` is populated at creation (the right fix), or (b) if "รับค่าคอม" is not in active use, hide the module (navHidden) until wired — don't ship a page that shows ฿0 as the headline. At minimum, source the list's "ควรได้" from the same `potentialExpected` fallback the dashboard uses so the two agree. |
| D3 | CONFLICT (numbers) | AgentPayoutDetail.vue (:168 gross) vs CommissionPayoutDetail.vue (:418 net) | Same agent, same money, two pages, two numbers (gross vs net-of-WHT). See C2. | Per C2 — show net on the pay surface. |
| D4 | BUG (data/demo) | AgentRecruitment.vue (:82-94) | **Hardcoded fabricated "recent click log"** — 5 invented rows (`'2026-06-05 11:42' Facebook Bangkok converted:true` …), sliced by `clicks`, rendered as a real activity feed. Comment literally says `// Demo:`. An operator reads fake geo/source data as real. | Remove the demo array; either wire to real click events on `recruitment_links` or hide the "recent clicks" panel. |
| D5 | CONFUSING-UX / inconsistency | AgentApprovals.vue (:50), CommissionPayoutDetail.vue (:270) | **`window.prompt`/native `confirm()` for destructive actions** (agent-reject reason; batch cancel) — inconsistent with the styled-modal pattern used everywhere else, and fragile. | Replace with the inline-panel pattern already used for promotion reject. |
| D6 | NOTE (not a bug) | soft-deleted policies | **No orphaned commission** on soft-deleted policies — verified 0 rows across batch_items / receivables / ledgers. The prior rider/benef orphan fixes held on this surface. | None — recorded as negative evidence. |

---

## (E) Top suggestions, ranked by impact ÷ effort

1. **Fix the WHT double-source (D1).** HIGH impact (tax-filing correctness), LOW-MED effort. One authority table, backfill the 1 legacy batch, delete the duplicate `/wht-report` endpoint or make it call the same service. This is the only item that is a genuine *correctness/compliance* defect — do it first.
2. **Add agent+month filter to PayoutHistory (C1).** HIGH impact (the single most-asked operator question "what did we pay agent Y"), LOW effort — the joins already exist.
3. **Show NET (not gross) on the pay button, with the WHT breakdown inline (C2/D3/C9).** HIGH impact (removes the scariest "the number changed after I paid" confusion), LOW effort.
4. **Decide the receivable model (D2).** HIGH impact (either make "รับค่าคอม" real or hide it), MED effort. Today it is a ฿0 shell that contradicts its own dashboard. Simplest interim: hide the module via `navHidden` until policy-issuance wiring exists.
5. **Unify the two pay paths' governance + drop "จ่ายทั้งหมด"/GENERATED ghost state (C3/C4/C10).** MED impact, LOW effort — collapses the payout UX to one intuitive path: pick agent(s) → review net → approve (by someone else, unless self_approve) → pay. Simplest is best.
6. **Surface tier/rank chip on ledger rows (C6).** MED impact (makes "why this %" answerable), TRIVIAL effort — the data (`tier_id`, `rank_id_at_accrual`) is already 100% populated.
7. **Portal: rank-progress + my-policies list + downline override rollup (B1/B2/B3).** MED impact for agents, LOW-MED effort — all reuse existing logic (board, PolicyResource, ledger group-by).
8. **Localize the Rebate page + split the "รออนุมัติ" chip + remove demo click data (C7/C8/D4).** LOW effort polish that removes three "this looks unfinished / wrong" signals.

### The single dashboard an operator wants first
One "เงินค่าคอม" page with four clearly-labelled tiles sourced from one query each:
`ควรได้จากบริษัท (receivable)` · `รับจากบริษัทแล้ว (received)` · `ต้องจ่ายตัวแทน (payable = unsettled ledger)` · `จ่ายตัวแทนแล้ว (paid = settled ledger / payees)`.
ReconDashboardPanel already computes all four — promote it to the module landing page instead of burying it in a "สรุปผล" tab.

### The single number an AGENT wants first
"เดือนนี้คุณได้ ฿X (โอนแล้ว ฿Y · รอจ่าย ฿Z)" — `earnings.summary` already has these; just lead with them.

### Jargon to kill (lay-user confusion)
`ค่าคอม` (commission) vs `รับค่าคอม` (receive-from-carrier) vs `ทำจ่ายค่าคอม` (pay-to-agent) are three different directions of money under one root word. Rename the menu items by *direction*: "รับจากบริษัท", "จ่ายให้ตัวแทน", "ประวัติจ่าย". Plus the English InH/OV/AG on the Rebate page (C7).

---
## FIXES APPLIED (2026-12-03) — D1, D4, C2, C6, C7, C8
- **D1 FIXED** (WhtReportService.php): the accounting WHT report now reads the WHT/net from
  commission_payout_payees (the tax-correct base — WHT on taxable, VAT excluded, w/ cert_no) via a
  LEFT JOIN, falling back to batch_agents only for legacy v1 PAID batches without payees (batch 36).
  So /wht-report and the official PND3/PND53 export now use the SAME authority for every v2 batch.
  VERIFIED: v2 batches now use payee WHT (182.24 not 195.00, etc.); report total 2,173.91 reconciles
  row-by-row. Payee uniqueness per (batch,agent) confirmed = 1 (no fan-out).
  NOTE (pre-existing, not in scope): a CANCELLED batch (#34) still has paid=1 agent rows counted by the
  report — flagged D1b for a separate decision (should cancelled-batch WHT be excluded?).
- **D4 FIXED** (AgentRecruitment.vue): removed the hardcoded fake "recent click log" (invented
  Facebook/Bangkok rows). Returns empty until real click-event tracking exists → honest "ยังไม่มีการคลิก".
- **C2 FIXED** (CommissionPayoutService + AgentPayoutDetail.vue): agentDetail totals now include whtAmount +
  net (via payeeAmounts); the pay button shows "โอน ฿net (ค่าคอม ฿gross − หัก 3% ฿wht)" instead of the
  gross the operator won't actually transfer.
- **C6 FIXED** (AgentCommissionController + AgentViewPage.vue): the ledger table now shows base × rate% and a
  tier/rank chip (tier_name · LvN) per row — the "why this %" is answerable from data already stamped on
  every ledger row.
- **C7 FIXED** (RebateReconciliation.vue): localized the whole page to Thai (InH→ในบ้าน, OV→ค่าแนะนำ,
  AG→ตัวแทน, calc/actual/Δ, Prev/Next, KPI cards, subtitle).
- **C8 FIXED** (AgentListV2.vue): the single "รออนุมัติ N" chip split into two — "ตัวแทนรออนุมัติ N" +
  "เลื่อนระดับรออนุมัติ N" — so 0 agents + 12 promotions no longer reads as 12 new agents.

## Still open (not this batch)
- C1 (agent+month filter on ประวัติการจ่าย), D2 (receivables shell), C3/C4/C10 (payout governance + ghost
  states), B1-B5 (agent self-service), C5/C9 (receive signposting, VAT column), D1b (cancelled-batch WHT).
