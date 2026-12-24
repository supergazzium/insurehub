<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reward-request status — a SEPARATE machine from CampaignStatus, as spec §3
 * requires ("แยกสถานะคำขอรางวัลออกจากสถานะแคมเปญ").
 *
 *   RESERVED ──verify──> VERIFIED ──deliver──> DELIVERED
 *      │  ↑                  │
 *      │  └──release─── HELD ─┘
 *      └──hold──> HELD ──reject──> REJECTED
 *
 * HELD exists because of TC-25: if a cancellation drops an agent below target
 * after they redeemed but before delivery, the shipment must be paused and
 * flagged for review — never silently paid, and never silently cancelled
 * either. A human decides whether it releases or is rejected.
 *
 * REJECTED is terminal and is the only status that returns the slot to the
 * pool (and only while redemption is still open — see the service).
 */
final class RedemptionStatus
{
    /** Slot taken, waiting for the settlement check. Card shows "รอสรุปยอด". */
    public const RESERVED = 'reserved';

    /** Confirmed after settlement — eligible to be shipped/paid. */
    public const VERIFIED = 'verified';

    /** Paused for review (typically: total fell below target). */
    public const HELD = 'held';

    /** Shipped / handed over, with a tracking number where applicable. */
    public const DELIVERED = 'delivered';

    /** Checked and failed. Terminal. */
    public const REJECTED = 'rejected';

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::RESERVED => [self::VERIFIED, self::HELD, self::REJECTED],
        self::VERIFIED => [self::DELIVERED, self::HELD],
        // A held request can be released back to either side, or killed.
        self::HELD => [self::VERIFIED, self::RESERVED, self::REJECTED],
        self::DELIVERED => [],
        self::REJECTED => [],
    ];

    /**
     * Statuses that occupy a slot. A rejected request frees its slot; a
     * delivered one has consumed it permanently.
     */
    public const OCCUPIES_SLOT = [
        self::RESERVED,
        self::VERIFIED,
        self::HELD,
        self::DELIVERED,
    ];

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

    public static function occupiesSlot(string $status): bool
    {
        return in_array($status, self::OCCUPIES_SLOT, true);
    }

    public static function label(string $status): string
    {
        return [
            self::RESERVED => 'จองสิทธิ์แล้ว รอสรุปยอด',
            self::VERIFIED => 'ยืนยันสิทธิ์แล้ว',
            self::HELD => 'พักไว้เพื่อตรวจสอบ',
            self::DELIVERED => 'ส่งมอบแล้ว',
            self::REJECTED => 'ไม่ผ่านการตรวจสอบ',
        ][$status] ?? $status;
    }
}
