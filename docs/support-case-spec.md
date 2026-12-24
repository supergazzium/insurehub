# Support Case — Flow & Build Spec

> **Status:** IMPLEMENTED (Phases 0-7 complete, 2026-12-23). Kept as the
> reference for how the module is meant to work; §8 records the bugs the
> rebuild replaced. Deviations found during implementation are noted inline.
> **Date:** 2026-12-23
> **Module:** `agent-support` (`/insurehub/support`)
> **Supersedes:** the current mock-data implementation in
> `frontend/src/pages/support/AgentSupport.vue`

---

## 1. What this module is

An **internal case desk for shopping quotations**. Internal staff (and agents,
from the portal) open a case; a staff owner emails several insurance companies
asking for a quotation; the insurers reply with a PDF; staff forward the chosen
PDF to the agent or customer; when the customer agrees to buy, one button
prefills a draft policy.

It is **not** a quotation *generator*. The insurer produces the PDF. We only
track the conversation and pass the file along, unmodified.

### Scope boundary

| In scope | Out of scope |
|---|---|
| Case record + owner assignment | Generating quotation PDFs (insurer does this) |
| Outbound email to insurers | Structured premium/coverage comparison tables |
| Capturing replies **and their PDF attachments** | AI extraction / reply summarisation |
| Forwarding a stored PDF, unchanged | Editing / rebranding the insurer's PDF |
| Handoff to the policy wizard | LINE / WhatsApp API integration (manual send for v1) |

---

## 2. The flow

```
1. CREATE    internal user OR agent (portal) creates a case
2. ASSIGN    internal user assigns an owner (an internal user)
3. SHOP      owner emails N insurance companies asking for a quotation
4. COLLECT   replies arrive automatically; PDFs are stored
5. CHOOSE    owner picks the best quotation
6. DELIVER   forward that PDF to the agent/customer (in-system, or download
             the file and send via LINE/WhatsApp manually)
7. DECISION  agent reports back: customer buys, or declines
8. HANDOFF   "สร้างกรมธรรม์" prefills a draft policy → policy wizard
```

---

## 3. State machine

Six states. Two terminal outcomes, deliberately split so win-rate is
measurable and the handoff button has an unambiguous trigger.

| # | Key | Thai label | Enters when | Exits when |
|---|---|---|---|---|
| 1 | `new` | ใหม่ | Case created | Owner assigned |
| 2 | `requesting` | กำลังขอใบเสนอราคา | First email sent to an insurer | First reply arrives |
| 3 | `quotes_received` | ได้รับใบเสนอราคา | ≥1 inbound reply logged | PDF forwarded to agent |
| 4 | `sent_to_agent` | ส่งให้ตัวแทนแล้ว | A quotation PDF is forwarded | Agent reports the outcome |
| 5a | `won` | ✅ ลูกค้าตัดสินใจทำ | Agent confirms purchase | **terminal** |
| 5b | `lost` | ❌ ลูกค้าปฏิเสธ | Agent reports decline / no response | reopen → `requesting` |

### Legal transitions

```
new             → requesting, lost
requesting      → quotes_received, lost
quotes_received → sent_to_agent, requesting, lost
sent_to_agent   → won, lost, quotes_received      (re-send a different quote)
won             → (terminal — a policy exists)
lost            → requesting                       (reopen; customer came back)
```

**Rules**

- `won` is terminal. Never transition out of it — a policy has been issued.
- `lost` is reopenable. Re-entering `requesting` keeps the existing thread
  history.
- Transitions are **enforced server-side**. The existing frontend state machine
  in `frontend/src/composables/useCaseStatus.ts` is pure and unenforced; its
  rules move into the Laravel controller (the file's own header comment
  anticipates this).
- Every transition writes an audit row (from, to, reason, user, timestamp).

### `lost_reason` (required when entering `lost`)

Stored as a short enum string, following the existing convention in
`import_failures.reason` (`database/migrations/.../create_import_failures`).

