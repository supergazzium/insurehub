<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The settled rules for "does this policy count toward this campaign?".
 *
 * This file is the single place those rules live, so the qualification engine,
 * the admin report, the agent card and any export cannot drift apart. The
 * engine itself lands in step 5; these constants and predicates are fixed now
 * because the decisions behind them are made, and writing them down stops the
 * engine from quietly re-deciding.
 *
 * Campaigns are FORWARD-LOOKING. A job counts only when it is filed after the
 * agent pressed เข้าร่วม, and joining requires a published campaign — so no
 * policy that exists today can ever score. Row counts quoted below are about
 * whether a COLUMN is trustworthy going forward, never about impact.
 *
 * Full rationale + evidence: docs/campaign-field-mapping.md
 */
final class CampaignEligibility
{
    /**
     * D10 — product match is MAIN PRODUCT ONLY (settled 2026-12-24).
     *
     * `policies.product_id` is the only test. A rider whose product is in the
     * campaign set does NOT qualify the policy, and rider premium is never
     * counted separately. For a policy that DOES qualify the counted amount is
     * the policy gross, which already includes rider premium — intentional:
     * "งานเดียวนับเบี้ยรวมครั้งเดียว". Apportioning the gross per rider is
     * not described in the spec and is not done.
     */
    public const MATCH_RIDER_PRODUCTS = false;

    /**
     * D11 — installment (ผ่อน) policies never count (settled 2026-12-24).
     * Only a full annual payment qualifies.
     */
    public const ALLOW_INSTALLMENTS = false;

    /**
     * Payment states from PolicyPaymentService::paymentStatus() that satisfy
     * "ชำระแล้ว" (D3 + decision 6).
     *
     *  paid           — outstanding within the ±฿1.00 tolerance
     *  overpaid       — customer paid more than due; still fully paid
     *  legacy_settled — legacy import with zero payment rows. Included purely
     *                   so the engine doesn't choke on the status; no legacy
     *                   policy can pass the join gate anyway.
     *
     * Explicitly NOT here: `partial` (the state 04_AI_Implementation.md step 3
     * warns about — "ห้ามตีความว่ายอดรับชำระมากกว่า 0 เท่ากับชำระแล้ว"),
     * `unpaid`, `unknown`.
     */
    public const PAID_STATUSES = ['paid', 'overpaid', 'legacy_settled'];

    /**
     * Policy statuses that disqualify outright (spec §04: "ตัดงานร่าง
     * ถูกปฏิเสธ หรือยกเลิก"). Pre-issue stages are excluded too — nothing has
     * been sold yet.
     */
    public const EXCLUDED_POLICY_STATUSES = [
        'draft',
        'quotation',
        'submitted',
        'cancelled',
        'rejected',
    ];

    /**
     * Reason codes recorded on a non-counting row, so the jobs list
     * (`campaigns.jobs.view`) can explain every exclusion rather than leaving
     * a silent gap.
     */
    public const REASON_PRODUCT_NOT_IN_CAMPAIGN = 'product_not_in_campaign';
    public const REASON_RIDER_ONLY_MATCH = 'rider_only_match';
    public const REASON_INSTALLMENT = 'installment_not_eligible';
    public const REASON_NOT_APPROVED = 'not_approved';
    public const REASON_NOT_PAID = 'not_paid';
    public const REASON_BEFORE_JOIN = 'filed_before_join';
    public const REASON_OUTSIDE_WINDOW = 'outside_campaign_window';
    public const REASON_EXCLUDED_STATUS = 'excluded_policy_status';
    public const REASON_NO_PREMIUM_FIGURE = 'no_premium_figure';

    /**
     * Is this policy on a genuine installment plan?
     *
     * The detection is deliberately NOT `installment_mode` (maintained on 2 of
     * 21,820 rows — unreliable for future policies too) and NOT "has any
     * policy_installments row": 16,990 policies carry a SINGLE-row schedule
     * that represents one annual payment. Only a multi-row schedule is ผ่อน
     * (121 policies in the current book). Off-by-one here would exclude ~78%
     * of everything.
     *
     * @param  int  $installmentRowCount  COUNT(*) of policy_installments for the policy
     */
    public static function isInstallment(int $installmentRowCount): bool
    {
        return $installmentRowCount > 1;
    }

    /** Does this payment status satisfy "ชำระแล้ว"? */
    public static function isPaid(string $paymentStatus): bool
    {
        return in_array($paymentStatus, self::PAID_STATUSES, true);
    }

    /** Is this policy status disqualifying? */
    public static function isExcludedStatus(string $policyStatus): bool
    {
        return in_array($policyStatus, self::EXCLUDED_POLICY_STATUSES, true);
    }

    /**
     * Gross premium in satang for the campaign's premium metric.
     *
     * Resolution order (D2): `total_premium_paid` is documented in
     * PremiumDue::due() as the authoritative gross — net + VAT + อากรแสตมป์,
     * with the อากร already baked in. `annual_premium` is the fallback for a
     * policy saved without a สูตร, where total_premium_paid stays 0. Tax is
     * NEVER re-added on top (TC-10: net 10,000 + 750 → 10,750, not 11,500).
     *
     * Returns 0 when neither figure is usable; the caller records
     * REASON_NO_PREMIUM_FIGURE so the row stays auditable instead of
     * vanishing from the total.
     */
    public static function grossSatang(?float $totalPremiumPaid, ?float $annualPremium): int
    {
        $gross = ($totalPremiumPaid !== null && $totalPremiumPaid > 0.0)
            ? $totalPremiumPaid
            : (float) ($annualPremium ?? 0.0);

        if ($gross <= 0.0) {
            return 0;
        }

        return (int) round($gross * 100);
    }
}
