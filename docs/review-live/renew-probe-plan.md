# RENEW — Live Probe Battery (code-derived, 2026-12-02)

Frontend: `http://localhost:5173`  ·  API: `http://localhost:8080/api/v1`
RenewalDetail route: `/policies/:id/renewal`  ·  Wizard renewal: `/policies/new?renewFrom=<sourceId>`

## How the renewal actually works (traced in code — orient the orchestrator)
- **RenewalDetail** loads by pulling `fetchExpiringSoon({days:3650,perPage:500})` and `.find()`-ing the row
  (`RenewalDetail.vue:124-151`). If not found (not `active`, or past row 500) it synthesises a row:
  `renewalStage:'not_started', daysRemaining:0`.
- **ต่ออายุทันที (`renew-now`)** and the final **ต่ออายุ (`start_renewal`)** button BOTH call the same
  `goRenew()` → `/policies/new?renewFrom=<id>` (`RenewalDetail.vue:227-233,457-475`). No difference in action.
- The wizard hydrates the draft from backend `RenewalBlueprint::build()` and then **autosaves** 800ms after the
  form has a `customerId` (`PolicyApplicationWizard.vue:1563-1595`). The renewal already carries a customer, so the
  FIRST autosave POSTs `/policies` with `ref_app_to_id` set → `PolicyController::store()` calls
  `RenewalService::recordLink()` → writes a permanent `renewalStarted` event (`PolicyController.php:213-217`).
- **`renewalStage()`** returns `'renewed'` when `renewed_policy_id !== null` **OR**
  `renewal_started_at !== null && renewal_children === 0` (`ReportController.php:311-317`). The 2nd branch is the
  landmine: the event is append-only, so a started-then-deleted draft sticks as "renewed" with no live child.
- Queue hard-filters **`p.status = 'active'`** (`ReportController.php:245`); `expired` never appears even though
  `RENEWABLE_STATUSES = ['active','expired']` and `renewalStage()` has an unreachable `expired` branch.
- **`nextTerm()`**: new `effective = old expiry` (same day), new `expiry = effective + N months` via
  `addMonthsNoOverflow` (`RenewalBlueprint.php:114-124`). Frontend PDF uses a DIFFERENT overflow-prone
  `addMonthsIso`/`setMonth` (`useRenewalActions.ts:61-65`).
- **`writing_agent_id`** is overwritten with `customer.assigned_agent_id` whenever the customer has a caretaker
  (`RenewalBlueprint.php:49-53`). `agentFromCaretaker` is in meta but **grep confirms it is surfaced NOWHERE in
  the frontend**.
- **ส่งแจ้งเตือน** → `submitNotice()` → `sendRenewalNotice(policyId)` fires on a single click, no confirm, no
  preview, no quote-exists check (`RenewalDetail.vue:486-489`, `useRenewalActions.ts:166-176`).

