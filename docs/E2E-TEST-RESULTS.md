# InsureHub — E2E Test Execution Results
**Date:** 2026-10-03 · **Env:** local Docker stack · **API:** http://localhost:8080/api/v1 · **App:** http://localhost:5173/insurehub/
**Auth:** admin@insurehub.co.th (super_admin) + created e2e.agent / e2e.finance for RBAC tests
**Seed data:** 360 customers, 494 policies, 397 agents, 46 carriers, 71 agents with payable commission (฿22,271.15)

## Summary
| Module | Result | Notes |
|---|---|---|
| 1. Customer Onboarding & KYC | ✅ PASS | Individual + corporate create/update, KYC verify, strict Thai-ID (MOD-11) + name-charset validation |
| 2. Policy Lifecycle & Quoting | ✅ PASS | draft→quotation→submitted→approved→issued; premium calc 4 modes; endorsements; renewal stages; dup-policyNo + illegal-transition guards |
| 3. Payments, Collections & Installments | ✅ PASS | partial+full payments, collections ledger, follow-ups, reminders, void/ledger-correction |
| 4. Commission, Payouts & Receivables | ✅ PASS (1 Low) | 3-stage DRAFT→APPROVED→PAID→REVERSED, WHT, CSV, PDF(zip), audit-log, find-by-ref, receivables, reconciliation, hierarchy ledger |
| 5. RBAC & Reports | ❌ FAIL (1 Critical) | All 11 reports PASS; **RBAC permission checks missing on ~43/47 controllers** |

## BUGS

### BUG-001 — CRITICAL — Broken Access Control: role permissions not enforced on most API controllers
- **Module:** 5 (RBAC)
- **Severity:** Critical
- **Route/Screen:** entire API under `['auth:sanctum','tenant']` group — no per-route permission middleware
- **Role used:** e2e.agent (permissions = only `portal.view`, `portal.update_profile`)
- **Steps:**
  1. Create a user with role `agent` (perms: portal.* only). Log in, get token.
  2. `GET /commission-payout-batches` → **200** (needs `payouts.view`)
  3. `GET /wht-report` → **200** (finance data)
  4. `GET /commission-reconciliation/dashboard` → **200**
  5. `GET /customers/361` → **200, returns UNMASKED idCard `1103700123458`** (needs `customers.view_pii`)
  6. `POST /commission-payout-batches/33/approve` → **200, batch APPROVED** (needs `payouts.approve`)
- **Expected:** 403 Forbidden on each (agent lacks the permission).
- **Actual:** 200 / state-changed. Only `admin.*` endpoints (AdminUser/AdminRole/AdminAgentApproval) and MotorActTariff correctly 403.
- **Root cause (verified in source):** Authorization is enforced only inside controllers via `Gate::authorize('<perm>')`. Just **4 of ~47** API controllers do this. The rest call only `authorizeTenant()` (tenant isolation, not permission). So `payouts.*`, `customers.*`, `finance.*`, `commissions.*`, `policies.*`, `quotes.*`, `carriers.*` (incl. **carrier credentials**) are UI-only and unenforced server-side.
- **Blast radius (controllers WITHOUT Gate::authorize):** AgentCommission, Agent, AgentHierarchy, Carrier (+BankAccount/Contact/Credential), CommissionPayout, CommissionReceipt, CommissionTier, Collections, Contract, Customer (+KycDoc/Assignment), Endorsement, FollowUp, Policy (+Document/Event/Payment/Rebate), Product, Quote, Report, WhtReport, Tenant, and more.
- **Impact:** Any authenticated low-privilege user (e.g. an agent) can read all customers' PII, carrier credentials, financial/WHT data, and **execute privileged financial actions** (approve/mark-paid/reverse payout batches). Horizontal + vertical privilege escalation.
- **Fix direction:** add `Gate::authorize()` (or a `can:` route middleware) to every controller/action keyed to its intended permission; or apply a route-level permission map. Add a test matrix asserting 403 for each role×endpoint.
- **Evidence:** docs/e2e-evidence/module5.log

### BUG-002 — LOW — Non-integer payout item id returns HTTP 500 instead of 404/422
- **Module:** 4
- **Severity:** Low (robustness / error-handling)
- **Route:** `POST /commission-payout-batches/{batch}/items/{item}/exclude` (inline closure with `int $item`)
- **Steps:** call with a non-numeric `{item}` that reaches the closure (e.g. the literal `None`).
- **Expected:** 404 or 422.
- **Actual:** 500 (unhandled TypeError in the serializable closure). Note: route-model-bound numeric-but-missing ids correctly give 404; only the raw closure cast throws.
- **Fix direction:** add a numeric route constraint `->whereNumber('item')` or validate before cast.
- **Evidence:** docs/e2e-evidence/module4.log

