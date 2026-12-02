# ADD PAYMENTS — Live Probe Battery

Target: บันทึกการชำระเงิน modal (`PolicyPaymentModal.vue` + `PolicyPaymentPanel.vue`) and
backend `POST /api/policies/{policy}/payments` (`PolicyPaymentController@store` →
`PolicyPaymentService::record`). Outstanding math: `PremiumDue::forPolicy`.

## Code facts the orchestrator must know before probing

- **There is NO separate WHT / withholding-tax credit field.** The only non-cash "credit"
  is `adjustment_amount`, set when `payMode = less_commission` (จ่ายหักคอมมิสชั่น) or
  `with_discount` (จ่ายมีส่วนลด). `paid = Σ(amount + adjustment_amount)` over non-voided rows
  (`PolicyPayment::creditSql`). Treat "WHT credit" in the brief as **adjustment_amount**.
- **outstanding = due − paid.** `due`: installment policy = Σ `amount_due` of งวด rows;
  non-installment = `GREATEST(base, (total_premium_paid>0 ? total_premium_paid : base) + endorsementTotal)`.
- **Overpay** is a SOFT guard: HTTP 409 `code=payment_overpay` when `paid + adding − due > 1.0`;
  UI shows a confirm bar, resubmits with `confirmOverpay=true`, and it is then **allowed**.
- **Duplicate** is a SOFT guard: 409 `code=payment_duplicate` when a non-voided row with same
  `whereDate(payment_date)` + amount(±0.005) + same installment exists AND was `created_at` within
  last **10 minutes**. Confirmable with `confirmDuplicate=true`. (Note the 10-min window — a true
  duplicate entered >10 min later is NOT flagged.)
- **Amount**: server `required|numeric|gt:0|max:999999999`; client blocks `<=0` and future date.
- **Date**: server `after_or_equal:2000-01-01` and `before_or_equal:today` (Asia/Bangkok).
  **No validation against the policy effective / issue date.** Buddhist era not accepted by `<input type=date>`.
- **installmentId**: client-supplied, only `Rule::exists(policy_installments, policy_id=this)` —
  so a payment can be linked to ANY งวด of the policy, including a future/out-of-order one.
- **Allocation** (`InstallmentSchedule::reallocate`, via observer): recomputed from ALL payments
  oldest-first on every create/void. A linked งวด is filled first; unlinked money fills oldest DUE
  งวด; excess lands on the last DUE งวด; future unlinked งวด are protected. So งวด status is
  **derived, not stored per-payment** — "double-pay one งวด" just overflows to the next.
- **State gating**: blocked only for `cancelled` / `expired` (422 `policy_not_payable`).
  `draft` and `issued` are allowed; `issued` auto-flips to `active` on first payment.
- **Reversibility**: void only (soft delete via `voided_at` + reason ≥3 chars). Blocked if the
  payment's commission is already in a paid payout round (409 `payment_commission_paid`).
- Concurrency: `record()` takes `lockForUpdate()` on the policy row inside a DB transaction.

Each probe uses the UI modal unless marked (API). Capture: toast text, the three summary tiles
(`payment-expected`, `payment-paid`, `payment-outstanding`), the status chip, the payment table,
and the server JSON + status code (network tab).

---

## P1. Negative & zero amount
**Policy:** active, has outstanding balance.
**Steps:** type `-500` then `0` in เงินที่ได้รับจริง, click บันทึก. Also try API direct `amount:-500` and `amount:0`.
**Hypothesis:** both rejected — client "ยอดเงินต้องมากกว่า 0", server `gt:0`. PASS = rejected both UI+API.
**Fail signal:** any negative/zero row persists or reduces outstanding.

## P2. Overpay a policy that still owes
**Policy:** active, outstanding ~฿X > 0.
**Steps:** enter amount = X + 5000, submit. Observe 409 confirm bar ("ยอดชำระรวมจะเกินเบี้ยที่ต้องชำระ").
Click ยืนยันบันทึก. Reload panel.
**Hypothesis:** overpay is blocked only by a confirmable warning; after confirm it saves, status → `overpaid`,
outstanding tile shows "ชำระเกินยอด" negative. PASS = warning appears AND confirm path works AND math is correct (paid = X+5000).
**Fail signal:** no warning (silent overpay), or confirm doesn't persist, or outstanding math wrong.

