<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Policy;
use App\Models\PolicyRebate;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recover policy_rebates.ov_date from the legacy staging table.
 *
 * MIGRATION BUG: the Access export carried a real OV date per application
 * (stg_application.rebate_ov_date, 11,730 non-empty, e.g. "1/1/2020"). But the
 * ETL that built insurehub_legacy.rebates_ledger copied rebate_earn_date →
 * earn_date yet DROPPED rebate_ov_date → ov_date, so the importer (which maps
 * rebates_ledger.ov_date → policy_rebates.ov_date faithfully) only ever saw
 * NULL. Result: ov_date is NULL across all 20,362 policy_rebates rows even
 * though the source has it.
 *
 * This reads the date straight from stg_application (still intact on the
 * insurehub_legacy connection), joins by application_code → policies.application_no,
 * and fills policy_rebates.ov_date — only where it is still NULL (idempotent;
 * a date already present, e.g. keyed by staff, is never overwritten). Requires
 * the `insurehub_legacy` DB connection to be configured (the migration source);
 * aborts cleanly with a message if it is absent.
 *
 *   php artisan policies:backfill-ov-date-from-staging [--dry-run]
 */
class BackfillOvDateFromStaging extends Command
{
    protected $signature = 'policies:backfill-ov-date-from-staging {--dry-run : report only, write nothing}';

    protected $description = 'Recover policy_rebates.ov_date from legacy stg_application.rebate_ov_date (dropped by the ETL).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        try {
            $legacy = DB::connection('insurehub_legacy');
            $legacy->getPdo();
        } catch (\Throwable $e) {
            $this->error('The `insurehub_legacy` connection is not available — run this against the migration source DB.');

            return self::FAILURE;
        }

        // application_code → raw date string (d/m/Y), non-empty only.
        $stg = $legacy->table('stg_application')
            ->whereNotNull('rebate_ov_date')
            ->where('rebate_ov_date', '!=', '')
            ->pluck('rebate_ov_date', 'application_code');

        // Live policy id by (normalised) application_no, in one query.
        $policyIdByApp = Policy::query()
            ->whereNotNull('application_no')
            ->pluck('id', 'application_no')
            ->mapWithKeys(fn ($id, $app) => [strtoupper(trim((string) $app)) => $id]);

        // Rebate rows still missing an ov_date, keyed by policy_id.
        $rebateByPolicy = PolicyRebate::query()
            ->whereNull('ov_date')
            ->pluck('id', 'policy_id');

        $updated = 0;
        $unparsed = 0;
        $samples = [];

        foreach ($stg as $code => $raw) {
            $pid = $policyIdByApp[strtoupper(trim((string) $code))] ?? null;
            if ($pid === null || ! isset($rebateByPolicy[$pid])) {
                continue; // no live policy / no rebate row / ov_date already set
            }

            $date = $this->parseDmy((string) $raw);
            if ($date === null) {
                $unparsed++;

                continue;
            }

            if (count($samples) < 10) {
                $samples[] = [$code, $raw, $date];
            }

            if (! $dry) {
                PolicyRebate::query()->whereKey($rebateByPolicy[$pid])->update([
                    'ov_date' => $date,
                    'updated_at' => DB::raw('NOW()'),
                ]);
            }
            $updated++;
        }

        if ($samples !== []) {
            $this->table(['application_code', 'raw stg date', 'parsed'], $samples);
        }
        $this->info(sprintf(
            '%s %d rebate rows got an ov_date (%d source values could not be parsed).',
            $dry ? '[dry-run] would update' : 'Updated',
            $updated,
            $unparsed,
        ));

        return self::SUCCESS;
    }

    /** Parse the Access "d/m/Y" (or "d/m/Y H:i:s") export format → Y-m-d, or null. */
    private function parseDmy(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        foreach (['d/m/Y H:i:s', 'd/m/Y', 'j/n/Y'] as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, $raw)->toDateString();
            } catch (\Throwable) {
                // try next format
            }
        }

        return null;
    }
}
