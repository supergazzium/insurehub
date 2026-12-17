<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CommissionPayoutBatchItem;
use App\Services\Commission\CommissionPayoutService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backfill the PDF display snapshot columns on existing payout batch items.
 *
 * WHY THIS EXISTS
 * ---------------
 * CommissionPayoutService::snapshotColumns() builds the premium / commission-%
 * / product columns the payout PDF renders (snapshot_net_premium,
 * snapshot_total_premium, snapshot_main_rate, snapshot_rider_rate,
 * snapshot_rider_name, snapshot_customer_name, …). That method existed but was
 * never called when items were inserted, so every item created before the fix
 * (PR "fix(payout-pdf)") has those columns at their migration default (0 / null)
 * and the PDF shows blank เบี้ย / ค่าคอม% / product.
 *
 * The forward fix populates them for NEW batches. This command re-derives and
 * fills them for OLD items so historical PDFs render correctly too.
 *
 * SAFETY
 *   - Only the display snapshot_* columns are written. The money columns
 *     (snapshot_agent_commission, snapshot_rider_commission, snapshot_wht_amount,
 *     vat_*, entitlement_amount, …) are NEVER touched — the main rate is
 *     DERIVED from the already-stored snapshot_agent_commission, not recomputed.
 *   - Idempotent: re-running yields the same values.
 *   - --dry-run shows what would change without writing.
 *
 * DERIVATION (mirrors CommissionPayoutService::snapshotColumns)
 *   net   = policy.main_premium
 *   total = policy.total_premium_paid ?? annual_premium ?? main_premium
 *   main_rate  = snapshot_agent_commission / net   (fraction; null if net<=0)
 *   rider_rate = MAX(policy_riders.com_rate_ag)
 *   rider_name = GROUP_CONCAT(policy_riders.name)
 */
class BackfillPayoutPdfSnapshots extends Command
{
    protected $signature = 'payout:backfill-pdf-snapshots
        {--batch= : Only this batch id}
        {--dry-run : Report changes without writing}
        {--force : Overwrite items that already have a non-zero net premium}';

    protected $description = 'Fill premium/%/product PDF snapshot columns on existing payout batch items';

    public function handle(): int
    {
        $wht = CommissionPayoutService::WHT_RATE;
        $dry = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $batchId = $this->option('batch') !== null ? (int) $this->option('batch') : null;

        $query = CommissionPayoutBatchItem::query()
            ->with(['policy:id,main_premium,total_premium_paid,annual_premium,discount_amount,credit_card_fee,customer_id', 'policy.customer:id,first_name,last_name'])
            ->when($batchId !== null, fn ($q) => $q->where('batch_id', $batchId))
            // By default only touch items that look un-backfilled (net premium 0
            // and no main rate). --force re-derives everything.
            ->when(! $force, fn ($q) => $q->where(function ($w): void {
                $w->whereNull('snapshot_net_premium')
                    ->orWhere('snapshot_net_premium', 0)
                    ->orWhereNull('snapshot_main_rate');
            }));

        $total = (clone $query)->count();
        if ($total === 0) {
            $this->info('Nothing to backfill — all targeted items already have premium/% snapshots.');

            return self::SUCCESS;
        }

        $this->info(($dry ? '[dry-run] ' : '').'Backfilling '.$total.' batch item(s)'.($batchId ? " in batch {$batchId}" : '').'…');

        // Rider aggregates for every policy touched, in ONE grouped query
        // (same shape as CommissionPayoutService::rows()).
        $policyIds = (clone $query)->pluck('policy_id')->filter()->unique()->values();
        $riderAgg = $policyIds->isEmpty() ? collect() : DB::table('policy_riders')
            ->whereIn('policy_id', $policyIds)
            ->whereNull('deleted_at')
            ->groupBy('policy_id')
            ->select([
                'policy_id',
                DB::raw(\App\Support\SqlDialect::groupConcat('name', ', ').' as rider_names'),
                DB::raw('MAX(com_rate_ag) as rider_rate_ag'),
            ])
            ->get()
            ->keyBy('policy_id');

        $changed = 0;
        $skipped = 0;
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        (clone $query)->chunkById(500, function ($items) use (&$changed, &$skipped, $riderAgg, $wht, $dry, $bar): void {
            foreach ($items as $it) {
                $p = $it->policy;
                if ($p === null) {
                    $skipped++;
                    $bar->advance();

                    continue;
                }

                $net = (float) ($p->main_premium ?? 0);
                $total = (float) ($p->total_premium_paid ?? $p->annual_premium ?? $p->main_premium ?? 0);
                $mainCommission = (float) $it->snapshot_agent_commission;
                $riderCommission = (float) $it->snapshot_rider_commission;
                $mainRate = ($net > 0 && $mainCommission > 0) ? round($mainCommission / $net, 4) : null;
                $agg = $riderAgg->get($it->policy_id);
                $customerName = $p->customer
                    ? trim(($p->customer->first_name ?? '').' '.($p->customer->last_name ?? ''))
                    : null;

                $it->snapshot_net_premium = round($net, 2);
                $it->snapshot_total_premium = round($total, 2);
                $it->snapshot_main_rate = $mainRate;
                $it->snapshot_rider_rate = $agg?->rider_rate_ag !== null ? (float) $agg->rider_rate_ag : null;
                $it->snapshot_payoff_discount = round((float) ($p->discount_amount ?? 0), 2);
                $it->snapshot_card_fee = round((float) ($p->credit_card_fee ?? 0), 2);
                $it->snapshot_wht_rate = $wht;
                $it->snapshot_customer_name = $customerName !== '' ? $customerName : null;
                $it->snapshot_rider_name = $agg?->rider_names ? trim((string) $agg->rider_names) : null;

                if ($it->isDirty()) {
                    if (! $dry) {
                        $it->save();
                    }
                    $changed++;
                }
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);
        $this->info(($dry ? '[dry-run] would update ' : 'Updated ').$changed.' item(s)'.($skipped ? ", skipped {$skipped} (no policy)" : '').'.');

        return self::SUCCESS;
    }
}
