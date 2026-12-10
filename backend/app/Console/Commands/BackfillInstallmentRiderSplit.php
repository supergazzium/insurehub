<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fix the main-vs-rider premium split on installment (ผ่อน) keeper policies.
 *
 * Background
 * ----------
 * The legacy source splits an installment year into N application rows, each
 * carrying the PER-INSTALLMENT figures:
 *   per-installment total = Main_Premium + ΣRider_Premium   (e.g. 402 + 1195 + 165 = 1762)
 *
 * BackfillInstallmentPremium correctly annualised the policy TOTAL
 *   total_premium_paid = per_installment_total × term        (1762 × 12 = 21,144)
 * but it wrote that whole annual figure into main_premium AND never annualised
 * the riders (which stepRiders imported verbatim, per-installment). Worse, there
 * are TWO rider stores and both were left per-installment:
 *   - policy_riders.premium          (rider list / commission source)
 *   - risk_data['riders.rows'][].premium  (the wizard's editable Rider section)
 *
 * So the keeper row showed main_premium 21,144 (riders absorbed), both rider
 * stores at 1,195 / 165, net_customer_paid 1,762 — the page double-counted
 * "เบี้ยหลัก 21,144 + Σriders 1,360" and ยอดสุทธิ stuck at the monthly 1,762.
 *
 * Correct annualised split (verified against stg_application):
 *   rider premium (annual, BOTH stores) = per_installment_rider × term
 *   main_premium  (annual)              = total_premium_paid − Σ(rider annual)
 *   net_customer_paid                   = total_premium_paid − discount − wht
 * On 18769: main 4,824 (= source 402×12), riders 14,340 / 1,980, which sum back
 * to total_premium_paid 21,144 exactly.
 *
 * Selection & idempotency
 * -----------------------
 * Targets installment keepers (installment_term numeric > 1) that have riders.
 * The command derives the PER-INSTALLMENT rider base from whichever store is
 * still per-installment (policy_riders, divided back by term if a prior run
 * already annualised them), annualises BOTH stores + main + net to it, and skips
 * rows already fully converged. Safe to re-run.
 *
 * Edge cases (SKIPPED + listed, never written): Σ(rider annual) > total → main
 * would go negative (riders exceed the policy total — a different defect, e.g. a
 * bundled/group policy). Reviewed individually.
 *
 *   php artisan policies:backfill-installment-rider-split [--tenant=1] [--dry-run] [--id=]
 */
class BackfillInstallmentRiderSplit extends Command
{
    protected $signature = 'policies:backfill-installment-rider-split
        {--tenant=1 : tenant id}
        {--id= : restrict to a single policy id (for verification)}
        {--dry-run : report only, write nothing}';

    protected $description = 'Annualise riders (policy_riders + risk_data) and recompute main_premium / net_customer_paid on installment keeper policies.';

    public function handle(): int
    {
        $tenant = (int) $this->option('tenant');
        $dry = (bool) $this->option('dry-run');
        $onlyId = $this->option('id') !== null ? (int) $this->option('id') : null;

        $q = DB::table('policies')
            ->where('tenant_id', $tenant)
            ->whereNull('deleted_at')
            ->whereRaw("installment_term REGEXP '^[0-9]+$'")
            ->whereRaw('CAST(installment_term AS UNSIGNED) > 1');
        if ($onlyId !== null) {
            $q->where('id', $onlyId);
        }
        $policies = $q->get([
            'id', 'policy_no', 'installment_term', 'main_premium', 'risk_data',
            'total_premium_paid', 'net_customer_paid', 'discount_amount', 'wht_amt',
        ]);

        $fixed = 0;
        $skippedConverged = 0;
        $skippedNoRiders = 0;
        $edgeCases = [];
        $samples = [];

        foreach ($policies as $p) {
            $term = (int) $p->installment_term;
            if ($term < 2) {
                continue;
            }

            $riders = DB::table('policy_riders')
                ->where('policy_id', $p->id)->whereNull('deleted_at')
                ->orderBy('slot')->get(['id', 'slot', 'premium']);
            if ($riders->isEmpty()) {
                $skippedNoRiders++;

                continue;
            }

            $total = (float) ($p->total_premium_paid ?? 0);
            $mainNow = (float) ($p->main_premium ?? 0);

            // Per-installment rider total. If policy_riders are already annualised
            // (main + Σriders ≈ total, and main < total), divide back by term to
            // recover the per-installment base; otherwise they ARE per-installment.
            $prSum = (float) $riders->sum('premium');
            $alreadyAnnualised = abs($mainNow + $prSum - $total) < 2.0 && ($total - $mainNow) > 2.0;
            $riderSumPerInst = $alreadyAnnualised ? round($prSum / $term, 2) : $prSum;
            if ($riderSumPerInst <= 2.0) {
                $skippedNoRiders++;

                continue;
            }

            $riderSumAnnual = round($riderSumPerInst * $term, 2);
            $newMain = round($total - $riderSumAnnual, 2);

            if ($newMain < 0) {
                $edgeCases[] = [$p->id, $p->policy_no, $term, $total, $riderSumAnnual, $newMain];

                continue;
            }

            $newNetCust = max(0.0, round($total - (float) ($p->discount_amount ?? 0) - (float) ($p->wht_amt ?? 0), 2));

            // Target annual premium per policy_rider id, and per risk_data row
            // (positional — riders.rows is written in slot order by the wizard).
            $perRiderAnnual = [];
            foreach ($riders as $r) {
                $base = $alreadyAnnualised ? round((float) $r->premium / $term, 2) : (float) $r->premium;
                $perRiderAnnual[$r->id] = round($base * $term, 2);
            }

            $risk = is_string($p->risk_data) ? (json_decode($p->risk_data, true) ?: []) : [];
            $riskRows = (isset($risk['riders.rows']) && is_array($risk['riders.rows'])) ? $risk['riders.rows'] : [];
            $annualBySlot = array_values($perRiderAnnual); // slot order
            $newRiskRows = [];
            $riskNeedsFix = false;
            foreach (array_values($riskRows) as $i => $rr) {
                $target = $annualBySlot[$i] ?? round(((float) ($rr['premium'] ?? 0)), 2);
                if (abs((float) ($rr['premium'] ?? 0) - $target) >= 0.5) {
                    $riskNeedsFix = true;
                }
                $rr['premium'] = $target;
                $newRiskRows[] = $rr;
            }

            // Convergence: main, net, policy_riders, and risk_data all already at target.
            $mainOk = abs($mainNow - $newMain) < 2.0;
            $netOk = $p->net_customer_paid !== null && abs((float) $p->net_customer_paid - $newNetCust) < 2.0;
            $prOk = true;
            foreach ($riders as $r) {
                if (abs((float) $r->premium - $perRiderAnnual[$r->id]) >= 0.5) {
                    $prOk = false;
                    break;
                }
            }
            if ($mainOk && $netOk && $prOk && ! $riskNeedsFix) {
                $skippedConverged++;

                continue;
            }

            if (count($samples) < 8) {
                $samples[] = [
                    $p->id,
                    $term,
                    $mainNow.'→'.$newMain,
                    $riderSumPerInst.'→'.$riderSumAnnual,
                    (($p->net_customer_paid === null ? 'null' : (float) $p->net_customer_paid).'→'.$newNetCust),
                ];
            }

            if (! $dry) {
                $risk['riders.rows'] = $newRiskRows;
                DB::transaction(function () use ($p, $riders, $perRiderAnnual, $newMain, $newNetCust, $risk, $riskRows) {
                    foreach ($riders as $r) {
                        DB::table('policy_riders')->where('id', $r->id)->update([
                            'premium' => $perRiderAnnual[$r->id],
                            'updated_at' => DB::raw('NOW()'),
                        ]);
                    }
                    $upd = [
                        'main_premium' => $newMain,
                        'net_customer_paid' => $newNetCust,
                        'premium_check' => 'ok',
                        'updated_at' => DB::raw('NOW()'),
                    ];
                    if (! empty($riskRows)) {
                        $upd['risk_data'] = json_encode($risk, JSON_UNESCAPED_UNICODE);
                    }
                    DB::table('policies')->where('id', $p->id)->update($upd);
                });
            }
            $fixed++;
        }

        if ($samples) {
            $this->table(
                ['policy_id', 'term', 'main old→new', 'riderΣ perInst→annual', 'net_cust old→new'],
                $samples,
            );
        }
        if ($edgeCases) {
            $this->warn('EDGE CASES (riders exceed total — SKIPPED, review individually):');
            $this->table(
                ['policy_id', 'policy_no', 'term', 'total', 'riderΣannual', 'wouldBeMain'],
                $edgeCases,
            );
        }

        $this->info(($dry ? '[dry-run] would fix ' : 'fixed ').$fixed.' installment rider-split policies; '
            .count($edgeCases).' edge cases skipped; '
            .$skippedConverged.' already-correct skipped; '
            .$skippedNoRiders.' rider-free skipped.');

        return self::SUCCESS;
    }
}
