<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Restore commission RATES from the raw source fraction.
 *
 * The staging transform (applications.main_commission_ag_pct etc.) divided the
 * source commission rate by 100 — source stg_application.main_com_ag = 0.52
 * (52%) became 0.0052 — and BackfillPolicyCommission copied that straight into
 * policies.comm_hub_to_agent_rate. So every migrated commission RATE is 100×
 * too small; the UI (rate × 100) then shows "0.52%" instead of 52% (a 12% rate
 * shows as 0.12%). The commission AMOUNTS are correct — only the rate field.
 *
 * Fix: re-derive each rate from the raw source fraction in stg_application:
 *   policies.comm_hub_to_agent_rate   ← main_com_ag
 *   policies.comm_carrier_to_hub_rate ← main_com_inh
 *   policy_riders.com_rate_ag/_inh    ← rider{slot}_com_ag / _inh
 * Amounts are untouched. Idempotent: only writes a rate that currently differs
 * from the source fraction, and only when the current stored value looks like
 * the ÷100 version (|stored*100 − source| small) — so a hand-corrected rate is
 * left alone.
 *
 *   php artisan commission:fix-rate-scale [--dry-run]
 */
class FixCommissionRateScale extends Command
{
    protected $signature = 'commission:fix-rate-scale {--dry-run : report only, write nothing}';

    protected $description = 'Restore commission rates (policy + rider, ag + inh) from the raw source fraction (fixes the ÷100 scale bug).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $num = static function (mixed $v): ?float {
            if ($v === null || (is_string($v) && trim($v) === '')) {
                return null;
            }
            $f = (float) $v;

            return $f;
        };
        // A source fraction is a plausible rate in [-1, 1].
        $plausible = static fn (?float $f): bool => $f !== null && $f >= -1.0 && $f <= 1.0;

        // source: application_code → main + rider rates
        $src = [];
        foreach (DB::connection('insurehub_legacy')->table('stg_application')->select(
            'application_code', 'main_com_ag', 'main_com_inh',
            'rider1_com_ag', 'rider1_com_inh', 'rider2_com_ag', 'rider2_com_inh',
            'rider3_com_ag', 'rider3_com_inh', 'rider4_com_ag', 'rider4_com_inh',
            'rider5_com_ag', 'rider5_com_inh',
        )->cursor() as $r) {
            $src[trim((string) $r->application_code)] = $r;
        }

        $polAg = 0;
        $polInh = 0;
        $ridAg = 0;
        $ridInh = 0;

        // ── Policy main rates ────────────────────────────────────────────────
        DB::table('policies as p')->whereNotNull('application_no')
            ->select('p.id', 'p.application_no', 'p.comm_hub_to_agent_rate', 'p.comm_carrier_to_hub_rate')
            ->orderBy('p.id')->chunk(1000, function ($rows) use (
                $src, $num, $plausible, $dry, &$polAg, &$polInh
            ): void {
                foreach ($rows as $p) {
                    $s = $src[trim((string) $p->application_no)] ?? null;
                    if ($s === null) {
                        continue;
                    }
                    $upd = [];
                    foreach ([
                        ['comm_hub_to_agent_rate', $num($s->main_com_ag)],
                        ['comm_carrier_to_hub_rate', $num($s->main_com_inh)],
                    ] as [$col, $want]) {
                        if (! $plausible($want)) {
                            continue;
                        }
                        $cur = $p->$col === null ? null : (float) $p->$col;
                        if ($cur === null) {
                            continue;              // never had a rate — leave null
                        }
                        // Only fix the ÷100 version: cur*100 ≈ want.
                        if (abs($cur - $want) < 1e-6) {
                            continue;              // already correct
                        }
                        if (abs($cur * 100 - $want) <= 0.01) {
                            $upd[$col] = round($want, 6);
                            $col === 'comm_hub_to_agent_rate' ? $polAg++ : $polInh++;
                        }
                    }
                    if ($upd !== [] && ! $dry) {
                        DB::table('policies')->where('id', $p->id)->update($upd + ['updated_at' => now()]);
                    }
                }
            });

        // ── Rider rates (by slot) ────────────────────────────────────────────
        DB::table('policy_riders as pr')
            ->join('policies as p', 'p.id', '=', 'pr.policy_id')
            ->select('pr.id', 'pr.slot', 'pr.com_rate_ag', 'pr.com_rate_inh', 'p.application_no')
            ->orderBy('pr.id')->chunk(1000, function ($rows) use (
                $src, $num, $plausible, $dry, &$ridAg, &$ridInh
            ): void {
                foreach ($rows as $r) {
                    $s = $src[trim((string) $r->application_no)] ?? null;
                    if ($s === null) {
                        continue;
                    }
                    $slot = (int) $r->slot;
                    if ($slot < 1 || $slot > 5) {
                        continue;
                    }
                    $upd = [];
                    foreach ([
                        ['com_rate_ag', $num($s->{"rider{$slot}_com_ag"})],
                        ['com_rate_inh', $num($s->{"rider{$slot}_com_inh"})],
                    ] as [$col, $want]) {
                        if (! $plausible($want)) {
                            continue;
                        }
                        $cur = $r->$col === null ? null : (float) $r->$col;
                        if ($cur === null || abs($cur - $want) < 1e-6) {
                            continue;
                        }
                        if (abs($cur * 100 - $want) <= 0.01) {
                            $upd[$col] = round($want, 6);
                            $col === 'com_rate_ag' ? $ridAg++ : $ridInh++;
                        }
                    }
                    if ($upd !== [] && ! $dry) {
                        DB::table('policy_riders')->where('id', $r->id)->update($upd + ['updated_at' => now()]);
                    }
                }
            });

        // ── risk_data JSON bag (what the wizard renders for rider rates) ─────
        // The wizard reads rider rate_inh/rate_ag from policies.risk_data
        // ['riders.rows'], a separate copy of the same ÷100 values. Fix those
        // too so the UI matches policy_riders + source.
        $bagRows = 0;
        DB::table('policies')->whereNotNull('application_no')->whereNotNull('risk_data')
            ->select('id', 'application_no', 'risk_data')
            ->orderBy('id')->chunk(500, function ($rows) use ($src, $num, $plausible, $dry, &$bagRows): void {
                foreach ($rows as $p) {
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
                        foreach ([['rate_ag', "rider{$slot}_com_ag"], ['rate_inh', "rider{$slot}_com_inh"]] as [$k, $srcCol]) {
                            $want = $num($s->$srcCol ?? null);
                            if (! $plausible($want) || ! array_key_exists($k, $row) || $row[$k] === null) {
                                continue;
                            }
                            $cur = (float) $row[$k];
                            if (abs($cur - $want) < 1e-6) {
                                continue;
                            }
                            if (abs($cur * 100 - $want) <= 0.01) {
                                $row[$k] = round($want, 6);
                                $changed = true;
                                $bagRows++;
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

        $this->info(sprintf(
            '%srates restored ×100 from source — policy ag:%d inh:%d · rider ag:%d inh:%d · risk_data rider rows:%d.',
            $dry ? '[dry-run] ' : '', $polAg, $polInh, $ridAg, $ridInh, $bagRows
        ));
        if ($dry) {
            $this->warn('DRY RUN — nothing written.');
        }

        return self::SUCCESS;
    }
}
