# Payment-Recording UX Audit

**Operator complaint:** "การบันทึกการชำระเงินตอนนี้ใช้ยากมาก" (recording payments is very hard to use).
**Goal:** simplest + most intuitive flow for an average Thai insurance clerk. Speed and low error rate first.

**Scope of files audited**
- `frontend/src/pages/policies/PolicyPaymentModal.vue` (758 lines) — the record-payment modal
- `frontend/src/pages/policies/PolicyPaymentPanel.vue` (329 lines) — payment panel on a policy
- `frontend/src/pages/policies/CollectionDetail.vue` (266 lines) — collections flow (reuses the same modal)
- `frontend/src/utils/paymentTypes.ts`, `frontend/src/utils/installmentCalc.ts`, `frontend/src/utils/premiumBreakdown.ts`
- `backend/app/Http/Controllers/Api/PolicyPaymentController.php`
- `backend/app/Services/Policy/PolicyPaymentService.php`, `PremiumDue.php`, `InstallmentSchedule.php`

**One-line verdict:** the modal is a *premium-engineering tool* (tax formula, installment calculator, payee, pay-mode, adjustment, per-row breakdown) wearing the clothes of a *"the customer paid, write it down"* task. For 90% of real recordings the operator should press one button. Today they face 8–14 fields.

---

## 1. Current flow walkthrough (step by step, per mode)

### Where the panel lives
`PolicyPaymentPanel.vue` is mounted **only inside `PolicyApplicationWizard.vue`** (`frontend/src/pages/policies/PolicyApplicationWizard.vue:3205`), the 3000-line create/edit policy wizard. There is **no standalone "policy detail → payments" page.** To record a payment the operator opens the whole policy in the wizard, scrolls to the panel. The panel's props (`expected`, `installmentMode`, `installmentCount`, `mainPremium`, `compulsoryPremium`) all come from the live wizard form (`PolicyApplicationWizard.vue:3208-3215`), i.e. from whatever is currently typed, not necessarily the saved policy.

The same `PolicyPaymentModal` is reused from the Collections detail page (`CollectionDetail.vue:234-243`). So the collections "บันทึกการชำระเงิน" button opens the **identical heavy modal** — collections gets no simpler path.

### Entry
Operator clicks **"บันทึกการชำระเงิน"** (`PolicyPaymentPanel.vue:178`). If no draft policy exists yet, the panel silently calls `ensureDraft()` first (`PolicyPaymentPanel.vue:103-111`) — otherwise it opens the modal.

### The modal has FIVE stacked sections, always rendered (PolicyPaymentModal.vue)
1. **"1. ชำระให้"** — payee radio: `ชำระให้ InsureHub` vs `ชำระให้บริษัทประกัน · <carrier>` (`:437-454`). A help paragraph appears when carrier is chosen (`:451-453`).
2. **"2. รูปแบบการชำระ"** — 5 pay-mode buttons: `จ่ายเต็ม / จ่ายหักคอมมิสชั่น / จ่ายมีส่วนลด / แบ่งชำระ / ผ่อน` (`PAY_MODES` `:334-340`, rendered `:459-463`).
3. **Three summary tiles** — เบี้ยที่ต้องชำระ / ชำระแล้ว / ยอดค้างชำระ (`:467-484`) + "บันทึกไว้ก่อนหน้านี้แล้ว" line (`:485-487`).
4. **Tax breakdown strip** — เบี้ยสุทธิ / อากรแสตมป์ / ภาษีมูลค่าเพิ่ม / รวมเบี้ย (`:489-496`), plus (for adjustment modes) a violet adjustment box (`:498-515`), plus a **"สูตรถอดภาษี" formula picker สูตร1–4** with a cryptic legend (`:517-529`).
5. **The actual entry area** — differs by mode (below).

### Annual / single (จ่ายครั้งเดียว)
`payMode = 'full'`. One card (`:588-635`) with **4 primary + 2 secondary fields**:
- เงินที่ได้รับจริง (บาท) — prefilled to the outstanding amount via `prefillAmount()` (`:259-263`)
- วันที่ชำระ — prefilled to today (`todayStr()` `:126-130`)
- ช่องทาง — select โอนเงิน/บัตรเครดิต/เงินสด (`:602-607`)
- สลิป / หลักฐาน — file attach (`:608-618`)
- เลขอ้างอิง / เลขที่สลิป (`:619-623`)
- หมายเหตุ (`:624-628`)
Then a per-row tax breakdown line appears once an amount is typed (`:630-634`).
Click **บันทึก** (`:750-753`). **Clicks to record a simple full payment: open → (amount prefilled) → บันทึก = 2 clicks IF they trust the defaults; but they must visually parse 5 sections to confirm nothing else needs touching.**

