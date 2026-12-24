<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The two campaign shapes and the two date bases, from spec §01.
 *
 * Kept as constants rather than enums to match the house style (see
 * SupportCaseStatus, PolicyStatus) and so the values are directly comparable
 * to the varchar columns without casting.
 *
 * Column mapping for DATE_BASIS lives in docs/campaign-field-mapping.md:
 *   SUBMITTED → policies.create_date   (NOT app_date — that is an APPROVAL
 *                                       date; app_date == approved_date on
 *                                       21,013 of 21,014 rows)
 *   COVERAGE  → policies.effective_date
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
