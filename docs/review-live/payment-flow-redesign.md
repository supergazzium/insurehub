# Payment-Flow Redesign — Two Clear Actions: Set-Up-Plan vs Record-Payment

**Status:** Planning only. No code changes in this document.
**Date:** 2026-12-03
**Spine of this redesign (the operator's core ask, verbatim, translated):**
> "The record-payment modal does not let me CREATE a payment plan — it only lets me record a payment. I want to SEPARATE creating the payment plan from recording the payment, into two clear buttons."

Everything below hangs off that one sentence. The four surrounding complaints —
(1) modal too big/complex, (2) flow scattered, (3) too many/confusing steps,
(4) no overview — are all symptoms of the **plan-setup controls and the
money-recording controls living in one overloaded modal**. Split them and the
other four problems collapse.

---

## 0. TL;DR

Two buttons, two jobs, one hub:

| Button (Thai) | Job | Writes | Never touches |
|---|---|---|---|
| **⚙️ สร้าง/แก้ไขแผนการชำระเงิน** | set the plan *shape* — how the premium is divided and to whom | policy columns `premium_mode` / `installment_term` / `installment_mode` / `type_of_paid` (via section PATCH); no money row | no `policy_payments`, no commission pipeline |
| **💳 บันทึกการชำระเงิน** | record money actually received against the plan | one or more `policy_payments` rows (via POST payments) | never changes `installment_mode` / term / frequency / payee of the policy |

Both live in **one authoritative payment hub** — the same section rendered in
the wizard edit page today, promoted to a standalone route
`/policies/:id/payments` so recording never needs the 3000-line wizard. The hub
shows the whole picture at a glance (status chip, เบี้ย/ชำระแล้ว/ค้าง, the two
buttons, the งวด schedule with per-งวด one-click pay, and a payment+reminder
timeline). The big modal's plan-setup controls (payee radio, A/B/C calculator,
tax-formula picker) **move out** into the plan dialog, leaving the record action
lean (amount / date / channel).

**Phase 1 is frontend-only** — every field the plan dialog sets is already
whitelisted by the existing section PATCH, and the lean record POST already
exists. No new or changed backend endpoint is required in Phase 1.

---

## 1. Reconciliation with the two existing docs (what's shipped, what still applies, what this supersedes)

This doc does not re-derive the A/B/C math, the plan dimensions, or the pain-point
catalogue — those live in the two prior docs. It consumes them.

### `docs/review-live/payment-ux-audit.md` — the pain-point + quick-win audit

**Already shipped since that audit (verified in current code, do not re-plan):**

- **P1 one-click per-งวด pay** — shipped in BOTH surfaces. `CollectionDetail.vue`
  has "✔ บันทึกชำระ" per งวด (`CollectionDetail.vue:253-256`) opening a 3-field
  quick-pay dialog (`CollectionDetail.vue:329-366`); `PolicyPaymentPanel.vue`
  gained the same inline schedule table (`PolicyPaymentPanel.vue:272-311`) and
  quick-pay dialog (`PolicyPaymentPanel.vue:421-457`), POSTing with the งวด's
  `installmentId` (`PolicyPaymentPanel.vue:146-156`). The audit's "recommended
  first move" is **done**.
- **P2 collapse tax-formula + calculator** — shipped. Both are now behind a
  "ปรับขั้นสูง (สูตรภาษี / แผนผ่อน)" toggle, collapsed by default
  (`PolicyPaymentModal.vue:536-555` formula; `:557-600` calculator;
  `showAdvanced = ref(false)` `:84`).
- **P4 shrink the full-payment card** — shipped. Full-payment card is
  amount/date/channel, with slip/reference/note under "เพิ่มรายละเอียด"
  (`PolicyPaymentModal.vue:614-663`, `showFullDetails` `:85`).
- **B4 cheque / directDebit channels** — shipped. `PAY_METHODS` now lists
  transfer/credit_card/cash/**cheque**/**directDebit** (`PolicyPaymentModal.vue:112-118`).