## P3. Pay an already fully-paid policy again
**Policy:** status `paid` (outstanding ≈ 0).
**Steps:** open modal (prefill should be null/0), enter ฿1000, submit → expect overpay 409 → confirm.
**Hypothesis:** every extra baht trips overpay warning; confirm still lets you stack unlimited payments on a settled policy (no hard cap). PASS = warning each time, confirmable, no server-side hard stop.
**Fail signal:** either a false hard block, OR silent acceptance with no warning.

## P4. Outstanding updates immediately & correctly after save
**Policy:** active, outstanding ฿Y.
**Steps:** record partial payment ฿(Y/2). Watch the modal's live tiles BEFORE save (paidTotal/outstanding
recompute client-side) and the panel tiles AFTER save (server summary).
**Hypothesis:** modal `outstanding = expectedAmount − (alreadyPaid + newPaid + adjustment)` matches server
`due − paid` to the baht; panel refreshes via `onSaved→load()` with no manual reload. PASS = client preview == server result == Y/2.
**Fail signal:** client preview diverges from server, or stale tile needs reload.

## P5. Adjustment (หักคอมมิสชั่น) counts as paid and reduces outstanding
**Policy:** active with an agent commission (`comm_hub_to_agent_amount` > 0), outstanding ฿Y.
**Steps:** payMode = จ่ายหักคอมมิสชั่น; set adjustment = commission cap; cash amount = Y − cap; submit.
**Hypothesis:** `paid = cash + adjustment`, outstanding → 0, row shows "+ ค่าคอมที่หักไว้ ฿cap".
PASS = outstanding 0 with less actual cash received. Also test adjustment > cap → 422 `commission_deduction_exceeds`.
**Fail signal:** adjustment ignored in paid total, or cap not enforced server-side.

## P6. Discount vs commission-deduct vs cash — semantic clarity (employee comprehension)
**Policy:** active.
**Steps:** switch between จ่ายเต็ม / จ่ายหักคอมมิสชั่น / จ่ายมีส่วนลด / แบ่งชำระ / ผ่อน. Read the helper
text and which field is "เงินที่ได้รับจริง" vs "ค่าคอม/ส่วนลด". Try to mis-enter the full premium as cash
while a discount is also set (double counting).
**Hypothesis (usability):** an average employee can distinguish "money received" from "adjustment". Risk:
setting discount AND entering full cash double-closes the premium → false overpay/overpaid. PASS = helper text
prevents confusion and totals stay sane; FAIL = easy to double-count or mislabel.

## P7. Installment — link payment to the correct งวด
**Policy:** ผ่อน (installment) policy with ≥3 unpaid งวด.
**Steps:** in ผ่อน mode, enter exact amount in งวด 2 only (leave งวด 1 blank), submit.
**Hypothesis:** payment links to งวด 2 via `installmentId`, BUT `reallocate` fills OLDEST DUE งวด first —
so the money may actually settle งวด 1, not งวด 2. PASS = schedule reflects the intended งวด; **likely FAIL/confusing**:
derived allocation reassigns it to งวด 1 regardless of the row the employee typed in.
**Fail signal:** งวด the employee paid ≠ งวด shown as paid afterward (allocation surprise).

## P8. Installment — overpay one งวด / pay out of order / double-pay
**Policy:** ผ่อน with งวด amounts e.g. [1000,1000,1000].
**Steps:** (a) pay ฿2500 against งวด 1; (b) separately pay งวด 3 before งวด 2; (c) pay งวด 1 twice.
**Hypothesis:** overpay of งวด 1 overflows to งวด 2 (excess cascades), out-of-order linked payment settles the
linked future งวด only if linked else oldest-due, double-pay just advances the schedule — no hard "already paid" block.
PASS = totals conserved, schedule monotonic. **Confusion risk:** employee thinks they paid งวด 3 but งวด 2 shows paid.
**Fail signal:** money lost/duplicated, งวด count or Σamount_paid ≠ Σ payments.

## P9. Future-due งวด must not be auto-settled by a lump sum
**Policy:** ผ่อน where งวด 1 is due (past), งวด 2–3 due_date in the future.
**Steps:** pay a lump = full plan total, unlinked (จ่ายเต็ม-style into oldest). 
**Hypothesis:** D7 rule — unlinked excess lands on the LAST DUE งวด, future งวด stay pending; policy should NOT
read ชำระครบแล้ว while งวด remain genuinely future. PASS = future งวด still `pending`, outstanding reflects them.
**Fail signal:** future งวด flips to paid / outstanding wrongly 0 (the exact D7 regression).

