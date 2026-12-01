<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Populate approved_date from app_date for legacy-approved policies (UAT A1).
 *
 * In Access, approval was a dropdown (Policy_Status = อนุมัติแล้ว). The new
 * การรับกรมธรรม์และจัดส่ง screen uses an "อนุมัติแล้ว" checkbox that ticks only
 * when approved_date is present (PolicyApplicationWizard: form.approved =
 * !!approvedDate). The migration never populated approved_date, so the checkbox
 * is unticked for every approved migrated policy.
 *
 * Source truth: app_date IS วันที่อนุมัติ (the approval date) — already imported
 * onto policies.app_date. So copy app_date → approved_date for policies whose
 * legacy status was อนุมัติแล้ว (legacy_policy_status_id = 5). Drafts are
 * excluded (a draft must not read as approved).
 *
 * Idempotent: only fills rows where approved_date IS NULL.
 *
 *   php artisan policies:fix-approved-date [--dry-run]
 */
class FixApprovedDateFromAppDate extends Command
{
    protected $signature = 'policies:fix-approved-date {--dry-run : report only, write nothing}';

    protected $description = 'Set approved_date = app_date for legacy-approved policies so the อนุมัติแล้ว checkbox ticks (UAT A1).';

    /** Legacy lu_policy_status id for อนุมัติแล้ว. */
    private const LEGACY_APPROVED = 5;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $base = DB::table('policies')
            ->whereNull('deleted_at')
            ->where('legacy_policy_status_id', self::LEGACY_APPROVED)
            ->whereNull('approved_date')
            ->whereNotNull('app_date')
            ->where('status', '!=', 'draft');

        $count = (clone $base)->count();
        if ($count === 0) {
            $this->info('Nothing to fill — every approved policy already has an approved_date.');

            return self::SUCCESS;
        }

        // Per-status breakdown for the report.
        $byStatus = (clone $base)->select('status', DB::raw('COUNT(*) as n'))
            ->groupBy('status')->orderByDesc('n')->get();
        $this->table(['status', 'count'], $byStatus->map(fn ($r) => [$r->status, $r->n])->all());

        if (! $dry) {
            // approved_date = app_date (the วันที่อนุมัติ from source).
            (clone $base)->update(['approved_date' => DB::raw('app_date')]);
        }

        $this->info(($dry ? '[dry-run] would set ' : 'set ').$count.' policies\' approved_date = app_date.');

        return self::SUCCESS;
    }
}
