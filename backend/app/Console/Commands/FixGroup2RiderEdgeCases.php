<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off: 3 reviewed "Group 2" rider-split edge cases (6839, 9050, 10350).
 *
 * These were NOT the main-absorbed-riders bug — each was decided individually
 * with the operator against stg_application:
 *
 *  • 6839 (5091037464) — both main & rider were per-installment vs the year's
 *    total; one short month (696.52) means a naive ×12 overshoots. DECISION: Σ the
 *    12 actual year-1 source records. main 55.62→667.44, rider iHealthy →18,510.40
 *    (Σ, not 19,494). main+rider = total 19,177.84 = Σ payment_amount exactly.
 *
 *  • 9050 (5091036565) — the source year-3 has TWO installment_term=1 records;
 *    migration mislabeled term=2/semiannual. DECISION: Σ the 2 source records.
 *    term→annual/1, main 747.76, riders 26,240.24 / 1,352, total 28,340. ชำระแล้ว
 *    24,917.36 = Σ source payment_amount (outstanding 3,422.64). Clear the schedule.
 *
 *  • 10350 (509-1037423) — the source year-2 has TWO installment_term=1 records
 *    (8,319.27 + 18,619.12). The 8,319.27 payment is a GENUINE source record
 *    (A2306030001), NOT a stray. DECISION: Σ the 2 records. term→annual/1, main
 *    1,603.68, rider 25,334.55, total 26,938.39 = ชำระแล้ว = Σ payment_amount.
 *    Clear the schedule.
 *
 * Both rider stores (policy_riders + risk_data['riders.rows']) are updated to the
 * per-slot source-year sum on all three policies.
 *
 * 10922 (cancelled, ฿0 collected) is intentionally NOT touched (leave-as-is).
 *
 * Idempotent per-policy (skips when already at the target main_premium).
 *
 *   php artisan policies:fix-group2-rider-edge-cases [--dry-run]
 */
class FixGroup2RiderEdgeCases extends Command
{
    protected $signature = 'policies:fix-group2-rider-edge-cases {--dry-run}';

    protected $description = 'Apply the 3 reviewed Group-2 rider-split edge-case fixes (Σ source records per year).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        // target main_premium is the idempotency key.
        $plan = [
            // 6839: Σ of the actual year-1 source records (handles the short month
            // exactly — rider 18,510.40, NOT a naive ×12 of 19,494). main 667.44 +
            // rider 18,510.40 = 19,177.84 = total (which already matches).
            6839 => [
                'main' => 667.44,
                'total' => 19177.84,
                'mode' => null, 'term' => null,
                'riders' => [1 => 18510.40],  // slot => Σ source rider1
                'clearSchedule' => false,
                'note' => 'Σ year-1 source records (short month handled); main+rider = total 19,177.84',
            ],
            // 9050: Σ of the 2 source year-3 records (both installment_term=1).
            // total = Σtotal 28,340; paid = Σpayment_amount 24,917.36 (outstanding
            // 3,422.64). NOT a single annual record — the source has two.
            9050 => [
                'main' => 747.76,
                'total' => 28340.00,
                'mode' => 'annual', 'term' => '1',
                'riders' => [1 => 26240.24, 2 => 1352.00],
                'clearSchedule' => true,
                'note' => 'Σ 2 source yr3 records; total 28,340; ชำระแล้ว 24,917.36 = Σ payment_amount',
            ],
            // 10350: Σ of the 2 source year-2 records (both installment_term=1).
            // total = Σtotal 26,938.39 = Σpayment_amount (the 8,319.27 payment is a
            // GENUINE source record A2306030001, not a stray — fully paid).
            10350 => [
                'main' => 1603.68,
                'total' => 26938.39,
                'mode' => 'annual', 'term' => '1',
                'riders' => [1 => 25334.55],
                'clearSchedule' => true,
                'note' => 'Σ 2 source yr2 records; total 26,938.39 = ชำระแล้ว = Σ payment_amount',
            ],
        ];

        $rows = [];
        $done = 0;
        $skipped = 0;