### Installment (ผ่อน) and แบ่งชำระ (split)
`payMode = 'installment' | 'split'` → `isInstallment` true (`:332`). Extra panel appears:
- **"คำนวณงวดผ่อน (ตามสูตร Insurehub)"** calculator box (`:531-574`): Mode A/B/C select, จำนวนงวด (2–10), เบี้ยหลัก (readonly), พ.ร.บ. (งวดแรก), plus a 7-field computed preview (งวด1 / งวด2–N / Fee ลูกค้า / ดอกเบี้ยลูกค้า / รวมลูกค้าจ่าย / Fee ตัวแทนรับภาระ / ดอกเบี้ยตัวแทนรับภาระ) `:563-571`.
- **A per-งวด list** (`:637-717`). **Each unpaid งวด row is a 6-field fieldset**: ยอดที่ต้องชำระ / เงินที่ได้รับจริง / วันที่ชำระ / ช่องทาง / สลิป / หมายเหตุ (`:671-710`), plus its own tax breakdown line (`:711-715`), plus a per-row status chip (ครบ/เกิน/ขาด/ยังไม่จ่าย `:649-665`).
- Footer summary: รวมยอดที่ต้องชำระ (แผน) vs ยอดเต็ม (`:721-732`) + the instruction "กรอกเฉพาะงวดที่ลูกค้าจ่ายแล้ว — งวดที่ยังไม่จ่ายเว้นว่างไว้ได้" (`:733-735`).

So to record **one** installment payment on a 12-งวด plan the operator sees 12 rows × 6 fields = a wall of ~72 inputs, and must find the right งวด, type the amount into "เงินที่ได้รับจริง" while leaving "ยอดที่ต้องชำระ" alone, pick a channel, and leave the other 11 rows blank. **This is the single worst part of the UX.**

### รายเดือน (monthly policies)
Monthly is modelled as a many-งวด installment plan: `premiumMode = 'monthly'` auto-sets 12 งวด (`PolicyApplicationWizard.vue:971-978`). So monthly recording inherits the exact installment wall above, just with 12 rows.

---

## 2. Pain points (ranked)

**P1 — No one-click "mark this งวด paid". Recording an installment payment means hand-entering into a 6-field row and finding the right งวด among N.**
`PolicyPaymentModal.vue:637-717`. There is no "pay this due" shortcut anywhere — not in the modal, not in the collections schedule table (`CollectionDetail.vue:186-205` only offers "ทวงงวดนี้", no "ชำระงวดนี้"). The operator's by-far most common action (customer paid งวด 3 the normal amount today) has no fast path. **Backend already supports it** — see §4: an unlinked payment auto-fills the oldest due งวด (`InstallmentSchedule.php:197-231`), so a one-field quick-pay needs no backend change.

**P2 — The modal always shows premium-engineering controls that clerks shouldn't touch: the tax-formula picker and the installment calculator.**
- "สูตรถอดภาษี สูตร1/2/3/4" (`:517-529`) with legend "สูตร1=อากร0.4%+VAT7% · สูตร2=VAT7% · สูตร3=อากร20 · สูตร4=อากร150". A clerk recording cash has no idea which formula to pick; it is auto-inferred (`inferFormula()` `:44-52`) yet still shown as a prominent editable control. Risk: they change it and silently corrupt the tax split.
- "คำนวณงวดผ่อน (ตามสูตร Insurehub)" with Mode A/B/C, Fee, ดอกเบี้ย, agent-cost rows (`:531-571`). This is a *plan-design* decision that belongs at policy-setup time, not at "customer handed me money" time. It re-appears on every installment recording even though `scheduleApplied` locks it after the first payment (`:533-535`).

