<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-status approved-but-no-policy-number policies from 'submitted' to
 * 'approved' (อนุมัติ รอเลขกรมธรรม์).
 *
 * The original status backfill (BackfillPolicyStatuses Rule 4) downgraded every
 * legacy อนุมัติแล้ว (approved) row that lacked a policy_no to 'submitted' as a
 * "data-quality error". But these are genuinely approved policies awaiting a
 * policy number — the new model has a dedicated 'approved' status for exactly
 * this, and they belong in the ยังไม่บันทึกเลขกรมธรรม์ งานค้าง queue, not lumped
 * in with รอพิจารณา. The 'ยังไม่บันทึกเลขกรมธรรม์' card showed 0 because of this
 * (UAT C17 / A1).
 *
 * Target (precise): status='submitted', no policy_no, and the LEGACY status was
 * อนุมัติแล้ว (legacy_policy_status_id = 5 → active). Legacy รอตรวจรถ (2) and
 * ส่งพิจารณา (3) are genuinely pending and are left as submitted.
 *
 * Idempotent: only rewrites rows still matching the target.
 *
 *   php artisan policies:fix-approved-no-policy [--dry-run]
 */
class FixApprovedNoPolicyStatus extends Command
{
    protected $signature = 'policies:fix-approved-no-policy {--dry-run : report only, write nothing}';

    protected $description = 'Set approved-but-no-policy-number policies to status "approved" (fixes UAT C17 no_policy_no empty).';

    /** Legacy lu_policy_status id for อนุมัติแล้ว (maps to policy_statuses active). */
    private const LEGACY_APPROVED = 5;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $ids = DB::table('policies')
            ->whereNull('deleted_at')
            ->where('status', 'submitted')
            ->where('legacy_policy_status_id', self::LEGACY_APPROVED)
            ->where(fn ($w) => $w->whereNull('policy_no')->orWhere('policy_no', ''))
            ->pluck('id');

        if ($ids->isEmpty()) {
            $this->info('Nothing to re-status — no submitted/approved rows without a policy number.');

            return self::SUCCESS;
        }

        $this->info(($dry ? '[dry-run] would set ' : 'setting ').$ids->count().' policies to status=approved.');

        if ($dry) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($ids): void {
            DB::table('policies')->whereIn('id', $ids)->update(['status' => 'approved']);

            // Audit trail so the change is traceable.
            $now = now();
            $rows = $ids->map(fn ($id): array => [
                'policy_id' => $id,
                'type' => 'statusCorrection',
                'occurred_at' => $now,
                'payload' => json_encode([
                    'from' => 'submitted',
                    'to' => 'approved',
                    'reason' => 'migration-fix: approved policy awaiting policy number (UAT C17)',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('policy_events')->insert($chunk);
            }
        });

        $this->info('Done. '.$ids->count().' policies set to approved.');

        return self::SUCCESS;
    }
}
