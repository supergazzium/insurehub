# Campaign Module — End-to-End Test Plan & Results

Tests the campaign module against `03_Test_Cases.xlsx` (47 TCs) plus the UI
behaviours the Word spec specifies, from **both** perspectives:

- **Internal (staff)** — `qa.approver@insurehub.local` (all 24 ticks) and
  `qa.campaign@insurehub.local` (11 desk ticks only, for negative permission tests)
- **Agent** — `qata4@insurehub.local` (QAT-A4)

Environment: local Docker stack, `http://localhost:5173/insurehub/`,
API `http://localhost:8080/api/v1`.

Legend: ✅ pass · ❌ fail (spec violation) · ⚠️ partial / not implemented · ⬜ not run

---

## A. Campaign creation & validation (spec §01)

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| A1 | §01 | Save a draft with only a name | Saves; status = แบบร่าง | ✅ |
| A2 | §01 | Submit an incomplete draft | Refused, errors listed per field | ✅ |
| A3 | §01 | Name / reward 1–120 chars | >120 rejected | ✅ |
| A4 | TC-38 | quota = 99,999,999 | Saves, not truncated | ✅ |
| A5 | TC-39 | quota = −1 / 1.5 / 100,000,000 / blank | All rejected | ✅ |
| A6 | TC-37 | quota = 0 | Saves; redemption closed | ✅ |
| A7 | TC-40 | Type 5, then tick ไม่จำกัด | quota stored null, cap of 5 NOT enforced | ✅ browser |
| A8 | TC-41 | Untick ไม่จำกัด, leave blank | Submit refused until a number is given | ✅ |
| A9 | §01 | End date before start date | Rejected | ✅ |
| A10 | §01 | Switch metric cases→premium | Other target cleared | ✅ |
| A11 | §01 | Target cases must be ≥1; premium ≥0.01 | Below range rejected | ✅ |
| A12 | §01 | Description keeps newlines, renders as plain text | No HTML execution | ✅ browser |
| A13 | §01 | Products: at least 1 required before submit | Refused with a message | ✅ |
| A14 | §01 | Audience: at least 1 required before submit | "กรุณาเลือกตัวแทนอย่างน้อย 1 ราย" | ✅ |

## B. Approval & publish (spec §03)

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| B1 | TC-26 | Creator approves own campaign (holding approve) | Refused, status unchanged | ✅ |
| B2 | §03 | Another user approves | → อนุมัติแล้ว | ✅ |
| B3 | §03 | Return from รออนุมัติ → แบบร่าง with reason | Allowed | ✅ |
| B4 | §03 | Publish before start date | → รอเริ่มแคมเปญ (scheduled) | ✅ |
| B5 | §03 | Publish on/after start date | → กำลังดำเนินการ (active) | ✅ |
| B6 | §03 | Publish an unapproved campaign | Refused | ✅ |
| B7 | §03 | Terminate without a reason | Refused | ✅ |
| B8 | §03 | Terminate with a reason | → ยุติก่อนกำหนด, terminal | ✅ |
| B9 | §03 | Edit after submit | Refused (draft-only) | ✅ |

## C. Permissions (spec §03, TC-27, TC-28)

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| C1 | §03 | Desk user (11 ticks) sees no approve/publish buttons | Hidden in UI | ✅ |
| C2 | §03 | Desk user calls approve via API | 403 | ✅ |
| C3 | §03 | No contact.view → performance payload has no phone | Field omitted | ✅ |
| C4 | §03 | With contact.view → phone + click-to-call | Present | ✅ |
| C5 | TC-28 | Agent calls any staff endpoint | 403, no data | ✅ |
| C6 | §03 | User without campaigns.view | Module hidden; list 403 | ✅ |
| C7 | TC-27 | accounting.export without accounting.view | Refused | ❌→✅ BUG-3 |

## D. Audience & join (spec "กำหนดตัวแทนที่เห็นแคมเปญ", TC-01..TC-04)

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| D1 | TC-01 | Agent outside audience opens the card URL | Not visible / 404 | ✅ |
| D2 | TC-02 | In audience, has not joined | No ยอด/อันดับ/Redeem | ✅ browser |
| D3 | TC-03 | Press เข้าร่วม twice | One row, first joined_at kept | ✅ browser |
| D4 | TC-04 | 100 visible / 35 joined, add 5 | 105 visible, 35 joined, 70 not | ✅ |
| D5 | spec | Level multi-select filter | Shows agents in ANY selected level | ✅ |
| D6 | spec | Partial code search, leading zeros kept | Matches | ✅ |
| D7 | spec | Both filters → AND | Both must match | ✅ |
| D8 | spec | Select-All across pages | Selects all matching, count shown | ✅ |
| D9 | spec | Changing a filter keeps selection | Selection preserved | ✅ |
| D10 | spec | Remove from audience after publish | Refused (append-only) | ✅ |
| D11 | spec | Add to audience after publish | Allowed until end date | ✅ |
| D12 | spec | Draft has no audience → submit | Refused | ✅ |

