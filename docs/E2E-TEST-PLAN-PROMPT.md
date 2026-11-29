# InsureHub — E2E Test Orchestration Prompt (corrected to actual system)

You are an expert QA Automation and Systems Integration Engineer. We need a
comprehensive End-to-End (E2E) test of **InsureHub**, a Thai insurance
**broker / agent-management** platform (Laravel API + Vue SPA, multi-tenant).

Base URLs (local Docker stack):
- App: http://localhost:5173/insurehub/
- API: http://localhost:8080/api/v1

Act as a testing orchestrator and walk through validating the platform across
its real lifecycle. Execute or simulate verification of the following **5 core
modules in sequence**. Use the real routes, statuses and roles listed in each
module — this system has **no Claims module and no client-invoicing / insurer
trust-accounting**; do not test those.

---

## 1. Customer Onboarding & KYC
**Objective:** Individual and corporate customers can be created, updated,
segmented, and have verifiable KYC documents.
**Actions:**
- Create an **Individual** customer (`customer_type=individual`): Thai
  name/prefix, national ID (13-digit), DOB, contact, address via the
  province/district/sub-district lookups, occupation/nationality.
- Create a **Corporate** customer (`customer_type=corporate`): company name,
  tax ID, primary contact person, address. (Also note `foreign_individual`.)
- Upload & verify KYC docs: `POST customers/{id}/kyc-docs` →
  `PATCH .../kyc-docs/{doc}/verify`. Confirm masked PII and that unmasking /
  viewing PII requires the `customers.view_pii` permission.
- Customer assignment to an agent, next-code generation, and **merge**
  (`POST customers/{id}/merge`) — verify no data loss on merge.

## 2. Policy Lifecycle & Quoting Engine
**Objective:** Accurate quoting, staged policy promotion, premium breakdown,
endorsements, and renewal triggers across lines of business (Motor w/ ACT
tariffs, Health, etc. — driven by Carrier → Product → Product-Type).
**Actions:**
- **Quote:** `POST quotes` + `POST quotes/premium/preview`. For Motor, exercise
  ACT tariffs (`quotes/act-tariffs`, `motor-act-tariffs`). Verify premium
  breakdown: gross/net premium, duty/stamp, VAT, broker/agent commission.
- **Promote through the real status machine:**
  `draft → quotation → submitted → issued → active`
  (`policies/draft`, `promote-to-quotation`, `promote-to-submitted`,
  `policies/{id}/issue`). Confirm policy number, effective/expiry dates,
  carrier + product, and premium figures persist at each stage.
- **Riders & beneficiaries:** `PUT policies/{id}/riders`,
  `PUT policies/{id}/beneficiaries`.
- **Endorsement (mid-term):** `POST policies/{id}/endorsements` and premium-change
  endorsement (`endorsements/premium`) — verify premium delta recalculates
  commission.
- **Renewal triggers:** expiring-soon report + the renewal stage machine
  (`renewal/contacted|started|send-notice|request-quote|send-quote|decline|mark-stage`).
  Verify a policy at expiry surfaces on `policies/expiring` and
  `reports/expiring-soon`.
- **Documents:** upload/download policy docs
  (`policies/{id}/documents/upload`, `.../download`).

## 3. Payments, Collections & Installments
**(replaces the generic "Claims" module — InsureHub has no claims)**
**Objective:** Client premium payment handling, installment schedules, and
overdue follow-up.
**Actions:**
- Record a policy payment: `POST policies/{id}/payments` — test **full vs
  partial**, payment method lookups, and allocation. Delete/void a payment and
  confirm ledger correction.
- Installment / collections: a part-paid policy appears in
  `policies/collections`; verify per-installment due tracking and that
  `collections/{policy}` shows the outstanding schedule.
- **Dunning / follow-up:** create reminders (`policies/{id}/reminders`),
  verify they appear in `policies/follow-ups` and the reminder history.
- Verify freelook window behavior (`freelook_active`) and the freelook report.