- **B5 method-label unification** — shipped. Both panel and collection detail now
  import `paymentMethodLabel` from `utils/paymentTypes`
  (`PolicyPaymentPanel.vue:3`, `CollectionDetail.vue:14`).

**Still open from that audit, addressed here:** P3 (payee + pay-mode confusing
upfront choices), P5 (ยอดที่ต้องชำระ vs เงินที่ได้รับจริง confusable), P6 (no
dedicated place — locked inside the wizard), P8 (4xl modal scroll-heavy), and
B1 (panel props bind to the live wizard form, not the saved policy). This doc's
two-action split + standalone hub is the structural fix the audit stopped short
of (its items 6 and 8 were "medium / larger refactors").

### `docs/review-live/installment-plan-redesign.md` — the dedicated plan dialog

That doc designed exactly the "สร้าง/แก้ไขแผนการผ่อน" dialog that the operator's
new ask now confirms they want. **This doc adopts it wholesale as the "create
plan" button** and does not redesign it. What that doc specified still applies in
full:

- the four plan dimensions D1–D4 (payee/credit model, A/B/C interest-fee mode,
  count/frequency, who-bears-the-cost);
- the guided single-modal dialog with the live งวด preview
  (`installment-plan-redesign.md` §3.2);
- the field map on save (§3.3) and the **no-new-endpoint** section-PATCH plumbing
  (§5);
- the paid-plan UI guard mirroring `scheduleApplied` (§5).

**What this doc adds on top of that doc:** it is broader. The plan-redesign doc
covered *installment* plans only ("สร้าง/แก้ไขแผนการผ่อน"). The operator's ask is
about the **payment plan in general** ("แผนการชำระเงิน"), which includes the
annual/single case (frequency รายปี/จ่ายครั้งเดียว — a one-payment "plan"). This
doc therefore:
1. generalises the button label to **"สร้าง/แก้ไขแผนการชำระเงิน"** (covers
   annual + installment), while the dialog body is the installment-plan dialog
   when term ≥ 2;
2. pairs it with the explicit second button and a **lean** record modal (the
   plan-redesign doc only moved D2 out of the modal; this doc moves D1 payee and
   the A/B/C calculator out too);
3. wraps both in the standalone **payment hub / route** (P6, B1).

**This doc supersedes** nothing in the two prior docs — it is the umbrella that
sequences them. Where the plan-redesign doc said "keep the create-form A/B/C
`<select>` as a read-only chip", that still holds.

---

## 2. The two-action model (precise boundary)

### 2.1 Action A — "สร้าง/แก้ไขแผนการชำระเงิน" (set up the plan, NO money)

**What it is:** the installment-plan dialog from `installment-plan-redesign.md`,
with an annual/single short-path. It answers the three operator questions on one
screen: ผ่อนไปที่ใคร (payee/credit model) · คิดดอกแบบไหน (A/B/C) · กี่งวด/ความถี่
(frequency + count).

**What it writes** — via `patchPolicySection(policyId, 'payment', {...})`:

| Dialog control | Column written | Whitelist evidence |
|---|---|---|
| ผ่อนไปที่ใคร | `type_of_paid` (`installment` \| `split`) | `PolicyController.php:651`, rule `:721` |
| คิดดอก/ค่าธรรมเนียม | `installment_mode` (`A`/`B`/`C`) | `PolicyController.php:655`, rule `:725` (`in:A,B,C`) |
| ความถี่ | `premium_mode` (`monthly`/`quarterly`/`semiannual`/`annual`/`single`) | `PolicyController.php:660`, rule `:730` |
| จำนวนงวด | `installment_term` (0–120) | `PolicyController.php:654`, rule `:724` |
| พ.ร.บ. (motor) | `compulsory_premium` | premium section `PolicyController.php:709` (send via premium section or draft PATCH) |

It does **not** create any `policy_payments` row and does **not** send
`installmentMode` on a payment POST, so it never triggers the commission pipeline
(see §6). The schedule rebuild happens automatically: changing any `PLAN_COLUMNS`
(`InstallmentSchedule.php:42-45`) re-plans the งวด via the policy observer →
`InstallmentSchedule::sync()`.