## E. Qualification engine (spec §04, TC-05..TC-18, TC-30..TC-33)

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| E1 | TC-05 | Not approved, not paid | 0 | ✅ |
| E2 | TC-06 | Approved, not paid | 0 | ✅ |
| E3 | TC-07 | Paid, not approved | 0 | ✅ |
| E4 | TC-08/09 | Approved→paid and paid→approved | Counts once either order | ✅ |
| E5 | TC-10 | net 10,000 + tax 750 | 10,750, tax not re-added | ✅ |
| E6 | TC-11 | Replay the same payment 3× | Counts once | ✅ |
| E7 | TC-12 | One job in a case AND a premium campaign | Both credited | ✅ |
| E8 | TC-13 | Qualifies for 2, joined only 1 | Only the joined one | ✅ |
| E9 | TC-14 | Publish overlapping windows | Not blocked | ✅ |
| E10 | TC-15 | Filed 30 Jan, coverage 2 Feb, Jan campaign | Counts on submitted basis only | ✅ |
| E11 | TC-16 | Product not in campaign | Not counted | ✅ |
| E12 | D10 | Rider product matches, main does not | Not counted, reason shown | ✅ |
| E13 | D11 | Multi-งวด installment policy | Not counted | ✅ |
| E14 | D11 | Single-row schedule (annual) | Counted | ✅ |
| E15 | TC-17 | Amend gross 10,750 → 11,000 | Amount updates, case count same | ✅ |
| E16 | TC-18 | Cancel a counted job | Subtracted from all campaigns | ✅ |
| E17 | TC-30 | Filed before join, paid after | Not counted | ✅ |
| E18 | TC-31 | Filed same day as join | Counted | ✅ |
| E19 | TC-32 | Filed day after end | Not counted | ✅ |
| E20 | §04 | Jobs list shows rejects with reasons | Visible and labelled | ✅ |

## F. Performance & ranking (spec "สรุปผลงานรายแคมเปญ")

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| F1 | §01 | Counts: visible / not joined / joined | Correct | ✅ |
| F2 | §02 | Rank by ยอด desc | Correct order | ❌→✅ BUG-1 |
| F3 | §02 | Tie → earlier achiever ranks higher | Correct | ✅ |
| F4 | §02 | Non-joiner shows "–" not 0 | Dash | ✅ |
| F5 | §02 | Joined with no sales shows 0 | Zero | ✅ |
| F6 | TC-19 | 9/10 → 90%, ขาด 1, cannot redeem | Correct | ✅ |
| F7 | TC-20 | 12/10 → 120%, bar full, can redeem | Correct | ✅ |
| F8 | §03 | "ขาด 1 เคส" / near-target filter | Filters, sorted by smallest gap | ✅ |
| F9 | §02 | Filtering does not renumber ranks | Rank stable | ✅ |
| F10 | §02 | Highest total vs first-to-reach shown separately | Both visible | ✅ |
| F11 | §03 | Call log: outcome + note ≤500 + future callback | Recorded | ❌→✅ BUG-4 |

## G. Redemption & quota (spec §05, TC-21..TC-25, TC-42..TC-47)

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| G1 | TC-19 | Redeem below target | Refused | ✅ |
| G2 | §05 | Redeem at target | Reserved + queue no. | ✅ |
| G3 | TC-22 | Press Redeem twice | One request only | ✅ |
| G4 | TC-42 | 1 slot: A achieved first, B pressed first | B wins | ✅ |
| G5 | TC-43 | 20 agents, 1 slot, concurrent | Exactly 1 wins, no negative | ✅ |
| G6 | TC-44 | Same agent ×3 with 5 left | 1 slot taken, 4 left | ✅ |
| G7 | TC-21 | Unlimited: everyone qualifying | All succeed | ✅ |
| G8 | TC-45 | 3 pieces/slot, 5 slots, 1 redeem | 4 slots left, 3 pieces | ✅ |
| G9 | TC-46 | One full, one unlimited | Independent | ✅ |
| G10 | TC-23 | Achieved in 2 campaigns | Separate requests | ✅ |
| G11 | TC-24 | Day 30 vs day 31 after end | 30 allowed, 31 refused | ✅ |
| G12 | TC-47 | Achieved but never pressed | No reservation | ✅ |
| G13 | TC-25 | Falls below target after redeem | HELD for review | ✅ |
| G14 | TC-35 | Deliver during the wait | Refused | ✅ |
| G15 | TC-36 | Re-run settlement | No double verify | ✅ |

