# Policy Categorization for Migration-Integrity Audit

**Scope:** Local imported DB `insurehub` ONLY. No source/legacy comparison. No `insurehub_legacy` access.
**Purpose:** Define 12 policy groups and populate each with real, count-verified sample policy IDs so a human can later pick which groups to verify against source.
**Date built:** 2026-12-02
**Total policies in DB:** 21,808

> This is CATEGORIZATION ONLY. No imported/not-imported/corrupted verdicts are made here. That is the next phase, which runs only after the human says go.

DB access used:
```
docker exec insurehub-mysql-1 mysql -uroot -prootpw insurehub -N -e "SQL"
```

## Status distribution (context)
| status | count |
|---|---|
| expired | 15,179 |
| active | 3,049 |
| approved | 2,438 |
| cancelled | 857 |
| issued | 147 |
| draft | 79 |
| submitted | 59 |

---

## Summary table

| # | Group | Count | SQL one-liner |
|---|---|---|---|
| 1 | Active group policy | 1,134 | `status='active' AND customer.customer_type='corporate'` |
| 2 | Active + multiple endorsements (>=2) | 27 | `status='active' AND endorsement_count>=2` |
| 3 | Active + multiple payments (>=2) | 54 | `status='active'` GROUP BY policy HAVING payments>=2 |
| 4 | Active + MANY endorsements AND MANY payments (>=3/>=3) | 14 | `status='active' AND endorsement_count>=3` HAVING payments>=3 |
| 5 | Life policy | 6,500 | `products.type='life'` |
| 6 | Car / motor policy | 5,369 | `products.type='motor'` |
| 7 | Multiple commission rows (>=2) | 183 | `commission_receivables` GROUP BY policy_id HAVING count>=2 |
| 8 | Life policy with rider | 2,087 | `products.type='life' AND EXISTS policy_riders` |
| 9 | Installment (ผ่อน) policy | 1,097 | `premium_mode<>'annual' OR installment_term>1` |
| 10 | Renewal policy | 2,512 | `new_or_renew='renew' OR ref_app_to_id IS NOT NULL` |
| 11 | Cancelled / refunded policy | 863 | `status='cancelled' OR cancel_status IS NOT NULL OR refund_premium>0` |
| 12 | Multi-policy customer (>=3) | 1,654 customers | `policies` GROUP BY customer_id HAVING count>=3 |

---

## Detection notes (read first)

### How "group policy" was detected
There is NO `group_policy` column and NO group-master foreign key on `policies`. Three candidate signals exist in the DB:

1. **`customers.customer_type='corporate'`** — a juristic entity, with `juristic_name` populated. These act as group-masters: top corporate customers hold 240 / 191 / 167 / 127 policies each (child member policies under one juristic client). **This is the signal used for Group 1** — it is the strongest "part of a group/juristic master" indicator and scales to active member policies.
2. `product_types.code IN ('GROUP_ACCIDENT','GROUP_HEALTH')` — 968 + 16 = 984 policies on explicitly group-typed products. (Product-side signal, not customer-side.)
3. `products.type='group'` — exactly ONE product (id 532, `PDMTP0022`, PA/TA group) in the whole catalog. Negligible as a detector.

**Ambiguity:** "Group policy" is defined here as *active member policy under a corporate/juristic client* (signal 1). If the human instead means *policy sold on a group-typed product*, use signal 2 (984 rows total / filter to active). The two populations overlap but are not identical. Flagged for human choice.

### Which table = "commission per policy" (Group 7)
Three candidates carry `policy_id`:
- **`commission_receivables`** — 527 rows across 344 policies. Carrier→hub expected commission, one line per `commission_type` (base vs rider) per policy-year. **Chosen as "commission per policy"** — it is the richest per-policy commission table and the one that naturally has >=2 rows (base + rider line).
- `commission_ledgers` — only 80 rows across 25 policies. Hub→agent payout accruals keyed per payment. Too sparse; >=2 gives just 25 policies. Reported as an alternate below.
- `product_commission_rates` / `product_commission_bands` — catalog rate tables, NOT per-policy. Excluded.

