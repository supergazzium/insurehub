<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Campaign status state machine — the server-side authority.
 *
 * Spec: IHOS_Campaign_Spec_V2.docx + 02_Technical_Spec.md §3
 *   Draft → Pending approval → Approved → Scheduled → Active
 *         → Settling (30 วัน) → Finalized → Closed
 * with a return path from Pending approval back to Draft, and early
 * termination (which always requires a reason).
 *
 * Two rules from the spec are enforced here rather than in a controller:
 *
 *  • "แยกสถานะคำขอรางวัลออกจากสถานะแคมเปญ" — reward-request status is a
 *    SEPARATE machine. Nothing in this file describes a redemption.
 *  • "หากเผยแพร่ในวันเริ่มให้เข้า Active ทันที" — publishing on or after the
 *    start date goes straight to ACTIVE, skipping SCHEDULED. The caller picks
 *    the target (see publishTarget()); both edges are legal from APPROVED.
 *
 * SETTLING → FINALIZED is driven by the cutoff (end_exclusive + 30 days), not
 * by an operator, so that edge exists but no permission maps to it.
 */
final class CampaignStatus
{
    public const DRAFT = 'draft';
    public const PENDING_APPROVAL = 'pending_approval';
    public const APPROVED = 'approved';
    public const SCHEDULED = 'scheduled';
    public const ACTIVE = 'active';
    public const SETTLING = 'settling';
    public const FINALIZED = 'finalized';
    public const CLOSED = 'closed';
    /** Ended early by a human. Terminal — the spec has no un-terminate. */
    public const TERMINATED = 'terminated';

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::DRAFT => [self::PENDING_APPROVAL],
        // "ส่งกลับแก้ไขได้จาก Pending approval ไป Draft"
        self::PENDING_APPROVAL => [self::APPROVED, self::DRAFT],
        // Publish → SCHEDULED when the start date is in the future, ACTIVE when
        // it is today or past. Terminating an approved-but-unpublished campaign
        // is allowed (it was never visible to anyone).
        self::APPROVED => [self::SCHEDULED, self::ACTIVE, self::TERMINATED],
        self::SCHEDULED => [self::ACTIVE, self::TERMINATED],
        // End date reached → SETTLING (the 30-day wait). No new jobs, no new
        // joins; existing jobs may still be approved + paid.
        self::ACTIVE => [self::SETTLING, self::TERMINATED],
        // cutoff_at reached → recompute, confirm winners, then pay/ship.
        self::SETTLING => [self::FINALIZED, self::TERMINATED],
        self::FINALIZED => [self::CLOSED],
        self::CLOSED => [],
        self::TERMINATED => [],
    ];

    /**
     * Statuses in which the campaign is visible to its audience. Used by the
     * agent portal — a draft or pending campaign must never leak to an agent.
     */
    public const AGENT_VISIBLE = [
        self::ACTIVE,
        self::SETTLING,
        self::FINALIZED,
    ];

    /**
     * Statuses whose core fields (dates, target, metric, products) are frozen.
     * Editing is draft-only per spec §01 ("แก้ไขข้อมูลในแบบร่าง").
     */
    public static function isEditable(string $status): bool
    {
        return $status === self::DRAFT;
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::TRANSITIONS);
    }

    /** @return list<string> */
    public static function allowedFrom(string $status): array
    {
        return self::TRANSITIONS[$status] ?? [];
    }

    public static function canTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return false;
        }

        return in_array($to, self::allowedFrom($from), true);
    }

    public static function isTerminal(string $status): bool
    {
        return self::allowedFrom($status) === [];
    }

    /**
     * Which status a publish lands in. Spec: publishing on the start date (or
     * later, e.g. an approval that ran late) opens the campaign immediately;
     * otherwise it waits.
     *
     * @param  string  $startDate  Y-m-d, interpreted in Asia/Bangkok
     */
    public static function publishTarget(string $startDate, ?string $todayIct = null): string
    {
        $today = $todayIct ?? now('Asia/Bangkok')->toDateString();

        return $startDate <= $today ? self::ACTIVE : self::SCHEDULED;
    }

    /** Is the campaign still accepting Join / new qualifying jobs? */
    public static function acceptsJoins(string $status): bool
    {
        return $status === self::ACTIVE;
    }

    /** Thai label, matching the spec's own wording. */
    public static function label(string $status): string
    {
        return [
            self::DRAFT => 'แบบร่าง',
            self::PENDING_APPROVAL => 'รออนุมัติ',
            self::APPROVED => 'อนุมัติแล้ว',
            self::SCHEDULED => 'รอเริ่มแคมเปญ',
            self::ACTIVE => 'กำลังดำเนินการ',
            self::SETTLING => 'รอสรุปยอด',
            self::FINALIZED => 'สรุปยอดแล้ว',
            self::CLOSED => 'ปิดแคมเปญ',
            self::TERMINATED => 'ยุติก่อนกำหนด',
        ][$status] ?? $status;
    }
}
