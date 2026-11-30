<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Policy;
use App\Models\PolicyInstallment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Restore installment_term from the AUTHORITATIVE source note #N/M marker.
 *
 * Note_Type_of_paid carries the real installment count as "#N/M" (e.g.
 * "6#12/12" = year 6, installment 12 OF 12 → a 12-installment plan). The legacy
 * Installment_Term column is unreliable, and a few policies ended up with a
 * stored installment_term that disagrees with the note's M (e.g. A2511240012:
 * note says /12 but stored 11 → only 11 งวด, missing the 12th on 2026-11-05,
 * which is when it should flip to renew).
 *
 * Per the user decision, the #N/M note is authoritative. For each policy whose
 * stored installment_term differs from the note's M:
 *   - set installment_term = M and premium_mode from M (12→monthly, 4→quarterly,
 *     2→semiannual, 1→annual, other→monthly),
 *   - if the policy already has an installment schedule, extend/trim it to M
 *     rows, PRESERVING existing paid rows (only append the missing tail งวด as
 *     pending, or trim surplus unpaid tail rows — never delete a paid งวด).
 *
 * Policies without a schedule just get the term/mode corrected (no schedule is
 * resurrected — that is a separate concern).
 *
 *   php artisan policies:fix-installment-term-from-note [--dry-run]
 */
class FixInstallmentTermFromNote extends Command
{
    protected $signature = 'policies:fix-installment-term-from-note {--dry-run : report only, write nothing}';

    protected $description = 'Restore installment_term from source Note_Type_of_paid #N/M (authoritative installment count).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        // source: application_code → note M (installment count)
        $noteM = [];
        foreach (DB::connection('insurehub_legacy')->table('stg_application')
            ->select('application_code', 'note_type_of_paid')->cursor() as $r) {
            $note = (string) ($r->note_type_of_paid ?? '');
            if (preg_match('/#\d+\/(\d+)/', $note, $m)) {
                $noteM[trim((string) $r->application_code)] = (int) $m[1];
            }
        }

        $termFixed = 0;
        $schedExtended = 0;
        $schedTrimmed = 0;
        $rows = [];

        Policy::query()
            ->whereNotNull('application_no')
            ->orderBy('id')
            ->chunkById(500, function ($policies) use (
                $noteM, $dry, &$termFixed, &$schedExtended, &$schedTrimmed, &$rows
            ): void {
                foreach ($policies as $p) {
                    $code = trim((string) $p->application_no);
                    if (! array_key_exists($code, $noteM)) {
                        continue;
                    }
                    $m = $noteM[$code];
                    $cur = (int) ($p->installment_term ?? 0);
                    if ($m === $cur) {
                        continue;
                    }

                    // Safety: if the policy already has MORE paid งวด than the
                    // note's M, the note conflicts with recorded payments — do NOT
                    // force a smaller term (that would strand paid rows past the
                    // term). Skip; these need a human decision.
                    $paidCount = PolicyInstallment::where('policy_id', $p->id)
                        ->where('status', PolicyInstallment::STATUS_PAID)->count();
                    if ($m < $paidCount) {
                        $this->warn(sprintf(
                            '  SKIP %s — note M=%d < %d paid งวด (conflict, needs review).',
                            $p->application_no, $m, $paidCount
                        ));

                        continue;
                    }

                    $mode = match ($m) {
                        12 => 'monthly',
                        4 => 'quarterly',
                        2 => 'semiannual',
                        0, 1 => 'annual',
                        default => 'monthly',
                    };

                    $rows[] = [$p->application_no, $p->status, "term {$cur}->{$m}", $mode];
                    $termFixed++;

                    if (! $dry) {
                        $p->installment_term = (string) $m;
                        $p->premium_mode = $mode;
                        $p->saveQuietly();
                    }

                    // Reconcile an EXISTING schedule to M rows, preserving paid.
                    $sched = PolicyInstallment::where('policy_id', $p->id)
                        ->orderBy('installment_no')->get();
                    if ($sched->isEmpty()) {
                        continue;
                    }
                    $have = $sched->count();

                    if ($m > $have) {
                        // Append the missing tail งวด as pending, spaced from the
                        // last due date by the mode's month step.
                        if (! $dry) {
                            $this->appendTail($p, $sched, $m, $mode);
                        }
                        $schedExtended++;
                    } elseif ($m < $have) {
                        // Trim surplus tail rows, but only UNPAID ones (never drop
                        // a paid งวด — that would lose a real payment record).
                        $surplus = $sched->slice($m)->filter(
                            fn (PolicyInstallment $i) => $i->status !== PolicyInstallment::STATUS_PAID
                        );
                        if ($surplus->count() === ($have - $m)) {
                            if (! $dry) {
                                PolicyInstallment::whereIn('id', $surplus->pluck('id'))->delete();
                                PolicyInstallment::where('policy_id', $p->id)
                                    ->update(['installment_total' => $m]);
                            }
                            $schedTrimmed++;
                        }
                        // else: some surplus rows are paid → leave schedule as-is,
                        // term is corrected but we don't destroy payment history.
                    }
                }
            });

        foreach ($rows as [$no, $status, $change, $mode]) {
            $this->line(sprintf('  %-16s %-10s %-14s %s', $no, $status, $change, $mode));
        }
        $this->info(sprintf(
            '%sinstallment_term fixed: %d  (schedules extended: %d, trimmed: %d).',
            $dry ? '[dry-run] ' : '', $termFixed, $schedExtended, $schedTrimmed
        ));
        if ($dry) {
            $this->warn('DRY RUN — nothing written.');
        }

        return self::SUCCESS;
    }

    /**
     * Append งวด (have+1 .. M) to an existing schedule as pending rows, stepping
     * the due date by the mode's month interval from the last existing งวด.
     */
    private function appendTail(Policy $p, $sched, int $m, string $mode): void
    {
        $step = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6][$mode] ?? 1;
        /** @var PolicyInstallment $last */
        $last = $sched->last();
        $amount = (float) $last->amount_due;
        $lastDue = $last->due_date ? \Illuminate\Support\Carbon::parse($last->due_date) : null;

        $new = [];
        for ($no = $sched->count() + 1; $no <= $m; $no++) {
            $due = $lastDue
                ? $lastDue->copy()->addMonthsNoOverflow(($no - $sched->count()) * $step)->toDateString()
                : null;
            $new[] = [
                'tenant_id' => $p->tenant_id,
                'policy_id' => $p->id,
                'installment_no' => $no,
                'installment_total' => $m,
                'due_date' => $due,
                'amount_due' => $amount,
                'amount_paid' => 0,
                'status' => PolicyInstallment::STATUS_PENDING,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        PolicyInstallment::insert($new);
        PolicyInstallment::where('policy_id', $p->id)->update(['installment_total' => $m]);
    }
}