**When it appears / stays editable:** always available in the hub header (like
the current pay button, it calls `ensureDraft()` first so a plan can be set on a
not-yet-saved policy — `PolicyPaymentPanel.vue:104-108`). **It locks once money
is applied.** Confirmed guard: `InstallmentSchedule::sync()` computes
`$applied = Σ amount_paid > 0 OR any PolicyPayment linked to a งวด` and, if true,
returns `false` without deleting/replanning
(`InstallmentSchedule.php:142-147`). But `sync()` only guards the *schedule rows*
— the policy *columns* would still change and desync from the frozen schedule.
**Therefore the dialog must also guard at the UI layer**, disabling the controls
and showing the ⚠ banner when the loaded schedule has any paid งวด
(`scheduleApplied = schedule.some(i => i.amountPaid > 0)` —
`PolicyPaymentModal.vue:211`). This mirrors the modal's existing lock
(`PolicyPaymentModal.vue:559-561`). Do not rely on the backend to reject the
column write.

### 2.2 Action B — "บันทึกการชำระเงิน" (record money, NEVER changes the plan)

**What it is:** a lean record modal (or the per-งวด quick-pay) that writes money
against the already-defined plan. The payee radio and the A/B/C calculator that
currently sit inside this modal **move out** into Action A.

**What it writes** — via POST `policies/{id}/payments`: one or more
`policy_payments` rows (amount, date, method, optional slip/reference/note,
optional `installmentId`). Crucially, in the lean path it **omits
`installmentMode`** from the payload. Evidence this keeps the plan untouched:
`PolicyPaymentService::record()` only updates `installment_mode` when
`$instMode = $data['installmentMode']` is non-null and differs
(`PolicyPaymentService.php:73-82`), and only fires `agentCost->record()` when
`$instMode !== null` (`PolicyPaymentService.php:141-149`). Omit the field → no
plan write, no commission-cost row. Payee defaults silently from the plan kind
(`split → carrier`, else `insurehub` — exactly what quick-pay already does at
`PolicyPaymentPanel.vue:146`).

### 2.3 What physically moves out of the record modal

| Control today in `PolicyPaymentModal.vue` | Moves to |
|---|---|
| "1. ชำระให้" payee radio (`:456-473`) | Action A (plan dialog, step ① ผ่อนไปที่ใคร) — becomes the plan's default payee |
| "2. รูปแบบการชำระ" `ผ่อน` / `แบ่งชำระ` buttons (`:475-484`, modes `:357-358`) | Action A — these are plan-shape decisions, not "how the customer paid" |
| "คำนวณงวดผ่อน" A/B/C calculator (`:557-600`) | Action A (plan dialog preview) |
| "ปรับขั้นสูง" tax-formula picker (`:543-555`) | stays, but only in the Action-B **advanced** path (auto-inferred otherwise) |
| `จ่ายหักคอมมิสชั่น` / `จ่ายมีส่วนลด` modes (`:355-356`) | stays in Action B **advanced** (they are money-recording accounting variants, not plan shape) |

After the move, the default Action-B modal is **just the full-payment card**:
amount / date / channel (`PolicyPaymentModal.vue:614-634`), with everything else
under "แบบกำหนดเอง / ปรับขั้นสูง". This also resolves P3 (payee/pay-mode no longer
asked at pay-time) and P8 (modal shrinks from 4xl/90vh to a small card).

---

## 3. The payment hub (fixes 'scattered' + 'no overview')

One authoritative payment section, rendered identically in the wizard edit page
**and** reachable as its own view. ASCII mockup of the redesigned header + body:

```
┌─ การชำระเงิน                                           [ ผ่อน · ชำระ 60% ] ──┐
│  แผนปัจจุบัน:  ผ่อนกับ InsureHub · 4 งวด (ราย 3 เดือน) · คิดค่าธรรมเนียม (Mode B) │  ← plan summary line (term ≥ 2)
│                                                                              │
│   เบี้ยที่ต้องชำระ ฿14,000      ชำระแล้ว ฿8,400      ยอดค้าง ฿5,600            │
│                                                                              │
│                        [ ⚙️ สร้าง/แก้ไขแผนการชำระเงิน ]  [ 💳 บันทึกการชำระเงิน ]│  ← THE TWO BUTTONS
├──────────────────────────────────────────────────────────────────────────┤
│  ตารางงวด (ผ่อน 4 งวด · ราย 3 เดือน)                                          │
│  ┌──────┬───────────┬──────────┬──────────┬───────────────────────────────┐ │
│  │ งวด  │  จำนวน    │ ชำระแล้ว │  สถานะ   │                               │ │
│  ├──────┼───────────┼──────────┼──────────┼───────────────────────────────┤ │
│  │ 1/4  │  3,290    │  3,290   │ ✅ ชำระ  │                               │ │
│  │ 2/4  │  3,000    │  3,000   │ ✅ ชำระ  │                               │ │
│  │ 3/4  │  3,000    │   —      │ ⏰ ถึงแล้ว│ [ ✔ บันทึกชำระงวดนี้ ]        │ │ ← one click
│  │ 4/4  │  3,000    │   —      │ รอชำระ   │ [ ✔ บันทึกชำระงวดนี้ ]        │ │
│  └──────┴───────────┴──────────┴──────────┴───────────────────────────────┘ │
│                                                                              │
│  ประวัติ / ไทม์ไลน์                                                           │
│   03/12  💳 รับชำระ งวด 2  ฿3,000  (โอนเงิน · บันทึกโดย สมชาย)  [ดูสลิป] [ยกเลิก]│
│   01/12  🔔 ทวง งวด 2  (โทรศัพท์)                                              │
│   01/11  💳 รับชำระ งวด 1  ฿3,290  (เงินสด)                                    │
└──────────────────────────────────────────────────────────────────────────┘
```

For an annual/single policy the schedule collapses to one row (the whole
premium) with the same "✔ บันทึกชำระ" button; the plan-summary line reads
"ชำระเต็มครั้งเดียว · รายปี".

The hub is assembled almost entirely from pieces that **already exist**: the
status chip + three summary tiles (`PolicyPaymentPanel.vue:217-262`), the inline
schedule with per-งวด quick-pay (`:272-311` + dialog `:421-457`), and the payment
history table (`:317-381`). New in the hub: the **plan-summary line** (derived
from `installment_mode` + `installment_term` + `premium_mode` + payee — the
installment-plan-redesign doc §3.1) and the **second button**. The "ไทม์ไลน์" is
a Phase-3 merge of the existing payment list + reminder list.

### 3.1 Standalone route vs embedded — RECOMMENDATION: add the route

**Recommend: extract `/policies/:id/payments` as its own route, and mount the
same hub component there and inside the wizard.**

Reasoning:

- **Fixes P6 directly.** Today the only way into the panel is the wizard; `/policies/:id`
  itself just redirects into the wizard (`router/index.ts:218` →
  `policy-edit-draft`). Recording a payment means loading the 3000-line editor.
  A standalone route makes recording a first-class, lightweight destination
  (linkable from the policy list, from Collections, from follow-ups) without the
  wizard.
- **Fixes B1 (the real correctness win).** In the wizard the panel's props bind
  to the **live form**, not the saved policy: `:main-premium="Number(form.mainPremium)"`,
  `:installment-count`, `:installment-mode`, `:frequency-label` all come from
  `form.*` (`PolicyApplicationWizard.vue:3227-3232`). If the operator edited a
  premium figure but did not save, the plan dialog preview and the record modal's
  schedule compute from the unsaved number. A standalone route sources these from
  the **saved policy** via the payments/summary API (the hub already loads
  `fetchPolicyInstallments` + `fetchPolicyPayments` — `PolicyPaymentPanel.vue:82-88`),
  eliminating the live-form coupling.
- **Keep it embedded too.** Do not remove the panel from the wizard — an operator
  mid-create still needs to record a first payment inline. The component is the
  same; only its prop source differs (saved-policy summary on the route; live
  form in the wizard). This is a one-component, two-mount arrangement.

