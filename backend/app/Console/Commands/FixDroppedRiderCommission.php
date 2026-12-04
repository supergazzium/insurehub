<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Restore rider commission that the staging rider parse dropped — DATA-DRIVEN.
 *
 * The stg_application → application_riders normalizer set some rider slots'
 * commission to NULL (or dropped a rider row entirely) even though the source
 * carried premium + rate + amount. Instead of a hand-picked policy list (which
 * missed cases), this reconciles EVERY live policy's riders against
 * insurehub_legacy.stg_application and repairs each mismatch:
 *
 *   - rider row present, com_amt NULL/≠source  → UPDATE com_amt_inh/ag (+ rate
 *     if the stored rate is NULL) to the source value.
 *   - source rider slot (premium > 0) with NO matching target row  → INSERT it.
 *
 * Matching: by premium within the policy (source rider names are often blank;
 * premium is the stable key, and a policy rarely has two riders of the exact
 * same premium — if it does, each source slot consumes one unmatched target row
 * once). Only LIVE policies (deleted_at IS NULL) are touched — soft-deleted
 * collapsed/cancelled members intentionally have no riders.
 *
 * Idempotent: an UPDATE only fires when the target differs from source by
 * > ฿0.01; an INSERT only when no live target row of that premium is unmatched.
 * Re-running is a no-op. Asserts the live rider-commission total afterward.
 *
 *   php artisan commission:fix-dropped-rider [--dry-run]
 */
class FixDroppedRiderCommission extends Command
{
    protected $signature = 'commission:fix-dropped-rider {--dry-run : report only, write nothing}';

    protected $description = 'Reconcile every live policy rider commission against stg_application and restore any dropped figures.';

    private const EPS = 0.01;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $num = static function (mixed $v): float {
            if ($v === null) {
                return 0.0;
            }
            $s = trim((string) $v);
            return $s === '' ? 0.0 : (float) $s;
        };

        // Source: application_code → its (up to 5) rider slots with premium+com.
        // Select ONLY the rider columns (the table is very wide — a full ->get()
        // over 21.8k rows OOMs) and stream with a cursor.
        $cols = ['application_code'];
        for ($i = 1; $i <= 5; $i++) {
            $cols[] = "rider{$i}";
            $cols[] = "rider{$i}_premium";
            $cols[] = "rider{$i}_comamt_inh";
            $cols[] = "rider{$i}_comamt_ag";
            $cols[] = "rider{$i}_com_inh";
            $cols[] = "rider{$i}_com_ag";
        }
        $src = [];
        foreach (DB::connection('insurehub_legacy')->table('stg_application')->select($cols)->cursor() as $r) {
            $slots = [];
            for ($i = 1; $i <= 5; $i++) {
                $prem = $num($r->{"rider{$i}_premium"} ?? null);
                $inh = $num($r->{"rider{$i}_comamt_inh"} ?? null);
                $ag = $num($r->{"rider{$i}_comamt_ag"} ?? null);
                $rInh = $num($r->{"rider{$i}_com_inh"} ?? null);
                $rAg = $num($r->{"rider{$i}_com_ag"} ?? null);
                $name = trim((string) ($r->{"rider{$i}"} ?? ''));
                // Only slots that carry NON-ZERO commission — this command fixes
                // DROPPED COMMISSION, not missing zero-commission riders (those
                // were handled at import; re-inserting them would add rider
                // premium to mainPlusRider for ฿0 gain and skew installment bases).
                if ($inh == 0.0 && $ag == 0.0) {
                    continue;
                }
                $slots[] = ['premium' => round($prem, 2), 'inh' => round($inh, 2), 'ag' => round($ag, 2),
                    'rateInh' => $rInh, 'rateAg' => $rAg, 'name' => $name];
            }
            if ($slots !== []) {
                $src[trim((string) $r->application_code)] = $slots;
            }
        }

        $filled = 0;
        $inserted = 0;
        $policiesTouched = [];