| Value | Thai | Meaning |
|---|---|---|
| `price_too_high` | เบี้ยแพงเกินไป | Customer rejected on price |
| `chose_competitor` | ไปทำกับที่อื่น | Bought elsewhere |
| `customer_declined` | ลูกค้าเปลี่ยนใจ | Customer backed out |
| `insurer_declined` | บริษัทประกันไม่รับ | Underwriting refused — **we could not control this** |
| `no_response` | ติดต่อไม่ได้ | Went dark |
| `other` | อื่นๆ | Free text in `lost_note` |

`insurer_declined` is kept separate from `customer_declined` on purpose: one is
an underwriting outcome, the other is a sales outcome. Mixing them makes the
win/loss analysis useless.

---

## 4. Data model

### 4.1 `support_cases`

```php
$table->id();
$table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
$table->string('case_no', 32);                 // CASE-2026-0412 (per-tenant unique)

// Who the case is about
$table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
$table->string('customer_name');               // free text — cold leads have no customer row yet
$table->string('customer_phone', 32)->nullable();
$table->string('customer_email')->nullable();

// The selling agent this case belongs to
$table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();

// Ownership — an internal user, not an agent
$table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();

// What we're shopping for
$table->string('product_note');                // free text; no product_id — it isn't chosen yet
$table->decimal('target_premium', 14, 2)->nullable();
$table->text('requirements')->nullable();      // what to tell the insurers

$table->string('status', 24)->default('new');
$table->string('lost_reason', 32)->nullable();
$table->text('lost_note')->nullable();

// Outcome
$table->foreignId('won_carrier_id')->nullable()->constrained('carriers')->nullOnDelete();
$table->foreignId('won_attachment_id')->nullable();   // the PDF the customer accepted
$table->foreignId('converted_policy_id')->nullable()->constrained('policies')->nullOnDelete();

// Next action — the CRM primitive the current page lacks entirely
$table->string('next_action')->nullable();
$table->date('next_action_due')->nullable()->index();

$table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
$table->foreignId('created_by_agent_id')->nullable()->constrained('agents')->nullOnDelete();
$table->timestamp('status_changed_at')->nullable();
$table->timestamps();
$table->softDeletes();

$table->unique(['tenant_id', 'case_no']);
$table->index(['tenant_id', 'status']);
$table->index(['tenant_id', 'owner_user_id']);
```

**Note on `next_action` / `next_action_due`** — this is the single highest-value
addition. The current page has zero concept of a task: a grep for
`task`, `dueDate`, `nextAction`, `assignee`, `owner` across all 6,081 lines of
`AgentSupport.vue` returns **0 hits**. The page can say a case is *stuck* but
never *what to do next, by when, by whom*. Starting as two plain columns (not a
task entity) keeps this cheap; promote to a real table later only if a
cross-case task dashboard is wanted.

### 4.2 `support_case_insurers`

Which insurers we are shopping, and where each one stands. One row per insurer
per case.

```php
$table->id();
$table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
$table->foreignId('support_case_id')->constrained('support_cases')->cascadeOnDelete();
$table->foreignId('carrier_id')->constrained('carriers')->cascadeOnDelete();
$table->string('state', 16)->default('pending'); // pending|asked|quoted|declined|no_response
$table->timestamp('asked_at')->nullable();
$table->timestamp('replied_at')->nullable();
$table->text('note')->nullable();
$table->timestamps();

$table->unique(['support_case_id', 'carrier_id']);
```

This replaces the current compose UI's directory-wide fan-out. Today
`seedComposeState` (`AgentSupport.vue:1636`) loops
`Object.keys(carrierDirectory)` and renders a card for **every** carrier (7),
each with contact groups and its own search box. Instead: the owner explicitly
picks the 3–5 insurers being shopped, and only those appear.

### 4.3 `support_case_events`

One chronological audit + timeline feed.

```php
$table->id();
$table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
$table->foreignId('support_case_id')->constrained('support_cases')->cascadeOnDelete();
$table->string('type', 32);        // created|assigned|status_changed|note|email_sent|email_received|pdf_forwarded|converted
$table->string('from_status', 24)->nullable();
$table->string('to_status', 24)->nullable();
$table->text('body')->nullable();
$table->json('meta')->nullable();  // {mail_message_id, attachment_id, carrier_id, ...}
$table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
$table->timestamps();

$table->index(['support_case_id', 'created_at']);
```