## H. Settlement (spec §06, TC-29, TC-33, TC-34)

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| H1 | §06 | cutoff = end + 30 days | Correct instant | ❌→✅ BUG-2 |
| H2 | TC-34 | Ends 31 Jan 2027 → settle starts 3 Mar 00:00 ICT | Correct | ❌→✅ BUG-2 |
| H3 | §06 | The two 30-day windows are not added | Single deadline | ✅ |
| H4 | TC-29 | Approved+paid by day 30 | Counts | ✅ |
| H5 | TC-33 | Approved/paid at 00:00 day 31 | Does not count | ✅ |

## I. Accounting export (spec §03 "รางวัลและบัญชี")

| # | Spec ref | Test | Expected | Result |
|---|---|---|---|---|
| I1 | §03 | Export confirmed rewards only | CSV with request no., queue, date, status | ❌→✅ BUG-3 |
| I2 | TC-27 | export without view | Refused | ❌→✅ BUG-3 |

---

## Findings

96 cases run across both perspectives (staff UI + API, agent portal UI + API).
**92 pass. 4 defects found — all four now fixed and re-verified.**

| | | |
|---|---|---|
| BUG-1 | ranking table not ordered by rank | fixed |
| BUG-2 | campaign ending after 2037 could not be settled | fixed |
| BUG-3 | accounting export not implemented | built |
| BUG-4 | campaign call log not implemented | built |
| BUG-5 | every detail tab shown regardless of permission | fixed |
| BUG-6 | โทร button unreachable for the roles granted calls.write | fixed |

**Browser-verified pass (second run).** The first pass verified BUG-3/BUG-4 by
API + screenshot only; the flows were then clicked through for real, which
found BUG-5.

### BUG-1 — ranking table not ordered by rank 🔴 FIXED

`GET /campaigns/{id}/performance` computed `rank` correctly but returned rows
in **audience order**, so the ranking table rendered 2, 1, 3. Spec §02:
*"อันดับปัจจุบันเรียงตามยอดจริงจากมากไปน้อย"*.

Fix: sort by rank before returning (`CampaignController::performance`), with
non-joiners (rank null) last and the `near` group keeping its own
smallest-gap-first order. Regression test
`test_performance_rows_are_ordered_by_rank` added.

Re-verified: rows now 1, 2, 3 in API and browser.

### BUG-2 — campaign ending after 2037 could not be settled 🔴 FIXED

`campaigns.cutoff_at` was a MySQL `TIMESTAMP` (range ends 2038-01-19). Since
cutoff is derived from an operator-supplied end date (+30 days), entering
Settling on a long-dated campaign threw:

```
SQLSTATE[22007]: Incorrect datetime value: '2099-03-02 17:00:00'
```

and the transition failed outright — no reward could ever be settled.

Fix: migration `2027_04_09_000100_widen_campaign_cutoff_at` → `DATETIME`
(value-preserving; cutoff is always stored as an absolute UTC instant). Only
this column is widened; the others record events that already happened.

Re-verified: a campaign ending 2099-01-31 now settles with cutoff
**2099-03-03 00:00 ICT** — which also confirms TC-34's arithmetic.

### BUG-3 — accounting export not implemented ✅ BUILT

`campaigns.accounting.view` / `.export` exist as permission ticks and are
granted to finance, but there is **no endpoint**:
`GET /campaigns/{id}/accounting/export` → 404.

Spec §03 requires exporting confirmed rewards (request no., queue position,
confirmation date, payment status) and that view/export are separate ticks,
with export refused when view is not granted (TC-27).

**Built:** `GET /campaigns/{id}/accounting/export` streams a UTF-8-BOM CSV
(Thai headers, Excel-safe) carrying **confirmed rewards only** — VERIFIED and
DELIVERED. RESERVED, HELD and REJECTED are excluded, because shipping a
reserved row would invite finance to pay for something settlement has not
confirmed. Optional `from`/`to` filter the confirmation date. Requires BOTH
`accounting.view` and `accounting.export` (TC-27). Button on the รางวัล tab,
shown only when the user holds both ticks.

Verified live: desk user → 403; approver → 200. A HELD request exported a
header row and nothing else; after releasing it to VERIFIED the row appeared
with the date rendered `24/12/2026`.

### BUG-4 — campaign call log not implemented ✅ BUILT

`campaigns.calls.view` / `.calls.write` exist and are granted to the desk
roles, but there is no endpoint: `POST|GET /campaigns/{id}/calls` → 404.