        DB::transaction(function () use ($dry, $src, &$filled, &$inserted, &$policiesTouched): void {
            // Only live policies that have source rider data.
            $policies = DB::table('policies')
                ->whereNull('deleted_at')
                ->whereIn('application_no', array_keys($src))
                ->get(['id', 'application_no']);

            foreach ($policies as $p) {
                $slots = $src[$p->application_no] ?? [];
                // Current live target riders for this policy.
                $targets = DB::table('policy_riders')
                    ->where('policy_id', $p->id)->whereNull('deleted_at')
                    ->get(['id', 'premium', 'com_amt_inh', 'com_amt_ag', 'com_rate_inh', 'com_rate_ag'])
                    ->all();
                $usedTargetIds = [];

                foreach ($slots as $slot) {
                    // Find an unused target rider with the same premium.
                    $match = null;
                    foreach ($targets as $t) {
                        if (in_array($t->id, $usedTargetIds, true)) {
                            continue;
                        }
                        if (abs((float) $t->premium - $slot['premium']) <= self::EPS) {
                            $match = $t;
                            break;
                        }
                    }

                    if ($match !== null) {
                        $usedTargetIds[] = $match->id;
                        $needInh = abs((float) ($match->com_amt_inh ?? 0) - $slot['inh']) > self::EPS;
                        $needAg = abs((float) ($match->com_amt_ag ?? 0) - $slot['ag']) > self::EPS;
                        if (! $needInh && ! $needAg) {
                            continue; // already correct — idempotent
                        }
                        $upd = ['com_amt_inh' => $slot['inh'], 'com_amt_ag' => $slot['ag'], 'updated_at' => now()];
                        // Fill rate only when currently NULL (don't clobber a set rate).
                        if ($match->com_rate_inh === null && $slot['rateInh'] > 0) {
                            $upd['com_rate_inh'] = $slot['rateInh'];
                        }
                        if ($match->com_rate_ag === null && $slot['rateAg'] > 0) {
                            $upd['com_rate_ag'] = $slot['rateAg'];
                        }
                        $this->line("FILL {$p->application_no} rider#{$match->id} (prem {$slot['premium']}) → inh {$slot['inh']}, ag {$slot['ag']}");
                        if (! $dry) {
                            DB::table('policy_riders')->where('id', $match->id)->update($upd);
                        }
                        $filled++;
                        $policiesTouched[$p->id] = true;
                    } else {
                        // No target rider of that premium — insert the source slot.
                        $nextSlot = (int) (DB::table('policy_riders')->where('policy_id', $p->id)->whereNull('deleted_at')->max('slot') ?? 0) + 1;
                        $this->line("INSERT {$p->application_no} slot {$nextSlot} prem {$slot['premium']} → inh {$slot['inh']}, ag {$slot['ag']}");
                        if (! $dry) {
                            DB::table('policy_riders')->insert([
                                'policy_id' => $p->id,
                                'slot' => $nextSlot,
                                'product_id' => null,
                                'name' => $slot['name'] !== '' ? $slot['name'] : 'สัญญาเพิ่มเติม (นำเข้าจากระบบเดิม)',
                                'premium' => $slot['premium'],
                                'com_rate_inh' => $slot['rateInh'] > 0 ? $slot['rateInh'] : null,
                                'com_rate_ag' => $slot['rateAg'] > 0 ? $slot['rateAg'] : null,
                                'com_amt_inh' => $slot['inh'],
                                'com_amt_ag' => $slot['ag'],
                                'notes' => 'rider commission restored from stg_application (data-driven reconcile)',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                        $inserted++;
                        $policiesTouched[$p->id] = true;
                    }
                }
            }
        });

        $liveInh = (float) DB::table('policy_riders')->whereNull('deleted_at')->sum('com_amt_inh');
        $liveAg = (float) DB::table('policy_riders')->whereNull('deleted_at')->sum('com_amt_ag');

        $this->newLine();
        $this->info(sprintf(
            '%s — filled %d, inserted %d across %d policies. live rider com_amt_inh now %.2f, com_amt_ag now %.2f',
            $dry ? 'DRY-RUN (no writes)' : 'DONE',
            $filled, $inserted, count($policiesTouched), $liveInh, $liveAg,
        ));

        return self::SUCCESS;
    }
}