Today notes, threads, status history and timeline are four separate arrays in
the Vue component. Merging them into one feed matches every CRM reviewed
(Pipedrive, HubSpot, Close) and is simpler to render.

### 4.4 Mail layer changes — **the critical gap**

The insurer's PDF *is* the deliverable, and it is currently **thrown away**.

- `backend/app/Console/Commands/PollZohoMail.php` — a grep for `attach` returns
  **zero hits**. Only `content` is saved.
- `mail_messages` has no attachment table or column
  (`database/migrations/2026_06_30_001000_create_mail_tables.php`).
- `ZohoMailClient` has `uploadAttachment()` (outbound) but no download method.

**Verified against the Zoho Mail API** — this is fully supported:

```
GET /api/accounts/{accountId}/folders/{folderId}/messages/{messageId}/attachmentinfo
GET /api/accounts/{accountId}/folders/{folderId}/messages/{messageId}/attachments/{attachmentId}
    Accept: application/octet-stream
```

Three facts that make this low-risk:

1. **Scope is already correct** — `config/services.php:50-51` documents the
   refresh token as generated with `ZohoMail.attachments.ALL`. No re-auth.
2. **`folderId` and `hasAttachment` already arrive** in the `/view` list
   response that `searchMessages()` calls — the poller simply discards them.
3. **`hasAttachment`** lets us fetch attachment info only for messages that
   actually have one, instead of probing every message.

Required changes:

```php
// mail_messages — add
$table->string('zoho_folder_id', 64)->nullable();   // needed by the attachment endpoints
$table->boolean('has_attachment')->default(false);

// new table: mail_attachments
$table->id();
$table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
$table->foreignId('mail_message_id')->constrained('mail_messages')->cascadeOnDelete();
$table->string('zoho_attachment_id', 128)->nullable();
$table->string('filename');
$table->string('content_type', 128)->nullable();
$table->unsignedBigInteger('size_bytes')->default(0);
$table->string('disk', 32)->default('local');
$table->string('path');                              // stored file location
$table->string('direction', 8);                      // inbound | outbound
$table->timestamps();

$table->index(['tenant_id', 'mail_message_id']);
```

Plus: `ZohoMailClient::attachmentInfo()` and `::downloadAttachment()`, and a
poller step that stores files when `has_attachment` is true.

> **Separate pre-existing bug, fix alongside:** `searchMessages()` pulls a
> single page (`limit 200`, newest first) and filters by `receivedTime`
> client-side. If more than 200 messages arrive between polls, older ones are
> silently dropped. Needs real pagination or a server-side `since` filter.

### 4.5 Linking mail to cases

`mail_threads.case_id` already exists as an **indexed but FK-less string**
(`create_mail_tables.php:26`), with the comment "Optional linkage: which support
case… None of these are required". It points at a table that was never built.

Replace it with a proper FK:

```php
$table->foreignId('support_case_id')->nullable()->constrained('support_cases')->nullOnDelete();
```

Keep the legacy `case_id` string during migration, backfill, then drop.

---

## 5. Screens

### 5.1 Case queue (`/support`)

Default view is a **list** grouped by what needs attention, not the current flat
table of mock rows.

- Filters: owner (default = me), status, insurer, overdue-only
- Columns: `case_no` · customer · agent · insurers shopped · status ·
  **next action + due** · days in stage
- Row highlight when `next_action_due` is past
- Unassigned cases pinned at top (status `new`)
- Stat cards must be **derived and clickable-consistent** — see Bug B3

A kanban board is explicitly deferred to v2.

### 5.2 Case detail (`/support/:id`)

Single page, not a drawer. Two columns:

**Left — facts**
- Customer, agent, product note, target premium, requirements
- Owner (assign / reassign)
- Next action + due date (inline edit)
- Status, with the legal-transition dropdown only

**Right — the work**
- **Insurers table**: insurer · state · asked_at · replied_at · PDF(s) · note
- **Timeline**: one chronological feed from `support_case_events`
- Each inbound reply shows its stored PDF with **ดาวน์โหลด** and
  **ส่งต่อให้ตัวแทน**

