<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Backfill commission_receivables (the carrier→hub "money we should collect"
 * ledger) from the per-policy figures the importer DID migrate faithfully.
 *
 * WHY THIS EXISTS
 * ---------------
 * The migration 2027_03_23_000200_legacy_commission_received.php was meant to
 * seed this table but had two defects:
 *   1. It gated on `p.com_rec_check = 'Complete'`, matching only ~3.1k of the
 *      5.3k commissionable policies, and
 *   2. On the rows it did touch, `expected_amount` resolved from a source field
 *      that was blank at migration time, collapsing every row to 0.00.
 * Net result: 517 rows, all expected_amount = received_amount = 0.00 — a shell.
 *
 * Meanwhile policies.comm_carrier_to_hub_amount IS correct (reconciled to the
 * Access source to the baht in the commission-import audit). This command reads
 * that trustworthy per-policy figure and materialises the receivable ledger
 * from it. No source re-read; it's pure derivation from already-correct data.
 *
 * IMPACT OF LEAVING IT ZEROED
 * ---------------------------
 *   - The receivables dashboard ("ควรได้จากบริษัท") reports ฿0 instead of the
 *     ~฿15.9M actually owed by carriers.
 *   - PayoutEligibility holds every migrated policy in the "รอรับค่าคอมจาก
 *     บริษัทประกัน" (waiting-for-insurer) bucket when the insurer gate is on,
 *     because a missing / Pending MAIN receivable is treated as "not Received".
 *     Marking the legacy rows Received (they WERE collected in the old system)
 *     frees them to pay.
 *
 * SEMANTICS
 *   - Universe: imported, not deleted, carrier present, comm_carrier_to_hub_amount > 0.
 *   - expected_amount = received_amount = comm_carrier_to_hub_amount
 *     (fallback to policy_rebates.calculated_amount only if the comm amount is null).
 *   - status = 'Received', source = 'legacy' (faithful: these were received in
 *     the legacy system — Com Rec Check tracked that).
 *   - Idempotent upsert on (policy_id, commission_type='MAIN', line_no=0).
 *     Only inserts missing rows and refills zeroed legacy/system rows; never
 *     overwrites a row a human later edited (anything not source legacy/system
 *     with a non-zero expected_amount is left alone), and never touches a
 *     'No Commission' row.
 *
 * Usage:
 *   php artisan commission:backfill-receivables [--tenant=1] [--dry-run]
 */
class BackfillCommissionReceivables extends Command
{
    protected $signature = 'commission:backfill-receivables
        {--tenant=1 : restrict to one tenant id}
        {--dry-run : report only, write nothing}';

    protected $description = 'Materialise commission_receivables from policies.comm_carrier_to_hub_amount (fixes the zeroed legacy shell).';

    public function handle(): int
    {
        $tenantId = (int) $this->option('tenant');
        $dry = (bool) $this->option('dry-run');
        $now = Carbon::now();

        $inserted = 0;
        $refilled = 0;
        $skipped = 0;
        $sumExpected = 0.0;

        $base = DB::table('policies as p')
            ->leftJoin('policy_rebates as r', 'r.policy_id', '=', 'p.id')
            ->where('p.tenant_id', $tenantId)
            ->where('p.imported_from_legacy', true)
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.carrier_id')
            ->where('p.comm_carrier_to_hub_amount', '>', 0)
            ->select([
                'p.id', 'p.tenant_id', 'p.carrier_id', 'p.policy_year',
                'p.comm_carrier_to_hub_amount', 'r.calculated_amount',
            ])
            ->orderBy('p.id');

        $total = (clone $base)->count();
        $this->info(($dry ? '[DRY-RUN] ' : '').
            "Backfilling commission_receivables for tenant {$tenantId} — {$total} commissionable policies.");

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $base->chunk(500, function ($rows) use (&$inserted, &$refilled, &$skipped, &$sumExpected, $now, $dry, $bar): void {
            foreach ($rows as $p) {
                $bar->advance();

                $expected = round((float) ($p->comm_carrier_to_hub_amount ?: $p->calculated_amount ?: 0), 2);
                if ($expected <= 0) {
                    $skipped++;
                    continue;
                }

                $existing = DB::table('commission_receivables')
                    ->where('policy_id', $p->id)
                    ->where('commission_type', 'MAIN')
                    ->where('line_no', 0)
                    ->first();

                // Protect human-entered rows: anything that isn't a zeroed
                // migration shell (legacy/system with 0 expected) and isn't a
                // No-Commission marker is left untouched.
                if ($existing !== null) {
                    $isShell = in_array($existing->source, ['legacy', 'system'], true)
                        && (float) $existing->expected_amount == 0.0
                        && $existing->status !== 'No Commission';
                    if (! $isShell) {
                        $skipped++;
                        continue;
                    }
                }

                $sumExpected += $expected;

                if ($dry) {
                    $existing === null ? $inserted++ : $refilled++;
                    continue;
                }

                $values = [
                    'expected_amount' => $expected,
                    'received_amount' => $expected,
                    'status' => 'Received',
                    'received_date' => null,
                    'source' => 'legacy',
                    'note' => 'ยอดค่าคอมที่รับจากบริษัทในระบบเดิม (backfill จาก comm_carrier_to_hub_amount)',
                    'updated_at' => $now,
                ];

                if ($existing === null) {
                    $id = DB::table('commission_receivables')->insertGetId($values + [
                        'tenant_id' => $p->tenant_id,
                        'policy_id' => $p->id,
                        'insurer_id' => $p->carrier_id,
                        'policy_year' => $p->policy_year,
                        'commission_type' => 'MAIN',
                        'line_no' => 0,
                        'version' => 0,
                        'created_at' => $now,
                    ]);
                    $inserted++;
                    $action = 'receivable.backfill_insert';
                } else {
                    $id = $existing->id;
                    DB::table('commission_receivables')->where('id', $id)->update($values + [
                        'version' => (int) $existing->version + 1,
                    ]);
                    $refilled++;
                    $action = 'receivable.backfill_refill';
                }

                DB::table('audit_entries')->insert([
                    'tenant_id' => $p->tenant_id,
                    'user_id' => null,
                    'occurred_at' => $now,
                    'actor' => 'system',
                    'action' => $action,
                    'target' => "receivable:{$id}",
                    'result' => 'success',
                    'metadata' => json_encode([
                        'policy_id' => (int) $p->id,
                        'expected_amount' => $expected,
                        'reason' => 'Backfill from policies.comm_carrier_to_hub_amount (zeroed migration shell fix)',
                    ], JSON_UNESCAPED_UNICODE),
                ]);
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->table(['metric', 'value'], [
            ['inserted (new rows)', number_format($inserted)],
            ['refilled (zeroed shells)', number_format($refilled)],
            ['skipped (non-shell / human-edited / ฿0)', number_format($skipped)],
            ['Σ expected_amount', number_format($sumExpected, 2).' THB'],
        ]);

        if ($dry) {
            $this->warn('Dry run — nothing written. Re-run without --dry-run to apply.');
        } else {
            $this->info('Done. commission_receivables now reflects the migrated carrier→hub figures.');
        }

        return self::SUCCESS;
    }
}