**Ambiguity:** `commission_receivables` max is 2 rows/policy in this DB (base + rider). If the human wants payout-side commission multiplicity, switch to `commission_ledgers` (25 policies at >=2). Flagged for human choice.

### Other edge rules applied
- **`installment_mode`** column exists but is **100% NULL** (21,808/21,808). Not usable — Group 9 relies on `premium_mode` + `installment_term` instead.
- **`refund_premium` is stored NEGATIVE** for real refunds (e.g. -2991.59, -21350.47). So `refund_premium>0` matches only 15 rows and is essentially an artifact. The meaningful refund/cancel signal is `cancel_status` (663) and `status='cancelled'` (857). Group 11 OR-combines all three but the dominant driver is status/cancel_status.
- **1 policy has NULL `product_id`** (1 row, no matching products row) — it cannot be classified as life/motor and is excluded from Groups 5/6.
- `ref_app_to_id` (Group 10) is sometimes **reciprocal** (policy A → B and B → A, same customer, both `new_or_renew='new'`) rather than a true renewal pointer. Only 21 policies have it set; the renewal population is driven overwhelmingly by `new_or_renew='renew'` (2,493). Flagged as minor ambiguity.

---

## Group 1 — Active group policy

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies p
JOIN customers c ON c.id=p.customer_id
WHERE p.status='active' AND c.customer_type='corporate';
```
(b) **Count: 1,134**

(c) Sample policy IDs (ordered by endorsement_count desc, so high-cardinality first):
`18817, 17819, 18481, 18708, 19124, 18029, 18411, 18706, 19517, 19658, 20281, 18834, 20009, 20444, 20742`

(d) Ambiguity: "group" = corporate/juristic-client member policy (customer-side). Alternate detector = group-typed product (`GROUP_ACCIDENT`/`GROUP_HEALTH`, 984 rows). See Detection notes.

---

## Group 2 — Active policy with multiple endorsements (endorsement_count >= 2)

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies WHERE status='active' AND endorsement_count>=2;
```
(b) **Count: 27**

(c) Sample policy IDs (all 15 shown, full group is 27; highest endorsement counts first — 30, 25, 11, 10, 9...):
`18817, 17819, 18481, 18708, 19124, 18029, 18411, 18706, 20281, 19658, 19517, 20009, 20742, 20444, 18834`

(d) Ambiguity: none. `endorsement_count` is the authoritative count column (`policy_events.type` endorsement.* rows corroborate: 349 endorsement.premium_change events).

---

## Group 3 — Active policy with multiple payments (payment count >= 2)

(a) SQL definition:
```sql
SELECT COUNT(*) FROM (
  SELECT p.id FROM policies p
  JOIN policy_payments pp ON pp.policy_id=p.id
  WHERE p.status='active'
  GROUP BY p.id HAVING COUNT(pp.id)>=2
) t;
```
(b) **Count: 54**

(c) Sample policy IDs (payment count desc — 47, 30, 26, 12, 12, 11...):
`21485, 18817, 17819, 18481, 18100, 18668, 17785, 20731, 17857, 18708, 19124, 19820, 18699, 18769, 18897`

(d) Ambiguity: none. `policy_payments` has one row per payment (21,492 rows / 20,382 distinct policies).

---

## Group 4 — Active policy with MANY endorsements AND MANY payments

Threshold used: **endorsement_count >= 3 AND payment count >= 3** (requested default; produces a healthy 14 policies, no relaxation needed).

(a) SQL definition:
```sql
SELECT COUNT(*) FROM (
  SELECT p.id FROM policies p
  JOIN policy_payments pp ON pp.policy_id=p.id
  WHERE p.status='active' AND p.endorsement_count>=3
  GROUP BY p.id HAVING COUNT(pp.id)>=3
) t;
```
(b) **Count: 14**

