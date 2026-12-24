<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fix: a campaign ending after ~Dec 2037 could not enter Settling.
 *
 * `campaigns.cutoff_at` was a MySQL TIMESTAMP, whose range ends at
 * 2038-01-19 03:14:07 UTC. cutoff_at is derived from an operator-supplied end
 * date (end + 30 days), so unlike every other timestamp on the table it can
 * legitimately be far in the future. Entering Settling on such a campaign threw
 *
 *   SQLSTATE[22007]: Incorrect datetime value: '2099-03-02 17:00:00'
 *
 * and the transition failed outright — found by the E2E pass
 * (docs/campaign-e2e-test-plan.md, case H1).
 *
 * DATETIME has no such ceiling (year 1000–9999), and cutoff_at is always
 * written as an absolute UTC instant, so the switch is value-preserving.
 *
 * Only this column is widened. The others (approved_at, published_at,
 * status_changed_at, finalized_at, terminated_at) record when something
 * actually happened, so they can never be decades ahead.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return; // sqlite stores datetimes as text — no range limit.
        }
        DB::statement('ALTER TABLE campaigns MODIFY cutoff_at DATETIME NULL');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        // Rows beyond the TIMESTAMP ceiling would be rejected on the way back,
        // so clear those first rather than failing the rollback.
        DB::statement("UPDATE campaigns SET cutoff_at = NULL WHERE cutoff_at > '2038-01-18 00:00:00'");
        DB::statement('ALTER TABLE campaigns MODIFY cutoff_at TIMESTAMP NULL');
    }
};