**P3 — Payee + pay-mode are presented as mandatory upfront choices with overlapping/confusing meaning.**
- Payee radio (`:437-454`) and the 5 pay-modes (`:459-463`) are two separate decisions, but `แบ่งชำระ` auto-forces payee=carrier and `ผ่อน` forces payee=insurehub (`:287-288`), so the two controls are partly redundant and partly contradictory. "จ่ายหักคอมมิสชั่น" and "จ่ายมีส่วนลด" are *accounting* variants, not "how the customer paid" — mixing them into the same button row as "จ่ายเต็ม/ผ่อน/แบ่งชำระ" overloads the concept. Clerk must understand InsureHub-fronting vs carrier-direct credit semantics (documented only in `paymentTypes.ts:4-9`) to choose correctly.

**P4 — Too many fields for the 90% case; defaults are good but buried.**
Full-payment card has 6 fields (`:588-628`) when amount+date+channel are enough. The amount is auto-prefilled (`:259-263`) and date defaults to today (`:132-134`) — but these smart defaults are invisible behind the field wall, so operators still read and re-confirm every box.

**P5 — Two tiny field-label distinctions carry big consequences and are easy to swap.**
In each installment row, "ยอดที่ต้องชำระ" (editable, `:672-676`) sits immediately left of "เงินที่ได้รับจริง" (`:677-681`). Both are number inputs with near-identical styling. Typing the received amount into the wrong box changes the plan instead of recording a payment. Only when `scheduleApplied` is "ยอดที่ต้องชำระ" readonly (`:674`) — before the first payment it is freely editable.

**P6 — No dedicated place to record a payment; it is locked inside the edit wizard.**
Because the panel only lives in `PolicyApplicationWizard.vue`, recording a payment = loading the full policy editor. There is no lightweight "go to policy → record payment" route. Collections has its own button but it still opens the full modal.

**P7 — Reference/note/slip clutter every row even though they're optional.**
Slip, reference, note fields (`:608-628`, `:694-709`) are shown with equal visual weight to amount/date. For the common "เงินสดหน้าร้าน" case none are used.

**P8 — The modal is 4xl-wide, 90vh-tall, scroll-heavy.** `:423`. On a laptop the save button and the งวด rows aren't visible together, so the operator scrolls up/down to cross-check the summary vs the row they're editing.

---

## 3. Bugs / inconsistencies

**B1 (medium) — `expected`/plan props come from the live wizard form, not the saved policy.** `PolicyApplicationWizard.vue:3208-3215` bind `:main-premium="Number(form.mainPremium)"`, `:installment-count`, `:installment-mode` to the in-memory form. If the operator edited a premium figure but did NOT save, the payment modal computes `expectedAmount`/installment rows from the unsaved number. `dueTotal` in the modal (`PolicyPaymentModal.vue:91-98`) prefers `summary.due` (server) when > 0, which mitigates it for existing policies, but the installment schedule rows and the calculator preview use the form props (`props.mainPremium`, `props.installmentCount`), so a mismatch between displayed plan and saved plan is possible.

**B2 (low) — Tax-formula picker is editable but has no effect the operator can see, and can desync from the carrier's real tax treatment.** `inferFormula()` (`:44-52`) guesses from duty/vat; the operator can override to any of 4 formulas. The chosen formula drives `netAmount/dutyAmount/vatAmount` sent to the server (`:398-400`) and stored, but there is no validation that it matches the policy's actual tax basis. Wrong pick = wrong stored tax decomposition, silently.

**B3 (low) — Duplicate-guard window is only 10 minutes and keyed on date+amount+installment.** `PolicyPaymentService.php:225-234`. Two identical real payments (same งวด, same amount, same day) recorded >10 min apart will NOT trigger the duplicate warning; two recorded within 10 min force a confirm even when legitimately split. The guard is date+amount based, so a genuine second payment of a different amount on the same งวด isn't flagged.

**B4 (low) — Modal `PAY_METHODS` offers only 3 channels (transfer/credit_card/cash) `:106-110`, but the backend accepts 7** (`bankTransfer,creditCard,cash,cheque,directDebit,transfer,credit_card` — `PolicyPaymentController.php:72`) and the panel renders cheque/directDebit/legacyImport labels (`PolicyPaymentPanel.vue:39-46`). So a cheque or auto-debit payment **cannot be recorded through the UI**, only displayed if it came from import.

**B5 (cosmetic/consistency) — Method label maps differ across files.** `PolicyPaymentPanel.vue:39-46` uses `bankTransfer→โอนเงิน`; `CollectionDetail.vue:37-39` uses `bankTransfer→โอน`. Minor, but two sources of truth for the same enum.

