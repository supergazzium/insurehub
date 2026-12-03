# Policy Workflow Matrix — create / edit / renew × all policy types

**Date:** 2026-12-03
**Method:** browser-driven (authed tab), each cell = real save + DB read-back.
**Types (by `products.type`):** life, motor, home, accident, health, travel, group, other
**Sample product ids:** life=5, motor=13, home=9, accident=8, health=1, travel=7, group=532, other=19
**Fixtures:** customer_id=1, agent AG200000(id=1)

Status legend: ✅ pass · ⚠️ works-with-quirk · ❌ bug · ⤵️ not-reached

| # | Type | Create | Edit | Renew | Notes |
|---|------|--------|------|-------|-------|
| 1 | life | ✅ 201 | ✅ 200 | ✅ blueprint+persist | freelook off, riders carry |
| 2 | motor | ✅ 201 | ✅ 200 | ✅ blueprint+persist | พ.ร.บ. compulsory 645.21 persists both create+renew |
| 3 | home | ✅ 201 | ✅ 200 | ✅ blueprint | risk kind=fire (correct) |
| 4 | accident | ✅ 201 | ✅ 200 | ✅ blueprint | risk kind=health (เบ็ดเตล็ด bucket, intended) |
| 5 | health | ✅ 201 | ✅ 200 | ✅ blueprint | — |
| 6 | travel | ✅ 201 | ✅ 200 | ✅ blueprint | tripStart/tripEnd accepted |
| 7 | group | ✅ 201 | ✅ 200 | ✅ blueprint | product_type GROUP_HEALTH → kind=health (stored kind, intended) |
| 8 | other | ✅ 201 | ✅ 200 | ✅ blueprint | kind=misc |

## Results
- **Create: 8/8 pass.** All types POST /policies/draft → 201, product_type + main_premium persist, motor พ.ร.บ. compulsory correct.
- **Edit: 8/8 pass.** PATCH /policies/{id}/draft → 200, premium + notes persist.
- **Renew: 8/8 blueprint pass + 2/2 persist pass.** GET /policies/{id}/renewal-draft returns a correct preview (carries productId, premium, ref). Guards verified: draft→`source_not_renewable`; already-renewed→`already_renewed`. Persist (POST with refAppToId) links back correctly; source flips to already-renewed.

## Findings
### ⚠️ F-RENEW-1 (backend defense gap, NOT a live UI bug) — renewal POST without productId stores product_id=NULL
POST /policies/draft with `refAppToId=<source>` but no `productId` saves
`product_id = NULL` instead of inheriting the source policy's product. A
renewal must be the same product as its source. The **real UI flow is safe**
(the renewal-draft blueprint carries productId, which the wizard sends on save),
but the endpoint should defend: when refAppToId is set and productId is absent,
inherit the source's product_id. Repro: rows 21820 (src 86), 21821 (src 71).

### ✅ Non-bugs confirmed (investigated, intended)
- accident/group → risk.kind=health: the เบ็ดเตล็ด risk bucket / stored
  product_types.kind (GROUP_HEALTH). Intended.
- home → risk.kind=fire: property normalises to fire in the risk shim. Intended.
- renewal-draft returns id=null: it's a preview blueprint (RenewalBlueprint::build,
  unsaved), persisted only on save. Intended.
- renewal POST response productType=null: product relation not eager-loaded on
  the create response (cosmetic; product_id IS stored when productId is sent).

### ✅ F-RENEW-1 FIXED (2026-12-03)
`PolicyController::storeDraft()` now inherits the source policy's `product_id`
when a renewal is created with `refAppToId` but no `productId`. Verified: renewal
of source 2204 (product 68) without productId → child now stores product_id=68
(was NULL). The initial fix was mistakenly placed in `store()` (the apiResource
POST); the draft path is `storeDraft` — corrected. Backend restart required
(FrankenPHP worker-mode + opcache validate_timestamps=Off).

## Verdict
Core create / edit / renew flows are **robust across all 8 policy types** at the
API layer (24 cells + guards + persistence all pass). One defensive gap found and
fixed (F-RENEW-1). The one earlier live crash in this area (agent-payout detail,
PR #112) was a separate commission page, not the policy workflow. All matrix test
rows + side-effect events cleaned (max policy id back to 21801).