Backend: the route is pure frontend — it reuses `GET policies/{id}/payments`
(`PolicyPaymentController::index`) and `GET policies/{id}/installments`
(`::installments`), both already in `routes/api.php`. The summary meta already
carries everything the header needs (`due`/`paid`/`outstanding`/`status`/
`installmentCount` — `PolicyPaymentController.php:124-138`).

---

## 4. The lean "record payment" flow (after plan controls move out)

Three real cases, in order of frequency:

**(a) Full / annual payment — the default.** The record modal opens as just:
```
┌─ บันทึกการชำระเงิน ─────────────────────────────┐
│  จำนวนเงิน  [ 12,000.00 ]  ← prefilled to ค้าง   │
│  วันที่ชำระ  [ 03/12/2026 ] ← วันนี้              │
│  ช่องทาง    [ โอนเงิน ▾ ]  ← last-used default   │
│  ⌄ เพิ่มรายละเอียด (สลิป / เลขอ้างอิง / หมายเหตุ) │
│             [ ยกเลิก ]   [ ✔ บันทึก ]            │
└──────────────────────────────────────────────┘
```
This is the current full-payment card (`PolicyPaymentModal.vue:614-663`) with the
payee radio, pay-mode row, summary tiles, and tax strip removed from the default
view. Amount prefilled via `prefillAmount()` (`:267-271`), date today
(`:134-138`). Payload omits `installmentMode` → plan untouched.

**(b) One งวด — the existing one-click quick-pay.** No change needed; it already
exists in both the hub panel (`PolicyPaymentPanel.vue:128-166`, dialog `:421-457`)
and Collections (`CollectionDetail.vue:88-127`, dialog `:329-366`). Three
prefilled fields (amount = งวด outstanding, date = today, channel), press บันทึก.
Payee derived from plan kind; `installmentId` sent so the backend links it to
that งวด (reconcile at `InstallmentSchedule.php:177-237`).

**(c) Edge cases behind "แบบกำหนดเอง / ปรับขั้นสูง".** Partial amount, discount
(`with_discount`), commission-deduct (`less_commission`), carrier-direct
(`payee = carrier`), tax-formula override, and multi-งวด entry stay in the current
heavy modal, reachable from a secondary link in the record modal. These are the
genuine "accounting variants" and belong to recording, not plan-shape — so they
stay in Action B, just demoted. P5 (ยอดที่ต้องชำระ vs เงินที่ได้รับจริง confusion)
is scoped to this advanced per-งวด grid only (`PolicyPaymentModal.vue:705-744`);
in Action B's default path the operator never sees the editable "ยอดที่ต้องชำระ"
column, so the confusion disappears for the 95% case. For the advanced grid,
still make "ยอดที่ต้องชำระ" readonly once a plan exists (it is plan data) —
`:708` already sets `:readonly="scheduleApplied"`; extend that to "readonly
whenever a schedule exists", not only when paid.

---

## 5. Step-count before / after

Clicks/fields to complete each task (a "field touch" = read-and-confirm or type).

| Task | TODAY | PROPOSED |
|---|---|---|
| **Set up a 12-งวด plan** | open wizard → scroll to premium section → set `premiumMode`=รายเดือน (`Wizard:2989`) → (installmentCount auto 12) → scroll to installment sub-head → set A/B/C `<select>` (`Wizard:3010`) → บันทึกร่าง → (payee is implicit, decided later at pay-time) = **~6–7 steps across 2 form regions, plan shape never shown together** | hub → **⚙️ สร้าง/แก้ไขแผนการชำระเงิน** → pick ผ่อนไปที่ใคร → pick A/B/C → set ความถี่=รายเดือน (count auto) → บันทึกแผน = **5 clicks, one screen, live preview** |
| **Record งวด 3** (normal amount, today) | open wizard → scroll to panel → (quick-pay shipped) click ✔ บันทึกชำระ → บันทึก = **4** *(was ~72 inputs before quick-pay shipped)* | hub → ✔ บันทึกชำระงวดนี้ on the row → บันทึก = **2** (hub is the landing page; no wizard load) |
| **Record a full annual payment** | open wizard → scroll to panel → บันทึกการชำระเงิน → parse 5 modal sections (payee, mode, tiles, tax strip, card) → บันทึก = **~5 + visual parse of 5 sections** | hub → 💳 บันทึกการชำระเงิน → บันทึก (amount/date/channel prefilled, no other sections) = **2** |

