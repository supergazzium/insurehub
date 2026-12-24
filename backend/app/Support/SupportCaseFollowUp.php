<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\SupportCase;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * ติดตามงาน — derives whether a case needs chasing RIGHT NOW.
 *
 * Phase 8 of docs/support-case-spec.md. The first cut treated follow-up as a
 * passive field: staff typed a date, and `overdueOnly` sorted on it. A case
 * sitting ten days with a silent insurer was therefore invisible, because
 * nobody had typed anything. That is the opposite of what a follow-up queue is
 * for.
 *
 * Staleness is now computed from timestamps the module already keeps:
 *   - `new` with no owner        → nobody has picked it up
 *   - `requesting`               → an insurer has been silent too long
 *   - `quotes_received`          → we are sitting on a quote we haven't sent
 *   - `sent_to_agent`            → the agent hasn't reported back
 * A hand-typed `next_action_due` in the past still counts, so the manual
 * override keeps working alongside the derived signal.
 *
 * Pure functions over an already-loaded case: no queries, so the list endpoint
 * can map over a page of cases without N+1.
 */
final class SupportCaseFollowUp
{
    /** Why a case is being surfaced. Ordered loosely by urgency. */
    public const REASON_UNASSIGNED = 'unassigned';
    public const REASON_INSURER_SILENT = 'insurer_silent';
    public const REASON_QUOTE_NOT_SENT = 'quote_not_sent';
    public const REASON_AGENT_SILENT = 'agent_silent';
    public const REASON_ACTION_DUE = 'action_due';

    /** Terminal states are never chased. */
    private const DONE = [SupportCaseStatus::WON, SupportCaseStatus::LOST];

    /**
     * SLA thresholds for a tenant, with sane fallbacks so a missing tenant
     * row can never make the queue silently empty.
     *
     * @return array{insurer: int, agent: int, unassigned: int}
     */
    public static function thresholds(?Tenant $tenant): array
    {
        return [
            'insurer' => (int) ($tenant->case_insurer_sla_days ?? 5),
            'agent' => (int) ($tenant->case_agent_sla_days ?? 3),
            'unassigned' => (int) ($tenant->case_unassigned_sla_days ?? 1),
        ];
    }

    /**
     * Evaluate one case.
     *
     * `insurers` must already be loaded when the case is in `requesting`,
     * otherwise the insurer-silence check is skipped rather than guessed.
     *
     * @param  array{insurer: int, agent: int, unassigned: int}  $sla
     * @return array{needsFollowUp: bool, reasons: list<string>, daysWaiting: int|null, dueLabel: string|null}
     */
    public static function evaluate(SupportCase $case, array $sla, ?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $status = (string) $case->status;

        if (in_array($status, self::DONE, true)) {
            return self::none();
        }

        $reasons = [];
        $days = [];

        // A date someone typed, now in the past. Kept so the manual override
        // still works — it is just no longer the ONLY signal.
        if ($case->next_action_due !== null
            && Carbon::parse($case->next_action_due)->startOfDay()->lt($now->copy()->startOfDay())) {
            $reasons[] = self::REASON_ACTION_DUE;
            // diffInDays returns a float in Carbon 3 — cast, or label() blows up.
            $days[] = (int) Carbon::parse($case->next_action_due)
                ->startOfDay()->diffInDays($now->copy()->startOfDay());
        }

        if ($status === SupportCaseStatus::NEW && $case->owner_user_id === null) {
            $age = self::daysSince($case->created_at, $now);
            if ($age !== null && $age >= $sla['unassigned']) {
                $reasons[] = self::REASON_UNASSIGNED;
                $days[] = $age;
            }
        }

        if ($status === SupportCaseStatus::REQUESTING && $case->relationLoaded('insurers')) {
            foreach ($case->insurers as $insurer) {
                // Only an insurer we actually asked, and which hasn't replied.
                if ((string) $insurer->state !== 'asked' || $insurer->replied_at !== null) {
                    continue;
                }
                $waited = self::daysSince($insurer->asked_at, $now);
                if ($waited !== null && $waited >= $sla['insurer']) {
                    $reasons[] = self::REASON_INSURER_SILENT;
                    $days[] = $waited;
                }
            }
        }

        if ($status === SupportCaseStatus::QUOTES_RECEIVED) {
            $held = self::daysSince($case->status_changed_at, $now);
            if ($held !== null && $held >= $sla['agent']) {
                $reasons[] = self::REASON_QUOTE_NOT_SENT;
                $days[] = $held;
            }
        }

        if ($status === SupportCaseStatus::SENT_TO_AGENT) {
            $waited = self::daysSince($case->status_changed_at, $now);
            if ($waited !== null && $waited >= $sla['agent']) {
                $reasons[] = self::REASON_AGENT_SILENT;
                $days[] = $waited;
            }
        }

        if ($reasons === []) {
            return self::none();
        }

        $reasons = array_values(array_unique($reasons));
        $worst = max($days);

        return [
            'needsFollowUp' => true,
            'reasons' => $reasons,
            'daysWaiting' => $worst,
            'dueLabel' => self::label($reasons[0], $worst),
        ];
    }

    /** Thai one-liner for the queue row. */
    public static function label(string $reason, int $days): string
    {
        return match ($reason) {
            self::REASON_UNASSIGNED => "ยังไม่มอบหมาย {$days} วัน",
            self::REASON_INSURER_SILENT => "บริษัทประกันยังไม่ตอบ {$days} วัน",
            self::REASON_QUOTE_NOT_SENT => "ยังไม่ส่งใบเสนอราคาให้ตัวแทน {$days} วัน",
            self::REASON_AGENT_SILENT => "ตัวแทนยังไม่แจ้งผล {$days} วัน",
            self::REASON_ACTION_DUE => "เลยกำหนดงานถัดไป {$days} วัน",
            default => "ค้าง {$days} วัน",
        };
    }

    /**
     * The next action a transition should set, and how many days it gets.
     * P2: no case should ever sit with a blank next action.
     *
     * @return array{action: string, days: int}|null
     */
    public static function defaultNextAction(string $status, array $sla): ?array
    {
        return match ($status) {
            SupportCaseStatus::NEW => ['action' => 'มอบหมายผู้รับผิดชอบ', 'days' => $sla['unassigned']],
            SupportCaseStatus::REQUESTING => ['action' => 'ติดตามใบเสนอราคาจากบริษัทประกัน', 'days' => $sla['insurer']],
            SupportCaseStatus::QUOTES_RECEIVED => ['action' => 'ส่งใบเสนอราคาให้ตัวแทน', 'days' => $sla['agent']],
            SupportCaseStatus::SENT_TO_AGENT => ['action' => 'ติดตามผลการตัดสินใจจากตัวแทน', 'days' => $sla['agent']],
            // Terminal: nothing left to chase.
            default => null,
        };
    }

    private static function daysSince(mixed $when, Carbon $now): ?int
    {
        if ($when === null) {
            return null;
        }
        $at = $when instanceof Carbon ? $when : Carbon::parse((string) $when);

        return (int) $at->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());
    }

    /** @return array{needsFollowUp: bool, reasons: list<string>, daysWaiting: int|null, dueLabel: string|null} */
    private static function none(): array
    {
        return ['needsFollowUp' => false, 'reasons' => [], 'daysWaiting' => null, 'dueLabel' => null];
    }
}