**B6 (low) — `installmentId` is only sent when `scheduleApplied` (a payment already exists); the first installment payment is sent unlinked.** `PolicyPaymentModal.vue:402` sends `installmentId` only `if (isInstallment && r.installmentId)`, and `buildInstallmentRows` only assigns `installmentId` from an existing schedule (`:205-228`). The first-ever installment payment therefore relies on the backend oldest-due fill (works — `InstallmentSchedule.php:197-231`), but a payment the operator *intended* for a specific future งวด can't be explicitly linked until the plan has been billed once. Not data-loss, but it defeats "pay งวด 5 early."

---

## 4. Redesign proposal (core deliverable)

### Design principle
Split the ONE overloaded modal into **two intents that match how a clerk thinks**:
- **"ลูกค้าจ่ายงวดนี้" (customer paid this due)** — the 95% case. One click from a visible schedule, confirm date, done.
- **"บันทึกการชำระแบบกำหนดเอง" (custom/advanced)** — the current modal, kept for adjustments, split-to-carrier, odd amounts, tax-formula overrides. Hidden behind a secondary link.

The premium-engineering controls (tax formula, installment Mode A/B/C calculator) move OUT of the day-to-day path entirely: the plan is designed at policy setup; recording a payment should never re-ask it.

### Backend reality check (good news)
The ideal one-click flow needs **no new write endpoint**. `InstallmentSchedule::reconcile` already applies an unlinked payment to the oldest DUE งวด and lands excess on the last due งวด (`InstallmentSchedule.php:197-231`). So "mark this งวด paid" = POST the existing `policies/{id}/payments` with a single row `{ amount: <งวด outstanding>, paymentDate: today, method: <default>, installmentId: <this งวด> }`. One optional change: a GET of the schedule already exists (`fetchPolicyInstallments`) and `CollectionDetail` already loads it — so the schedule UI data is in hand today.

### Proposed PANEL (schedule-first)

```
┌─ การชำระเงิน                                   [ชำระครบ 60%] ───────────┐
│  เบี้ยที่ต้องชำระ 14,000   ชำระแล้ว 8,400   ค้าง 5,600                   │
│                                                                         │
│  ตารางงวด (ผ่อน 12 งวด · รายเดือน)                                      │
│  ┌──────┬──────────┬───────────┬──────────┬──────────────────────────┐ │
│  │ งวด  │ ครบกำหนด │  จำนวน    │ สถานะ    │                          │ │
│  ├──────┼──────────┼───────────┼──────────┼──────────────────────────┤ │
│  │ 1/12 │ 01/01    │  1,400    │ ✅ ชำระ  │                          │ │
│  │ 2/12 │ 01/02    │  1,400    │ ✅ ชำระ  │                          │ │
│  │ 3/12 │ 01/03    │  1,400    │ ⏰ ถึงแล้ว│ [ ✔ บันทึกชำระงวดนี้ ]   │ │ ← one click
│  │ 4/12 │ 01/04    │  1,400    │ รอชำระ   │ [ ✔ บันทึกชำระงวดนี้ ]   │ │
│  └──────┴──────────┴───────────┴──────────┴──────────────────────────┘ │
│                                                                         │
│  [ + บันทึกแบบกำหนดเอง ]   ← opens the advanced modal (today's modal)    │
└─────────────────────────────────────────────────────────────────────────┘
```

For annual/single policies the panel shows ONE row (the whole premium) with the same "✔ บันทึกชำระ" button.

### Proposed QUICK-PAY confirm (the one-click path)

```
┌─ บันทึกชำระ งวดที่ 3/12 ───────────────┐
│  จำนวน    [ 1,400.00 ]  ← prefilled     │
│  วันที่    [ 03/12/2026 ] ← today       │
│  ช่องทาง  (โอนเงิน) ▾   ← last-used/def │
│  แนบสลิป  [ไม่บังคับ]                   │
│                                         │
│         [ ยกเลิก ]   [ ✔ บันทึก ]       │
└─────────────────────────────────────────┘
```

Three visible fields, all prefilled; the clerk usually just presses บันทึก. Payee defaults to the policy's kind (ผ่อน→InsureHub, แบ่งชำระ→carrier) silently; tax formula auto-inferred and not shown; pay-mode = full implicitly.

