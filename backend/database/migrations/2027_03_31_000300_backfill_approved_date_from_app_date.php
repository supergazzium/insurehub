<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Date-semantics fix (Source Access alignment).
 *
 * The Source Access DB uses two business dates on an application:
 *   - `Create_date` = the date the application was created → "วันที่สมัคร"
 *   - `App_date`    = the date the policy was approved     → "วันที่อนุมัติ"
 *
 * The migration faithfully carried both across (policies.create_date /
 * policies.app_date — verified 1:1 against Application.xlsx), but the APP
 * read the wrong columns: it showed `app_date` as "วันที่สมัคร" and surfaced
 * `create_date` nowhere. The UI fix now binds "วันที่สมัคร" → create_date and
 * "วันที่อนุมัติ" → approved_date.
 *
 * `approved_date` already equalled `app_date` on 19,570 migrated rows (set by
 * an earlier backfill), but ~1,440 migrated rows have an `app_date` with a
 * NULL `approved_date`. Copy app_date → approved_date on exactly those rows so
 * the approval date is complete for every migrated policy. Rows where
 * approved_date is already set are left untouched (idempotent, re-runnable).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('policies')
            ->whereNull('approved_date')
            ->whereNotNull('app_date')
            ->update(['approved_date' => DB::raw('app_date')]);
    }

    public function down(): void
    {
        // Non-reversible on purpose: we cannot distinguish rows this backfill
        // touched from rows that already had approved_date = app_date. Leaving
        // approved_date populated is the correct, safe state either way.
    }
};
