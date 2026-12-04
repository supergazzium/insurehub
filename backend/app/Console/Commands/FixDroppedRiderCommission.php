<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Restore rider commission that the staging rider parse dropped.
 *
 * The stg_application → application_riders normalizer set some rider slots'
 * commission to NULL (or dropped a nameless rider row entirely) even though the
 * source carried premium + rate + amount. Audit found exactly 4 live policies
 * affected (฿53,660.40 carrier→hub + ฿25,074.97 hub→agent lost). The source
 * data is intact in insurehub_legacy.stg_application, so this re-derives the
 * missing figures directly from there.
 *
 * Two shapes:
 *   A) rider row EXISTS, com_amt_inh/ag are NULL  → UPDATE the two amounts.
 *      (A2610220007 slot 4; A2608280001 slot 4 — rates already correct.)
 *   B) rider row MISSING entirely (nameless source rider skipped at import)
 *      → INSERT the rider (premium + rate + amount). main_premium equals the
 *      source main (rider NOT folded), so this restores both the rider premium
 *      to mainPlusRider and its commission.
 *      (A2505290004; A2605270031 — source rider1: prem 33192, 0.10/0.05.)
 *
 * Idempotent: Case A only fills a currently-NULL amount; Case B only inserts
 * when no live rider with that premium exists. Re-running is a no-op.
 *
 *   php artisan commission:fix-dropped-rider [--dry-run]
 */
class FixDroppedRiderCommission extends Command
{
    protected $signature = 'commission:fix-dropped-rider {--dry-run : report only, write nothing}';

    protected $description = 'Restore rider commission dropped by the staging parse on 4 policies (from stg_application).';

    /** The slot to fill when the existing rider row has NULL commission. */
    private const FILL = [
        // application_no => [slot, comAmtInh, comAmtAg]
        'A2610220007' => [4, 35271.00, 16481.78],
        'A2608280001' => [4, 11751.00, 5491.12],
    ];

    /** Policies whose rider row is missing entirely and must be inserted. */
    private const INSERT = [
        // application_no => [premium, comRateInh, comRateAg, comAmtInh, comAmtAg, name]
        'A2505290004' => [33192.00, 0.10, 0.05, 3319.20, 1551.03, 'สัญญาเพิ่มเติม (นำเข้าจากระบบเดิม)'],
        'A2605270031' => [33192.00, 0.10, 0.05, 3319.20, 1551.03, 'สัญญาเพิ่มเติม (นำเข้าจากระบบเดิม)'],
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $beforeInh = (float) DB::table('policy_riders')->whereNull('deleted_at')->sum('com_amt_inh');
        $beforeAg = (float) DB::table('policy_riders')->whereNull('deleted_at')->sum('com_amt_ag');

        $filled = 0;
        $inserted = 0;

        DB::transaction(function () use ($dry, &$filled, &$inserted): void {
            // ── Case A — fill NULL commission on an existing rider row ──────────
            foreach (self::FILL as $appNo => [$slot, $inh, $ag]) {
                $policy = DB::table('policies')->where('application_no', $appNo)->whereNull('deleted_at')->first(['id']);
                if ($policy === null) {
                    $this->warn("A: policy {$appNo} not found — skipped");
                    continue;
                }
                $rider = DB::table('policy_riders')
                    ->where('policy_id', $policy->id)->where('slot', $slot)->whereNull('deleted_at')
                    ->first(['id', 'com_amt_inh', 'com_amt_ag']);
                if ($rider === null) {
                    $this->warn("A: {$appNo} slot {$slot} rider not found — skipped");
                    continue;
                }
                if ($rider->com_amt_inh !== null && $rider->com_amt_ag !== null) {
                    $this->line("A: {$appNo} slot {$slot} already has commission — skip (idempotent)");
                    continue;
                }
                $this->line("A: {$appNo} slot {$slot} rider#{$rider->id} → inh {$inh}, ag {$ag}");
                if (! $dry) {
                    DB::table('policy_riders')->where('id', $rider->id)->update([
                        'com_amt_inh' => $inh,
                        'com_amt_ag' => $ag,
                        'updated_at' => now(),
                    ]);
                }
                $filled++;
            }

            // ── Case B — insert a rider row that was dropped at import ──────────
            foreach (self::INSERT as $appNo => [$prem, $rInh, $rAg, $aInh, $aAg, $name]) {
                $policy = DB::table('policies')->where('application_no', $appNo)->whereNull('deleted_at')->first(['id']);
                if ($policy === null) {
                    $this->warn("B: policy {$appNo} not found — skipped");
                    continue;
                }
                $exists = DB::table('policy_riders')
                    ->where('policy_id', $policy->id)->where('premium', $prem)->whereNull('deleted_at')->exists();
                if ($exists) {
                    $this->line("B: {$appNo} rider (prem {$prem}) already present — skip (idempotent)");
                    continue;
                }
                $nextSlot = (int) (DB::table('policy_riders')->where('policy_id', $policy->id)->whereNull('deleted_at')->max('slot') ?? 0) + 1;
                $this->line("B: {$appNo} insert rider slot {$nextSlot} prem {$prem} → inh {$aInh}, ag {$aAg}");
                if (! $dry) {
                    DB::table('policy_riders')->insert([
                        'policy_id' => $policy->id,
                        'slot' => $nextSlot,
                        'product_id' => null,
                        'name' => $name,
                        'premium' => $prem,
                        'com_rate_inh' => $rInh,
                        'com_rate_ag' => $rAg,
                        'com_amt_inh' => $aInh,
                        'com_amt_ag' => $aAg,
                        'notes' => 'rider commission restored from stg_application (FixDroppedRiderCommission)',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                $inserted++;
            }

            if ($dry) {
                // Roll back nothing was written anyway; abort the (empty) txn cleanly.
                return;
            }
        });

        $afterInh = (float) DB::table('policy_riders')->whereNull('deleted_at')->sum('com_amt_inh');
        $afterAg = (float) DB::table('policy_riders')->whereNull('deleted_at')->sum('com_amt_ag');

        $this->newLine();
        $this->info(sprintf(
            '%s — filled %d, inserted %d. rider com_amt_inh %.2f → %.2f (+%.2f), com_amt_ag %.2f → %.2f (+%.2f)',
            $dry ? 'DRY-RUN (no writes)' : 'DONE',
            $filled, $inserted,
            $beforeInh, $afterInh, $afterInh - $beforeInh,
            $beforeAg, $afterAg, $afterAg - $beforeAg,
        ));

        return self::SUCCESS;
    }
}
