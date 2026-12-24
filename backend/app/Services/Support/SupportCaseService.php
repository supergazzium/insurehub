<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Models\SupportCase;
use App\Models\SupportCaseChase;
use App\Models\SupportCaseEvent;
use App\Support\SupportCaseFollowUp;
use App\Support\SupportCaseStatus;
use Illuminate\Validation\ValidationException;

/**
 * Owns every state change on a support case, so the rules live in one place
 * instead of being re-implemented per endpoint.
 *
 * Each mutation writes a `support_case_events` row — that table is both the
 * audit trail and the timeline the UI renders, so there is no way to change a
 * case without it showing up in the feed.
 */
class SupportCaseService
{
    /**
     * Move a case to a new status, validating the transition.
     *
     * @param  array<string,mixed>  $extra  columns to set alongside the status
     *
     * @throws ValidationException when the transition is not legal
     */
    public function transition(
        SupportCase $case,
        string $to,
        ?int $userId,
        ?string $reason = null,
        array $extra = [],
    ): SupportCase {
        $from = (string) $case->status;

        if (! SupportCaseStatus::canTransition($from, $to)) {
            throw ValidationException::withMessages([
                'status' => SupportCaseStatus::isTerminal($from)
                    ? sprintf(
                        'เคสอยู่ในสถานะ "%s" ซึ่งเป็นสถานะสุดท้าย เปลี่ยนสถานะไม่ได้',
                        SupportCaseStatus::label($from),
                    )
                    : sprintf(
                        'เปลี่ยนสถานะจาก "%s" เป็น "%s" ไม่ได้',
                        SupportCaseStatus::label($from),
                        SupportCaseStatus::label($to),
                    ),
            ]);
        }

        // Losing a case requires a reason — without it the win/loss analysis
        // the won/lost split exists for is worthless.
        if ($to === SupportCaseStatus::LOST) {
            $lostReason = $extra['lost_reason'] ?? null;
            if (! is_string($lostReason) || ! in_array($lostReason, SupportCaseStatus::LOST_REASONS, true)) {
                throw ValidationException::withMessages([
                    'lost_reason' => 'ต้องระบุเหตุผลที่ลูกค้าปฏิเสธ',
                ]);
            }
        }

        // Reopening clears the previous loss so a reopened case doesn't carry
        // a stale reason around.
        if ($from === SupportCaseStatus::LOST && $to === SupportCaseStatus::REQUESTING) {
            $extra['lost_reason'] = null;
            $extra['lost_note'] = null;
        }

        $case->fill($extra);
        $case->status = $to;
        $case->status_changed_at = now();
        // P2 — every transition seeds the next action, so a case never sits
        // with a blank "what happens next". An explicitly-supplied value in
        // $extra wins; terminal states clear it since nothing is owed.
        if (! array_key_exists('next_action', $extra)) {
            $this->applyDefaultNextAction($case, $to);
        }
        $case->save();

        $this->recordEvent($case, 'status_changed', $userId, $reason, [
            'from' => $from,
            'to' => $to,
        ], $from, $to);

        return $case->refresh();
    }

    /**
     * Seed `next_action` / `next_action_due` for the status just entered.
     * Public so the mail service can refresh the clock when staff re-chase an
     * insurer without changing status.
     */
    public function applyDefaultNextAction(SupportCase $case, ?string $status = null): void
    {
        $sla = SupportCaseFollowUp::thresholds($case->tenant);
        $next = SupportCaseFollowUp::defaultNextAction($status ?? (string) $case->status, $sla);
        if ($next === null) {
            // Terminal — clear the clock rather than leaving a stale due date.
            $case->next_action = null;
            $case->next_action_due = null;

            return;
        }
        $case->next_action = $next['action'];
        $case->next_action_due = now()->addDays($next['days'])->toDateString();
    }

    /** Assign (or reassign) the internal user responsible for the case. */
    public function assign(SupportCase $case, ?int $ownerUserId, ?int $byUserId): SupportCase
    {
        $case->owner_user_id = $ownerUserId;
        // Assigning clears the "nobody has picked this up" chase; the next
        // thing owed is emailing the insurers. Keyed on status rather than on
        // matching the previous label, which would break the moment the
        // wording changes.
        if ($ownerUserId !== null && (string) $case->status === SupportCaseStatus::NEW) {
            $case->next_action = 'ส่งอีเมลขอใบเสนอราคา';
            $case->next_action_due = now()->addDays(
                SupportCaseFollowUp::thresholds($case->tenant)['unassigned']
            )->toDateString();
        }
        $case->save();

        $this->recordEvent($case, 'assigned', $byUserId, null, [
            'owner_user_id' => $ownerUserId,
        ]);

        return $case->refresh();
    }

    /**
     * Log a chase (ทวง) — P3 of the follow-up work.
     *
     * `days_waiting` is snapshotted so the history still reads correctly once
     * the case moves on and the live counter resets.
     */
    public function recordChase(
        SupportCase $case,
        string $target,
        string $channel,
        ?string $note,
        ?int $carrierId,
        ?int $userId,
        ?int $daysWaiting = null,
    ): SupportCaseChase {
        $chase = SupportCaseChase::create([
            'tenant_id' => $case->tenant_id,
            'support_case_id' => $case->id,
            'target' => $target,
            'carrier_id' => $carrierId,
            'channel' => $channel,
            'note' => $note,
            'days_waiting' => $daysWaiting,
            'created_by_user_id' => $userId,
        ]);

        // Chasing is work — it belongs on the timeline, and it restarts the
        // follow-up clock so the queue doesn't keep nagging for a chase just done.
        $this->recordEvent($case, 'chased', $userId, $note, [
            'target' => $target,
            'channel' => $channel,
            'carrier_id' => $carrierId,
            'chase_id' => $chase->id,
        ]);

        // Pushing next_action_due alone is NOT enough: `insurer_silent` is
        // derived from asked_at, which a phone/LINE chase never touches, so the
        // case would stay flagged forever however hard it was chased. Chasing an
        // insurer therefore re-stamps asked_at — we have asked again.
        if ($target === 'insurer') {
            $case->insurers()
                ->when($carrierId !== null, fn ($q) => $q->where('carrier_id', $carrierId))
                ->where('state', 'asked')
                ->whereNull('replied_at')
                ->update(['asked_at' => now()]);
        }

        $case->loadMissing('tenant');
        $this->applyDefaultNextAction($case);
        $case->save();

        return $chase;
    }

    /**
     * Append a row to the case timeline.
     *
     * @param  array<string,mixed>|null  $meta
     */
    public function recordEvent(
        SupportCase $case,
        string $type,
        ?int $userId = null,
        ?string $body = null,
        ?array $meta = null,
        ?string $fromStatus = null,
        ?string $toStatus = null,
    ): SupportCaseEvent {
        return SupportCaseEvent::create([
            'tenant_id' => $case->tenant_id,
            'support_case_id' => $case->id,
            'type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'body' => $body,
            'meta' => $meta,
            'user_id' => $userId,
        ]);
    }
}
