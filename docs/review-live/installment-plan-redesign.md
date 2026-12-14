# UX Redesign — "สร้างแผนการผ่อน" (Define Installment Plan) Flow

**Status:** Planning only. No code changes in this document.
**Date:** 2026-12-03
**Scope:** A dedicated button in the การชำระเงิน (payment) section that opens a single guided dialog to define the installment-plan *shape* — payee/credit model, interest/fee mode, frequency, and who bears the fee/interest — instead of burying those controls across the premium form and the payment modal's calculator.

---

## 0. TL;DR

Today the three things that together define an installment plan — **ผ่อนไปที่ใคร** (payee / credit model), **คิดดอกแบบไหน** (interest + fee mode), and **กี่งวด/ความถี่** (count + frequency) — are set in **three different places** (premium form, the payment modal's A/B/C calculator, and a radio inside the same modal). A clerk never sees them together and cannot tell, at a glance, who fronts the money or how interest is charged.

**Core proposal (one sentence):** Add a **"⚙️ สร้าง/แก้ไขแผนการผ่อน"** button to the การชำระเงิน panel header that opens one guided dialog capturing payee → interest/fee mode → count/frequency → who bears fee/ดอก in plain Thai, shows a live งวด preview table, and on save PATCHes the policy's existing `premium_mode` / `installment_term` / `installment_mode` fields (reusing `InstallmentSchedule::sync()`), leaving the create-form controls as a collapsed quick-path.

---

## 1. What dimensions actually define an installment plan?

An installment plan is **four independent dimensions**. The operator's three Thai questions map onto them as follows.

| # | Operator's question | Dimension | Field(s) | Values / Thai labels | Plain meaning for a clerk |
|---|---------------------|-----------|----------|----------------------|---------------------------|
| **D1** | **ผ่อนไปที่ใคร / จ่ายไปที่ใครแบบไหน** | **Payee + credit model** | Policy: `type_of_paid` (`split` / `installment`); per-payment `payee` (`insurehub` / `carrier`) | **ผ่อน (InsureHub สำรองจ่าย)** = `installment` → payee `insurehub`; **แบ่งชำระ (จ่ายตรงบริษัทประกัน)** = `split` → payee `carrier` | **ผ่อน** = InsureHub pays the carrier up-front and the customer repays InsureHub (InsureHub carries credit risk). **แบ่งชำระ** = customer pays the carrier directly in chunks; InsureHub fronts nothing. |
| **D2** | **คิดดอกแบบไหน** | **Interest + fee mode** | `installment_mode` = `A` / `B` / `C` | **A — ไม่คิดดอก ไม่คิดค่าธรรมเนียม**; **B — คิดค่าธรรมเนียม (ไม่คิดดอก)**; **C — คิดดอกเบี้ย + ค่าธรรมเนียม** | A = customer pays premium only. B = customer also pays a 2% fee. C = customer pays 2% fee **and** 1%/เดือน interest. (Fee/interest rates are fixed in code — see §1a.) |
| **D3** | **กี่งวด / ความถี่** | **Count + frequency** | `installment_term` (count, persisted), `premium_mode` (frequency) | `premium_mode`: **รายเดือน** (12) / **ราย 3 เดือน** (4) / **ราย 6 เดือน** (2) / **รายปี** (1) / **จ่ายครั้งเดียว** (1); `installment_term` = actual งวด count | How many payments and how far apart. รายปี/จ่ายครั้งเดียว = not an installment (one payment). |
| **D4** | *(implied by "คิดดอกแบบไหน")* | **Who bears the fee/ดอก — customer vs agent** | Derived from `installment_mode` → per-payment `agentFeeCost` / `agentInterestCost` | Mode A: agent bears fee **and** interest. Mode B: customer bears fee, **agent bears interest**. Mode C: customer bears both; agent bears nothing. | The A/B/C choice *also* decides whether the standard fee/interest is charged to the agent's commission instead of the customer. It is not a separate input — it falls out of D2. |

### 1a. The A/B/C financial meaning — unambiguous, from the code

Confirmed from `frontend/src/utils/installmentCalc.ts:4-8` (the header comment) and `installmentCalc.ts:77-90` (the `switch (mode)` block), and mirrored in `backend/app/Services/Policy/InstallmentSchedule.php:96-105` (`financePlan()`):

- **Fee** = `main_premium × 2%` (`FEE_RATE = 0.02`, `InstallmentSchedule.php:35`).
- **Interest** = `main_premium × 1%/เดือน × จำนวนงวด` (`INT_RATE = 0.01`, `InstallmentSchedule.php:36`).
- Fee and interest are **both loaded onto งวด 1 only**, together with พ.ร.บ. (`installmentCalc.ts:92-93`; `InstallmentSchedule.php:101`).

| Mode | Thai (current label, `installmentCalc.ts:118-122`) | Customer pays | Agent bears | Code evidence |
|------|------|---------------|-------------|---------------|
| **A** | `A — 0% ไม่มีดอก ไม่มี Fee` | premium only | **fee + interest** (`agentFeeCost`, `agentInterestCost`) | `installmentCalc.ts:78-81` — `agentFeeCost = standardFee; agentInterestCost = standardInterest` |
| **B** | `B — 0% ไม่มีดอก มี Fee` | premium + **fee** | **interest only** | `installmentCalc.ts:82-85` — `customerFee = standardFee; agentInterestCost = standardInterest` |
| **C** | `C — มีดอก มี Fee` | premium + **fee + interest** | nothing | `installmentCalc.ts:86-89` — `customerFee = standardFee; customerInterest = standardInterest` |

So **"คิดดอกแบบไหน"** is literally: *mode A = charge the customer nothing extra; mode B = charge the 2% fee; mode C = charge the 2% fee and the 1%/เดือน interest.* The redesign must present D2 in exactly those plain terms (see §3), not as the cryptic "A/B/C" letters.

### 1b. Down-payment rule (affects the preview)

- 2–4 งวด: no down payment — งวด 1 = `main/count` (+ พ.ร.บ. + any fee/ดอก). (`installmentCalc.ts:66`; `InstallmentSchedule.php:98`)
- 5–10 งวด: งวด 1 = `main × 25%` down (`DOWN_RATE = 0.25`), the rest split evenly. (`installmentCalc.ts:66`; `InstallmentSchedule.php:98`)
- The A/B/C finance engine is defined only for **2–10 งวด** (`installmentCalc.ts:61`; `InstallmentSchedule.php:67`). A 12-งวด monthly plan (`premium_mode=monthly`) is NOT A/B/C — it is an **even split** (`InstallmentSchedule::evenSplit()`, `InstallmentSchedule.php:112-121`). This matters: the dialog must allow count > 10 (even-split, no A/B/C) as well as 2–10 (A/B/C finance).

---

## 2. Where each dimension is set today, and why it's confusing

### D3 (count + frequency) — in the **premium form** of the create/edit wizard

- `frontend/src/pages/policies/PolicyApplicationWizard.vue:2989-3002` — `premiumMode` `<select>` (ความถี่การชำระ) and `installmentCount` number box, under the `installment` sub-heading at `PolicyApplicationWizard.vue:2982`.
- `premiumMode` auto-sets `installmentCount` via `INSTALLMENTS_BY_MODE` (`PolicyApplicationWizard.vue:965-979`), and either one writes `installment_term` (`PolicyApplicationWizard.vue:986-990`).
- Persisted in the submit payload at `PolicyApplicationWizard.vue:1766-1768` (`premiumMode`, `installmentTerm`, `installmentMode`).

### D2 (interest/fee mode) — in **two** places, both confusing

- **Create form:** a bare `installmentMode` `<select>` labelled only **"รูปแบบการผ่อน (Mode)"** with the cryptic A/B/C options (`PolicyApplicationWizard.vue:3010-3016`), shown only when `hasInstallmentPlan` (`PolicyApplicationWizard.vue:997-1000`).
- **Payment modal calculator:** the **"คำนวณงวดผ่อน (ตามสูตร Insurehub)"** block (`frontend/src/pages/policies/PolicyPaymentModal.vue:557-600`) buried behind an "ปรับขั้นสูง" advanced toggle (`PolicyPaymentModal.vue:536-541`, collapsed by default per the comment at `:80-83`). The mode `<select>` is at `PolicyPaymentModal.vue:566-568`. The modal even re-saves `installment_mode` on submit via `installmentMode` in the payload (`PolicyPaymentModal.vue:403-407`), which the backend writes in `PolicyPaymentService.php:73-82`.

### D1 (payee / credit model) — a **radio inside the payment modal**

- `payee` radio (**ชำระให้ InsureHub** / **ชำระให้บริษัทประกัน**) at `PolicyPaymentModal.vue:456-473`.
- `payMode` buttons include **แบ่งชำระ** / **ผ่อน** (`PolicyPaymentModal.vue:353-359`), and selecting one flips the payee automatically (`PolicyPaymentModal.vue:289-302`: `split → carrier`, `installment → insurehub`).
- The split-vs-installment credit-risk distinction is documented only in a code comment (`frontend/src/utils/paymentTypes.ts:4-9`) and the option labels (`paymentTypes.ts:22-23`). It is **never surfaced as a plan-design decision** — it appears as a per-payment radio at the moment money is being recorded.

### Why this is confusing (the operator's complaint, concretely)

1. **The three decisions never appear together.** Frequency is decided when creating the policy; A/B/C is decided (or silently defaulted to A, `PolicyPaymentModal.vue:315-316`) deep inside an advanced toggle at pay-time; payee is a radio at pay-time. No single screen says "this policy is paid in 4 งวด, to InsureHub, with a 2% fee."
2. **"คิดดอกแบบไหน" is encoded as A/B/C letters** — a clerk cannot read the credit terms off the screen.
3. **"ผ่อนไปที่ใคร" (the credit-risk model) is invisible until pay-time** and framed as "who do I hand the money to", not "does InsureHub front this premium".
4. **Mode defaults to A silently** (`PolicyPaymentModal.vue:315`) — a plan can be recorded with "no fee / no interest" without anyone deciding that.

---

## 3. Proposed new flow — "สร้าง/แก้ไขแผนการผ่อน"

### 3.1 Entry point — a button in the การชำระเงิน panel

Add a secondary button to the `PolicyPaymentPanel.vue` header (next to the existing **"บันทึกการชำระเงิน"** button at `PolicyPaymentPanel.vue:225-228`). It is disabled with the same `blockedText` rule and, like the pay button, calls `ensureDraft()` first so a plan can be set on a not-yet-saved policy.

```
┌─ การชำระเงิน ─────────────────────────── [ชำระครบแล้ว] ───────────────────────┐
│  บันทึกเงินที่ได้รับจากลูกค้า — จ่ายเต็ม / หักคอมมิสชั่น / มีส่วนลด / ผ่อน            │
│                                                                                │
│                            [ ⚙️ สร้าง/แก้ไขแผนการผ่อน ]  [ 💳 บันทึกการชำระเงิน ]│
├────────────────────────────────────────────────────────────────────────────┤
│  แผนปัจจุบัน:  ผ่อนกับ InsureHub · 4 งวด (ราย 3 เดือน) · คิดค่าธรรมเนียม (Mode B) │  ← summary line, only when a plan exists
│  เบี้ยที่ต้องชำระ ฿12,000   ชำระแล้ว ฿3,050   ยอดค้าง ฿8,950                      │
└────────────────────────────────────────────────────────────────────────────┘
```

A **one-line plan summary** ("แผนปัจจุบัน: …") renders above the summary cards when `installment_term ≥ 2`, derived from `installment_mode` + `installment_term` + `premium_mode` + payee. This is the "see all three at once" fix.

### 3.2 The guided dialog (ASCII mockup)

Single modal, four numbered steps top-to-bottom (not a multi-page wizard — a clerk sees everything), ending in a live preview. Plain Thai throughout; the A/B/C letter appears only as a small muted tag.

```
┌──────────────────── สร้าง/แก้ไขแผนการผ่อน ────────────────────────────── [✕] ┐
│                                                                              │
│  ① ผ่อนไปที่ใคร / ใครสำรองจ่าย                                                 │
│  ┌──────────────────────────────┐  ┌──────────────────────────────┐          │
│  │ ● ผ่อนกับ InsureHub           │  │ ○ แบ่งชำระ จ่ายตรงบริษัทประกัน  │          │
│  │   InsureHub สำรองจ่ายเบี้ยให้  │  │   ลูกค้าโอนให้บริษัทประกันเอง    │          │
│  │   บริษัทประกันก่อน ลูกค้าผ่อน  │  │   เป็นงวด ๆ InsureHub ไม่ได้     │          │
│  │   คืน InsureHub (มีความเสี่ยง) │  │   สำรองจ่าย ไม่มีความเสี่ยง      │          │
│  └──────────────────────────────┘  └──────────────────────────────┘          │
│       → payee=insurehub, type_of_paid=installment   → payee=carrier, split    │
│                                                                              │
│  ② คิดดอกเบี้ย / ค่าธรรมเนียมแบบไหน                                            │
│  ┌──────────────┐ ┌──────────────┐ ┌──────────────────────────┐              │
│  │ ○ ไม่คิดอะไร   │ │ ● คิดค่าธรรม-  │ │ ○ คิดดอกเบี้ย + ค่าธรรมเนียม│              │
│  │   เลย         │ │   เนียม 2%     │ │   ค่าธรรมเนียม 2% +         │              │
│  │   ลูกค้าจ่าย   │ │   (ไม่คิดดอก)   │ │   ดอกเบี้ย 1%/เดือน          │              │
│  │   แต่เบี้ย     │ │              │ │                          │              │
│  │  ╌╌╌╌╌╌╌╌╌╌  │ │  ╌╌╌╌╌╌╌╌╌╌  │ │  ╌╌╌╌╌╌╌╌╌╌╌╌╌╌╌╌╌╌╌╌╌  │              │
│  │ Mode A        │ │ Mode B        │ │ Mode C                    │              │
│  └──────────────┘ └──────────────┘ └──────────────────────────┘              │
│       ↳ ใครรับภาระ?  Mode A: ตัวแทนรับภาระ fee+ดอก · Mode B: ตัวแทนรับภาระดอก   │
│                      Mode C: ลูกค้าจ่ายเองทั้งหมด            (auto, read-only)  │
│                                                                              │
│  ③ กี่งวด / ความถี่                                                            │
│   ความถี่: [ ราย 3 เดือน ▾ ]   จำนวนงวด: [ 4 ]   พ.ร.บ.(งวดแรก): [ 0.00 ]      │
│   (รายปี / จ่ายครั้งเดียว = ชำระเต็มครั้งเดียว ไม่ใช่การผ่อน)                      │
│                                                                              │
│  ──────────────── ตัวอย่างงวดที่ลูกค้าต้องจ่าย (คำนวณสด) ────────────────────── │
│   งวด   ครบกำหนด        จำนวน                                                  │
│    1    01/01/2027     ฿3,290   (เบี้ย ฿3,000 + Fee ฿240 + พ.ร.บ. ฿0 ... )     │
│    2    01/04/2027     ฿3,000                                                 │
│    3    01/07/2027     ฿3,000                                                 │
│    4    01/10/2027     ฿3,000                                                 │
│   ─────────────────────────────                                              │
│   รวมลูกค้าจ่าย  ฿12,290     ค่าธรรมเนียมลูกค้า ฿240   ดอกเบี้ยลูกค้า ฿0          │
│   ตัวแทนรับภาระ: ดอกเบี้ย ฿480                                                 │
│                                                                              │
│  ⚠ มีการรับชำระแล้ว — เปลี่ยนแผนไม่ได้ จนกว่าจะยกเลิกรายการชำระทั้งหมด (if locked)│
├──────────────────────────────────────────────────────────────────────────┤
│                                              [ ยกเลิก ]  [ บันทึกแผนการผ่อน ] │
└──────────────────────────────────────────────────────────────────────────┘
```

### 3.3 How the dialog maps to fields on save

| Dialog control | Writes |
|----------------|--------|
| ① ผ่อนไปที่ใคร | `type_of_paid` = `installment` | `split`; the per-งวด `payee` default used by the quick-pay/modal flows (`insurehub` vs `carrier`) |
| ② คิดดอก/ค่าธรรมเนียม | `installment_mode` = `A` / `B` / `C` |
| ③ ความถี่ | `premium_mode` = `monthly`/`quarterly`/`semiannual`/`annual`/`single` |
| ③ จำนวนงวด | `installment_term` = the count |
| ③ พ.ร.บ. | `compulsory_premium` (motor only) |

The live preview calls the **existing** `calcInstallment()` (`installmentCalc.ts:53`) for 2–10 งวด A/B/C, and an even split for > 10 งวด — the exact mirror of what `InstallmentSchedule::plan()` will persist, so the preview equals the saved schedule. Reuse the preview math already present in `PolicyPaymentModal.vue:199-208` and `INSTALLMENT_MODES` (`installmentCalc.ts:118-122`).

### 3.4 Component wiring

- New component `frontend/src/pages/policies/InstallmentPlanDialog.vue`, opened from `PolicyPaymentPanel.vue`.
- Props it needs are **already passed into the panel** by the wizard (`PolicyApplicationWizard.vue:3205-3216`): `mainPremium`, `compulsoryPremium`, `installmentCount`, `installmentMode`, `frequencyLabel`, `policyId`, `ensureDraft`.
- On save it calls `patchPolicySection(policyId, 'payment', {...})` — see §5.
- Emit `changed` so the panel reloads its schedule + summary (the panel already has `load()` and an inline schedule table at `PolicyPaymentPanel.vue:272-311`).

---

## 4. Keep the existing create-form controls?

**Recommendation: keep them, but demote them to a collapsed "quick path", and make the new dialog the primary, blessed way.**

Reasoning:

- **Do not hide/remove them.** The premium form's `premiumMode` + `installmentCount` also feed renewals (`RenewalBlueprint.php:81`), reports, and the collections page; power users creating many policies want the inline `<select>` without opening a dialog. Removing them risks regressions across those consumers.
- **Do not make them read-only mirrors** either — that adds a sync headache (two editable surfaces for the same fields) for little gain, and the create form is where a brand-new policy's frequency naturally gets set first.
- **Demote `installment_mode` (the A/B/C `<select>`) specifically.** It is the single most confusing control (`PolicyApplicationWizard.vue:3010-3016`). Move its *authoritative* editing into the new dialog; in the create form, either collapse it under the same "ปรับขั้นสูง" affordance used in the modal, or replace the bare `<select>` with a short read-only chip ("แผนผ่อน: Mode B — คิดค่าธรรมเนียม · แก้ไขที่ปุ่มแผนการผ่อน") that deep-links to the dialog. The frequency + count stay as the quick inline path.
- Net: **one source of truth for the *shape*** (the dialog), with the create form offering a fast inline shortcut for the two least-confusing fields (frequency, count) and surfacing the rest via the dialog.

The operator's explicit requirement — *"the frequency options (รายปี/รายเดือน/ราย6เดือน) must remain available"* — is satisfied: they live in the dialog's step ③ **and** remain in the create form.

---

## 5. Backend impact

**No new endpoint required.** The sectioned PATCH already accepts every field the dialog sets:

- `PATCH /policies/{policy}/section/payment` (`backend/routes/api.php:339`, `PolicyController::patchSection`).
- The `payment` section's field map (`PolicyController.php:649-662`) and rules (`PolicyController.php:723-731`) already whitelist: `premiumMode`, `installmentTerm` (`integer, min:0, max:120`), `installmentMode` (`in:A,B,C`), `typeOfPaid`, `financeCompany`, `subsidiseFromAgent`, `subsidiseToFinance`, `firstDueInstDate`, etc.
- The frontend helper `patchPolicySection(id, section, payload)` already exists (`frontend/src/api/policies.ts:190`).

One small note: `premium_mode` is **not** currently in the `payment` section's rules in the slice I read (the map has `premiumMode → premium_mode` at `PolicyController.php:660`, and a rule line at `PolicyController.php:731` begins `'premiumMode' => [...]`). Confirm the rule is present; if the dialog must change frequency, `premiumMode` must be an accepted key in the `payment` section (it appears to be). If for any reason it isn't, send `premiumMode` via the pre-save draft PATCH (`PATCH /policies/{id}/draft`) instead — still no new endpoint.

### Auto-generation is already wired

- Changing any of `PLAN_COLUMNS` (`premium_mode, installment_term, installment_mode, main_premium, net_premium, annual_premium, compulsory_premium, first_due_inst_date, effective_date` — `InstallmentSchedule.php:42-45`) on an eligible policy triggers a re-plan via `PolicyObserver::updated()` (`PolicyObserver.php:86-90`) → `syncInstallments()` → `InstallmentSchedule::sync()` (`PolicyObserver.php:218`).
- "Eligible" now includes a draft with `installment_term ≥ 2` regardless of status (`PolicyObserver::scheduleEligible()`, `PolicyObserver.php:64-70`) — confirming the "schedule auto-generates when installment_term ≥ 2" behaviour. So simply PATCHing the `payment` section rebuilds the งวด table; the dialog does not touch `policy_installments` directly.

### Guarding an already-paid plan — confirmed safe

`InstallmentSchedule::sync()` refuses to rebuild once money is applied: `sync()` locks the existing rows and computes `$applied` = any `amount_paid > 0` **or** any `PolicyPayment` linked to a งวด; if `$applied` is true it returns `false` without deleting/replanning (`InstallmentSchedule.php:135-142`). So a plan change on a paid policy silently no-ops the schedule rebuild — **but the policy columns (`installment_mode` etc.) would still change**, which would make the stored shape disagree with the frozen schedule.

**Therefore the dialog must guard at the UI layer:** when the loaded schedule has any paid งวด (the panel already knows this; `PolicyPaymentModal.vue:211` computes `scheduleApplied`), disable the plan controls and show the ⚠ banner in the mockup (§3.2). This matches the modal's existing behaviour (`PolicyPaymentModal.vue:559-561`). Mirror that guard rather than relying on the backend to reject the column write.

---

## 6. Phasing (ranked by impact ÷ effort)

### Phase 1 — Minimal first version (ship this)

**Highest impact / lowest effort.** The button + guided dialog, reusing existing fields, engine, and PATCH endpoint.

1. New `InstallmentPlanDialog.vue` with steps ①–③ in plain Thai (card-style radios, A/B/C shown only as a muted tag).
2. Live preview table via the existing `calcInstallment()` / even-split math.
3. "สร้าง/แก้ไขแผนการผ่อน" button + one-line plan summary in `PolicyPaymentPanel.vue`.
4. Save via `patchPolicySection(policyId, 'payment', { premiumMode, installmentTerm, installmentMode, typeOfPaid })`; emit `changed`.
5. UI guard: disable controls + ⚠ banner when `scheduleApplied`.
6. Demote the create-form A/B/C `<select>` to a read-only chip that deep-links to the dialog (keep frequency + count inline).

Covers all three of the operator's questions in one screen. No backend change.

### Phase 2 — Polish (later, medium impact / higher effort)

Ranked:

1. **Per-งวด custom amounts** — let the dialog override individual งวด amounts (today `InstallmentSchedule::plan()` is formulaic). Requires persisting a custom schedule and teaching `sync()`/`matches()` to respect it. *Highest of the Phase-2 items — real ops demand, but touches the engine.*
2. **Agent-subsidy UI** — surface `subsidise_from_agent` / `subsidise_to_finance` (D4 money) as editable fields in the dialog (both already PATCH-accepted at `PolicyController.php:661-662`, `:730-731`), so the "ใครรับภาระ" line becomes an editable amount, not just a derived label. *Medium — fields exist, just needs UI + wiring to the commission-cost path (`InstallmentAgentCost`, `PolicyPaymentService.php:141-149`).*
3. **Finance-company field** — expose `finance_company` (`type_of_paid = installment` with an external financier) in step ①, for the "InsureHub สำรองจ่าย" vs "บริษัทไฟแนนซ์ภายนอกสำรองจ่าย" distinction the migration data carries (`InsureHubImporter.php:1034`). *Lowest — niche; only ~some legacy policies use it.*

---

## 7. File/line reference index (every current-behaviour claim)

- A/B/C financial meaning: `frontend/src/utils/installmentCalc.ts:4-8, 77-90, 118-122`; `backend/app/Services/Policy/InstallmentSchedule.php:34-36, 96-105`.
- Down-payment + 2–10 clamp: `installmentCalc.ts:61, 66`; `InstallmentSchedule.php:67, 98, 112-121`.
- D3 in premium form: `PolicyApplicationWizard.vue:2989-3016`, `965-990`, `997-1000`, `1766-1768`, `313-320`.
- D2 in payment modal calculator: `PolicyPaymentModal.vue:536-600`, `315-316`, `403-407`; backend write `PolicyPaymentService.php:73-82`.
- D1 payee radio / split-vs-installment: `PolicyPaymentModal.vue:456-473`, `289-302`, `353-359`; `frontend/src/utils/paymentTypes.ts:4-9, 22-23`; constants `backend/app/Models/PolicyPayment.php:17-29`.
- Panel (new button host) + inline schedule: `PolicyPaymentPanel.vue:225-228`, `272-311`, `102-110` (`openModal`/`ensureDraft`).
- Backend reuse: PATCH route `routes/api.php:339`; section map/rules `PolicyController.php:649-662, 723-731`; frontend helper `api/policies.ts:190`.
- Auto-sync + paid-guard: `PolicyObserver.php:64-70, 86-90, 218`; `InstallmentSchedule.php:42-45, 129-142`; `PolicyPaymentInstallmentObserver.php:41-47`.
- Finance fields: `PolicyResource.php:56-68, 175-182`; `PolicyRequest.php:67-72`; `InsureHubImporter.php:1032-1043`.