        foreach ($plan as $id => $t) {
            $p = DB::table('policies')->where('id', $id)->whereNull('deleted_at')->first();
            if ($p === null) {
                $this->warn("policy $id not found");
                $skipped++;

                continue;
            }
            // Already at target: main AND (when specified) total AND term all match.
            $mainOk = abs((float) ($p->main_premium ?? 0) - $t['main']) < 0.5;
            $totalOk = $t['total'] === null || abs((float) ($p->total_premium_paid ?? 0) - $t['total']) < 0.5;
            $termOk = $t['term'] === null || (string) $p->installment_term === (string) $t['term'];
            if ($mainOk && $totalOk && $termOk) {
                $skipped++;

                continue;
            }

            $riders = DB::table('policy_riders')
                ->where('policy_id', $id)->whereNull('deleted_at')->orderBy('slot')->get(['id', 'slot', 'premium']);

            $newNetCust = $t['total'] !== null
                ? max(0.0, round($t['total'] - (float) ($p->discount_amount ?? 0) - (float) ($p->wht_amt ?? 0), 2))
                : null;

            // risk_data riders by slot order (6839 needs its row rewritten; 9050/
            // 10350 already correct but we rewrite defensively to the target).
            $risk = is_string($p->risk_data) ? (json_decode($p->risk_data, true) ?: []) : [];
            $riskRows = (isset($risk['riders.rows']) && is_array($risk['riders.rows'])) ? $risk['riders.rows'] : [];
            $bySlot = $riders->pluck('slot')->values()->all(); // positional slot list
            $newRiskRows = [];
            foreach (array_values($riskRows) as $i => $rr) {
                $slot = $bySlot[$i] ?? null;
                if ($slot !== null && isset($t['riders'][$slot])) {
                    $rr['premium'] = $t['riders'][$slot];
                }
                $newRiskRows[] = $rr;
            }

            $rows[] = [$id, $p->policy_no, (float) $p->main_premium.'→'.$t['main'],
                ($p->total_premium_paid.($t['total'] !== null ? '→'.$t['total'] : ' (kept)')),
                $t['note']];

            if (! $dry) {
                DB::transaction(function () use ($id, $t, $riders, $newNetCust, $risk, $newRiskRows, $riskRows) {
                    foreach ($riders as $r) {
                        if (isset($t['riders'][(int) $r->slot])) {
                            DB::table('policy_riders')->where('id', $r->id)->update([
                                'premium' => $t['riders'][(int) $r->slot],
                                'updated_at' => DB::raw('NOW()'),
                            ]);
                        }
                    }
                    $upd = [
                        'main_premium' => $t['main'],
                        'premium_check' => 'ok',
                        'updated_at' => DB::raw('NOW()'),
                    ];
                    if ($t['total'] !== null) {
                        $upd['total_premium_paid'] = $t['total'];
                    }
                    if ($newNetCust !== null) {
                        $upd['net_customer_paid'] = $newNetCust;
                    }
                    if ($t['mode'] !== null) {
                        $upd['premium_mode'] = $t['mode'];
                    }
                    if ($t['term'] !== null) {
                        $upd['installment_term'] = $t['term'];
                    }
                    if (! empty($riskRows)) {
                        $risk['riders.rows'] = $newRiskRows;
                        $upd['risk_data'] = json_encode($risk, JSON_UNESCAPED_UNICODE);
                    }
                    DB::table('policies')->where('id', $id)->update($upd);

                    if ($t['clearSchedule']) {
                        DB::table('policy_installments')->where('policy_id', $id)->delete();
                    }
                });
            }
            $done++;
        }

        if ($rows) {
            $this->table(['policy_id', 'policy_no', 'main', 'total', 'note'], $rows);
        }
        $this->warn('10922 (cancelled, ฿0) left as-is by decision.');
        $this->info(($dry ? '[dry-run] would fix ' : 'fixed ').$done.'; '.$skipped.' skipped (already at target / missing).');

        return self::SUCCESS;
    }
}