The drop is demonstrable on every task; the biggest win is that "record" no
longer requires loading or scrolling the wizard, and "set up plan" is one screen
instead of two scattered form regions plus a pay-time radio.

---

## 6. Backend impact

**Phase 1 and 2 need no new or changed endpoint.** Everything maps to existing
routes:

| Need | Endpoint | Evidence |
|---|---|---|
| Action A save (plan) | `PATCH policies/{id}/section/payment` | route `api.php:339`; field map `PolicyController.php:649-663`; rules `:719-733` |
| Action A frontend helper | `patchPolicySection(id, 'payment', payload)` | `api/policies.ts:190` |
| Action B record (money) | `POST policies/{id}/payments` | `PolicyPaymentController::store`, route in `api.php`; helper `createPolicyPayments` `api/policies.ts:384` |
| Hub reads | `GET .../payments` + `GET .../installments` | `PolicyPaymentController::index/installments:24-49`; helpers `api/policies.ts:384,404` |

**Confirm — plan dialog save does NOT fire the commission pipeline.** The
commission-cost path (`InstallmentAgentCost::record`) is invoked **only** inside
`PolicyPaymentService::record()` and **only** when a payment POST carries a
non-null `installmentMode` (`PolicyPaymentService.php:141-149`). The plan dialog
uses the **section PATCH** (a different controller path entirely —
`PolicyController::patchSection`), which writes `installment_mode` as a plain
column and never calls the payment service. So setting/editing the plan rebuilds
the งวด schedule (via the observer) but creates no commission rows. 

**Confirm — the paid-plan guard.** `InstallmentSchedule::sync()` refuses to
rebuild once any งวด has `amount_paid > 0` or any linked `PolicyPayment` exists
(`InstallmentSchedule.php:142-147`), returning `false`. This protects the
schedule rows but **not** the policy columns — so the UI must also lock the plan
dialog on `scheduleApplied` (§2.1). No backend change; just do not weaken this
guard.

**One field-mapping note (carry-over from the plan-redesign doc §5):**
`premiumMode` IS present in both the payment-section map (`PolicyController.php:660`)
and its rules (`:730`, `in:monthly,quarterly,semiannual,annual,single`), so the
dialog can change frequency through the `payment` section directly — confirmed,
no fallback needed. `compulsory_premium` is in the **premium** section, not
payment (`PolicyController.php:709`); if the motor พ.ร.บ. field is editable in the
dialog, send it via the premium section or the draft PATCH — still no new
endpoint.

**Possible Phase-3 backend touch (optional, not required):** the B3 duplicate
guard is a 10-minute window keyed on date+amount+installment
(`PolicyPaymentService.php:220-248`), and B6 (explicitly targeting a future งวด on
the first payment) already works because quick-pay sends `installmentId`
(`PolicyPaymentPanel.vue:154`; reconcile honours explicit links even for future
งวด — `InstallmentSchedule.php:209-214`). Neither needs touching for the
two-button split.

---

## 7. Phasing (ranked by impact ÷ effort)

### Phase 1 — the two-button split (ship first; frontend-only)

The structural fix and the operator's explicit ask. Touches:

1. **New `InstallmentPlanDialog.vue`** — the dialog from
   `installment-plan-redesign.md` §3 (steps ①–③, live preview via
   `calcInstallment()` / even-split, A/B/C shown only as a muted tag). UI guard:
   disable + ⚠ banner when `scheduleApplied`.
2. **`PolicyPaymentPanel.vue`** — add the **⚙️ สร้าง/แก้ไขแผนการชำระเงิน** button
   next to the existing **💳 บันทึกการชำระเงิน** button (`:225-228`); add the
   one-line plan-summary line above the summary tiles; open the new dialog;
   on its `changed` emit, call `load()` (already present `:112-116`).
