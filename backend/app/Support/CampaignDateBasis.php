<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which policy date decides whether a job falls inside the campaign window.
 * Spec §01: a single radio — "วันที่แจ้งงาน" or "วันที่เริ่มคุ้มครอง".
 *
 * SUBMITTED maps to `policies.create_date` — the application date (วันที่สมัคร)
 * in this system. It is the field the policy page labels วันที่สมัคร, next to
 * วันเริ่มคุ้มครอง, and the only policy date the application wizard writes.
 *
 * The legacy `policies.app_date` column (carried over from the Access import)
 * is NOT used here.
 *
 * See docs/campaign-field-mapping.md §1.1.
 */
final class CampaignDateBasis
{
    /** วันที่แจ้งงาน → policies.create_date */
    public const SUBMITTED = 'submitted';

    /** วันที่เริ่มคุ้มครอง → policies.effective_date */
    public const COVERAGE = 'coverage';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::SUBMITTED, self::COVERAGE];
    }

    /**
     * The policies column this basis reads. Centralised so the qualification
     * engine, the admin report and any export all agree.
     */
    public static function column(string $basis): string
    {
        return $basis === self::COVERAGE ? 'effective_date' : 'create_date';
    }

    public static function label(string $basis): string
    {
        return [
            self::SUBMITTED => 'วันที่แจ้งงาน',
            self::COVERAGE => 'วันที่เริ่มคุ้มครอง',
        ][$basis] ?? $basis;
    }
}
