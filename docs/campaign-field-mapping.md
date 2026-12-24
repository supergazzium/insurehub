# Campaign Module — Field Mapping (spec → real IHOS)

Deliverable for step 2 of `04_AI_Implementation.md`: *"ทำตารางจับคู่ field จริงพร้อมชื่อไฟล์ต้นทาง … ใช้ข้อมูลเดิม ห้ามสร้าง master data ใหม่หรือสมมติค่าสถานะจริง"*.

Every row below is verified against the live local database (`insurehub`, 21,820 policies / 707 agents / 941 products, dump of 2026-12-23) **and** the migration or service that owns the column. Counts are the evidence — where a spec field has no usable column, that is stated rather than guessed.

> **How to read the counts.** Campaigns are forward-looking: a job counts only
> if it is filed *after* the agent joins, and joining requires a published
> campaign — so **no policy in the current book can ever score**. The historical
> counts here are therefore **not** impact estimates. They are used for exactly
> two things: (a) establishing which column is semantically correct (e.g.
> `create_date` is the filing date, proven by `application_code`, §1.1 — the
> same would be wrong for new policies too), and (b)
> establishing which columns are actually maintained, so a predicate still
> works on future rows (e.g. `installment_mode` is set on 2 of 21,820 rows and
> cannot be trusted going forward). Do not quote these totals as "how much a
> campaign would pay".

Source spec files: `IHOS_Campaign_Spec_V2.docx`, `02_Technical_Spec.md`, `03_Test_Cases.xlsx`, `04_AI_Implementation.md` (in `~/Desktop/insurehub-feedback/Campaign Creator Function - Ihos/`).

---

## 0. Summary of decisions

| # | Question | Decision | Why |
|---|---|---|---|
| D1 | Job dedupe key | **`policies.id`** | `job_no` present on 19/21,820 rows (0.09%) |
| D2 | Premium metric (เบี้ยรวมภาษีอากร) | **`policies.total_premium_paid`**, fallback `annual_premium` | documented as authoritative gross = net+VAT+อากร; payment-level `net_amount` only 3.7% populated |
| D3 | "ชำระแล้ว" (paid) | **`PremiumDue::forPolicy()` → status ∈ {`paid`,`overpaid`,`legacy_settled`}** | no stored payment status exists; must not use `amount > 0` |
| D4 | "อนุมัติแล้ว" (approved) | **`status` ∈ approved-or-later, timing from `approved_date` (date only)** | `underwritingApproved` event exists in code but **0 rows** in live data |
| D5 | Agent Level filter | **`agents.level`** (not `rank_id`) | `level` 707/707 populated; `rank_id` 4/707 |
| D6 | ~~Product match incl. riders~~ | **SUPERSEDED by D10** | — |
| **D10** | **Product match** | **`policies.product_id` ONLY — riders never qualify a policy** | business decision 2026-12-24 (§10) |
| **D11** | **Installments** | **multi-row `policy_installments` → excluded; annual-in-full only** | 121 genuine ผ่อน; `installment_mode` unusable (2/21,820) |
| D7 | Timezone | **explicit `'Asia/Bangkok'` per call** | `config/app.php` is `UTC`; house pattern already does this |
| D8 | Selling agent | **`policies.writing_agent_id`** | 21,820/21,820 populated |
| **D9** | **วันที่แจ้งงาน (submitted date)** | **`policies.create_date` — NOT `app_date`** | **`application_code` matches `create_date` on 21,008/21,010 rows (99.99%) vs `app_date` 56%; and the wizard writes no `app_date` at all** |

---

## 1. Campaign → policy (งาน) field mapping

The qualification engine needs seven facts about a policy. This is where each comes from.

