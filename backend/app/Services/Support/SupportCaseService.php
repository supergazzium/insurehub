<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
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
        $case->save();

        $this->recordEvent($case, 'status_changed', $userId, $reason, [
            'from' => $from,
            'to' => $to,
        ], $from, $to);

        return $case->refresh();
    }

    /** Assign (or reassign) the internal user responsible for the case. */
    public function assign(SupportCase $case, ?int $ownerUserId, ?int $byUserId): SupportCase
    {
        $case->owner_user_id = $ownerUserId;
        $case->save();

        $this->recordEvent($case, 'assigned', $byUserId, null, [
            'owner_user_id' => $ownerUserId,
        ]);

        return $case->refresh();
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
