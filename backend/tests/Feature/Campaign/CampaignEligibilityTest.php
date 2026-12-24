<?php

declare(strict_types=1);

namespace Tests\Feature\Campaign;

use App\Support\CampaignEligibility;
use Tests\TestCase;

/**
 * Locks the settled qualification rules (docs/campaign-field-mapping.md §10)
 * so the step-5 engine cannot quietly re-decide them.
 *
 * These are pure-function tests — no database. The engine's integration
 * behaviour (TC-05..TC-18) is step 5.
 */
class CampaignEligibilityTest extends TestCase
{
    /** D10 — riders never qualify a policy. */
    public function test_rider_products_do_not_qualify_a_policy(): void
    {
        $this->assertFalse(CampaignEligibility::MATCH_RIDER_PRODUCTS);
    }

    /** D11 — ผ่อน never counts. */
    public function test_installments_are_not_eligible(): void
    {
        $this->assertFalse(CampaignEligibility::ALLOW_INSTALLMENTS);
    }

    /**
     * The off-by-one that matters most: a SINGLE-row schedule is one annual
     * payment (16,990 policies in the current book), not ผ่อน. Only a
     * multi-row schedule is ผ่อน (121). Treating ">= 1" as installment would
     * exclude ~78% of everything.
     */
    public function test_only_a_multi_row_schedule_counts_as_an_installment(): void
    {
        $this->assertFalse(CampaignEligibility::isInstallment(0), 'no schedule is not ผ่อน');
        $this->assertFalse(CampaignEligibility::isInstallment(1), 'a single annual payment is NOT ผ่อน');
        $this->assertTrue(CampaignEligibility::isInstallment(2));
        $this->assertTrue(CampaignEligibility::isInstallment(12));
    }

    /** D3 + decision 6 — which payment states satisfy "ชำระแล้ว". */
    public function test_paid_statuses(): void
    {
        $this->assertTrue(CampaignEligibility::isPaid('paid'));
        $this->assertTrue(CampaignEligibility::isPaid('overpaid'));
        $this->assertTrue(CampaignEligibility::isPaid('legacy_settled'));

        // The one 04_AI_Implementation.md step 3 explicitly warns about.
        $this->assertFalse(CampaignEligibility::isPaid('partial'));
        $this->assertFalse(CampaignEligibility::isPaid('unpaid'));
        $this->assertFalse(CampaignEligibility::isPaid('unknown'));
    }

    public function test_excluded_policy_statuses(): void
    {
        foreach (['draft', 'quotation', 'submitted', 'cancelled', 'rejected'] as $status) {
            $this->assertTrue(CampaignEligibility::isExcludedStatus($status), $status.' must be excluded');
        }
        foreach (['approved', 'issued', 'active', 'expired'] as $status) {
            $this->assertFalse(CampaignEligibility::isExcludedStatus($status), $status.' must be allowed');
        }
    }

    /** TC-10 — gross already includes VAT + duty; never re-add tax. */
    public function test_gross_satang_uses_total_premium_paid_and_never_re_adds_tax(): void
    {
        // net 10,000 + tax/duty 750 → total_premium_paid 10,750.
        $this->assertSame(1_075_000, CampaignEligibility::grossSatang(10750.00, 10750.00));

        // total_premium_paid wins over a divergent annual_premium.
        $this->assertSame(
            288_963_800,
            CampaignEligibility::grossSatang(2889638.00, 4078666.00),
            'total_premium_paid is the authoritative gross',
        );
    }

    public function test_gross_satang_falls_back_to_annual_premium(): void
    {
        // A policy saved without a สูตร leaves total_premium_paid at 0.
        $this->assertSame(5_000_000, CampaignEligibility::grossSatang(0.0, 50000.00));
        $this->assertSame(5_000_000, CampaignEligibility::grossSatang(null, 50000.00));
    }

    /** Decision 5 — no usable figure yields 0, flagged, not dropped. */
    public function test_gross_satang_returns_zero_when_no_figure_is_usable(): void
    {
        $this->assertSame(0, CampaignEligibility::grossSatang(null, null));
        $this->assertSame(0, CampaignEligibility::grossSatang(0.0, 0.0));
        $this->assertSame('no_premium_figure', CampaignEligibility::REASON_NO_PREMIUM_FIGURE);
    }

    /** Satang rounding must not drift on a .005 boundary. */
    public function test_gross_satang_rounds_to_whole_satang(): void
    {
        $this->assertSame(1_075_013, CampaignEligibility::grossSatang(10750.125, null));
        $this->assertSame(1, CampaignEligibility::grossSatang(0.01, null), '0.01 บาท = 1 สตางค์');
    }
}