3. **`PolicyPaymentModal.vue`** — make the default view the lean full-payment
   card only: hide payee radio (`:456-473`), the pay-mode row (`:475-484`), the
   summary tiles (`:486-506`) and tax strip (`:508-515`) behind the existing
   "แบบกำหนดเอง / ปรับขั้นสูง" path; keep `installmentMode` OUT of the default
   payload so recording never changes the plan. (The A/B/C calculator block
   `:557-600` is now redundant with Action A — collapse/remove from the modal.)
4. Wire the new button into **`CollectionDetail.vue`** too (`:219-226` button
   row), so the plan can be set/edited from Collections as well.

**Backend in Phase 1: none.** All four items use `patchPolicySection` /
`createPolicyPayments` / existing GETs.

### Phase 2 — the payment-hub overview / standalone route

5. **Extract the hub component** from `PolicyPaymentPanel.vue` and add route
   `/policies/:id/payments` (`router/index.ts`, after the specific
   `policies/:id/*` routes, before the `:id` redirect at `:218`). Mount the same
   component there (prop source = saved-policy summary API) and in the wizard
   (prop source = live form). Fixes P6 and B1.
6. Link to the route from the policy list, Collections, and follow-ups.

Backend: none (reuses the two GET endpoints).

### Phase 3 — polish

7. **Merged payment + reminder timeline** in the hub (today they are two separate
   lists — payments `PolicyPaymentPanel.vue:317-381`, reminders only in
   `CollectionDetail.vue:281-293`).
8. **Remember last-used channel per operator** as the quick-pay / record default
   (quick-pay currently hard-defaults `method: 'transfer'` —
   `PolicyPaymentPanel.vue:136`, `CollectionDetail.vue:97`).
9. **Per-งวด custom amounts** in the plan dialog (requires persisting a custom
   schedule + teaching `sync()`/`matches()` to respect it — the one Phase-3 item
   that touches the backend engine; `installment-plan-redesign.md` §6 Phase-2-1).

---

## 8. File / line reference index (every current-behaviour claim)

- Two-mount panel, props bind to **live wizard form** (B1): `PolicyApplicationWizard.vue:3222-3233` (`:main-premium="Number(form.mainPremium)"` etc.).
- No standalone payment view; `/policies/:id` redirects to the wizard: `router/index.ts:212-218`.
- Hub pieces already present: status chip + tiles `PolicyPaymentPanel.vue:217-262`; inline schedule `:272-311`; per-งวด quick-pay `:128-166` + dialog `:421-457`; payment history `:317-381`; `load()` reads both GETs `:82-88`.
- Record modal sections that move out: payee radio `PolicyPaymentModal.vue:456-473`; pay-mode row `:475-484`; A/B/C calculator `:557-600`; advanced toggle + tax formula `:536-555`; lean full card `:614-634`; prefill `:267-271`; `scheduleApplied` `:211`; paid-lock note `:559-561`.
- Quick-pay payee-from-kind default: `PolicyPaymentPanel.vue:146`; `CollectionDetail.vue:109`.
- Collections already has per-งวด pay + plan-button host: `CollectionDetail.vue:219-226` (button row), `:253-256` (per-งวด pay), `:329-366` (dialog).
- Action A save plumbing: section PATCH route `routes/api.php:339`; map `PolicyController.php:649-663`; rules `:719-733`; helper `api/policies.ts:190`.
- Plan columns + auto-replan + paid guard: `InstallmentSchedule.php:42-45` (`PLAN_COLUMNS`), `:136-169` (`sync()`), `:142-147` (paid guard), `:177-237` (reconcile / oldest-due + future-งวด rules).
- Action B record never changes plan unless `installmentMode` sent: `PolicyPaymentService.php:73-82`; commission pipeline gated on `instMode !== null`: `:141-149`; method normalise `:268-275`.
- POST payments validation (channels, installmentId exists-rule): `PolicyPaymentController.php:67-93`; summary meta `:124-138`.
- A/B/C math + labels (preview source for Action A): `installmentCalc.ts` (per installment-plan-redesign doc); mirror in `InstallmentSchedule.php:103-128` (`financePlan` / `evenSplit`).