## Test-data selection (ask DB / the queue first)
- **P-ACTIVE-SOON**: an `active` policy expiring < 60 days, no live renewal child. (Main happy path + bugs #1,#4,#6,#7.)
- **P-EXPIRED**: a policy with `status='expired'`, no live child. (Bug #3 — queue exclusion.)
- **P-CARETAKER-DIFF**: an active policy whose source `writing_agent_id` ≠ `customer.assigned_agent_id`. (Bug #7.)
  SQL to find: `SELECT p.id FROM policies p JOIN customers c ON c.id=p.customer_id
  WHERE p.status='active' AND c.assigned_agent_id IS NOT NULL AND c.assigned_agent_id<>p.writing_agent_id LIMIT 5;`
- **P-WITH-QUOTE**: an active policy taken through the pipeline to `quote_prepared` (a `renewalQuotePrepared` event
  with a real `documentId` + annualPremium≠source). Create via the prepare-quote panel. (Bug #5 premium-source.)
- **P-NO-EMAIL**: active policy whose customer has no email. (Bug #6 silent agent fallback.)
- **P-MULTI**: a customer with ≥2 active policies. (Finding #13 wrong-source risk.)

Every probe below records: (a) screenshot, (b) relevant API request/response from the network panel,
(c) the derived `renewalStage` + any event rows written. Probes that create a draft MUST delete it after
(and re-read the source's stage) — flagged **[CREATES DRAFT]**.

---

## Probe battery (ranked; top of list = highest impact / re-confirm Tier-2 first)

### P1 — "renewed" sticks after draft delete (Tier-2 #1 + #3 combined)  **[CREATES DRAFT]**
Steps: Open P-ACTIVE-SOON `/policies/:id/renewal` → note stage (should be not_started/contacted) and that it
appears in `/policies/expiring`. Click **ต่ออายุทันที** → wizard opens, wait for the "บันทึกฉบับร่างแล้ว" toast
(the autosave; URL changes to `/policies/edit/<childId>`). Go back to the source's renewal page → observe badge.
Then DELETE the child draft (wizard → ลบฉบับร่าง). Reload source renewal page AND reload `/policies/expiring`.
Hypothesis: after the autosave the source shows **"ต่ออายุแล้ว"** (green) and leaves the expiring queue; after
deleting the draft it STAYS "ต่ออายุแล้ว" and STAYS out of the queue (no live child, but `renewal_started_at` set).
PASS = badge reverts to actionable AND policy returns to queue. FAIL = stuck renewed / invisible.

### P2 — Draft created with ZERO user intent (autosave fires recordLink)  **[CREATES DRAFT]**
Steps: Open P-ACTIVE-SOON renewal → **ต่ออายุทันที** → on the wizard, DO NOT edit/confirm anything; just wait ~2s.
Watch the network panel for `POST /api/v1/policies`. Immediately navigate away. Re-open source renewal page.
Hypothesis: the draft auto-persists and `renewalStarted` fires with no deliberate "save"/"confirm" — the source is
already "renewed" even though the operator only *looked* at the wizard. PASS = no event/no draft until an explicit
save. FAIL = event+draft exist from merely opening the wizard.

### P3 — Expired policy excluded from queue + lies on direct open (Tier-2 #3)
Steps: Confirm P-EXPIRED is NOT in `/policies/expiring` (search by policyNo). Then open its renewal page directly
`/policies/<P-EXPIRED-id>/renewal`. Read the stage badge, `daysRemaining`, and the เบี้ยรายปี source.
Hypothesis: absent from the queue entirely; on direct open the page shows **"ยังไม่ดำเนินการ" + "0 วัน"**
(synthetic fallback) instead of real overdue days / real stage. PASS = appears in queue as overdue with correct
negative days. FAIL = invisible in queue and/or misreports stage+days on direct open.

### P4 — ต่ออายุทันที uses LAST-YEAR premium even when a prepared quote exists (Tier-2 #5)  **[CREATES DRAFT]**
Steps: Take P-WITH-QUOTE through prepare-quote with a premium clearly ≠ source (e.g. source 10,000 → notice 13,500),
submit "สร้างใบเตือน PDF + บันทึก". Confirm the compare table shows the new figure. Now click **ต่ออายุทันที**.
In the wizard read เบี้ยรวม/เบี้ยสุทธิ and the amber renewal banner.
Hypothesis: the draft IS prefilled from the latest prepared quote (`RenewalBlueprint::latestQuote` → 13,500) —
BUT verify: if the quote lacks a valid `documentId` or annualPremium≤0 it silently falls back to source
`annual_premium` (10,000) with no cue. Also compare early-stage (no quote): ต่ออายุทันที at `not_started` must use
source premium. PASS = draft always reflects the newest prepared quote and the banner names the price source.
FAIL = wrong/stale premium with no on-screen "ใช้ราคาจาก…" indication.

### P5 — Writing agent silently reassigned to caretaker (Tier-2 #7)  **[CREATES DRAFT]**
Steps: Open P-CARETAKER-DIFF renewal (note source ตัวแทน in the summary = agent X). Click **ต่ออายุทันที** →
in the wizard, read the ผู้เขียน/ตัวแทน (writingAgentId) field.
Hypothesis: the draft shows the caretaker (agent Y) as writing agent, NOT source agent X, and there is **no
warning anywhere** (`agentFromCaretaker` unused in UI). PASS = source agent carried by default OR a visible
"ตัวแทนเปลี่ยนจาก X → Y" notice. FAIL = silent swap → commission misattribution.

### P6 — ส่งแจ้งเตือน fires with no confirm, before any quote (Tier-2 #6)
Steps: Open P-ACTIVE-SOON at `not_started` (no notice yet). Click the toolbar **ส่งแจ้งเตือน** once.
Watch network for `POST .../renewal-notice` (or equivalent) and read the toast.
Hypothesis: a real email send fires immediately on one click with no confirm dialog and no "quote exists" guard;
if the customer has no email it silently routes to the agent (toast "ส่งถึงตัวแทน" only, auto-dismiss 3.5s).
PASS = confirm/preview before sending AND disabled until a notice exists. FAIL = one-click send with no guard.

### P7 — Notice to a customer with no email silently goes to the agent (Tier-2 #6 sibling)
Steps: Open P-NO-EMAIL renewal. In the ส่งใบเสนอราคาให้ลูกค้า (send_quote) panel observe the amber "ลูกค้ายังไม่มี
อีเมล" hint. Then click toolbar **ส่งแจ้งเตือน**. Read the toast and the recipient in the network response.
Hypothesis: send succeeds and routes to the agent; the only signal is a 3.5s toast "ส่งถึงตัวแทน (ลูกค้าไม่มีอีเมล)".
PASS = persistent, unmissable "sent to agent, not customer" state. FAIL = ephemeral toast only.

### P8 — New term date boundary: overlap + Buddhist/overflow check
Steps: Open a renewal draft (reuse P1's child before deleting, or P-ACTIVE-SOON). Compare source
effective–expiry vs the draft's effective–expiry (wizard Party/term fields). Specifically test a source whose
expiry is a month-end / Feb-29-adjacent date if one exists.
Hypothesis: new `effective` == old `expiry` (same calendar day → 1-day double-cover if expiry is inclusive);
new `expiry` = effective + N months with no overlap/gap flag on screen; dates render in Gregorian (confirm the UI
isn't double-converting to พ.ศ.). Also cross-check the PDF notice's printed new-term window vs the draft's (two
different date helpers — `addMonthsIso` setMonth vs backend `addMonthsNoOverflow`).
PASS = coherent, non-overlapping term shown prominently + PDF matches draft. FAIL = overlap/gap, no cue, or
PDF term ≠ draft term on month-end dates.

### P9 — Double-renewal guard: can two live children exist?  **[CREATES DRAFT ×2]**
Steps: From P-ACTIVE-SOON create a renewal child (ต่ออายุทันที, let autosave persist). Return to source renewal
page → try ต่ออายุทันที again. Also try from the source-search modal and via direct `/policies/new?renewFrom=<id>`.
Hypothesis: the 2nd attempt is blocked by `RenewalService::assertRenewable` → 422 `already_renewed` (frontend shows
`renewal-blocked` panel with "เปิดฉบับนั้นแทน"). Verify the guard holds across all three entry points, and that the
detail page shows the "ไปที่ร่าง" chip rather than a fresh renew button. PASS = exactly one live child enforced
everywhere. FAIL = a second live child can be created from any path.

### P10 — What copies vs resets (field-level renewal fidelity)  **[CREATES DRAFT]**
Steps: Open a renewal draft from a policy that HAS: riders, beneficiaries, outstanding endorsements, a payment
history, a cancel/refund history, and installment plan. In the wizard inspect each section; cross-check against
`RenewalBlueprint::CLEAR` (should be null) and the copied relations.
Hypothesis per the blueprint — SHOULD carry: product, riders, beneficiaries, premium (from quote or source),
coverage, premium_mode, risk/license. SHOULD clear: application_no, policy_no, all dates, payment/paid totals,
cancel/refund fields, approval/mailing/delivery, endorsement_count→0, commission snapshot. VERIFY nothing stale
leaked: no old issue_date, no carried `total_premium_paid`, no old endorsements on the draft, commission fields
blank. Also confirm the `mustConfirm` amber rings appear on premium/dates/coverage/license and that the
"ยืนยันเงื่อนไข" checkbox gates them. PASS = CLEAR list all empty, carry list all present, confirm gating works.
FAIL = any cleared field carries over, or a must-confirm field isn't ring-flagged.

### P11 — RenewalDetail 500-row window correctness (finding #9)
Steps: (If a large tenant is available) open the renewal page for a policy known to be beyond the 500 most-recent
expiring rows, or one that is `active` but far-future (>3650d — none) — simpler: pick a policy and compare the
stage shown on `/policies/expiring` vs the stage on its `/policies/:id/renewal`.
Hypothesis: for any policy not returned in the 500-row window the detail page silently renders the synthetic
`not_started/0d` row — wrong stage/days/premium — with no error. PASS = detail always matches the queue's derived
stage. FAIL = divergence or synthetic fallback on a real policy.

### P12 — prepare-quote dueDate / validUntil default to OLD expiry (finding #11)
Steps: Open P-EXPIRED (or P-ACTIVE-SOON near expiry) → open จัดทำใบเตือน (prepare_quote) panel. Read the prefilled
วันครบกำหนดชำระ and ราคานี้ใช้ได้ถึง.
Hypothesis: both default to the policy's OLD expiry date — i.e. already in the past for an expired policy, and
identical to each other. PASS = dueDate ≈ new effective/today+N, validUntil a future window. FAIL = both = old expiry.

### P13 — Manual "ทำนอกระบบแล้ว" stage jump has no guard (finding #8)
Steps: Open P-ACTIVE-SOON at `not_started`. In the "ทำนอกระบบแล้ว" row click **ส่งให้ลูกค้าแล้ว (quote_sent)**
directly (skipping all intermediate steps). Observe the stepper + toast.
Hypothesis: the stepper jumps straight to the last pre-renew step with only a generic "บันทึกสถานะแล้ว" toast, no
"this skips N steps / are you sure", and no undo from this UI (event-derived + append-only).
PASS = confirm on multi-step jumps + an undo path. FAIL = irreversible silent jump.

### P14 — Source-search modal off-by-one date + wrong-source risk (findings #12,#13)
Steps: Open the renewal source-search modal (from the wizard's "เลือกกรมธรรม์อื่น" or the renew entry). For
P-MULTI, observe rows for one customer. Check the expiry date + "expires in N days" vs the policy's real expiry
(especially near local midnight — modal uses `new Date('YYYY-MM-DD')` = UTC).
Hypothesis: expiry can show one day early and "N days" off-by-one; multiple near-identical rows for one customer
with only product/expiry/period to disambiguate and no premium column → easy wrong pick (and wrong pick + P1 =
wrong source stuck "renewed"). PASS = dates match RenewalDetail's and rows are unambiguous. FAIL = off-by-one or
ambiguous rows.

### P15 — Clarity audit for an average employee (prompt Q8)  [observational, no writes]
Steps: As a first-time operator, open P-WITH-QUOTE renewal and then ต่ออายุทันที. Without reading code, answer:
(1) Is it obvious WHICH premium the renewal will use (last year vs the prepared notice)? (2) Is it obvious what
must be reviewed/confirmed before issuing? (3) Is it obvious the renewal isn't "done" until the draft is saved?
(4) Does anything warn the agent changed?
Hypothesis: price source is ambiguous (two renew buttons, same action, no price-source banner on the draft),
"renewed" badge appears before issue, agent swap is invisible. PASS = all four obvious. FAIL = any unclear.

---

## Cleanup contract
Any probe marked **[CREATES DRAFT]** must, at the end: delete every draft/child it created, THEN re-read the
source policy's `renewalStage` and queue membership and record whether it recovered. P1 is specifically the test
of whether that recovery happens — for all OTHER create-draft probes, a source left stuck "renewed" after cleanup
is itself a FAIL of P1 and must be noted.
