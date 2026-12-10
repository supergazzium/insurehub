<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;

/**
 * Fix the premium split on 11 partially-paid installment keeper policies by
 * summing the ACTUAL source installment records for the policy's year.
 *
 * Why source-sum (not × term): a year can have 12 monthly / 4 quarterly / 2
 * semiannual records, and a record may be short (a pro-rated month). Multiplying
 * a per-installment figure by `term` overshoots on short months and assumes the
 * frequency. Summing the real `stg_application` rows for `policy_no + policy_year`
 * is exact and frequency-agnostic. This also matches how fully-paid keepers were
 * set (e.g. 18769: total = full-year 21,144 even though only 8/12 installments
 * were paid) — so partially-paid keepers carry the FULL-YEAR premium too, and the
 * page shows a real outstanding balance (เบี้ยที่ต้องชำระ = full year, ชำระแล้ว =
 * what was collected).
 *
 * Per policy (keyed to its legacy application_no → policy_no + policy_year):
 *   total_premium_paid = Σ source total_premium_paid for that policy_no+year
 *   main_premium        = Σ source main_premium
 *   each rider.premium  = Σ source riderN_premium  (matched to the migrated rider
 *                         by product_code; both policy_riders + risk_data updated)
 *   net_customer_paid   = total − discount − wht
 * Verified: Σmain + Σriders = Σtotal exactly for all 11.
 *
 * Idempotent (skips when total_premium_paid already equals the source-year sum).
 * Touches ONLY these 11 ids.
 *
 *   php artisan policies:fix-partial-pay-rider-split [--dry-run]
 */
class FixPartialPayRiderSplit extends Command
{
    protected $signature = 'policies:fix-partial-pay-rider-split {--dry-run}';

    protected $description = 'Set 11 partially-paid installment keepers to the full source-year premium (Σ of the actual installment records).';

    private const IDS = [6473, 6594, 6719, 8430, 9157, 9245, 9406, 9650, 11024, 13434, 14894];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $legacy = DB::connection('insurehub_legacy');
        $rows = [];
        $fixed = 0;
        $skipped = 0;

