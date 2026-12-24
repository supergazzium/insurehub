<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which policy date decides whether a job falls inside the campaign window.
 * Spec §01: a single radio — "วันที่แจ้งงาน" or "วันที่เริ่มคุ้มครอง".
 *
 * SUBMITTED maps to `policies.create_date` — the date the job entered the
 * system. Proven against the legacy source: `application_code` embeds its own
 * creation date and matches `create_date` on 21,008/21,010 rows (99.99%) vs
 * `app_date` on 56%. `app_date` is a separately keyed business date that runs
 * up to 5 years either side of creation, and the policy wizard writes no value
 * to it at all — a campaign keyed on it would score nothing on new policies.
 *
 * Full evidence: docs/campaign-field-mapping.md §1.1.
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