### Proposed ANNUAL quick form (2–3 fields)

```
┌─ บันทึกชำระเบี้ย ───────────────────────┐
│  จำนวน [ 12,000.00 ]   วันที่ [ วันนี้ ] │
│  ช่องทาง (โอนเงิน) ▾   แนบสลิป (ไม่บังคับ)│
│          [ ✔ บันทึก ]                   │
└─────────────────────────────────────────┘
```

### Before / after field counts

| Scenario | Fields today | Clicks today | Fields proposed | Clicks proposed |
|---|---|---|---|---|
| Annual full payment | 6 fields + 2 sections (payee, mode) to read + tax-formula picker | parse 5 sections → บันทึก | 2–3 (amount, date, channel — all prefilled) | open → บันทึก (2) |
| Pay one installment งวด | ~72 inputs on screen (12 rows × 6) + calculator (4) + formula (1) | find งวด → type into right box → บันทึก | 1 field to confirm (amount prefilled) | "ชำระงวดนี้" → บันทึก (2) |
| Carrier-direct / discount / commission-deduct | same heavy modal | same | unchanged — kept in "กำหนดเอง" advanced modal | unchanged |

### Advanced modal — keep, but trim for everyone
Even the advanced modal should: (a) hide the tax-formula picker behind a "ปรับสูตรภาษี" disclosure (default collapsed, `:517-529`); (b) hide the installment calculator once `scheduleApplied` (it already locks — just collapse it, `:531-535`); (c) collapse reference/note/slip under "เพิ่มรายละเอียด (ไม่บังคับ)" per row; (d) make "ยอดที่ต้องชำระ" visually distinct from "เงินที่ได้รับจริง" (different label color / grouping) to kill P5.

---

## 5. Scope / phasing (ranked by impact ÷ effort)

### Quick wins (small edits, high impact — do first)
1. **[P1, highest ROI] Add "✔ บันทึกชำระงวดนี้" to the Collections schedule table** (`CollectionDetail.vue:186-205` already renders every งวด with amount/due/status; add a button next to "ทวงงวดนี้"). It opens a 3-field confirm prefilled from the งวด and POSTs the existing endpoint with `installmentId`. **No backend change** (reconcile handles it). Highest-frequency action, smallest change.
2. **[P2] Collapse the tax-formula picker behind a disclosure** and hide the installment calculator once `scheduleApplied` in `PolicyPaymentModal.vue` (`:517-574`). Pure template/`v-if` change.
3. **[P4] Shrink the full-payment card to amount/date/channel by default**, with reference/note/slip under "เพิ่มรายละเอียด" (`:588-628`). Template-only.
4. **[B4] Add cheque / directDebit to `PAY_METHODS`** (`:106-110`) so those payments are recordable. One-line array edit (labels already exist in the panel).
5. **[B5] Unify the method-label map** into one shared constant imported by panel + collection detail.

### Medium (new component, still uses existing API)
6. **Build the schedule-first panel + QuickPayDialog component** and mount it on a lightweight "policy → payments" view AND inside the wizard (replace the raw `PolicyPaymentPanel` list). Reuses `fetchPolicyInstallments` + `createPolicyPayments`. Moves the advanced modal to a "+ บันทึกแบบกำหนดเอง" link. This is the real fix for P1/P3/P6.
7. **[P5] Rework installment-row layout** so "ยอดที่ต้องชำระ" and "เงินที่ได้รับจริง" can't be confused (group, colour, or make ยอดที่ต้องชำระ always readonly in the advanced modal — it's plan data). `:671-681`.

### Larger refactors (optional, lower urgency)
8. **Extract a dedicated Policy → Payments route** so recording never requires loading the 3000-line wizard (fixes P6, fixes B1 by sourcing props from the saved policy via the summary API instead of the live form).
9. **[B6] Let the operator explicitly target a future งวด** in quick-pay (pass `installmentId` even on first payment). Backend already honours explicit links (`InstallmentSchedule.php:202-208`).
10. **Remember last-used channel per operator** as the default so the channel field needs no touch in the common case.

**Recommended first move:** item 1 (one-click "บันทึกชำระงวดนี้" in Collections) — it directly answers the operator's complaint, is a template-level change on an existing page, and needs zero backend work.
