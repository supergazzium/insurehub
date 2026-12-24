<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Outcomes for a campaign follow-up call. Spec §03: "เลือกผล รับสาย / ไม่รับ /
 * โทรกลับ ... ถ้าเลือกโทรกลับให้ระบุวันเวลาในอนาคต".
 */
final class CampaignCallOutcome
{
    public const ANSWERED = 'answered';
    public const NO_ANSWER = 'no_answer';
    public const CALL_BACK = 'call_back';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::ANSWERED, self::NO_ANSWER, self::CALL_BACK];
    }

    /** Only CALL_BACK carries a scheduled time. */
    public static function requiresNextCall(string $outcome): bool
    {
        return $outcome === self::CALL_BACK;
    }

    public static function label(string $outcome): string
    {
        return [
            self::ANSWERED => 'รับสาย',
            self::NO_ANSWER => 'ไม่รับ',
            self::CALL_BACK => 'โทรกลับ',
        ][$outcome] ?? $outcome;
    }

    public const NOTE_MAX = 500;
}
