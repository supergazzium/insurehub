<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The two campaign shapes, from spec §01.
 *
 * Kept as constants rather than enums to match the house style (see
 * SupportCaseStatus, PolicyStatus) and so the values are directly comparable
 * to the varchar columns without casting.
 *
 * The premium metric reads `policies.total_premium_paid` — documented in
 * PremiumDue::due() as the authoritative gross (net + VAT + อากรแสตมป์, with
 * the อากร already baked in), which is exactly the spec's
 * "เบี้ยรวมภาษีและอากร". Never re-add tax. See
 * docs/campaign-field-mapping.md §2.
 */
final class CampaignMetric
{
    /** นับจำนวนเคส — one qualifying policy = 1. Target is an integer ≥ 1. */
    public const CASES = 'cases';

    /** เบี้ยรวมภาษีและอากร — gross premium incl. VAT + duty, in satang. */
    public const PREMIUM = 'premium';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::CASES, self::PREMIUM];
    }

    public static function label(string $metric): string
    {
        return [
            self::CASES => 'จำนวนเคส',
            self::PREMIUM => 'เบี้ยรวมภาษีและอากร',
        ][$metric] ?? $metric;
    }

    /** Unit suffix for display — "เคส" vs "บาท". */
    public static function unit(string $metric): string
    {
        return $metric === self::PREMIUM ? 'บาท' : 'เคส';
    }
}
