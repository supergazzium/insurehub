<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fill rider commission rates that the migration left NULL even though the
 * source has one. Separate from the ÷100 scale fix (FixCommissionRateScale,
 * which only rescales an existing value): a handful of riders imported with a
 * NULL com_rate_ag/com_rate_inh while stg_application.rider{slot}_com_ag/_inh
 * carries a real fraction (e.g. 0.075 = 7.5%). Set the rate from source — it's
 * already a proper fraction, no scaling.
 *
 * Only writes a rate that is currently NULL (never overwrites a set value), and
 * only when the source value is a plausible rate in [-1, 1].
 *
 *   php artisan commission:fill-missing-rider-rate [--dry-run]
 */
class FillMissingRiderCommissionRate extends Command
{
    protected $signature = 'commission:fill-missing-rider-rate {--dry-run : report only, write nothing}';

    protected $description = 'Fill NULL rider commission rates from the source fraction (rider{slot}_com_ag/_inh).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $num = static function (mixed $v): ?float {
            if ($v === null || (is_string($v) && trim($v) === '')) {
                return null;
            }

            return (float) $v;
        };
        $plausible = static fn (?float $f): bool => $f !== null && $f >= -1.0 && $f <= 1.0;

        $src = [];
        foreach (DB::connection('insurehub_legacy')->table('stg_application')->select(
            'application_code',
            'rider1_com_ag', 'rider1_com_inh', 'rider2_com_ag', 'rider2_com_inh',
            'rider3_com_ag', 'rider3_com_inh', 'rider4_com_ag', 'rider4_com_inh',
            'rider5_com_ag', 'rider5_com_inh',
        )->cursor() as $r) {
            $src[trim((string) $r->application_code)] = $r;
        }

        $filledAg = 0;
        $filledInh = 0;
        $rows = [];

        DB::table('policy_riders as pr')
            ->join('policies as p', 'p.id', '=', 'pr.policy_id')
            ->select('pr.id', 'pr.slot', 'pr.name', 'pr.com_rate_ag', 'pr.com_rate_inh', 'p.application_no')
            ->orderBy('pr.id')->chunk(1000, function ($riders) use (
                $src, $num, $plausible, $dry, &$filledAg, &$filledInh, &$rows
            ): void {
                foreach ($riders as $r) {
                    $s = $src[trim((string) $r->application_no)] ?? null;
                    if ($s === null) {
                        continue;
                    }
                    $slot = (int) $r->slot;
                    if ($slot < 1 || $slot > 5) {
                        continue;
                    }
                    $upd = [];
                    if ($r->com_rate_ag === null) {
                        $w = $num($s->{"rider{$slot}_com_ag"} ?? null);
                        if ($plausible($w) && $w != 0.0) {
                            $upd['com_rate_ag'] = round($w, 6);
                            $filledAg++;
                        }
                    }
                    if ($r->com_rate_inh === null) {
                        $w = $num($s->{"rider{$slot}_com_inh"} ?? null);
                        if ($plausible($w) && $w != 0.0) {
                            $upd['com_rate_inh'] = round($w, 6);
                            $filledInh++;
                        }
                    }
                    if ($upd !== []) {
                        $rows[] = sprintf('  %-16s slot %d  %s', $r->application_no, $slot, json_encode($upd));
                        if (! $dry) {
                            DB::table('policy_riders')->where('id', $r->id)->update($upd + ['updated_at' => now()]);
                        }
                    }
                }
            });

        // Also fill the risk_data['riders.rows'] bag the wizard renders.
        $bagFilled = 0;
        DB::table('policies')->whereNotNull('application_no')->whereNotNull('risk_data')
            ->select('id', 'application_no', 'risk_data')
            ->orderBy('id')->chunk(500, function ($policies) use ($src, $num, $plausible, $dry, &$bagFilled): void {
                foreach ($policies as $p) {
                    $s = $src[trim((string) $p->application_no)] ?? null;
                    if ($s === null) {
                        continue;
                    }
                    $risk = json_decode((string) $p->risk_data, true);
                    if (! is_array($risk) || ! isset($risk['riders.rows']) || ! is_array($risk['riders.rows'])) {
                        continue;
                    }
                    $changed = false;
                    foreach ($risk['riders.rows'] as $i => &$row) {
                        $slot = $i + 1;
                        if ($slot > 5) {
                            continue;
                        }
                        foreach ([['rate_ag', "rider{$slot}_com_ag"], ['rate_inh', "rider{$slot}_com_inh"]] as [$k, $col]) {
                            // Only fill when the bag has no value yet.
                            if (array_key_exists($k, $row) && $row[$k] !== null) {
                                continue;
                            }
                            $w = $num($s->$col ?? null);
                            if ($plausible($w) && $w != 0.0) {
                                $row[$k] = round($w, 6);
                                $changed = true;
                                $bagFilled++;
                            }
                        }
                    }
                    unset($row);
                    if ($changed && ! $dry) {
                        DB::table('policies')->where('id', $p->id)
                            ->update(['risk_data' => json_encode($risk, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                    }
                }
            });

        foreach ($rows as $line) {
            $this->line($line);
        }
        $this->info(sprintf('%srider rates filled from source — ag:%d inh:%d · risk_data cells:%d.', $dry ? '[dry-run] ' : '', $filledAg, $filledInh, $bagFilled));
        if ($dry) {
            $this->warn('DRY RUN — nothing written.');
        }

        return self::SUCCESS;
    }
}