## 4. Commission Engine, Payout Batches & Receivables
**(replaces the generic "insurer remittance / trust accounting")**
**Objective:** Financial accuracy of agent commission tiers, hierarchy
overrides, 3-stage payout batches, withholding tax, and carrier receivables.
**Actions:**
- **Commission calc:** verify per-agent commission from `commission-tiers` +
  rank/hierarchy overrides (`agents/{code}/commission-detail`). Confirm upline
  override vs direct agent split on a multi-level downline.
- **3-stage payout batch:** `preview` → `store` (draft) → `approve` →
  `mark-paid`, plus `generate-pdfs`, `export.csv`, `audit-log`. Test
  **adjustments**, **item exclude/include**, **reverse / reverseAgent**,
  **reissue**, and **cancel**. Confirm the batch reference lookup
  (`find-by-reference`) and that `markPaid` is gated by `payouts.mark_paid`
  and `approve` by `payouts.approve`.
- **Withholding tax (ภาษีหัก ณ ที่จ่าย):** `wht-report` + CSV export —
  verify WHT % applied to each payout line and the total ties to the batch.
- **Carrier receivables (money owed *by* insurers):**
  `commission-receivables` review → `confirm-received` /
  `mark-no-commission` / `reopen` / `resync-expected`; receipt batches +
  file upload; and the reconciliation dashboard/summary.

## 5. Reporting, Analytics & RBAC
**Objective:** Data-visibility boundaries by role + executive reporting.
**Actions:**
- **RBAC:** exercise roles **super_admin / admin / agent** (plus per-user
  permission overrides via `admin/users/{user}/overrides`). Verify boundaries
  on real permission keys, e.g.:
  - `agent` can see own portal/earnings/downline but **not** `finance.view_ledger`,
    `payouts.approve`, `admin.users`, or other agents' PII (`customers.view_pii`).
  - `admin` without `finance.*` can't reach receivables/WHT.
  - Confirm the API enforces this (not just hidden UI) — call the endpoint
    directly with the lower-privilege token and expect 403.
- **Reports:** run and validate
  - Expiring policies (30/60/90 day) — `reports/expiring-soon` (+ PDF).
  - GWP & commission revenue for the month — `reports/dashboard-kpis`,
    `reports/agent-performance`, `reports/product-performance`,
    `reports/new-vs-renew-by-month`.
  - Receivables/outstanding — `policies/collections` aging +
    `reports/payment-history`; cancellation & rebate ledgers
    (`reports/cancellations`, `rebate-reconciliation`), freelook, mailing pipeline.

---

## Deliverables requested
1. A step-by-step execution plan / test-script outline for each module, using the
   real routes above and the actual status/permission values.
2. Edge cases to watch:
   - Thai national-ID vs corporate tax-ID validation; `foreign_individual`.
   - Multi-level MLM **override commission** stacking (double-pay / orphaned
     upline when an agent is deactivated mid-batch).
   - **Overlapping / out-of-order endorsements** and premium recalculation →
     commission drift after a payout batch is already **approved** (does it
     require reverse+reissue?).
   - WHT rounding and VAT/duty/stamp on Motor; ACT-tariff vs voluntary premium.
   - Partial-payment allocation order (premium vs fee) and freelook refunds.
   - Payout batch **idempotency / race** on `mark-paid` and `reverse`.
   - Multi-tenant isolation (every row scoped by tenant; cross-tenant 404/403).
   - Customer **merge** collisions (two customers, overlapping policies).
3. A bug/test-result log template (per module) — see below.

## Bug / Test-Result Log Template (per test case)
| Field | Value |
|---|---|
| Test ID | `M<module>-<nn>` e.g. M2-07 |
| Module | 1–5 |
| Title | short imperative |
| Route / Screen | e.g. `POST /api/v1/quotes` · `/insurehub/quotes/new` |
| Role used | super_admin / admin / agent / custom-override |
| Preconditions | seed data, tenant, prior state |
| Steps | 1… 2… 3… |
| Expected | … |
| Actual | … |
| Result | PASS / FAIL / BLOCKED |
| Severity | Critical / High / Medium / Low |
| Evidence | screenshot path, response body, request id |
| Notes / follow-up | … |
