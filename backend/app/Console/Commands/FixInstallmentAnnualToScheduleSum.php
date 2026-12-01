<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fix the annual premium of installment policies whose summary fields were
 * set to per-งวด × (payments made) instead of per-งวด × term (UAT A1).
 *
 * Root cause: BackfillInstallmentPremium runs `annual = per-installment × term`
 * but only for rows where installment_term was already numeric. These policies
 * got their installment_term set LATER (FixInstallmentTermFromNote), so the
 * premium backfill skipped them and left annual_premium at per-งวด × payments
 * (e.g. A2511240012: 3,560 × 11 = 39,160 instead of × 12 = 42,720; A2605120021:
 * 8,260 × 5 = 41,300 instead of × 12 = 99,120).
 *
 * The SOURCE truth is the installment SCHEDULE, which was built correctly from
 * the source per-งวด amount × term — verified: for every target,
 * per-งวด × term === SUM(policy_installments.amount_due) exactly. So the fix
 * sets the gross summary fields to the schedule sum and scales net
 * proportionally (preserving each policy's net:gross tax ratio).
 *
 * Target: live policies with a real schedule (≥2 งวด) whose annual_premium
 * differs from the schedule sum by > 1 baht. Idempotent.
 *
 *   php artisan policies:fix-installment-annual [--dry-run]
 */
class FixInstallmentAnnualToScheduleSum extends Command
{
    protected $signature = 'policies:fix-installment-annual {--dry-run : report only, write nothing}';

    protected $description = 'Set installment policies\' annual/main/net/total premium to the (source-faithful) schedule sum (fixes UAT A1 per-งวด×payments bug).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $rows = DB::table('policies as p')
            ->join(DB::raw('(SELECT policy_id, COUNT(*) n, SUM(amount_due) sum_due FROM policy_installments GROUP BY policy_id) s'), 's.policy_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->where('s.n', '>=', 2)
            ->whereRaw('ABS(p.annual_premium - s.sum_due) > 1')
            ->get(['p.id', 'p.application_no', 'p.annual_premium', 'p.net_premium', 'p.main_premium', 'p.total_premium_paid', 's.sum_due', 's.n']);

        if ($rows->isEmpty()) {
            $this->info('Nothing to fix — every installment policy\'s annual matches its schedule sum.');

            return self::SUCCESS;
        }

        $report = [];
        DB::beginTransaction();
        try {
            foreach ($rows as $r) {
                $sched = round((float) $r->sum_due, 2);
                $oldAnnual = (float) $r->annual_premium;
                // Scale net by the same factor so the net:gross ratio (the tax
                // split) is preserved. If old annual is 0 (shouldn't happen on a
                // real schedule), fall back to net = gross.
                $netRatio = $oldAnnual > 0 ? ((float) $r->net_premium / $oldAnnual) : 1.0;
                $newNet = round($sched * $netRatio, 2);

                $report[] = [
                    $r->application_no,
                    number_format($oldAnnual, 2),
                    number_format($sched, 2),
                    (int) $r->n,
                ];

                if (! $dry) {
                    DB::table('policies')->where('id', $r->id)->update([
                        'annual_premium' => $sched,
                        'main_premium' => $sched,
                        'total_premium_paid' => $sched,
                        'net_premium' => $newNet,
                    ]);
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

        $this->table(['application_no', 'old annual', 'new annual (= schedule)', 'term'], $report);
        $this->info(($dry ? '[dry-run] would fix ' : 'fixed ').count($report).' installment policies.');

        return self::SUCCESS;
    }
}
