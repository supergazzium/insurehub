<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CommissionLedger;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Services\Commission\MgmCommissionEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recompute the commission ledger for one or more policies from their payments.
 *
 * WHY
 * ---
 * The per-payment ledger (MgmCommissionEngine) is the single source of truth for
 * commission. When the accrual rules change (e.g. bug 1b — seller earns the base
 * rate only; bug 4 — endorsement accrues on settle), existing ledger rows are
 * stale. This replays every non-voided payment through the current engine so the
 * ledger reflects the current rules.
 *
 * SAFETY
 * ------
 *   - Only deletes ledger rows that are UNSETTLED and NOT in a payout batch
 *     (payout_batch_id NULL). Rows already paid/consumed by a batch are left
 *     untouched — recompute never rewrites money that has been paid out.
 *   - --dry-run reports the before/after DIRECT totals without writing.
 *   - Idempotent: the engine upserts by idempotency_key, so re-running after the
 *     delete rebuilds the exact same rows.
 *   - Scope is explicit: --policy=ID (repeatable) or --application=CODE, never
 *     "all policies" without an explicit list, to avoid touching real data.
 */
class RecomputeCommissionLedger extends Command
{
    protected $signature = 'commission:recompute
        {--policy=* : Policy id(s) to recompute}
        {--application=* : Application no(s) to recompute}
        {--dry-run : Report before/after without writing}';

    protected $description = 'Replay payments through the commission engine to rebuild the ledger for given policies';

    public function handle(MgmCommissionEngine $engine): int
    {
        $ids = array_map('intval', (array) $this->option('policy'));
        $apps = (array) $this->option('application');
        if ($apps !== []) {
            $ids = array_merge($ids, Policy::whereIn('application_no', $apps)->pluck('id')->map(fn ($v) => (int) $v)->all());
        }
        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === []) {
            $this->error('Provide at least one --policy=ID or --application=CODE.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $this->info(($dry ? '[dry-run] ' : '').'Recomputing ledger for '.count($ids).' policy(ies): '.implode(', ', $ids));

        foreach ($ids as $pid) {
            $policy = Policy::find($pid);
            if ($policy === null) {
                $this->warn("  policy $pid: not found — skipped");

                continue;
            }

            $before = (float) CommissionLedger::where('policy_id', $pid)->sum('amount');
            $beforeDirect = (float) CommissionLedger::where('policy_id', $pid)
                ->where('payout_type', CommissionLedger::TYPE_DIRECT_COMMISSION)->sum('amount');

            if ($dry) {
                $this->line("  policy $pid ({$policy->application_no}): total={$before} direct={$beforeDirect} (dry-run — no change)");

                continue;
            }

            DB::transaction(function () use ($policy, $pid, $engine): void {
                // Delete only the recomputable rows: unsettled AND not in a batch.
                $deleted = CommissionLedger::where('policy_id', $pid)
                    ->where('status', CommissionLedger::STATUS_UNSETTLED)
                    ->whereNull('payout_batch_id')
                    ->delete();
                $this->line("  policy $pid: deleted $deleted unsettled/un-batched ledger row(s)");

                // Replay payments in chronological order. Normal payments →
                // accrueForPayment; settled endorsement payments → accrueEndorsementDelta
                // (bug 4: endorsement commission exists only once settled).
                $payments = PolicyPayment::where('policy_id', $pid)
                    ->whereNull('voided_at')
                    ->orderBy('payment_date')
                    ->orderBy('id')
                    ->get();

                foreach ($payments as $payment) {
                    if ($payment->adjustment_kind === PolicyPayment::ADJ_ENDORSEMENT) {
                        if ($payment->settled_at !== null) {
                            $net = round((float) ($payment->net_amount ?? 0), 2);
                            if (abs($net) >= 0.005) {
                                $engine->accrueEndorsementDelta($policy, $payment, $net);
                            }
                        }

                        continue;
                    }
                    $engine->accrueForPayment($payment);
                }
            });

            $after = (float) CommissionLedger::where('policy_id', $pid)->sum('amount');
            $afterDirect = (float) CommissionLedger::where('policy_id', $pid)
                ->where('payout_type', CommissionLedger::TYPE_DIRECT_COMMISSION)->sum('amount');
            $this->info("  policy $pid ({$policy->application_no}): total {$before} → {$after} | direct {$beforeDirect} → {$afterDirect}");
        }

        $this->info('Done.');

        return self::SUCCESS;
    }
}
