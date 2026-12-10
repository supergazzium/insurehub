# ค่าคอม tab redesign — AgentViewPage (v2)

Design proposal for the commission ("ค่าคอม") tab on the agent detail page.
Status: **proposal for review — not implemented.** Investigation was read-only on
localhost against live data (agents 400 / IN240454 and 132 / IN210103).

File under redesign: `frontend/src/pages/agents/AgentViewPage.vue`, block
`v-else-if="tab === 'commission'"` (≈ lines 686–814) plus the `<script setup>`
commission state (lines 118–122, 286–320).

---

## Revision note (what changed from v1)

v1 built **one union table of `pending.ready ∪ pending.waiting ∪ ledger`**, led
with a **"พร้อมจ่ายรอบถัดไป" (next-payout)** forecast hero, and made the status
cards (incl. พร้อมจ่าย) the primary filter over that union. Per new user direction
this revision changes three things:

1. **DROP "next payout" entirely.** No พร้อมจ่ายรอบถัดไป hero, no next-cycle
   forecast card, no `pending.ready` in the main view. The agent does not need to
   be told when/how much the next payout is.
2. **KEEP รอเงื่อนไข (waiting).** This is the one forward-looking thing agents DO
   want — which commissions are held and *why* (`reasons[]`). It stays visible and
   actionable, as a **clearly-separated, labeled "ค้างเงื่อนไข" block with its own
   subtotal** — **NOT** merged into the ledger/stream totals.
3. **Ledger-centric.** The page now centers on what the agent has actually EARNED
   (the ledger — ลงบัญชีแล้ว), with สถานะ as a column. Because we no longer lead
   with the forward forecast, the two-population mismatch (§2) stops mattering for
   the headline: the **main table = the ledger only** (not a union). Cards = the
   streams the agent cares about and they filter the one table directly below them.

Net effect: the main backbone is **ledger streams → one ledger table**; รอเงื่อนไข
is a sidecar block; next-payout forecast is gone.

---

## 1. The problem (confirmed in-browser, still valid)

The current tab stacks **three sections, each with its own list**, and the lists
compete:

| # | Section (Thai) | Orientation | Data source |
|---|---|---|---|
| 1 | **ค่าคอมของตัวแทน** — 3 status cards + "พร้อมจ่ายรอบถัดไป" table + "รอเงื่อนไข" list | STATUS (ready / waiting / paid) | `pending` (`AgentCommissionPending`) — policy payout engine, same source as `/portal/earnings` |
| 2 | **ยอดขาย & ค่าคอมมิชชั่น** — 2 stream cards + 3 filter chips + the ledger table | TYPE / STREAM (direct / referral) | `commission.ledger` (`AgentCommissionLedgerRow[]`) — accrued ledger |
| 3 | **ประวัติการจ่ายค่าคอม** — paid batches + PDF | SETTLED HISTORY | `payoutBatches` (`AgentPayoutBatchRow[]`) |

**The user's exact complaint, reproduced:** the filter chips / stream cards in
section 2 control the **ledger table**, which sits *far down the page below
section 1's separate lists*. Clicking "ค่าแนะนำตรง" while looking at section 1's
amber list changes nothing visible — the filter appears to "do nothing" because
its target table is elsewhere on the page. Screenshot
`400-commission-filter-direct-active.jpg` captures this exactly: the filtered
ledger (2 rows) is at the bottom while an unaffected "รอเงื่อนไข" list sits above
it.

Two problems compound:

- **Adjacency**: the control (chips/cards) is glued to section 2, but the first
  list a scrolling user meets after clicking is section 1's list, which the
  control does not touch.
- **Duplication feeling**: both section 1 and section 2 read as "lists of this
  agent's commissions" with an inconsistent filter.

The user's ask (unchanged): fold **สถานะ (status) + รายการ (item) + ประเภท (type)**
into **ONE intuitive table + highlight cards**, with cards as the primary filter
and the table right beneath them.

---

## 2. Data recap — the two populations (why we DON'T merge totals)

Re-confirmed live (Dec 2026). The two sources are **two different populations**,
not two views of the same rows:

**Agent 400 (IN240454), rich:**
- `commission.ledger` = **13 rows**, `totals.grandTotal` = **฿17,303.00**. Streams:
  ค่าแนะนำตรง (direct) **฿10,500.00** / Referral (mgm) **฿6,803.00**. Mostly 2020
  accruals, **plus a fresh current-dated endorsement** (`9 ธ.ค. 2569 · ค่าคอมสลักหลัง
  · ฿300×1% · ฿3.00`) — so the ledger is no longer purely historical.
- `pending.waiting` = **3 rows**, `waitingAmount` = **฿4,022.56**
  (reasons seen live: `ลูกค้ายังไม่ชำระ`, `ยังไม่ตั้งอัตราค่าคอม`).
  `pending.ready` = 13 rows / ฿19,740.14 → **dropped from the view** per this revision.
- `payoutBatches` = **1 batch** (฿13,520.00 net).

**Agent 132 (IN210103), sparse but revealing:**
- `ledger` = **2 ENDORSEMENT rows** on policy **509-1037423**:
  `฿-8,000.00 × 0%` and `฿2,000.00 × 0%`. **Important rendering fact re-confirmed:**
  on these rows the **`amount` (ยอด) column is ฿0.00** (rate is 0%), and the
  **sign lives in `basePremium` (ฐาน): `฿-8,000.00`**. So "± clawback visibility"
  must come from the **ฐาน×เรท cell**, not only from ยอด — the amount can be ฿0 on a
  0%-rate endorsement. `grandTotal` = ฿0.