(c) Sample policy IDs (all 14 — endorsement/payment pairs run 30/30, 25/26, 11/12, 10/9, 9/9, 7/8...):
`18817, 17819, 18481, 18708, 19124, 18029, 18706, 18411, 19658, 20281, 19517, 18834, 20009, 20444`

(d) Ambiguity: none. Threshold 3/3 kept as specified.

---

## Group 5 — Life policy

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies p
JOIN products pr ON pr.id=p.product_id
WHERE pr.type='life';
```
(b) **Count: 6,500**

(c) Sample policy IDs (low-id creation spread + recent active spread):
`1, 2, 3, 4, 5, 6, 7, 8, 9, 10` and recent-active `21799, 21780, 21740, 21687, 21686`

(d) Ambiguity: `products.type='life'` (527 life products) aligns with `product_types.kind='life'` (WHOLE_LIFE, ENDOWMENT, ANNUITY, TERM, LIFE_RIDER). Rider standalone products are also kind=life — relevant only to Group 8.

---

## Group 6 — Car / motor policy

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies p
JOIN products pr ON pr.id=p.product_id
WHERE pr.type='motor';
```
(b) **Count: 5,369**

(c) Sample policy IDs (early creation spread + recent active spread):
`71, 76, 77, 110, 111, 310, 1028, 1031, 1201, 1206` and recent-active `21776, 21729, 21719, 21718, 21691`

(d) Ambiguity: `products.type='motor'` (183 motor products) = `product_types.kind='motor'` (Class 1/2+/3+, heavy, Compulsory/พรบ). Compulsory (พรบ.) is included under motor. The `policies.vehicle_on_non_motor` flag exists but is 0 for all; not used here.

---

## Group 7 — Policy with multiple commission rows (>= 2)

Table chosen as "commission per policy": **`commission_receivables`** (see Detection notes).

(a) SQL definition:
```sql
SELECT COUNT(*) FROM (
  SELECT policy_id FROM commission_receivables
  GROUP BY policy_id HAVING COUNT(*)>=2
) t;
```
(b) **Count: 183** (alternate `commission_ledgers` >=2 = 25 policies)

(c) Sample policy IDs (each has 2 rows = base + rider line; low and high spread):
`11, 12, 13, 14, 15, 18, 19, 20, 26, 41` and high-end `493, 492, 491, 490, 489`

(d) Ambiguity: receivables caps at 2 rows/policy here (base + rider). If payout-side multiplicity is wanted, use `commission_ledgers` (25 policies). Flagged for human choice.

---

## Group 8 — Life policy with rider product

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies p
JOIN products pr ON pr.id=p.product_id
WHERE pr.type='life' AND EXISTS (SELECT 1 FROM policy_riders r WHERE r.policy_id=p.id);
```
(b) **Count: 2,087**

(c) Sample policy IDs (rider count desc — 4, 4, 4, 3, 3...):
`20765, 21391, 8493, 9029, 9022, 9023, 7586, 8144, 9024, 9025, 9026, 9027, 10488, 10617, 16348`

(d) Ambiguity: none. All 2,087 distinct policies in `policy_riders` are life-typed — rider rows exist only on life policies (confirms every rider-bearing policy is life).

---

## Group 9 — Installment (ผ่อน) policy

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies
WHERE premium_mode<>'annual'
   OR (installment_term IS NOT NULL AND CAST(installment_term AS UNSIGNED)>1);
```
(b) **Count: 1,097**
(premium_mode breakdown: monthly 937, quarterly 97, semiannual 62; annual 20,712)

(c) Sample policy IDs (monthly-12 and quarterly runs + recent):
`5001, 5002, 5003, 5004, 5005, 5006, 5007, 5008, 5009, 5010` and recent `21597, 21596, 21595, 21594, 21593`

