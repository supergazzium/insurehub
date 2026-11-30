<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Policy;
use App\Models\PolicyInstallment;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Restore effective_date from the source Coverage_start (the actual คุ้มครอง
 * start date). Per Tae: App_date = วันที่อนุมัติ (approval, separate); the
 * coverage period is Coverage_start → Coverage_end, and effective_date must be
 * Coverage_start.
 *
 * The importer already maps effective_date <= coverage_start, and 99.6% of
 * policies match. But FixRenewalCoverageDates (D8) recomputed effective_date for
 * renewal-chain sequencing, and that logic also touched some STANDALONE policies
 * (a single record for its policy_no), pulling their effective_date off the
 * source Coverage_start (e.g. A2511240012: source 2026-11-05 but stored
 * 2025-12-05 = expiry − 1yr).
 *
 * This command ONLY fixes STANDALONE policies (policy_no used by exactly one live
 * record) whose effective_date != source Coverage_start. Genuine renewal CHAINS
 * are left to D8 (resetting them could re-introduce the overlaps D8 fixed) — they
 * are reported for separate review.
 *
 * Source Coverage_start is DD/MM/YYYY text (e.g. "5/11/2026" = 5 Nov 2026).
 *
 * When the policy has an installment schedule anchored on the OLD effective date,
 * every งวด due_date is shifted by the same day delta so the schedule stays
 * consistent (count / amounts / paid status unchanged — dates only).
 *
 *   php artisan policies:fix-effective-from-source [--dry-run]
 */
class FixEffectiveDateFromSource extends Command
{
    protected $signature = 'policies:fix-effective-from-source {--dry-run : report only, write nothing} {--resync-schedule : also re-anchor the installment schedule on effective even when effective already matches source}';

    protected $description = 'Restore standalone policies effective_date from source Coverage_start (DD/MM/YYYY).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        // source: application_code → coverage_start (DD/MM/YYYY text)
        $srcStart = [];
        foreach (DB::connection('insurehub_legacy')->table('stg_application')
            ->select('application_code', 'coverage_start')->cursor() as $r) {
            $s = trim((string) ($r->coverage_start ?? ''));
            if ($s !== '') {
                $srcStart[trim((string) $r->application_code)] = $s;
            }
        }

        // policy_no → count of live records (to detect chains)
        $chainCount = DB::table('policies')
            ->whereNull('deleted_at')->whereNotNull('policy_no')->where('policy_no', '<>', '')
            ->select('policy_no', DB::raw('COUNT(*) as cnt'))
            ->groupBy('policy_no')->pluck('cnt', 'policy_no');

        $fixed = 0;
        $skippedChain = 0;
        $skippedBad = 0;
        $schedShifted = 0;

        Policy::query()->whereNotNull('application_no')->orderBy('id')
            ->chunkById(500, function ($policies) use (
                $srcStart, $chainCount, $dry, &$fixed, &$skippedChain, &$skippedBad, &$schedShifted
            ): void {
                foreach ($policies as $p) {
                    $code = trim((string) $p->application_no);
                    if (! array_key_exists($code, $srcStart)) {
                        continue;
                    }
                    $target = $this->parseDdmy($srcStart[$code]);
                    if ($target === null) {
                        continue;
                    }
                    // Reject source sentinel/garbage dates (e.g. 1/1/9000) — only
                    // trust a plausible coverage year.
                    $yr = (int) substr($target, 0, 4);
                    if ($yr < 2015 || $yr > 2035) {
                        continue;
                    }
                    // Only correct policies that already HAVE an effective date
                    // which disagrees with source — never invent one for a NULL.
                    // With --resync-schedule, also act on already-matching policies
                    // to re-anchor a schedule that an earlier delta-shift left drifted.
                    $cur = $p->effective_date?->toDateString();
                    $resync = (bool) $this->option('resync-schedule');
                    if ($cur === null || ($cur === $target && ! $resync)) {
                        continue;
                    }

                    // Chains stay with D8.
                    if ((int) ($chainCount[$p->policy_no] ?? 1) > 1) {
                        $skippedChain++;

                        continue;
                    }
                    // Never set effective >= expiry.
                    if ($p->expiry_date !== null && $target >= $p->expiry_date->toDateString()) {
                        $this->warn("  SKIP {$p->application_no} — target {$target} >= expiry {$p->expiry_date->toDateString()}");
                        $skippedBad++;

                        continue;
                    }

                    $delta = Carbon::parse($cur)->diffInDays(Carbon::parse($target), false);
                    $this->line(sprintf('  %-16s effective %s -> %s  (%+d days)', $p->application_no, $cur, $target, $delta));
                    $fixed++;

                    if (! $dry) {
                        $p->effective_date = $target;
                        $p->saveQuietly();

                        // Re-anchor the installment schedule on the corrected
                        // effective date: งวด N due = effective + N·step months
                        // (step from premium_mode), keeping clean month boundaries.
                        // Count / amounts / paid status are untouched — dates only.
                        $ins = PolicyInstallment::where('policy_id', $p->id)
                            ->orderBy('installment_no')->get();
                        if ($ins->isNotEmpty()) {
                            $step = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6][$p->premium_mode] ?? 1;
                            $base = Carbon::parse($target);
                            foreach ($ins->values() as $idx => $i) {
                                $i->due_date = $base->copy()->addMonthsNoOverflow($idx * $step)->toDateString();
                                $i->saveQuietly();
                            }
                            $schedShifted++;
                        }
                    }
                }
            });

        $this->info(sprintf(
            '%seffective_date fixed: %d  (schedules shifted: %d; chains left for D8: %d; skipped eff>=expiry: %d).',
            $dry ? '[dry-run] ' : '', $fixed, $schedShifted, $skippedChain, $skippedBad
        ));
        if ($dry) {
            $this->warn('DRY RUN — nothing written.');
        }

        return self::SUCCESS;
    }

    /** Parse DD/MM/YYYY (source Access text) → Y-m-d, or null. */
    private function parseDdmy(string $s): ?string
    {
        if (! preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', trim($s), $m)) {
            return null;
        }
        [$_, $d, $mo, $y] = $m;
        if ((int) $mo < 1 || (int) $mo > 12 || (int) $d < 1 || (int) $d > 31) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', (int) $y, (int) $mo, (int) $d);
    }
}
