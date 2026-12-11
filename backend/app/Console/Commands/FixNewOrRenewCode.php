<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Map legacy new_or_renew codes to the app enum (new | renew).
 *
 * The importer (InsureHubImporter line ~1000) stored the raw legacy code
 * verbatim — `(string) $row->new_or_renew` — so 5,790 policies carry '1',
 * '2' or '3' instead of 'new' / 'renew'. The policy form validates
 * `new_or_renew in:new,renew`, so saving ANY of those policies (even a
 * status-only change, e.g. → ยกเลิก) fails with
 * "The selected new or renew is invalid." (UAT B6, A2601160012 = code '2').
 *
 * Source lookup `lu_new_or_renew`: 1=New, 2=Renew, 3=Other.
 *   '1' → new
 *   '2' → renew
 *   '3' (Other, mixed) → renew when policy_year > 1 (a later-year record),
 *                        else new. No source referred_application_code to
 *                        lean on, so policy_year is the best available signal.
 *   NULL / '' → new (the importer's own default; left as-is since it already
 *               stored 'new').
 *
 * Idempotent: only rewrites a value that is NOT already 'new' / 'renew'.
 *
 *   php artisan policies:fix-new-or-renew [--dry-run]
 */
class FixNewOrRenewCode extends Command
{
    protected $signature = 'policies:fix-new-or-renew {--dry-run : report only, write nothing}';

    protected $description = 'Map legacy new_or_renew codes (1/2/3) to the app enum (new|renew). Fixes UAT B6 save failure.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        // Only rows whose stored value is not already a valid enum string.
        $rows = DB::table('policies')
            ->select('id', 'new_or_renew', 'policy_year')
            ->whereNotIn('new_or_renew', ['new', 'renew'])
            ->get();

        if ($rows->isEmpty()) {
            $this->info('Nothing to map — every policy already has new|renew.');

            return self::SUCCESS;
        }

        $counts = ['1→new' => 0, '2→renew' => 0, '3→new' => 0, '3→renew' => 0, 'other→new' => 0];

        DB::beginTransaction();
        try {
            foreach ($rows as $r) {
                $code = trim((string) ($r->new_or_renew ?? ''));
                $target = match ($code) {
                    '1' => 'new',
                    '2' => 'renew',
                    '3' => ((int) ($r->policy_year ?? 0)) > 1 ? 'renew' : 'new',
                    default => 'new', // NULL / '' / anything unexpected
                };

                $key = match ($code) {
                    '1' => '1→new',
                    '2' => '2→renew',
                    '3' => $target === 'renew' ? '3→renew' : '3→new',
                    default => 'other→new',
                };
                $counts[$key]++;

                if (! $dry) {
                    DB::table('policies')->where('id', $r->id)->update(['new_or_renew' => $target]);
                }
            }

            if ($dry) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['mapping', 'count'], collect($counts)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info(($dry ? '[dry-run] would map ' : 'mapped ').$rows->count().' policies.');

        return self::SUCCESS;
    }
}
