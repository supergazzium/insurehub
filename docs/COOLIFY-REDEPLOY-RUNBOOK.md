# Coolify Redeploy Runbook

**I (Claude) cannot reach your Coolify/prod — you run every step here.**

---

## Which round is this? (read first)

There are **two kinds** of redeploy. Pick the right one — they are NOT the same
and mixing them corrupts prod.

| | **A. Data round** | **B. Code-only round** |
|---|---|---|
| When | A fresh migrated dump must replace prod data | Only app code + schema changed; prod data stays |
| You do | Restore a `.sql.gz` dump (drop + restore) | `git push` → redeploy → **`php artisan migrate`** |
| `artisan migrate` | **NO** (the dump already contains every backfill) | **YES** (new migrations must run on the live data) |
| Restore a dump | **YES** | **NO** (never drop/restore — you'd lose live edits) |
| Parity checksum | **YES** (§7b) | No (data is unchanged; just verify the app boots) |
| Section to follow | **§0–§8 below** | **"Code-only redeploy" (right here)** |

> How to tell: if someone handed you a new `insurehub_migrated_*.sql.gz` to load,
> it's **A**. If you're just shipping merged PRs (no new dump), it's **B**.

---

## Code-only redeploy (Round B)

Ship merged `main` to prod when **no new data dump** is involved — code and/or
new migrations only. The live prod data is kept; new migrations run on top of it.

### B-0. Know what's pending

New migrations since the last prod deploy are what make this round need
`migrate`. Current pending set (as of this writing — all additive/safe):

| Migration | What it does | Safe? |
|---|---|---|
| `…_widen_policy_events_type` | varchar(32)→(48) on policy_events.type | ✅ widen column |
| `…_add_endorsement_event_to_policy_payments` | nullable FK endorsement_event_id | ✅ additive |
| `…_backfill_approved_date_from_app_date` | fill approved_date = app_date where null | ✅ idempotent data backfill |
| `…_add_settled_at_to_policy_payments` | settled_at / settled_by_user_id; backfill existing → settled | ✅ additive + idempotent backfill |

The authoritative list is always `php artisan migrate:status` on prod (see B-3) —
run it and trust it over any table in this doc.

### B-1. Deploy the code (both services)

Code changes touch **both** frontend and backend this round.

- **Frontend** (Coolify → frontend → **Redeploy**) — all merged UI changes.
- **Backend** (Coolify → backend → **Redeploy**, then **Restart** for OPcache
  `validate_timestamps=Off`) — controllers / services / resources.

If the GitHub `Deploy` workflow still can't fire the Coolify webhooks
(`COOLIFY_*_WEBHOOK` unset), redeploy each service manually in Coolify.

Confirm the backend came up: open `https://<your-domain>/up` → expect `200`.

### B-2. ⚠️ Back up prod BEFORE migrating (safety net)

Migrations run against live data, so snapshot it first (same command as §3):

```bash
# In the Coolify MySQL container terminal:
mysqldump -u root -p --default-character-set=utf8mb4 \
  --single-transaction --quick --routines --triggers --no-tablespaces \
  insurehub | gzip > /tmp/insurehub_prod_backup_$(date +%Y%m%d_%H%M).sql.gz
# copy it off the container to a safe place.
```

### B-3. Run migrations (this is the step that differs from Round A)

```bash
# In the Coolify BACKEND container terminal:
php artisan migrate:status        # review what's pending FIRST
php artisan migrate --force       # run it (this round DOES migrate)
php artisan config:clear
php artisan cache:clear
php artisan route:clear
# NO db:seed. NO *backfill* artisan commands. NO collapse/fold.
# The migrations themselves carry the only backfills needed.
```

(Restart the backend service in Coolify after if OPcache didn't pick up the new
code — same gotcha as local.)

### B-4. Verify (app-level, data is unchanged)

1. **Login** `admin@insurehub.co.th` → dashboard loads; counts look like prod's
   current numbers (they should NOT change — no data was restored).
2. **Migrations applied** — `php artisan migrate:status` shows every row `Ran`.
3. **Smoke the shipped features**, e.g. for the current batch:
   - Policy edit → **วันที่สมัคร** = create_date, **วันที่อนุมัติ** = approved_date.
   - Record a ปรับเบี้ย สลักหลัง → a payment row appears **as pending**
     (รอเก็บ/รอคืน), and **บันทึกการรับ/การคืน** settles it with a slip.
   - That same endorsement creates commission for **both** the seller and the
     upline (ทำจ่ายค่าคอม), signed (เพิ่ม→จ่าย / ลด→หักคืน).
   - Access Control → **สร้างผู้ใช้** creates a login + assigns a role.
   - A customer/carrier list row opens in **one** new tab (not two).
4. **PII still decrypts** — open an agent's ข้อมูลส่วนตัว; bank account reads
   normally (migrations don't touch APP_KEY, but confirm nothing regressed).

### B-5. Rollback (if a migration or smoke test fails)

```bash
# restore the B-2 backup (drops the partially-migrated state):
mysql -u root -p -e "DROP DATABASE insurehub; CREATE DATABASE insurehub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c /tmp/insurehub_prod_backup_YYYYMMDD_HHMM.sql.gz | mysql -u root -p insurehub
php artisan config:clear && php artisan cache:clear
```

Then redeploy the previous image tag in Coolify, or `git revert` the offending
PR and redeploy.

### B — what NOT to do

- ❌ Restore a data dump / drop+recreate the DB (Round A only — you'd wipe live edits).
- ❌ `php artisan key:generate` (breaks PII decryption).
- ❌ `php artisan db:seed` or any `*backfill*` / collapse / fold command.
- ❌ Skip `migrate` — the new columns/tables won't exist and the app 500s.

---

> Everything below is **Round A (data round)** — restoring a migrated dump.
> Skip it entirely for a code-only redeploy.

---

## 0. What you're deploying

| Item | Value |
|---|---|
| **Dump** | `insurehub_migrated_full_20261204_1719.sql.gz` (repo root, **gitignored — PII**) |
| **Dump sha256** | `dc0c24281632927c974f73424d4fa46a86431dd8b53979bb074c579e5b8fa2d4` |
| **Code** | `main` @ 9a2669b — PRs through #145 merged. Highlights: payment-flow redesign, installment engine (rider in base #128, 12-งวด fee/interest + even-split mode D + วินาศภัย installments #129/#130), สลักหลัง 3-type redesign #135, fulfilment tweaks (#141 WHT-off / auto received-date / tracking link / DHL, #142 drop approval-ref), date fmt #140, duration off-by-one #139, schema-textarea autosize #136, and the **commission work: rider-commission reconcile (#143/#144) + ทำจ่ายค่าคอม re-pointed to the policy source so it shows the real ~฿4.19M instead of ฿13k (#145)**. **Frontend AND backend both change** — `InstallmentSchedule`, `PolicyResource.mainPlusRider`, `EndorsementController`/`EndorsementRecorder`, `CommissionPayoutService`, `PolicyController` (rider-commission preserve + mode-D enum). Backend MUST be redeployed + restarted. |
| Rows the dump contains | 20,436 live policies (21,807 incl. soft-deleted), 11,313 customers, 703 agents, **5,877 commission_receivables (฿15.89M expected)**, **17,972 policy_installments (all multi-งวด plans)** |
| Money | payment sum **฿263,870,196.18** (incl. synthesized legacy rows) |
| Fixes baked in | license flags (72 agents), commission zero-fill (1,030 policies), collapse, fold, premium backfill, PII encryption, **annual_premium gross fix (468 policies)**, **stale installment-schedule cleanup (92 policies / 153 rows)**, **endorsement source notes (252 events)**, **endorsement re-sequencing to source $N order (22 policies / 199 events)**, **WHT include/exclude restored (5,102 policies)**, **policy_year restored from source (1,957 policies)**, **payment payee restored — InsureHub/Insurance Company (19,986 payments)**, **re-migrated from the 25/11 export (full pipeline via run_migration.sh)**, **same-national-ID customer dedup**, **payment payee re-fixed per-policy from source (104 payments / 44 policies the per-payment backfill missed)**, **installment_term restored from #N/M note (27 policies; A2511240012 11→12 งวด; 2 note-vs-paid conflicts flagged for review)**, **R-1: Rider5 restored on A2608280001 (฿19,800 dropped in flattening)**, **R-2: GM group-master main_premium = group sum — fixes false ชำระเกิน on 5 masters (GM 62/63/64/65)**, **travel trip_start/trip_end seeded from coverage dates (2,066 policies)**, **session UI test policies removed (count 21,801)**, **commission_receivables materialised from carrier amounts (5,360 rows / ฿15.89M — fixes zeroed shell + payout eligibility waiting-bucket)**, **installment schedules backfilled (14,373 policies — all multi-งวด installment policies now have their งวด rows; fixes "can't record งวด 2")** |

Because the dump was cut **after** every backfill ran locally, **you do NOT run
any artisan backfill commands on prod.** Restore-and-go.

---

## 1. ⚠️ APP_KEY — the one that will silently break PII

The agent bank accounts, ID cards, and licenses in the dump are **encrypted with
your local `APP_KEY`**. Coolify's backend must use the **same** `APP_KEY`, or
those fields decrypt to garbage (you'll see it on an agent's ข้อมูลส่วนตัว tab).

- **Do:** copy the `APP_KEY` from your local `backend/.env` into the Coolify
  backend service's environment variables (Coolify → backend service →
  Environment Variables). It starts with `base64:`.
- **Do NOT** run `php artisan key:generate` on prod — that mints a *new* key and
  permanently breaks decryption of the restored PII.
- If prod already has a different `APP_KEY` and you can't change it, the fix is
  to re-encrypt: not covered here — ask before doing it.

**This is the #1 migration deploy mistake. Confirm the keys match before step 4.**

---

## 2. Deploy the code

Pushing `main` triggers CI → on green, the GitHub `Deploy` workflow fires the
Coolify webhooks (`COOLIFY_BACKEND_WEBHOOK` / `COOLIFY_FRONTEND_WEBHOOK`).

- Check **GitHub → Actions**: the `CI` then `Deploy` runs for `9a2669b` should be
  green. If `Deploy` says *"COOLIFY_*_WEBHOOK secret is not set"*, the webhooks
  aren't wired — redeploy manually in Coolify (each service → **Redeploy**).
- Confirm the backend came up: open `https://<your-domain>/up` → expect `200`.

### ⚠️ BOTH frontend AND backend must be redeployed this round

Unlike the data-only rounds, this release changes **application code on both
services** (the payment-flow redesign + installment engine). Redeploy both:

- **Frontend** (Coolify → frontend → **Redeploy**): the plan dialog / record
  modal split, mode D, วินาศภัย-no-frequency, status badge editor, modal cleanups.
- **Backend** (Coolify → backend → **Redeploy**, then **Restart** for OPcache):
  `InstallmentSchedule::plan()` (rider base + fee/interest at any งวด count +
  mode D even-split), `PolicyResource.premium.mainPlusRider`, and the
  `installmentMode` enum widened to accept **D** (`PolicyController` +
  `PolicyRequest`). Without the backend redeploy a mode-D plan 422s and 12-งวด
  fee/interest and rider-inclusive schedules silently stay wrong.

Code must be live on **both** services **before** the restore (the dump's schema
matches `main`).

---

## 3. Back up what's on prod now (safety net)

Before overwriting, snapshot the current prod DB so you can roll back.

```bash
# In the Coolify MySQL container's terminal (Coolify → MySQL service → Terminal):
mysqldump -u root -p --default-character-set=utf8mb4 \
  --single-transaction --quick --routines --triggers --no-tablespaces \
  insurehub | gzip > /tmp/insurehub_prod_backup_$(date +%Y%m%d).sql.gz
# then download it off the container, or copy to a safe volume.
```

---

## 4. Upload the dump to Coolify

Get `insurehub_migrated_full_20261204_1719.sql.gz` onto the Coolify MySQL container. Options:

- **scp** to the host, then `docker cp` into the MySQL container; or
- Coolify file manager / a mounted volume; or
- `curl` it from a temporary signed URL.

Verify the file arrived intact:

```bash
sha256sum insurehub_migrated_full_20261204_1719.sql.gz
# must equal: dc0c24281632927c974f73424d4fa46a86431dd8b53979bb074c579e5b8fa2d4
```

If the sha256 doesn't match, the upload corrupted — re-upload. Do not restore a
mismatched file.

> This sha is for **this exact dump file** and only checks the upload didn't
> corrupt. `mysqldump` isn't byte-reproducible, so re-cutting the dump from the
> same data yields a *different* file sha — that's normal. The proof the **data**
> is faithful is the content-hash table in §7b, not this file sha.

---

## 5. Restore

```bash
# In the Coolify MySQL container terminal, with the .gz present:

# 5a. (optional but clean) drop + recreate so no stale rows linger
mysql -u root -p -e "DROP DATABASE IF EXISTS insurehub;
  CREATE DATABASE insurehub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# 5b. restore
gunzip -c insurehub_migrated_full_20261204_1719.sql.gz | \
  mysql -u root -p --default-character-set=utf8mb4 insurehub
```

Restore is clean (verified by a local round-trip: 0 errors). It should finish in
well under a minute.

> Make sure the DB name / user in the restore matches what the backend's `.env`
> `DB_DATABASE` / `DB_USERNAME` point at.

---

## 6. Clear backend caches (so it reads the fresh data + env)

```bash
# In the Coolify BACKEND container terminal:
php artisan config:clear
php artisan cache:clear
php artisan route:clear
# NO migrate, NO db:seed, NO backfills — the dump is complete.
```

(If the backend image has OPcache with `validate_timestamps=Off`, a service
**Restart** in Coolify guarantees it picks up the new code — same gotcha as
local.)

---

## 7. Verify (hard gates)

Open the app and confirm, in order:

1. **Login** `admin@insurehub.co.th` → dashboard loads.
2. **Counts** — dashboard shows **19,638** policies (NOT 38,955 = stale backend),
   **11,312** customers, **703** agents.
3. **Money** — in the backend container:
   `php artisan tinker --execute="echo \App\Models\PolicyPayment::whereNull('voided_at')->sum('amount');"`
   → **263861196.18** exact.
4. **PII decrypts (APP_KEY check)** — open agent `AG210001` → ข้อมูลส่วนตัว →
   bank account reads **กสิกรไทย 744-2-51287-0** (readable, not garbled). Garbled
   here = APP_KEY mismatch → fix step 1, re-restore.
5. **Agent login** — an agent logs in (password = birthdate `ddmmyyyy`).
6. **Commission warning quiet** — งานค้าง → ยังไม่บันทึกค่าคอม shows a small/zero
   count (migrated zero-commission policies no longer warn).
7. **Premium reconciles (no false overpay)** — open policy `GM 65`
   (`/policies/21043/edit-draft`) → payment panel shows **ชำระครบแล้ว / ฿0**,
   not ชำระเกินยอด.
8. **Endorsement notes + $N order (frontend redeploy check)** — open policy
   `0222465843` (`/policies/18817/edit-draft`) → สลักหลัง history → the
   รายละเอียด column reads the staff notes ("แจ้งเข้า 16 คน",
   "IN260677_นาวิน จ่าย 7%"), NOT the generic "สมาชิกเพิ่ม…". Generic text here =
   the **frontend wasn't redeployed** (step 2), not a data problem. Also confirm
   the ฿-24,917 refund shows at **$24** (source order), not $3.

### 7b. Deployed-parity checksum (the systematic proof)

This proves the Coolify restore is **bit-identical** to the verified local dump —
not just "counts look right". Run the same script on both and diff.

```bash
# On the Coolify MySQL container (or via its terminal):
mysql -u root -p --default-character-set=utf8mb4 insurehub \
  < docs/verify/parity_checksum.sql
```

The output must match this local reference **exactly** (same row counts AND
content hashes). A single changed cell flips a hash; a dropped row changes a
count:

| tbl | rows | content_hash |
|---|---|---|
| policies | 21801 | 83071338 |
| policy_payments | 21491 | 64FF3E0E |
| policy_installments | 17972 | B25C53FA |
| policy_events | 25526 | 7FD5A890 |
| commission_ledgers | 80 | E286C99A |
| customers | 11313 | A51C9927 |
| agents | 703 | 5F92CEEC |

Any divergence = the restore is NOT faithful → re-check the sha256 of the
uploaded dump and re-restore. (The hashes are APP_KEY-independent: they run on
raw stored ciphertext, so they match across a faithful restore regardless of
decryption — a hash mismatch is a *data* problem, a garbled bank-account in
step 4 is an *APP_KEY* problem. Check both.)

Two deeper suites can also be run on the restored DB for logic (not just
byte-parity) confidence — both ship in `docs/verify/`:
- `business_rules.sql` — 10 invariants; R1/R2/R3/R6/R7/R8/R9/R10 must be 0.
  (R4≈198 and R5=2 are known source-faithful anomalies, documented in
  `docs/MIGRATION-DEFECTS.md`.)
- the row-by-row source reconciliation (needs the `insurehub_legacy` source DB,
  so run it locally pre-deploy, not on Coolify).

Then run the full `docs/REDEPLOY-TEST-PLAN.html` (P0–P9) for thorough coverage.

---

## 8. Rollback (if a hard gate fails)

```bash
# restore the step-3 backup:
mysql -u root -p -e "DROP DATABASE insurehub; CREATE DATABASE insurehub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c /tmp/insurehub_prod_backup_YYYYMMDD.sql.gz | mysql -u root -p insurehub
php artisan config:clear && php artisan cache:clear
```

---

## Quick reference — what NOT to do

- ❌ `php artisan key:generate` on prod (breaks PII decryption)
- ❌ `php artisan db:seed` (overwrites migrated data with demo seed)
- ❌ any `php artisan *backfill*` / `collapse` / `fold` command (already applied in the dump)
- ❌ restoring a dump whose sha256 doesn't match