- `pending.waiting` **also** contains 509-1037423 twice ("ลูกค้ายังไม่ชำระ
  (ชำระบางส่วน)"). Same policy, different facet, not dedupable.

### The decision (revised)

Because next-payout is gone and the backbone is ledger-centric, we **do not build a
union table**. Instead:

- **Main table = `commission.ledger` only** (what was earned / ลงบัญชีแล้ว), with a
  **สถานะ column** derived from ledger fields.
- **รอเงื่อนไข (`pending.waiting`) = a separate, labeled sidecar block** with its own
  subtotal, **excluded from every stream/ledger/card total** (stated explicitly in
  §3c so no double-count).

This sidesteps the v1 caveat entirely: we never sum two populations into one number.
The ledger grandTotal is the headline; waiting is shown but never added to it.

#### ledger สถานะ taxonomy (honest, 2 states — each traceable to a real field)

| สถานะ chip | Field logic | Colour |
|---|---|---|
| **ลงบัญชีแล้ว** (accrued) | `commission.ledger[]` where `status !== 'settled'` | sky |
| **จ่ายแล้ว** (settled in ledger) | `commission.ledger[]` where `status === 'settled'` | slate |

> **Caveat kept (footnote under the table):** `settled` on migrated ledger rows means
> "closed in the legacy ledger," **not** "appears in a downloadable payout batch." The
> only authoritative "money that left" record is §3d (ประวัติการจ่าย + PDF). One line
> under the table footnotes this so nobody reads "จ่ายแล้ว" as "has a payout slip."

(We intentionally do NOT add พร้อมจ่าย/รอเงื่อนไข as ledger-table statuses — those are
`pending` population, kept out of the ledger table. รอเงื่อนไข gets its own block; ready
is dropped.)

---

## 3. Proposed design

### 3a. Stream cards (the primary filter — directly above the one table)

A single card row at the very top of the tab. Cards are **toggle filters** that
drive the ledger table *immediately below them* (fixing the adjacency complaint).
All totals are **signed** so endorsement clawbacks net in.

```
┌───────────────────┬───────────────────┬───────────────────┬───────────────────┐
│ ขายเอง (direct)    │ ทีม-Referral (mgm) │ สลักหลัง (±)        │ รวม (ledger)       │
│ ฿10,500.00        │ ฿6,803.00         │ ฿3.00             │ ฿17,303.00        │
│ n รายการ           │ n รายการ           │ n รายการ           │ 13 รายการ          │
│ [sky]             │ [violet]          │ [teal]            │ [brand, ro]       │
└───────────────────┴───────────────────┴───────────────────┴───────────────────┘
      ↑ click = filter table to that stream (toggle)         ↑ click = clear (ทั้งหมด)
```

- **ขายเอง (direct)** and **ทีม-Referral (mgm)** = the two streams from `rowStream()`
  / `streamTotals` (split by `sourceAgentCode === ownCode`). Single-select toggle:
  click to filter the table to that stream, click again to clear.
- **สลักหลัง (±)** = optional 3rd card. A *cross-cutting* filter: all ledger rows
  with `payoutType === 'ENDORSEMENT_COMMISSION'` regardless of stream, so the agent
  can isolate clawbacks/adjustments. Its total is the signed sum of endorsement
  rows (can be negative). If a program dislikes the extra card it can be demoted to
  a chip — but it answers "what adjustments hit me?" cleanly, so default = show it.
- **รวม (ledger)** = **`streamTotals.direct + streamTotals.referral`
  (= ledger grandTotal ฿17,303.00)**. This is now the plain **ledger grand total**,
  NOT a forecast and NOT `headlineTotal` (which included ready+waiting+paid). It
  doubles as the **"ทั้งหมด / clear filter"** affordance — clicking it resets to all
  ledger rows. It is the only card that is a total-not-a-stream-filter.
  - **Note:** `สลักหลัง (±)` overlaps the stream cards (an endorsement row is also
    either direct or referral). That's fine because card selection is **single-select**
    — the three stream/endorsement cards are mutually exclusive *views*, not additive.
    รวม always equals direct+referral (endorsement already folded into whichever stream),
    so the card row still reconciles: `ขายเอง + ทีม = รวม`; `สลักหลัง` is a lens, not a
    4th addend.

A thin **status chip row** sits under the cards for the orthogonal สถานะ axis:
`ทั้งหมด / ลงบัญชีแล้ว / จ่ายแล้ว`.

- Responsive: `grid-cols-2 sm:grid-cols-4`, each `rounded-lg border p-3`, label
  `text-[10px]`, value `text-base font-semibold`. Active card → `ring-1` + tinted
  bg (same pattern lines 739–746 already use).

> **Compose with AND.** Stream (card) × สถานะ (chip). Example: card "ขายเอง" + chip
> "ลงบัญชีแล้ว" → accrued ledger rows on the agent's own sales only. A small
> "ล้างตัวกรอง" link clears both; the รวม card also clears the stream axis.

### 3b. The ONE unified ledger table (directly under the cards)

One `<table>` whose rows = **`commission.ledger`** (the filtered subset). Columns:

| # | หัวตาราง | Content | Source field(s) | Notes |
|---|---|---|---|---|
| 1 | **วันที่** | Thai date | `paymentDate \|\| createdAt` | default sort (desc) |
| 2 | **กรมธรรม์ / รายการ** | policyNo (or "—") + payout-type sub-label | `policyNo`, `payoutType` via `PAYOUT_LABEL` | truncate + title |
| 3 | **ประเภท** (stream badge) | ขายเอง / Referral pill + the payout sub-type (ค่าคอมผู้ขาย / ค่าแนะนำ / ส่วนต่างบริหาร / ค่าคอมสลักหลัง) | `rowStream()` + `PAYOUT_LABEL`/`PAYOUT_BADGE` | the two-tone badge already exists |
| 4 | **สถานะ** (chip) | ลงบัญชีแล้ว / จ่ายแล้ว (+ existing `paymentPending` "รอชำระ/รอคืนเงิน" micro-pill) | `status`, `paymentPending` | the new unifying column |
| 5 | **ฐาน × เรท** | `฿base × rate%` | `basePremium`, `rateApplied` | **± lives HERE**: `basePremium < 0` → red `฿-8,000.00` (agent 132) |
| 6 | **tier** | tierNameTh / tierCode · Lv{rankLevelAtAccrual} | `tierCode`, `tierNameTh`, `rankLevelAtAccrual` | "—" when null |
| 7 | **ยอด** | `฿amount`, right-aligned, **± signed** | `amount` | `amount < 0` → red with leading `−`; **note `amount` can be ฿0.00 on a 0%-rate endorsement** (then the sign shows in col 5, not here) |

- **Sorting**: default วันที่ desc; click-to-sort on วันที่ and ยอด. A light
  `sortKey`/`sortDir` ref — no table lib.
- **± / clawback rows (two shapes, both confirmed live):**
  1. **Negative amount** (e.g. a genuine negative accrual) → ยอด in `text-rose-600`
     with explicit `−`.
  2. **Negative base, ฿0 amount** (agent 132: `฿-8,000 × 0% → ฿0`) → the **ฐาน×เรท
     cell** renders `฿-8,000.00` in `text-rose-600`; ยอด shows `฿0.00`. The ประเภท
     badge "ค่าคอมสลักหลัง" labels it as an adjustment. Without colouring col 5 the
     clawback would be invisible — this is the key correction from v1.
- **Empty states**: active filter yields nothing → "— ไม่มีรายการในสถานะ/ประเภทนี้ —".
  Agent has *no ledger at all* → one friendly empty block (not three empty sections).
- **Row count + filtered subtotal** line above the table (reuse the existing
  `filteredLedger.length` / `filteredLedgerTotal` pattern):
  `{{ filteredLedger.length }} รายการ · รวม ฿{{ money2(filteredLedgerTotal) }}`.

### 3c. รอเงื่อนไข block (kept, separate, labeled — NOT in any total)

A distinct block **below** the ledger table (or collapsible), clearly headed
**"ค้างเงื่อนไข — รอปลดล็อกค่าคอม"**, fed by **`pending.waiting[]` only**. It answers
the one forward question agents want: *what's stuck and why.*

```
┌───────────────────────────────────────────────────────────────────────────┐
│ ⏳ ค้างเงื่อนไข — รอปลดล็อกค่าคอม        (3 รายการ · รวม ฿4,022.56)            │
│   ไม่ถูกนับรวมในยอดค่าคอมด้านบน                                               │ ← explicit: excluded from totals
│   • 626-01031-21950   ลูกค้ายังไม่ชำระ (ยังไม่ชำระ)              ฿3,924.96     │
│   • 626-0133-10420    ลูกค้ายังไม่ชำระ (ยังไม่ชำระ)              ฿97.60        │
│   • 78042385-260508   ยังไม่ตั้งอัตราค่าคอม (ค่าคอม ฿0)          ฿0.00         │
└───────────────────────────────────────────────────────────────────────────┘
```

- Each line shows **กรมธรรม์/application · reason text (`reasons[].label`) · ยอด**.
  Reuse the existing amber `<li>` rendering (lines 722–728) — it already shows
  policyNo + joined reasons + amount.
- Its **own subtotal** (`pending.totals.waitingAmount`) is shown in the block
  header, with the explicit micro-caption **"ไม่ถูกนับรวมในยอดค่าคอมด้านบน"** so the
  reader knows waiting is *not* added into the stream cards or the ledger grand
  total. **No double-count by construction** — waiting rows are a different
  population and live in their own block.
- Amber styling (held/attention), distinct from the ledger table's neutral rows.
- If `pending.waiting` is empty → block hides (or "— ไม่มีค่าคอมค้างเงื่อนไข —").
- **`pending.ready` is NOT rendered here or anywhere** (next-payout dropped).

### 3d. What stays separate (keep, unchanged)

**ประวัติการจ่ายค่าคอม · ดาวน์โหลดใบจ่าย** stays its own section at the bottom. It's
**settled batch history with PDFs** — a different object (`payoutBatches`, keyed by
batch, not by commission line) and the authoritative "money that actually moved."
Folding batches into the per-line ledger table would conflate "a line's status"
with "a payout run." Keep it, unchanged (lines 789–813).

### 3e. Mobile / responsive

- Wrap the ledger table in `<div class="overflow-x-auto">` (body never scrolls
  sideways). Columns 5 (**ฐาน×เรท**) and 6 (**tier**) get `hidden sm:table-cell`, so
  phones show วันที่ / รายการ / ประเภท / สถานะ / ยอด only; detail columns appear ≥sm.
  - **Caveat for the hidden-ฐาน case:** because the ± sign can live in ฐาน (agent
    132), when col 5 is hidden on mobile a ฿0-amount clawback would show ยอด ฿0 with
    no sign. Mitigation: on mobile the ประเภท badge "ค่าคอมสลักหลัง" + a tiny `(ปรับปรุง)`
    tag still flags it; or keep ยอด showing the signed base when `amount===0 &&
    basePremium<0`. Call this out to the implementer (one-liner in build notes).
- Cards wrap `grid-cols-2` on mobile; chip row wraps.

---

## 4. Proposed layout (ASCII mockup, top → bottom)

```
ค่าคอม  (tab)
┌───────────────────────────────────────────────────────────────────────────┐
│  [ขายเอง ฿10,500] [ทีม-Referral ฿6,803] [สลักหลัง ฿3] [รวม ฿17,303]          │ ← stream cards = primary filter (toggle); รวม = clear/all
│       ▲ click to filter the table ↓                                         │
│  สถานะ:  (•ทั้งหมด) ( ลงบัญชีแล้ว ) ( จ่ายแล้ว )                  [ล้างตัวกรอง] │ ← status chips (orthogonal axis, AND)
│  13 รายการ · รวม ฿17,303.00                                                  │ ← filtered count + subtotal
│  ┌──────────┬────────────────────┬────────────┬──────────┬──────────┬─────┬────────┐ │
│  │ วันที่ ▼   │ กรมธรรม์ / รายการ      │ ประเภท      │ สถานะ     │ ฐาน×เรท  │tier │   ยอด ▼ │ │
│  ├──────────┼────────────────────┼────────────┼──────────┼──────────┼─────┼────────┤ │
│  │ 05 เม.ย.63│ A5954../00188      │ ขายเอง ผู้ขาย│ ลงบัญชีแล้ว│45,000×14%│ Lv3 │ 6,300.00│ │
│  │ 05 เม.ย.63│ A5954../00189      │ ทีม ส่วนต่าง │ ลงบัญชีแล้ว│50,000×4% │ Lv3 │ 2,000.00│ │
│  │ 09 ธ.ค.69 │ —                  │ ขายเอง สลักหลัง│ ลงบัญชีแล้ว│   300×1% │  —  │    3.00│ │
│  │ 10 ธ.ค.69 │ 509-1037423        │ ขายเอง สลักหลัง│ ลงบัญชีแล้ว│ −8,000×0%│  —  │   0.00│ │ ← base red (−), ยอด ฿0
│  └──────────┴────────────────────┴────────────┴──────────┴──────────┴─────┴────────┘ │
│  * "จ่ายแล้ว" = ปิดในบัญชี ไม่ได้แปลว่ามีใบจ่าย — ดูใบจ่ายจริงด้านล่าง                   │ ← settled-vs-batch footnote
└───────────────────────────────────────────────────────────────────────────┘
┌───────────────────────────────────────────────────────────────────────────┐
│  ⏳ ค้างเงื่อนไข — รอปลดล็อกค่าคอม        (3 รายการ · รวม ฿4,022.56)            │ ← KEPT, separate, labeled
│     ไม่ถูกนับรวมในยอดค่าคอมด้านบน                                              │ ← explicit: NOT in totals
│     • 626-01031-21950  ลูกค้ายังไม่ชำระ                          ฿3,924.96     │
│     • 626-0133-10420   ลูกค้ายังไม่ชำระ                          ฿97.60        │
│     • 78042385-260508  ยังไม่ตั้งอัตราค่าคอม                      ฿0.00         │
└───────────────────────────────────────────────────────────────────────────┘
┌───────────────────────────────────────────────────────────────────────────┐
│  ประวัติการจ่ายค่าคอม · ดาวน์โหลดใบจ่าย        (KEEP SEPARATE — settled batches)  │
│  28 ต.ค.69 · October 2026 · ฿13,520.00 · [📄 ขายเอง] [📄 แนะนำ]                  │
└───────────────────────────────────────────────────────────────────────────┘
```

Behaviour that fixes the complaint: the cards and the ledger table are
**adjacent**. Clicking "ขายเอง" visibly re-renders the very next element (the
table). There is no longer a second, unfiltered list between the control and its
target — รอเงื่อนไข is a deliberately separate, clearly-labeled sidecar, not a rival
list the filter silently fails to touch.

---

## 5. Interaction model summary

- **Stream cards** (ขายเอง / ทีม-Referral / สลักหลัง±) = single-select toggle filter
  on the ledger table. **รวม** card = clear/all (and the read-only ledger grand total).
- **สถานะ chips** (ทั้งหมด / ลงบัญชีแล้ว / จ่ายแล้ว) = single-select filter on ledger
  `status`.
- The two axes compose with **AND**; `ล้างตัวกรอง` (and the รวม card) reset.
- Filtered subtotal updates live above the table; sort on วันที่ / ยอด.
- **รอเงื่อนไข block** = separate, its own subtotal, **excluded from all totals**.
- **next-payout (`pending.ready`) = removed entirely.**
- Section 3 (batches + PDF) is untouched.

### Build notes (for whoever implements)
- Keep `rowStream()`, `streamTotals`, `filteredLedger`, `filteredLedgerTotal`,
  `ledgerFilter`, `PAYOUT_LABEL`, `PAYOUT_BADGE`, `money2`, `fmtDateThai`.
- Add a parallel **สถานะ axis**: `statusFilter: '' | 'accrued' | 'settled'`, derived
  from `l.status === 'settled'`. `filteredLedger` applies **both** `ledgerFilter`
  (incl. new `'endorsement'` value for the สลักหลัง card → `payoutType ===
  'ENDORSEMENT_COMMISSION'`) **and** `statusFilter`.
- Add `STATUS_LABEL` / `STATUS_BADGE` maps (accrued=sky, settled=slate).
- **± rendering:** colour **both** ยอด (`amount < 0`) **and** ฐาน (`basePremium < 0`)
  in `text-rose-600`; this is required because agent 132's clawback has
  `amount === 0` and the sign is only in `basePremium`. On mobile where ฐาน is
  hidden, show the signed base in ยอด when `amount === 0 && basePremium < 0`, or at
  minimum keep the "ค่าคอมสลักหลัง" badge visible.
- Move `pending.waiting` out of its combined section into its own `ค้างเงื่อนไข`
  block; delete the พร้อมจ่ายรอบถัดไป card + `pending.ready` table (lines 691–695,
  708–718). Do **not** add `waitingAmount` into any card/stream total.
- `headlineTotal` / `pending.totals.readyAmount` are no longer used by this tab
  (header stat elsewhere may still reference them — check before removing the
  computeds).
- No API change required — all fields already exist on the current response.

---

## 6. Screenshots (evidence, reused from v1)

All under `docs/design/screens/` (absolute:
`/Users/prachumchanman/Documents/insurehub/docs/design/screens/`):

- `400-commission-section1-pending.jpg` — agent 400, old section 1 (the now-removed
  status cards + พร้อมจ่าย table + waiting list).
- `400-commission-section2-ledger.jpg` — agent 400, old section 2 (stream cards +
  chips + ledger), tail of section 1 visible above.
- `400-commission-filter-direct-active.jpg` — **the complaint reproduced**: filter
  active but the list directly above it is unaffected (adjacency failure).
- `132-commission-section1-pending.jpg` — agent 132, rich pending with ฿0 ledger.
- `132-commission-zero-ledger.jpg` — agent 132, the two ± endorsement rows on
  509-1037423 (base `฿-8,000`/`฿2,000`, amount ฿0) that also appear in waiting —
  proof the sign lives in ฐาน and that the two sources are different facets.

> Live re-confirmation (Dec 2026) matched v1 except: (a) agent 400's ledger now
> also carries a **current-dated** endorsement (`9 ธ.ค. 2569 · ฿3.00`), so the
> ledger is not purely 2020; (b) agent 132's clawback sign is in **`basePremium`**
> with **`amount === 0`**, which drives the §3b col-5 colouring rule.
