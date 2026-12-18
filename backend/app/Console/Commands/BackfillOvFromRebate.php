<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Policy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backfill policies.comm_carrier_to_hub_ov_* from the migrated CALCULATED OV.
 *
 * "OV" (override) is the extra commission the carrier pays InsureHub on top of
 * the standard carrier→hub rate — company income, not paid out. The policy
 * page's OV box has two editable fields that live on `policies`:
 *   - comm_carrier_to_hub_ov_rate   (the OV rate, a fraction of net premium)
 *   - comm_carrier_to_hub_ov_amount (the CALCULATED OV = rate × net)
 * The migrated book left both null, so old policies show a blank OV even though
 * the figure exists in policy_rebates (Access Cal_Rebate_OV → calculated_ov).
 *
 * This copies the CALCULATED OV onto the policy field (the "what we should get"
 * figure, paired on the page with the separate actual_ov "what was paid" field
 * for reconciliation) and derives the rate as calculated_ov / net_premium
 * (verified constant at 18.5% across the book).
 *
 *   calculated_ov        → comm_carrier_to_hub_ov_amount
 *   calculated_ov / net  → comm_carrier_to_hub_ov_rate   (fraction; null when net ≤ 0)
 *
 * Idempotent + safe: only writes a policy whose comm_carrier_to_hub_ov_amount is
 * still empty, so a value staff already keyed in is never overwritten and a
 * second run is a no-op. Pre-reads the whole join so it stays a few queries.
 *
 *   php artisan policies:backfill-ov-from-rebate [--dry-run]
 */
class BackfillOvFromRebate extends Command
{
    protected $signature = 'policies:backfill-ov-from-rebate {--dry-run : report only, write nothing}';

    protected $description = 'Backfill policies.comm_carrier_to_hub_ov_* from the migrated policy_rebates.calculated_ov.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $rows = DB::table('policies as p')
            ->join('policy_rebates as r', 'r.policy_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->where('r.calculated_ov', '>', 0)
            ->where(function ($q): void {
                $q->whereNull('p.comm_carrier_to_hub_ov_amount')
                    ->orWhere('p.comm_carrier_to_hub_ov_amount', 0);
            })
            ->select('p.id', 'p.application_no', 'p.net_premium', 'r.calculated_ov')
            ->get();

        $updated = 0;
        $noNet = 0;
        $samples = [];

        foreach ($rows as $row) {
            $amount = round((float) $row->calculated_ov, 2);
            $net = (float) $row->net_premium;
            $rate = $net > 0 ? round($amount / $net, 5) : null;
            if ($rate === null) {
                $noNet++;
            }

            if (count($samples) < 10) {
                $samples[] = [
                    $row->application_no ?? $row->id,
                    number_format($amount, 2),
                    $rate !== null ? number_format($rate * 100, 3).'%' : '—',
                ];
            }

            if (! $dry) {
                Policy::query()->whereKey($row->id)->update([
                    'comm_carrier_to_hub_ov_amount' => $amount,
                    'comm_carrier_to_hub_ov_rate' => $rate,
                    'updated_at' => DB::raw('NOW()'),
                ]);
            }
            $updated++;
        }

        if ($samples !== []) {
            $this->table(['policy', 'OV amount (calculated)', 'OV rate'], $samples);
        }
        $this->info(sprintf(
            '%s %d policies (%d had no net_premium → rate left null).',
            $dry ? '[dry-run] would update' : 'Updated',
            $updated,
            $noNet,
        ));

        return self::SUCCESS;
    }
}