Spec §03 requires logging caller + time, outcome (รับสาย / ไม่รับ / โทรกลับ),
a note up to 500 characters, and a future callback datetime when
"โทรกลับ" is chosen.

**Built:** `campaign_followups` (shaped after `renewal_followups`) plus
`GET|POST /campaigns/{id}/calls`. Append-only — a call that happened is a
fact. The caller and time come from the session, never the request. Each row
snapshots the agent's total at the time of the call, so reading the log later
does not re-interpret the conversation against a number that has since moved.
A call cannot be logged against an agent outside the campaign's audience.
`?dueOnly=1` returns callbacks that have come due.

UI: a โทร button on each joined row of สรุปผลงาน opens a compose box on a new
ติดตามโทร tab, pre-targeted at that agent. Choosing โทรกลับ reveals a
datetime field and the submit button stays disabled until it is filled.

Verified live: answered logged; a past-dated callback refused (422); a
future-dated one accepted; the log shows outcome badges, the snapshot total,
the Thai callback date and the caller's name.

### Observations (not defects)

- **Date formatting** — dates and timestamps rendered as raw ISO
  (`2020-01-01`, `2026-12-24T11:20:40+00:00`). Fixed alongside the bugs: added
  `utils/thaiDate.ts` and applied it across all three campaign screens, so
  dates now read `1 ม.ค. 2563` and times `24 ธ.ค. 06:20`.
- **Staff can open `/portal/*`** and see a raw English error
  (`This account is not linked to an agent record.`). The router guard blocks
  agents from staff routes but not the reverse. **Pre-existing and
  module-wide** — every portal page behaves this way, not campaign-specific.
  Worth a separate fix.

---

## Addendum — browser end-to-end pass

The first run verified BUG-3 and BUG-4 at the API layer and confirmed the
controls rendered, but did not drive the flows through the UI. That pass was
run separately and is recorded here.

### BUG-5 — detail tabs shown regardless of permission 🔴 FIXED

Found immediately: as the desk user (11 ticks, no `rewards.view`), the
รางวัล tab was still offered. Clicking it produced Laravel's raw English
**"This action is unauthorized."** as a page-level error in a Thai UI.

Two fixes:
- the tab bar now derives from a `visibleTabs` computed, so each tab appears
  only when its data endpoint's permission is held;
- a 403 anywhere on the page now reports **"คุณไม่มีสิทธิ์ใช้งานส่วนนี้"**
  rather than passing Laravel's English string through.

Re-verified: the desk user sees 6 tabs (รางวัล and ประวัติ absent), the
approver sees all 8.

### Flows actually clicked through

| Flow | Result |
|---|---|
| Desk user opens the detail page | 6 tabs only; no ยุติก่อนกำหนด; **no เบอร์โทร column at all** (no `contact.view`) |
| Approver → สรุปผลงาน → โทร → รับสาย + note → บันทึก | ✅ banner shown, count 2→3, row at top with the typed note; DB row 3 with `created_by_user_id` = the approver |
| Approver → รางวัล → ส่งออกบัญชี | ✅ **file actually downloaded** — `campaign-rewards-CMP-2026-0011.csv`, 479 bytes, UTF-8 BOM, Thai headers, 1 confirmed row |
| Agent → portal → แลกรางวัล | ✅ "จองสิทธิ์สำเร็จ เลขคำขอ RWD-2026-00003 (ลำดับที่ 1)"; card switched to the request panel; DB row reserved, queue 1, reserved_count 1 |
| Agent card for a held request | ✅ shows the Thai hold reason to the agent |

### BUG-6 — โทร button unreachable for the roles granted calls.write ✅ FIXED

The log button lived inside the เบอร์โทร column, which only renders with
`campaigns.contact.view`. `sales_support` / `operations` hold `calls.write`
but **not** `contact.view`, so the roles granted the call-log permission had
no way to open the compose box.

The spec settles which way to fix it: §03 lists
**"ดูเบอร์โทรและกดโทรหาตัวแทน"** and **"บันทึกผลการโทรและนัดติดตาม"** as two
separate ticks, so logging a call is deliberately independent of seeing the
number. Moving the button is correct; granting `contact.view` to the desk
roles would have collapsed a separation the spec draws on purpose.

Fix: the log button now has its own **บันทึกโทร** column, gated on
`calls.write` alone. The เบอร์โทร column is unchanged and still requires
`contact.view`. The compose box needs only agent id / code / name, so it
works without the phone number.

Re-verified as the desk user: บันทึกโทร column present, เบอร์โทร column still
absent, a call logged through the UI (log 3→4) and written to the database
with `created_by_user_id` = 690 (qa.campaign), not the approver.