## P10. Date handling — future, pre-effective, boundary
**Policy:** active, known effective/issue date.
**Steps:** (a) set วันที่ชำระ = tomorrow (date picker `:max=today` should block; test API with future date);
(b) set payment date BEFORE policy effective date (e.g. a year earlier); (c) set date 1999-12-31.
**Hypothesis:** future blocked both layers (`before_or_equal:today`); 1999 blocked (`after_or_equal:2000-01-01`);
**pre-effective date is ACCEPTED** — no validation ties payment date to policy start. PASS for (a)(c) = blocked;
(b) documents a gap (payment dated before coverage even exists).
**Fail signal:** future/1999 slips through, OR note (b) as a data-integrity gap.

## P11. Buddhist vs Gregorian year entry
**Policy:** any.
**Steps:** observe the native `<input type=date>` — it uses the OS locale. In a Thai locale browser the picker
may DISPLAY พ.ศ. (2569) while the value stored is ค.ศ. (2026). Enter a date via picker and via keyboard; check the
stored `payment_date` in the row/table and network payload.
**Hypothesis:** value submitted is ISO Gregorian `YYYY-MM-DD` regardless of display; risk = employee reads 2569 in picker,
assumes พ.ศ., types 2569 as a year somewhere → off-by-543. PASS = always stored as correct Gregorian; FAIL/confusion = any 543-year drift.

## P12. Double-submit / fast double-click (idempotency)
**Policy:** active, outstanding.
**Steps:** enter a valid payment; double-click บันทึก rapidly. Also replay the same POST twice via network tab
within 10 min, and again after 10 min.
**Hypothesis:** UI `saving` ref disables the button during the request (guards most double-clicks); backend has NO
idempotency key — only the soft duplicate guard (same date+amount+งวด within 10 min, confirmable). So two near-identical
submits >10 min apart create TWO payments silently. PASS = single payment from one user action; document the 10-min/no-key gap.
**Fail signal:** one click → two rows, OR confirmable-duplicate makes accidental doubles too easy.

## P13. Save feedback + reversibility (void)
**Policy:** active with ≥1 recorded payment.
**Steps:** record a payment (read toast "บันทึกการชำระเงินเรียบร้อยแล้ว"), then ยกเลิกรายการ with reason <3 chars
(expect block), then valid reason. Verify row shows ยกเลิกแล้ว + reason, paid total drops, งวด reallocates.
**Hypothesis:** no hard delete — void is clear, reversible-safe, reason required ≥3 chars, summary + schedule update.
PASS = mistaken payment easily voided with audit trail; outstanding restored.
**Fail signal:** void silently fails, doesn't restore outstanding, or audit trail missing.

## P14. Void blocked once commission is paid out
**Policy:** a payment whose agent commission is already in a PAID payout round.
**Steps:** attempt ยกเลิกรายการ.
**Hypothesis:** 409 `payment_commission_paid` — "ค่าคอม...อยู่ในรอบจ่ายค่าคอมแล้ว"; void refused to protect ledger.
PASS = blocked with clear message. **Then the only correction path is a compensating entry** — note whether UI offers one.
**Fail signal:** void succeeds and desyncs an already-paid commission (money-safety bug).

## P15. State gating — draft / issued / cancelled / expired (API)
**Policy set:** one each of draft, issued, cancelled, expired.
**Steps:** try to record a payment on each (UI button disabled state + direct API POST).
**Hypothesis:** cancelled/expired → 422 `policy_not_payable` (both UI block + server guard). **draft is ALLOWED**
(no block) and issued auto-flips to active. PASS = cancelled/expired hard-blocked server-side even via API;
document whether paying a not-yet-issued DRAFT policy is intended.
**Fail signal:** cancelled/expired payable via API (UI-only gate), OR draft payment has odd side effects.

## P16. Tenant isolation on the payment endpoint (API)
**Policy:** a policy belonging to another tenant.
**Steps:** POST a payment to `/api/policies/{otherTenantPolicy}/payments` with this session.
**Hypothesis:** `authorizeTenant` → 404 (not 403) when `tenant_id` mismatches. PASS = 404, no cross-tenant write.
**Fail signal:** any 2xx — cross-tenant payment injection.

---

### Allocation / math invariants to assert on every installment probe
- Σ `installments.amount_paid` == Σ non-voided `payments.(amount + adjustment_amount)` (within ฿0.01).
- No งวด `amount_paid` negative; no งวด `status=paid` with `amount_paid < amount_due`.
- Panel `summary.paid` == modal preview `paidTotal` == DB recompute.
