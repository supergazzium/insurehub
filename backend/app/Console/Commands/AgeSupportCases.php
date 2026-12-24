<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SupportCase;
use App\Models\Tenant;
use App\Services\Support\SupportCaseService;
use App\Support\SupportCaseFollowUp;
use App\Support\SupportCaseStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Phase 8 P5 of docs/support-case-spec.md — daily ageing sweep.
 *
 * The follow-up verdict is computed on read, so the queue is always current
 * without this command. What it adds is the bit a read-time computation
 * cannot do: leaving a durable mark when a case first goes stale, so the
 * timeline shows WHEN it went quiet rather than only that it is quiet now.
 *
 * Idempotent — one `aged` event per case per day, so re-running is harmless.
 */
class AgeSupportCases extends Command
{
    protected $signature = 'support:age-cases {--dry-run : Report without writing events}';

    protected $description = 'Flag support cases that have gone stale and record it on their timeline.';

    public function handle(SupportCaseService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $flagged = 0;
        $skipped = 0;

        foreach (Tenant::query()->where('active', true)->cursor() as $tenant) {
            $sla = SupportCaseFollowUp::thresholds($tenant);

            SupportCase::query()
                ->where('tenant_id', $tenant->id)
                ->whereNotIn('status', [SupportCaseStatus::WON, SupportCaseStatus::LOST])
                ->with(['insurers'])
                ->chunkById(200, function ($cases) use ($service, $sla, $dryRun, &$flagged, &$skipped): void {
                    foreach ($cases as $case) {
                        $verdict = SupportCaseFollowUp::evaluate($case, $sla);
                        if (! $verdict['needsFollowUp']) {
                            continue;
                        }

                        // One mark per day: re-running must not spam the timeline.
                        $already = $case->events()
                            ->where('type', 'aged')
                            ->whereDate('created_at', now()->toDateString())
                            ->exists();
                        if ($already) {
                            $skipped++;

                            continue;
                        }

                        $flagged++;
                        if ($dryRun) {
                            $this->line("  {$case->case_no}: {$verdict['dueLabel']}");

                            continue;
                        }

                        $service->recordEvent($case, 'aged', null, $verdict['dueLabel'], [
                            'reasons' => $verdict['reasons'],
                            'days_waiting' => $verdict['daysWaiting'],
                        ]);
                    }
                });
        }

        $mode = $dryRun ? ' (dry run)' : '';
        $this->info("Support cases needing follow-up: {$flagged} flagged, {$skipped} already marked today{$mode}");
        if (! $dryRun && $flagged > 0) {
            Log::info('Support cases aged', ['flagged' => $flagged]);
        }

        return self::SUCCESS;
    }
}