| Spec concept | Real column / call | Source | Coverage | Notes |
|---|---|---|---|---|
| เลขที่งาน (job identity) | **`policies.id`** | — | 100% | See D1. `job_no` is display-only. |
| display job number | `policies.job_no` → fallback `policy_no` → `application_no` | `2027_02_20_000100_add_job_no_to_policies.php` | 19 / 18,872 / 21,820 | render first non-null |
| รหัสตัวแทน (credited agent) | `policies.writing_agent_id` → `agents.agent_code` | `2026_06_30_000500_create_policies.php:28` | 21,820 (100%) | D8. Nullable since `2027_02_15_000400` **only** so wizard autosave can persist a partial draft before the agent picker; drafts are excluded by §3 anyway, so no qualifying policy can have a null agent. Engine should still guard. |
| วันที่แจ้งงาน (submitted date) | **`policies.create_date`** (date) | `2027_01_01_000100:29` | **21,806 (99.9%)** | the `date_basis='submitted'` field. **NOT `app_date`** — see §1.1 |
| วันที่เริ่มคุ้มครอง (coverage start) | `policies.effective_date` (date) | `:35` (Access `Coverage_start`) | 21,494 (98.5%) | the `date_basis='coverage'` field |
| สถานะอนุมัติ | `policies.status` + `approved_date` | `:81`, `2027_03_14_000100` | 21,017 have `approved_date` | D4. Do NOT substitute `app_date` — it is a separately keyed business date (±5 yrs from creation), not an approval date; see §1.1 |
| สถานะชำระ | `PremiumDue::forPolicy($policy)` | `app/Services/Policy/PremiumDue.php:118` | derived | D3 |
| ยอดรวมภาษีอากร | `policies.total_premium_paid` | `:54` | 21,612 (99.0%) | D2 |
| สถานะยกเลิก | `policies.status='cancelled'` + `cancel_status` | `:108` | 856 cancelled | `cancel_status` ∈ {`Cancel` 660, `Reject` 3} |
| ผลิตภัณฑ์ | **`policies.product_id` only** | `:27` | 21,820 (100%) | **D10** — riders never qualify a policy; see §6 |

### 1.1 `create_date` is the submission date — proven by the application code

The trap here is the column *name*: `app_date` reads like "application date" but is
not when the record was filed. Settled by checking the **legacy source**
(`insurehub_legacy.applications`), not by trusting a migration comment.

**The proof is `application_code`.** It is minted when the record is created and
embeds that date (`A2611240010` → 2026-11-24). Testing which column it matches:

| column | matches the code's own date |
|---|---|
| **`create_date`** | **21,008 / 21,010 (99.99%)** |
| `app_date` | 11,784 / 21,010 (56%) |

So `create_date` is unambiguously the creation/filing date.

**What `app_date` actually is:** a separately keyed business date, not a
timestamp of anything automatic. Relative to `create_date` it is earlier on
4,275 rows, later on 4,950, same-day on 11,785 — average gap 25 days, **max
1,835 days (5 years)**. That is a human-entered date (customer signed earlier,
or paperwork back-dated), which is why it swings both directions.

The three dates, with their real meanings:

| Thai | column | basis |
|---|---|---|
| วันที่แจ้งงาน / วันที่สมัคร | **`create_date`** | matches `application_code` 99.99%; the ONLY date the wizard writes |
| (customer's own application date, keyed by staff) | `app_date` | ±5 years from creation; **not written by the current wizard at all** |
| วันที่อนุมัติ | `approved_date` | auto-stamped on status→approved (`Policy.php:52`) |

**Decision: `date_basis='submitted'` → `policies.create_date`.**

Two independent reasons, either sufficient:
1. It is the filing date, per the application-code evidence above.
2. It is the only one of the three the policy wizard populates — `form.appDate`
   is sent to the API but has **no input bound to it**
   (`PolicyApplicationWizard.vue`: only `createDate` has a `DateInput`).
   A campaign keyed on `app_date` would score nothing on new policies: see
   policy 21908, created 2026-12-10 with `app_date` NULL.

#### ⚠️ Pre-existing inconsistencies this uncovered (NOT campaign work)

Flagged rather than changed, since they touch policy code:

- **`2027_03_31_000300_backfill_approved_date_from_app_date.php`** documents
  Access `App_date` as "the date the policy was approved" and backfilled
  `app_date → approved_date` on ~1,440 rows. The source data does not support
  that reading. The resulting `app_date == approved_date` on 21,013 rows is an
  artefact **of that backfill**, not evidence of shared meaning — do not cite it
  as such (an earlier draft of this document did).
- **`i18n/th.ts:1892`** labels the key `appDate: 'วันที่สมัคร'` while the field
  it renders is bound to `createDate`. The label is right for the bound column
  and wrong for its own key name.

### Columns the spec asked for that DO NOT exist

| Spec field | Reality | Consequence |
|---|---|---|
| `paid_at` (timestamp) | no such column. Payment timing = `policy_payments.payment_date` (**date**) or `policy_events.occurred_at` where `type='premiumPaid'` (**datetime**, 809 rows, 0 at midnight → real time-of-day) | `cutoff_at` must compare `MIN(payment_date)` as a date, or join `policy_events` for datetime precision. See §4. |
| `approved_at` (timestamp) | `approved_date` is a **DATE**. `underwritingApproved` **is** still a live transition verb (`PolicyEventController.php:48`, `submitted→approved`) and writes a `policy_events` row with a true datetime `occurred_at` — but **0 such rows exist in live data** (all 21,801 legacy policies were backfilled via `approved_date`/`app_date`, never via the event). `approvalUpdated` (3 rows) is a separate column-change audit written by `PolicyObserver`. | For policies approved **through the UI from now on**, datetime precision is available via `policy_events`. For all historical data it is not. **Engine must use `approved_date` (date) as the portable rule**, optionally refining with the event when present. TC-33 therefore enforces at date granularity for approvals. |
| policy-level "paid" flag | none — `policies.status` has no `paid` value (verified: `draft, quotation, submitted, approved, issued, active, expired, cancelled`) | must call the service, D3 |

---

## 2. D2 — the premium metric (the money decision)

**Chosen: `policies.total_premium_paid`.**

`PremiumDue::due()` documents this column verbatim (`PremiumDue.php:76-78`):

> *"total_premium_paid, when present, is the AUTHORITATIVE gross of the bill — it is net + VAT + อากรแสตมป์ as saved by the wizard (and by the legacy import). It must be used as-is; the อากร is already baked in."*

That is exactly TC-10 (net 10,000 + tax/duty 750 → accumulate 10,750, never re-add tax). Verified arithmetically on live data:

```
rows with total_premium_paid > 0 .................. 21,612
  |total − (net+vat+duty)| ≤ ฿1.00 ................ 21,131  (97.8%)
  |total − annual_premium| ≤ ฿1.00 ................ 21,105  (97.7%)
```

The primary basis for this choice is the **documented contract** above, which
holds for a policy created tomorrow exactly as it does for a legacy row. The
divergence counts below are secondary — they show the two columns genuinely
disagree in the wild, not that campaigns would have mispaid (no existing policy
can score). Note the `annual_premium` defect fixed in PR #71/#77 was on
**UI-created** policies, so this is not a legacy-only concern.

### Why NOT `annual_premium`

507 policies have `annual_premium` materially larger than `total_premium_paid` — on these `annual_premium == main_premium` while `total_premium_paid == net+vat+duty`:

| id | annual_premium | main_premium | net_premium | vat | duty | total_premium_paid |
|---|---|---|---|---|---|---|
| 18817 | 4,078,666 | 4,078,666 | 2,878,125 | 0 | 11,513 | 2,889,638 |
| 12339 | 2,307,224 | 2,307,224 | 1,574,660 | 0 | 40 | 1,574,700 |
| 12772 | 672,300 | 672,300 | 241,080 | 0 | 20 | 241,100 |

Total absolute divergence **฿8,464,302** (max single row ฿1,189,028). Using `annual_premium` would overstate campaign totals on these rows. Note this repo already fixed a defect of exactly this family (`bug-annual-premium-ui-create`, PR #71/#77).

### Why NOT `policy_payments.net_amount`

| | rows |
|---|---|
| `policy_payments` total | 21,513 |
| with `net_amount` | **799 (3.7%)** |
| with `vat_amount` | 818 |
| with `duty_amount` | 704 |

A payment-sum metric reads ฿0 for 96% of history. It is also the wrong semantic: the campaign target is "sell this much", not "collect this much" — and `net_amount` deliberately *excludes* VAT/duty (`PolicyPaymentService.php:93-97`: อากร + VAT "are recorded for the receipt only and never enter commission"), which contradicts the spec's *รวมภาษีและอากรแล้ว*.

### Resolution rule

```
gross_satang = round(100 * COALESCE(
    NULLIF(policies.total_premium_paid, 0),
    policies.annual_premium,
    0
))
```

Store in satang (integer) per `02_Technical_Spec.md` §1. Riders need no separate addition — verified `annual_premium = main_premium + Σ rider.premium`:

| policy | annual_premium | main_premium | Σ rider premium |
|---|---|---|---|
| 86 | 29,360 | 5,420 | 23,940 |
| 1312 | 25,611 | 786 | 24,825 |
| 1357 | 46,583 | 1,676 | 44,907 |

**Open for confirmation:** 208 policies have neither `total_premium_paid` nor a usable `annual_premium`. Proposal: treat as `gross_satang = 0` and mark `campaign_jobs.reason = 'no_premium_figure'` so they are auditable rather than silently dropped.

---

## 3. D3 — definition of "ชำระแล้ว"

There is **no stored payment status**. `PolicyPaymentService::paymentStatus()` (`app/Services/Policy/PolicyPaymentService.php:34-50`) derives it from the state built by `PremiumDue::forPolicy()`:

| returned status | condition | counts as paid for a campaign? |
|---|---|---|
| `legacy_settled` | `imported_from_legacy` AND zero payment rows | **YES** — see below |
| `unknown` | `due ≤ 0 AND paid ≤ 0` | no |
| `overpaid` | `outstanding < −1.0` | **YES** |
| `paid` | `outstanding ≤ 1.0` | **YES** |
| `partial` | `paid > 0 AND outstanding > 1.0` | **NO** ← this is the state `04` step 3 warns about |
| `unpaid` | `paid = 0` | no |

`partial` is real and reachable — this is precisely why *"ห้ามตีความว่ายอดรับชำระมากกว่า 0 เท่ากับชำระแล้ว"*. Tolerance is ±฿1.00.

### legacy_settled

21,801 of 21,820 policies are legacy imports. `PremiumDue::legacySettled()` (`:108`) treats a legacy policy with **zero** payment rows as fully paid (`paid := due`). For campaigns this is harmless in practice — those policies all predate any campaign and will fail the `joined_at ≤ create_date` gate anyway — but the engine must still accept the status rather than crash on it.

### Installments — D11: excluded outright

**Settled 2026-12-24: ผ่อน policies do not count at all. Only a full annual
payment counts.** The "first งวด vs fully settled" question is therefore moot.

Detection must **not** use `installment_mode` (set on 2 of 21,820 rows) and must
**not** use "has any `policy_installments` row" — 16,990 policies have a
single-row schedule that represents one annual payment, not ผ่อน. The test is
a multi-row schedule:

```sql
(SELECT COUNT(*) FROM policy_installments pi WHERE pi.policy_id = p.id) <= 1
```

Genuine ผ่อน in the current book: **121 policies**. Getting this predicate
wrong by one operator would exclude ~78% of the book.

### Exclusions (spec: ตัดงานร่าง ถูกปฏิเสธ หรือยกเลิก)

```
status NOT IN ('draft','quotation','submitted','cancelled','rejected')
AND policies.deleted_at IS NULL
```
Live: 83 draft, 5 quotation, 59 submitted, 856 cancelled. `Policy::DEAD_STATUSES = ['cancelled','rejected']` already exists — reuse it.

Voided payments are excluded automatically: `PremiumDue::PAID_TOTAL_SQL` filters `voided_at IS NULL`, and endorsement-adjustment rows are tracked on a separate track.

---

## 4. D4/D7 — time semantics

`config/app.php:68` is **`'timezone' => 'UTC'`**, but the spec requires every boundary in Asia/Bangkok (ใช้เวลาไทย). A 7-hour error would break TC-24, TC-33 and TC-34.

The house pattern already in use (`CommissionPayoutService.php:136-139`) is exactly right and should be copied:

```php
CarbonImmutable::parse($from, 'Asia/Bangkok')->startOfDay()          // inclusive start
CarbonImmutable::parse($to,   'Asia/Bangkok')->addDay()->startOfDay() // end_exclusive
```

| Spec term | Computation |
|---|---|
| campaign window | `[start_date 00:00 ICT, end_date+1 00:00 ICT)` |
| `end_exclusive` | `end_date->addDay()->startOfDay()` in ICT |
| `cutoff_at` | `end_exclusive + 30 calendar days` — **not** +30 then +30 again |
| join gate | `joined_at ≤ submitted_at < end_exclusive` |

Worked example from the spec (ends 31 Jan 2027): wait window 1 Feb – 2 Mar, settlement begins 3 Mar 00:00 ICT. Redeem at 2 Mar 23:59 ICT is valid (TC-34).

### Date-precision caveat

`create_date`, `effective_date`, `approved_date` and `payment_date` are **DATE** columns — no time-of-day. Consequences:

- `joined_at ≤ create_date` compares a timestamp to a date. Rule: cast `create_date` to **start of that day in ICT**. A policy filed on the same calendar day the agent joined therefore counts (satisfies TC-31 "แจ้งตรงเวลา Join → นับ 1 ครั้ง"; a stricter reading would reject it — **flagging as an open decision**, as same-day is the ambiguous case).
- TC-33 (approve/pay at exactly 00:00 on day 31) is enforceable at **date** granularity for approvals: `approved_date < cutoff_date`. Datetime precision exists only for payments, via `policy_events.occurred_at` where `type='premiumPaid'` (809 rows, all with real time-of-day).

### The UTC/ICT storage split (verified)

Two different storage conventions coexist, and mixing them is the subtle bug:

| kind | columns | stored as |
|---|---|---|
| business dates | `create_date`, `effective_date`, `approved_date`, `payment_date`, `expiry_date` | **timezone-free DATE**, holding the Thai business date as entered |
| audit timestamps | `policy_events.occurred_at`, `created_at`, `settled_at`, `voided_at` | **UTC** (written with bare `now()`) |

A payment recorded 00:00–07:00 Bangkok lands on the **previous UTC date**. Any comparison of a Bangkok-derived date string against a UTC timestamp column mis-buckets a ~7-hour band every day. Always convert first:
`CarbonImmutable::parse($date, 'Asia/Bangkok')->startOfDay()` → absolute instant, then compare.

Also note `App\Support\ThaiDate` calls `Carbon::parse()` with **no timezone argument** — safe for DATE columns, but it will render the wrong Thai day if handed a UTC timestamp. Use it only for the date columns.

---

## 5. D5 — Agent Level (reverses the obvious choice)

The spec: *"Agent Level — ดึงค่าจากข้อมูลระดับตัวแทนใน IHOS, เลือกหลายระดับ"*. Two columns exist.

| column | populated | values |
|---|---|---|
| `agents.level` varchar(4) | **707 / 707 (100%)** | `l1`=704, `l2`=1, `l4`=1, `l5`=1 |
| `agents.rank_id` → `ranks` | **4 / 707 (0.6%)** | 10 ranks seeded (`Lv1`–`Lv10`) |

`2027_02_01_000300`'s comment says `rank_id` is the MGM/commission source of truth and `level` is legacy — **but the backfill never populated it**. Filtering on `rank_id` today would return almost no agents.

**Decision: filter on `agents.level`**, display the label from `ranks` where `ranks.code = UPPER(level)` when a match exists. Revisit if/when `rank_id` gets backfilled. Note the real-world consequence: with 704/707 agents at `l1`, the Level filter is nearly inert today and **agent-code search is the primary audience tool**.

Other audience fields (all on `agents`, `2026_06_30_000400`):

| Spec | Column | Coverage |
|---|---|---|
| รหัสตัวแทน | `agent_code` varchar(16), unique per tenant | 100% |
| ชื่อ | `name` | 100% |
| เบอร์โทร (gated by `campaign.contact.view`) | `phone` varchar(32), also `tel_phone` | 683 / 707 (96.6%) |
| active | `active` | 707 all active |

Partial-code search must preserve leading zeros and trim — `agent_code` is a string (`AG200000` format), so `LIKE '%code%'` is safe.

---

## 6. D10 — product matching (main product only)

**Settled 2026-12-24: a policy qualifies on its MAIN product only. Riders never
qualify a policy.**

```sql
p.product_id IN (SELECT product_id FROM campaign_products WHERE campaign_id = ?)
```

| Source | Column | Coverage | Counts? |
|---|---|---|---|
| main product | `policies.product_id` → `products` | 21,820 (100%) | **yes — the only test** |
| rider products | `policy_riders.product_id` (nullable) | 2,471 rows across 1,593 policies | **no** |

What this means in practice:

- A policy whose main product is outside the campaign does **not** count, even
  if a rider's product participates. 1,593 policies hold ฿44.9M of rider
  premium that campaigns now ignore on that basis.
- For a policy that **does** qualify, the counted amount is still the policy
  gross (`total_premium_paid`), which **includes** rider premium — verified
  `annual_premium = main_premium + Σ rider.premium`. That is intentional:
  the match is main-product-only, the amount is "งานเดียวนับเบี้ยรวมครั้งเดียว".
  Apportioning the gross per-rider is not described anywhere in the spec and
  is not done.
- No rider-share column is needed in `campaign_jobs`; one row per
  (campaign, policy) stands.
- Rider soft-deletes (`policy_riders.deleted_at`, added 2027_03_30_000400)
  stop mattering for qualification entirely.

Product filter dropdown (spec: "เลือกประเภทเพื่อกรอง"):

| Field | Column | Coverage |
|---|---|---|
| canonical type | `products.product_type_id` → `product_types` (28 rows) | **940 / 941 (99.9%)** |
| legacy strings | `products.type`, `category`, `sub_category`, `sub_category_2`, `main_rider` | `type` 941 |

Use `product_type_id`. 941 active products, so Select-All-across-pages (spec requirement) must be a server-side "select all matching filter", not a client-side page loop.

---

## 7. Tenancy

Every table involved carries `tenant_id` (`policies:19`, `agents:17`, `products:62`). One tenant exists today (id 1).

**Critical: `EnsureTenant` does not scope anything.** It is purely a gate (`app/Http/Middleware/EnsureTenant.php:17-28` — 401 if unauthenticated, 403 if `tenant_id` is null and not super_admin). Its own docblock says *"controllers scope by `$user->tenant_id` directly."* There is **no `BelongsToTenant` trait and no global tenant scope anywhere** — the only `addGlobalScope` in the app filters `voided_at`, not tenant.

Scoping is manual, via `ApiController`:
- `ApiController.php:14` `tenantId(Request)` → `(int) $request->user()->tenant_id`
- `ApiController.php:20` `scopeTenant(Builder, Request)` → `->where('tenant_id', …)`
- plus a per-controller `authorizeTenant()` on every single-resource route (~10 controllers each carry their own copy, e.g. `PolicyController.php:1003`)

**Forget the `where` and you leak cross-tenant data.** Every campaign list query must call `scopeTenant()`; every `{campaign}` route must call `authorizeTenant()`.

Note `ranks` has **no `tenant_id`** — it is global reference data shared across tenants. Policy child tables (`policy_riders`, `policy_events`, `policy_payments`) also have none; they scope through `policy_id → policies.tenant_id`.

All nine campaign tables must carry `tenant_id` with cascade delete, and every uniqueness constraint from `02_Technical_Spec.md` §2 must be **tenant-scoped**:

| Spec constraint | Must become |
|---|---|
| `campaigns` code | `unique(tenant_id, campaign_code)` |
| `unique(campaign_id, product_id)` | as-is (campaign_id already implies tenant) |
| `unique(campaign_id, agent_id)` | as-is — on `campaign_audiences`, `campaign_participants`, `campaign_progress`, `campaign_redemptions` |
| `unique(campaign_id, job_id)` | **`unique(campaign_id, policy_id)`** per D1 |

---

## 8. Agent-portal binding

| Need | Reality |
|---|---|
| agent login | same `users` table + `auth:sanctum`; `users.agent_id` FK. **679 / 687 users linked to an agent** |
| agent identity on request | `auth()->user()->agent_id` — **never** from request body (spec: "ใช้รหัสตัวแทนจาก session เท่านั้น") |
| route prefix | `me/campaigns` (house style), not the spec's `/agent/campaigns` |
| authorization model | ownership-based, **no** `campaign.*` permissions — mirrors `MeSupportCaseController` (`routes/api.php:102-104`: *"agents hold none of the staff support_cases.* permissions by design"*) |
| frontend route name | **must** be `portal-*` — `router/index.ts:291-298` hard-locks agents to `portal-*` routes |

This directly satisfies TC-28 (agent calling an admin API must be refused with no data).

---

## 9. Reusable primitives (no new master data)

| Campaign need | Existing asset |
|---|---|
| 24 permission codes | `app/Rbac/PermissionCatalog.php` + `RbacPermissionSeeder` (grant by `where('module','campaigns')`) + `AccessControl.vue` matrix |
| permission check | `Gate::authorize('campaigns.x')` first line of each controller method |
| state machine | clone `app/Support/SupportCaseStatus.php` (const states + `TRANSITIONS` + `canTransition`) |
| per-entity audit trail | clone `support_case_events` pattern → `campaign_events` (service writes a row on every mutation) |
| campaign code allocator | clone `app/Support/SupportCaseNumbering.php`; for collision-safety use the `Tenant::lockForUpdate()` mutex from `RenewalNoticeController.php:70` |
| quota reservation | **nothing to reuse — new build.** Needs `SELECT … FOR UPDATE` on the campaign row + `reserved_count` increment in one transaction |
| follow-up / call log | clone `renewal_followups` (`channel`, `result`, `note`, `next_followup_at` + index) |
| CSV export | `streamDownload` + `fputcsv` + UTF-8 BOM — `CommissionPayoutController.php:583` |
| Thai dates | `App\Support\ThaiDate` (Buddhist-era display), `App\Services\Format\BahtText` |

---

## 10. Decisions

### ✅ SETTLED by the business (2026-12-24)

**D10 — Product match is MAIN PRODUCT ONLY. Riders do not count.**
Supersedes the earlier recommendation in §6. A policy qualifies **only** when
`policies.product_id ∈ campaign_products`. A rider whose product is in the
campaign set does **not** make the policy qualify, and rider premium is never
counted separately.

Consequences, stated plainly:
- 1,593 policies carry ฿44.9M of rider premium that campaigns will now ignore
  unless their *main* product also participates.
- `annual_premium` / `total_premium_paid` **include** rider premium
  (verified: `annual_premium = main_premium + Σ rider.premium`). So for a
  qualifying policy the campaign total still counts the rider money that is
  baked into the gross. **This is intentional under D10**: the match is
  main-product-only, but the amount remains the policy gross — "งานเดียวนับ
  เบี้ยรวมครั้งเดียว". Splitting the gross would require per-rider
  apportionment the spec never describes.
- No `campaign_jobs` column is needed for a rider share. The schema stays
  one row per (campaign, policy).

**D11 — Installment (ผ่อน) policies do NOT count. Annual payment in full only.**
Supersedes the earlier recommendation in §3. A policy counts only if its
premium is paid as a single full-year payment; anything on an installment
schedule is excluded outright — not "excluded until settled", but excluded.

Identifying ผ่อน is **not** `installment_mode` (set on only 2 of 21,820 rows).
Live data:

| signal | count | meaning |
|---|---|---|
| `policy_installments` rows exist | 17,111 policies | mostly NOT ผ่อน — see below |
| …of those, exactly 1 row | 16,990 | a single annual payment; **counts** |
| …of those, more than 1 row | **121** | genuine ผ่อน; **excluded** |
| `installment_mode IS NOT NULL` | 2 | unreliable, do not use |

Cross-check by `premium_mode` (multi-row schedules): annual 4, monthly 71,
quarterly 21, semiannual 25 — i.e. the 121 are overwhelmingly non-annual
premium modes, as expected.

**Exclusion predicate:**
```sql
-- excluded when the policy has a multi-row installment schedule
(SELECT COUNT(*) FROM policy_installments pi WHERE pi.policy_id = p.id) <= 1
```
A single-row schedule is an annual payment and is **not** ผ่อน. Using
"has any policy_installments row" would wrongly exclude 16,990 policies —
~78% of the book.

Combined with D3, a policy counts only when it is **fully paid** (`paid` /
`overpaid` / `legacy_settled`) **and** not on a multi-row schedule. The
earlier "first งวด vs fully settled" question is now moot — ผ่อน never counts
either way.

### Still open (defaults applied unless overruled)

3. **Same-day join** (§4) — policy filed on the join date: count or not.
   Applied: **count** (cast `create_date` to start-of-day ICT), matching TC-31.
4. **TC-33 approval precision** (§4) — approvals are date-only and there are
   zero `underwritingApproved` events live. Applied: **date-level enforcement**.
5. **Policies with no premium figure** (§2). Applied:
   **`gross_satang = 0` + `reason = 'no_premium_figure'`** so they stay
   auditable rather than silently absent. (The 208 current such rows are all
   legacy and can never score; this is a rule for *future* policies saved
   without a สูตร, where `total_premium_paid` stays 0.)
6. **`overpaid` / `legacy_settled` count as paid** (§3). Applied: **yes to both.**
   For `legacy_settled` this is purely defensive — no legacy policy can pass the
   join gate, so the engine simply must not choke on the status.

---

## 11. Verification queries

Re-runnable against any environment to re-measure coverage before building:

```sql
-- D1: job_no is unusable as a key
SELECT COUNT(*) total, SUM(job_no IS NOT NULL) has_job_no FROM policies;

-- D2: gross identity holds
SELECT SUM(ABS(total_premium_paid-(COALESCE(net_premium,0)+COALESCE(vat,0)+COALESCE(duty_stamp,0)))<=1.00) ok,
       COUNT(*) rows_with_total FROM policies WHERE total_premium_paid>0;

-- D2: annual_premium divergence (would overstate totals)
SELECT COUNT(*) n, ROUND(SUM(ABS(total_premium_paid-annual_premium)),2) abs_diff
FROM policies WHERE total_premium_paid>0 AND ABS(total_premium_paid-COALESCE(annual_premium,0))>1.00;

-- D2: payment-level tax split is mostly empty
SELECT COUNT(*) n, SUM(net_amount IS NOT NULL) has_net FROM policy_payments;

-- D5: level vs rank_id
SELECT COUNT(*) n, SUM(rank_id IS NOT NULL) has_rank, SUM(level IS NOT NULL) has_level FROM agents;

-- D6: riders carry products and premium
SELECT COUNT(*) rider_rows, COUNT(DISTINCT policy_id) policies,
       SUM(product_id IS NOT NULL) with_product, ROUND(SUM(premium),2) premium_total
FROM policy_riders WHERE deleted_at IS NULL;

-- §1: no 'paid' status exists on policies
SELECT status, COUNT(*) n FROM policies GROUP BY status ORDER BY n DESC;

-- D9: create_date is the filing date (application_code proves it)
-- Run against the LEGACY source; the application_code embeds its creation date.
SELECT COUNT(*) n,
       SUM(DATE_FORMAT(create_date,'%y%m%d') = SUBSTRING(application_code,2,6)) AS create_matches_code, -- ~99.99%
       SUM(DATE_FORMAT(app_date,'%y%m%d')    = SUBSTRING(application_code,2,6)) AS app_matches_code     -- ~56%
FROM insurehub_legacy.applications
WHERE application_code REGEXP '^A[0-9]{10}$' AND create_date IS NOT NULL AND app_date IS NOT NULL;

-- D4: no approval events exist in live data
SELECT COUNT(*) FROM policy_events WHERE type='underwritingApproved';  -- 0
```

Measured 2026-12-24 against local `insurehub` (dump 2026-12-23).