**Action bar (contextual by status)**
- `new` → มอบหมาย
- `requesting` / `quotes_received` → ส่งอีเมลขอใบเสนอราคา
- `quotes_received` → ส่งต่อ PDF
- `sent_to_agent` → ✅ ลูกค้าตัดสินใจทำ  /  ❌ ลูกค้าปฏิเสธ
- `won` → **สร้างกรมธรรม์**
- `lost` → เปิดเคสใหม่

### 5.3 Compose (one modal)

Replaces nine overlays' worth of compose machinery.

- Recipients = the insurers on this case (from `support_case_insurers`) +
  optional client/agent toggles
- Template picker (templates are already DB-backed and working)
- Attachments: tick stored case files, or upload new
- Send. No schedule menu, no custom-schedule dialog, no phases.

### 5.4 Forward PDF

A small dialog: pick recipient (agent / customer / other), optional message,
send. The file is **passed through unchanged** — read from disk →
`uploadAttachment()` (already exists) → `sendMessage()`.

### 5.5 Agent portal (`/portal/cases`)

Read-only for v1: case list, status, and any PDF sent to them, plus a
"แจ้งผลลูกค้า" button that posts the decision back. Agents may create cases.

---

## 6. Handoff to policy creation

Copy the proven renewal pattern — `PolicyApplicationWizard.vue:2573-2585`
reads `?renewFrom=<id>`, calls `fetchRenewalDraft()`, then `hydrateFromDraft()`.

```
GET  /api/v1/support-cases/{id}/policy-draft
     → builds a draft from the case + won_attachment_id + won_carrier_id

router.push({ name: 'policy-new', query: { fromCase: id } })
```

Prefilled: customer, agent + agent code, insurer, product note, premium,
payment mode. The case's stored PDF is copied onto the draft as a document.

On successful policy creation: set `converted_policy_id`, write a `converted`
event. The case stays `won` (terminal) and links to the policy.

**Guard:** the button appears only in `won`, and only when
`converted_policy_id` is null.

---

## 7. Delete list

These exist today and should go. They are the bulk of the 6,081 lines.

| What | Where | Why |
|---|---|---|
| Mock `cases` array | `AgentSupport.vue:188` (`// Mock data` at `:185`) | Replaced by the DB |
| Quotation builder + jsPDF render | `useQuotation.ts`, `useQuotationPdf.ts`, ~134 refs in the page | The insurer makes the PDF, not us |
| Stubbed DeepSeek "AI" | `useDeepseekApi.ts` (mock at `:50-55`) | Not wiring an LLM; also `VITE_DEEPSEEK_API_KEY` would expose the key to the browser |
| Keyword summariser + AI status suggestions | `AgentSupport.vue:2312`, ~70 refs | Keyword matching; `'ขอ'` (`:2321`) is far too broad a Thai token |
| Manual reply-paste modal | `openResponsePaste` `:2476` | Replies arrive via the poller |
| Simulated reply button | `simulateResponseForThread` `:2519` | Demo-only |
| Schedule UI (3 layers) | `scheduleSendAt` `:2030`, preset menu, custom dialog | Server owns timers; `setTimeout` leaks (Bug A5) |
| 7-card carrier directory sweep | `seedComposeState` `:1636`, `carrierRecipients`, `carrierPickerViews`, `CarrierBlockState[]` | Replaced by `support_case_insurers` |
| `/ops` page | `AgentOperationSupport.vue` (685 lines) | Duplicates the real, API-backed `/agents/approvals`; its approve/reject only splice a local array (`:207`, `:225`) |

**Net:** 9 overlays → 2 (compose, forward). 4 recipient state shapes → 1.
9 statuses → 6.

**Keep** (already real and working): `/api/v1/mail/*` + `MailController` +
`ZohoMailClient`, `email_templates` CRUD, `carrier_contact_groups` CRUD,
`PollZohoMail`.

---

## 8. Known bugs in the current implementation

Carried forward so none are lost in the rewrite.

### Critical

- **A1 — Nothing persists.** Every case, status change, note and document is
  browser-local; a refresh wipes it. No `support_cases` table or model exists.
- **A2 — Real emails about fake data.** `useEmailApi.ts:73` is
  `MODE = 'zoho-proxy'`, so sends are genuine while every case is mock.
