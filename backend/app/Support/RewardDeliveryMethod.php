<?php

declare(strict_types=1);

namespace App\Support;

/**
 * How a reward was handed over. Spec §03 only says "บันทึกการส่งมอบและเลข
 * ติดตาม", but a tracking number only fits a courier — these are the other
 * ways a campaign prize actually reaches an agent.
 */
final class RewardDeliveryMethod
{
    public const COURIER = 'courier';
    public const IN_PERSON = 'in_person';
    public const TRANSFER = 'transfer';
    public const OTHER = 'other';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::COURIER, self::IN_PERSON, self::TRANSFER, self::OTHER];
    }

    /** Only a courier delivery has a meaningful tracking number. */
    public static function usesTracking(string $method): bool
    {
        return $method === self::COURIER;
    }

    public static function label(string $method): string
    {
        return [
            self::COURIER => 'ส่งพัสดุ',
            self::IN_PERSON => 'รับด้วยตนเอง',
            self::TRANSFER => 'โอนเงิน',
            self::OTHER => 'อื่นๆ',
        ][$method] ?? $method;
    }

    public const NOTE_MAX = 500;
}