        foreach (self::IDS as $id) {
            $p = DB::table('policies')->where('id', $id)->whereNull('deleted_at')->first();
            if ($p === null) {
                $this->warn("policy $id not found");
                $skipped++;

                continue;
            }
            $pno = $p->policy_no;
            $year = (int) $p->policy_year;
            if ($pno === null || $pno === '') {
                $this->warn("policy $id has no policy_no — skipped");
                $skipped++;

                continue;
            }

            // Sum the actual source records for this policy_no + policy_year.
            $src = $legacy->table('stg_application')
                ->where('policy_number', $pno)
                ->where('policy_year', (string) $year)
                ->selectRaw('
                    COUNT(*) records,
                    SUM(CAST(main_premium AS DECIMAL(14,2))) smain,
                    SUM(CAST(NULLIF(rider1_premium,\'\') AS DECIMAL(14,2))) sr1,
                    SUM(CAST(NULLIF(rider2_premium,\'\') AS DECIMAL(14,2))) sr2,
                    SUM(CAST(NULLIF(rider3_premium,\'\') AS DECIMAL(14,2))) sr3,
                    SUM(CAST(NULLIF(rider4_premium,\'\') AS DECIMAL(14,2))) sr4,
                    SUM(CAST(NULLIF(rider5_premium,\'\') AS DECIMAL(14,2))) sr5,
                    SUM(CAST(total_premium_paid AS DECIMAL(14,2))) stotal
                ')->first();

            if ($src === null || (int) $src->records === 0) {
                $this->warn("policy $id ($pno yr$year): no source records — skipped");
                $skipped++;

                continue;
            }

            $sumTotal = round((float) $src->stotal, 2);
            $sumMain = round((float) $src->smain, 2);
            $riderColSum = [
                1 => round((float) ($src->sr1 ?? 0), 2),
                2 => round((float) ($src->sr2 ?? 0), 2),
                3 => round((float) ($src->sr3 ?? 0), 2),
                4 => round((float) ($src->sr4 ?? 0), 2),
                5 => round((float) ($src->sr5 ?? 0), 2),
            ];

            // Idempotency: total already at the source-year sum.
            if (abs((float) ($p->total_premium_paid ?? 0) - $sumTotal) < 0.5
                && abs((float) ($p->main_premium ?? 0) - $sumMain) < 0.5) {
                $skipped++;

                continue;
            }

            // Map migrated riders → source rider column by product_code, so the
            // right column-sum lands on the right rider. The source rider slot for
            // a product_code is the N in riderN that carries it (from one source row).
            $srcRow = $legacy->table('stg_application')
                ->where('policy_number', $pno)->where('policy_year', (string) $year)
                ->first(['rider1', 'rider2', 'rider3', 'rider4', 'rider5']);
            $codeToSlot = [];
            foreach ([1, 2, 3, 4, 5] as $n) {
                $code = $srcRow->{'rider'.$n} ?? '';
                if ($code !== '' && $code !== null) {
                    $codeToSlot[(string) $code] = $n;
                }
            }

            $riders = DB::table('policy_riders')
                ->where('policy_id', $id)->whereNull('deleted_at')->orderBy('slot')->get(['id', 'slot', 'premium', 'product_id']);

            // Resolve each migrated rider's product_code via risk_data (which has
            // product_code per slot in order) to find its source column sum.
            $risk = is_string($p->risk_data) ? (json_decode($p->risk_data, true) ?: []) : [];
            $riskRows = (isset($risk['riders.rows']) && is_array($risk['riders.rows'])) ? $risk['riders.rows'] : [];
            $riderTargetBySlot = [];      // policy_rider.slot => target premium
            $riskTargetByIndex = [];      // risk row index => target premium
            foreach ($riders->values() as $i => $r) {
                $code = $riskRows[$i]['product_code'] ?? null;
                $srcSlot = ($code !== null && isset($codeToSlot[(string) $code])) ? $codeToSlot[(string) $code] : ($i + 1);
                $target = $riderColSum[$srcSlot] ?? 0.0;
                $riderTargetBySlot[(int) $r->slot] = $target;
                $riskTargetByIndex[$i] = $target;
            }

            $sumRiders = array_sum($riderTargetBySlot);
            $newMain = round($sumTotal - $sumRiders, 2);
            if ($newMain < -0.5) {
                $this->error("policy $id: Σriders ($sumRiders) > Σtotal ($sumTotal) — unexpected, skipped");
                $skipped++;

                continue;
            }
            // prefer the source Σmain when it reconciles; else the residual.
            if (abs($sumMain + $sumRiders - $sumTotal) < 0.5) {
                $newMain = $sumMain;
            } else {
                $newMain = max(0.0, $newMain);
            }

            $newNetCust = max(0.0, round($sumTotal - (float) ($p->discount_amount ?? 0) - (float) ($p->wht_amt ?? 0), 2));

            $rows[] = [
                $id, $pno, (int) $src->records,
                (float) $p->main_premium.'→'.$newMain,
                (float) $p->total_premium_paid.'→'.$sumTotal,
                implode('/', array_map(fn ($v) => (string) $v, array_values($riderTargetBySlot))),
            ];

            if (! $dry) {
                $newRiskRows = [];
                foreach (array_values($riskRows) as $i => $rr) {
                    if (isset($riskTargetByIndex[$i])) {
                        $rr['premium'] = $riskTargetByIndex[$i];
                    }
                    $newRiskRows[] = $rr;
                }
                DB::transaction(function () use ($id, $riders, $riderTargetBySlot, $newMain, $sumTotal, $newNetCust, $risk, $newRiskRows, $riskRows) {
                    foreach ($riders as $r) {
                        if (isset($riderTargetBySlot[(int) $r->slot])) {
                            DB::table('policy_riders')->where('id', $r->id)->update([
                                'premium' => $riderTargetBySlot[(int) $r->slot],
                                'updated_at' => DB::raw('NOW()'),
                            ]);
                        }
                    }
                    $upd = [
                        'main_premium' => $newMain,
                        'total_premium_paid' => $sumTotal,
                        'net_customer_paid' => $newNetCust,
                        'premium_check' => 'ok',
                        'updated_at' => DB::raw('NOW()'),
                    ];
                    if (! empty($riskRows)) {
                        $risk['riders.rows'] = $newRiskRows;
                        $upd['risk_data'] = json_encode($risk, JSON_UNESCAPED_UNICODE);
                    }
                    DB::table('policies')->where('id', $id)->update($upd);
                });
            }
            $fixed++;
        }

        if ($rows) {
            $this->table(['id', 'policy_no', 'src_recs', 'main', 'total', 'riders→'], $rows);
        }
        $this->info(($dry ? '[dry-run] would fix ' : 'fixed ').$fixed.'; '.$skipped.' skipped.');

        return self::SUCCESS;
    }
}