- **A3 — Threads created before send.** `runHeadlessSend` (~`:1938`) pushes the
  thread, writes the note and auto-transitions `Draft → Pending Carrier`
  *before* `await emailApi.sendThread`. Total send failure still reads as
  "sent, awaiting carrier".
- **A4 — Uploads discard file bytes.** `addFile` (`:642`) records name/size
  only; `downloadDoc` (`:785`) returns a `.txt` placeholder.
- **A5 — Scheduled sends leak and die.** `setTimeout` with no `onUnmounted`
  anywhere in the file. Navigating away silently cancels a pending send.
- **A6 — Inbound PDFs are dropped.** §4.4.

### High

- **B1 — `liveStuckHours` is defined but bypassed.** Written at `:474` to
  replace the frozen mock value, yet SLA logic still reads static
  `c.stuckHours` at `:402` (stats), `:586-587` (pill colour), `:709` (filter)
  and `:4009` (detail). The clock never ticks.
- **B2 — No server-side transition enforcement.** `useCaseStatus.ts` is pure;
  manual changes also pass `allowIrregular=true`, bypassing legality entirely.
- **B3 — Stat card count ≠ its filter.** "Pending Quotes" counts
  `Pending Carrier` **+ Draft** (`:399`) but filters to `Pending Carrier` only
  (`:690`). "Converted MTD" is hardcoded `47` (`:406`) while filtering to
  `Ready to Issue`.
- **B4 — `/ops` duplicates a working feature** with fake data (see §7).

### Medium

- **C1 — Six `try` blocks have no `catch`** (9 `try` vs 3 `catch`).
  `generateQuotationPdf` (`:2724`) is `try/finally` — a failed render is
  silent.
- **C2 — ID collisions.** 25 IDs use bare `Date.now()`; multi-file drops in the
  same millisecond produce duplicate keys and corrupt list rendering.
- **C3 — Fake 2% bounce rate** still in the path
  (`useEmailApi.ts:311`, `Math.random() < 0.02`).
- **C4 — Modules are nav-visible and role-ungated.**
  `frontend/src/types/modules.ts:370-399` sets neither `navHidden` nor `roles`,
  and the backend has no permission entry for them — so staff can reach a page
  that loses their work.

---

## 9. Build order

**Phase 0 — stop the bleeding (do first, independently)**
Set `navHidden: true` on `agent-support` and `agent-operation-support` in
`modules.ts`, following the existing `quotes` precedent. Bug A2 alone justifies
this: real carrier email can go out carrying mock data.

**Phase 1 — mail attachments** (unblocks everything; highest risk, so go first)
`zoho_folder_id` + `has_attachment` columns · `mail_attachments` table ·
`attachmentInfo()` + `downloadAttachment()` · poller stores files ·
fix `searchMessages` pagination.

**Phase 2 — case core**
`support_cases`, `support_case_insurers`, `support_case_events` ·
model + controller with the §3 state machine enforced · `mail_threads` FK.

**Phase 3 — case UI**
Queue + detail page · one timeline · insurers table · assignment ·
next action.

**Phase 4 — email in-case**
One compose modal · forward-PDF pass-through · replies land on the timeline.

**Phase 5 — outcomes + handoff**
Won/Lost buttons · `lost_reason` · `policy-draft` endpoint · `?fromCase=`
prefill in the wizard.

**Phase 6 — agent portal**
`/portal/cases` read-only + report-outcome · agent-created cases.

**Phase 7 — cleanup**
Execute §7 delete list · un-hide the module · add RBAC permissions.

---

## 12. Phase 8 — ติดตามงาน (follow-up), added after review

The first seven phases shipped follow-up as a **passive field**: staff typed a
`next_action_due`, and `overdueOnly` sorted on it. Testing the real scenario
exposed the hole — a case sitting ten days with a silent insurer was
**invisible to the queue**, because nobody had typed anything. That is the
opposite of what a follow-up queue is for, and weaker than Collections /
Follow-ups, which already derive overdue from data.

**P1 — derived staleness** (`App\Support\SupportCaseFollowUp`). Computed from
timestamps the module already keeps, per tenant-configurable SLA
(`case_insurer_sla_days` 5 / `case_agent_sla_days` 3 /
`case_unassigned_sla_days` 1):