(d) Ambiguity: `installment_mode` column is 100% NULL and unusable; grouping relies on `premium_mode` + `installment_term`. `installment_term` is a varchar holding mostly "1"; CAST to UNSIGNED used.

---

## Group 10 — Renewal policy

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies
WHERE new_or_renew='renew' OR ref_app_to_id IS NOT NULL;
```
(b) **Count: 2,512** (breakdown: `new_or_renew='renew'` = 2,493; `ref_app_to_id` set = 21; nearly disjoint)

(c) Sample policy IDs (includes both renew-flag and ref-linked):
`77, 111, 1207, 1283, 1370, 1388, 1389, 1429, 2451, 2699, 2700, 2871, 2872, 5567, 5568`

(d) Ambiguity: `ref_app_to_id` (21 rows) is frequently **reciprocal** (A→B and B→A, same customer, both flagged `new`) rather than a true prior-policy renewal pointer. The renewal population is dominated by `new_or_renew='renew'`. If the human wants STRICT renewals only, use `new_or_renew='renew'` (2,493) and treat `ref_app_to_id` separately.

---

## Group 11 — Cancelled / refunded policy

(a) SQL definition:
```sql
SELECT COUNT(*) FROM policies
WHERE status='cancelled' OR cancel_status IS NOT NULL OR refund_premium>0;
```
(b) **Count: 863** (breakdown: `status='cancelled'` = 857; `cancel_status` set = 663 [Cancel 660 / Reject 3]; `refund_premium>0` = 15)

(c) Sample policy IDs (incl. ones carrying negative refund amounts):
`610, 726, 727, 986, 987, 1246, 1275, 1302, 1315, 1378, 1383, 1384, 1416, 1441, 1473`

(d) Ambiguity: `refund_premium` is stored NEGATIVE for real refunds, so `refund_premium>0` catches almost nothing (15, likely data-entry sign anomalies). The reliable cancel/refund signal is `status='cancelled'` + `cancel_status`. The `refund_amount` / `net_refund_amount` columns (positive) are the true refund magnitudes if the human wants refunded-specifically rather than cancelled.

---

## Group 12 — Multi-policy customer (>= 3 policies)

(a) SQL definition:
```sql
SELECT COUNT(*) FROM (
  SELECT customer_id FROM policies GROUP BY customer_id HAVING COUNT(*)>=3
) t;
```
(b) **Count: 1,654 customers**

(c) Sample customers (customer_id : policy_count):
| customer_id | npol | policy id range |
|---|---|---|
| 7050 | 240 | 11637 … 16369 |
| 10177 | 191 | 16496 … 21678 |
| 8364 | 167 | 15484 … 21301 |
| 5415 | 127 | 1449 … 21697 |
| 109 | 100 | 184 … 19596 |
| 7577 | 94 | 13145 … 21734 |
| 10207 | 88 | 16576 … 21720 |
| 5659 | 79 | 1913 … 21597 |
| 1469 | 75 | 186 … 21474 |

Concrete policy IDs for top customer **7050** (first 15 of 240):
`11637, 11648, 11659, 11664, 11679, 11843, 11862, 11911, 11932, 11991, 11992, 11994, 12011, 12023, 12103`

A small 3-policy example customer: **customer_id 50**.

(d) Ambiguity: top multi-policy customers are mostly the corporate/juristic group-masters from Group 1 (7050, 10177, 8364, 5415, 7577, 10207 are all corporate). Individual multi-policy customers also exist (e.g. 109, 1469). If the human wants only INDIVIDUAL multi-policy holders, add `customer_type='individual'`.

---

## Cross-group overlap note (for the human picking verify targets)
- Groups 2/3/4 are nested subsets, all drawn from the same handful of heavily-endorsed active corporate policies (18817, 17819, 18481 recur). Verifying Group 4 effectively exercises the hardest cases of 2 and 3.
- Group 1 (active corporate) overlaps heavily with Group 12's top rows.
- Group 8 ⊂ Group 5 (all rider policies are life).