## OBSERVATIONS (not bugs)
- Strict, correct validation throughout: Thai national-ID/tax-ID MOD-11 checksum, Thai-charset name regex for Thai individuals, gender enum `M/F`, customerCode uniqueness, premiumMode enum, issueDate `before_or_equal:today`, duplicate policyNo detection, and a real policy state-machine with `invalid_transition` 409s.
- Policy issue requires an intermediate **underwritingApproved** event between `submitted` and `issued` (not obvious from route names).
- Premium calculator modes verified: iterativeVat (net 10000 → duty 40 + VAT 702.80 = 10742.80), fixedDuty, bare, vatInclusive — all consistent with Thai 7% VAT + stamp duty.
- expiring-soon PDF is a valid 1-page PDF (`file` tool mis-reports "0 pages").
- Reports all return populated data (dashboard-kpis, agent-performance 128 rows, product-performance 200 rows, etc.).

## TEST DATA MUTATIONS (cleanup if needed)
- Customers created: id 361 (individual C9901450), 362 (corporate C9901451)
- Policies created: id 497 (issued, policyNo E2E-POL-0001) + a few throwaway drafts
- Payout batches: id 32 (REVERSED), 33 (APPROVED — left by BUG-001 test)
- Users created for RBAC: e2e.agent@insurehub.co.th, e2e.finance@insurehub.co.th (password: insurehub)
- To reset: `docker compose down -v && docker compose up -d` then re-seed.

---

# FIX LOG (2026-10-03)

## BUG-001 — FIXED ✅ (Broken Access Control)
**Approach:** Route-level `can:<permission>` middleware in `backend/routes/api.php` (Laravel idiom; the RBAC engine already wires `Gate::before` → `Rbac::userHasPermission`, which handles the super_admin/admin wildcard bypass + per-user overrides). Chose route-level over editing 40+ controllers: centralized, auditable, one diff.
**Scope:** every data/action route under the `auth:sanctum`+`tenant` group mapped to its catalog permission:
- payouts.* (preview/view/approve/mark_paid), commissions.* (view/override), finance.* (view_ledger/reconcile/export) for WHT + receivables + collections + rebates
- customers.* (view/create/update), carriers.manage (incl. carrier **credentials**), products.*, agents.* , contracts.*, quotes.*, policies.* (view/create/update/cancel/approve)
- reports.view_financial vs reports.view_operational; admin.settings for tenant + import-failures
**Deliberately left ungated** (no suitable permission / needed broadly): `auth/me`, `auth/change-password`, `me/agent/*` (self-scoped portal), `lookups/*` (read-only reference), `mail/*` (Zoho proxy). Controllers already using `Gate::authorize` (AdminUser/AdminRole/AdminAgentApproval/MotorActTariff) left as-is.
**Acceptance (agent role, perms = portal.* only):** 11/11 previously-leaking endpoints now **403** (payouts list, WHT, finance dashboard, customers, PII, carrier credentials, reports×2, policies, **approve**, **issue**); portal + lookups + auth still **200**. super_admin still **200/422** on all. See docs/e2e-evidence/module5-refix.log.
**Durability:** survived `docker compose up --build backend` (image rebuild from host source via `COPY . /app`) — not just a hot-copy.
**Note / follow-up:** roles `finance`, `executive`, `operations`, `corporate_sales`, `sales_support` have **no permissions seeded** (NULL) — they are now correctly locked out of everything until an admin assigns permissions via `PUT admin/roles/{role}/permissions`. This is expected post-fix behavior, but those role→permission maps should be seeded before go-live.

## BUG-002 — FIXED ✅ (500 on non-integer payout item id)
**Fix:** added `->whereNumber('item')` constraint to the two inline-closure routes `commission-payout-batches/{batch}/items/{item}/exclude|include`.
**Acceptance:** item ids `abc`, `None`, `1.5`, `%20` now all return **404** (was 500). See module5-refix.log.

## Regression
18 super_admin happy-path endpoints across all 5 modules re-checked post-fix — all **200**. No breakage.

## How to redeploy the fix
The backend image bakes the code (`COPY . /app`); no bind mount. The host `backend/routes/api.php` is the source of truth. `docker compose up -d --build backend` rebuilds with the fix. `git diff backend/routes/api.php` = 174 insertions / 148 deletions.