| Reason | Fires when |
|---|---|
| `unassigned` | `new` with no owner, past the unassigned SLA |
| `insurer_silent` | an insurer is `asked`, never replied, past the insurer SLA |
| `quote_not_sent` | `quotes_received` held past the agent SLA |
| `agent_silent` | `sent_to_agent` with no outcome past the agent SLA |
| `action_due` | a hand-typed `next_action_due` in the past (override still works) |

`overdueOnly` now means *needs attention* and is applied after the fetch, since
the verdict is derived rather than a column. The list carries
`meta.followUp` bucket counts over all open cases; terminal cases are never
chased.

**P2 — the next action is set automatically.** Creation (staff + portal), every
transition, assignment, and re-chasing an insurer all seed
`next_action` / `next_action_due`, so no case ever sits blank. A terminal
transition clears the clock instead of leaving a stale date nagging. An
explicitly-supplied value always wins.

**P3 — chase log** (`support_case_chases`, mirroring `payment_reminders`).
Phone/LINE chases were invisible: only email left a trace, so there was no way
to see how hard a silent insurer had already been pushed. `target`
(insurer/agent/customer) + `channel` + a `days_waiting` snapshot, surfaced as
`chaseCount` / `lastChasedAt`. Logging a chase restarts the follow-up clock,
and re-sending a quotation request to an insurer already asked auto-logs an
`email` chase.

**P4 — `GET /support-cases/my-work`**, the cross-case "งานของฉันวันนี้" queue,
bucketed overdue / today / thisWeek / later and defaulting to the caller.
Unassigned work appears for everyone so it cannot sit unclaimed; terminal
cases are excluded.

**P5 — `support:age-cases`**, scheduled daily at 00:25. The verdict is computed
on read, so the queue is current without it; what this adds is the durable
"went quiet on this date" mark on the timeline. Idempotent — one `aged` event
per case per day.

Fixed in passing: `diffInDays` returns a float in Carbon 3, which blew up the
label builder; and the assign-advances-next-action guard originally keyed on
an exact Thai string, which would break on any wording change.

---

## 11. Deviations from this spec, found while building

1. **`mail_attachments` already existed** (§4.4 said to create it). It was
   outbound-only — Zoho handles, not bytes — so Phase 1 extended it instead,
   relaxing `store_name` / `attachment_path` to nullable for inbound rows.
2. **`useQuotation.ts` was NOT deleted** (§7 said to). `useQuotationPdf` →
   `useRenewalNoticePdf` → `useRenewalActions` → RenewalDetail.vue is live
   renewal code that uses its `Quotation` types. Only the dead DeepSeek
   extraction half was stripped.
3. **`/ops` route redirects rather than 404s**, so bookmarks land on the
   real `/agents/approvals`.
4. **Permissions needed granting, not just cataloguing.** `sales_support`
   and `operations` had no `support_cases.*` permission, so the roles whose
   job this module is would have hit 403 everywhere.
5. **A lightweight `/support-cases/assignable-users` endpoint was needed** —
   `/admin/users` is gated behind `admin.users`, which support staff lack, so
   the owner dropdown would have been empty.
6. **Agents report outcomes through a separate portal controller**, not the
   staff `transition` endpoint, since agents hold none of the staff
   permissions. Only won/lost, only from `sent_to_agent`.

Bugs found and fixed in passing (beyond the §8 list): `fresh()` called
`load()` then `refresh()`, which discarded eager-loaded relations and
shipped empty `events`/`insurers` arrays; `reportOutcome` read
`$data['note']` unguarded, 500-ing when the field was omitted; and
`modules.ts` carried a stale `routeName`, which would have broken nav
highlighting for the rebuilt page.

---

## 10. Open questions

1. **Case creation fields** — deferred by agreement; to be specified before
   Phase 2.
2. **Attachment retention** — how long are insurer PDFs kept, and on which disk
   (local vs S3)? Affects Phase 1 storage config.
3. **Who may assign?** Any internal user, or only a supervisor role?
4. **Agent portal depth** — read-only confirmed for v1; may agents upload
   documents or comment in v2?
