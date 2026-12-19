<?php

declare(strict_types=1);

namespace Tests\Unit\Commission;

use App\Services\Commission\CommissionPayoutService as S;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for CommissionPayoutService::payeeAmounts() — the per-payee
 * gross/vat/wht/net breakdown.
 *
 * Regression guard for: WHT (3%) must be computed on the GROSS commission, with
 * any deduction (commission kept at source / clawback) removed from the net
 * transfer AFTER tax. The old code computed WHT on (gross − deduction), so the
 * portion an agent kept at source escaped WHT ("missing 3%").
 */
class PayeeAmountsTest extends TestCase
{
    public function test_wht_is_on_the_gross_not_on_gross_minus_deduction(): void
    {
        // Policy 21904: gross 5585.04, agent keeps the NET (5417.49) at source.
        // WHT is 3% of the GROSS (167.55); net transfer reconciles to 0.
        $m = S::payeeAmounts(5585.04, 5417.49, '1');
        $this->assertSame(5585.04, $m['taxable']);
        $this->assertSame(167.55, $m['wht']);
        $this->assertSame(0.0, $m['net']);
    }

    public function test_no_deduction_nets_gross_minus_wht(): void
    {
        $m = S::payeeAmounts(5585.04, 0, '1');
        $this->assertSame(167.55, $m['wht']);
        $this->assertSame(5417.49, $m['net']); // 5585.04 − 167.55
    }

    public function test_vat_exclude_keeps_vat_on_gross(): void
    {
        // vat_type '2' — VAT added on top of the gross; WHT on the gross.
        $m = S::payeeAmounts(1000, 0, '2');
        $this->assertSame(1000.0, $m['taxable']);
        $this->assertSame(70.0, $m['vat']);
        $this->assertSame(30.0, $m['wht']);
        $this->assertSame(1040.0, $m['net']); // 1000 + 70 − 30
    }

    public function test_vat_include_carves_vat_out_of_gross(): void
    {
        // vat_type '3' — gross already includes VAT; WHT on the VAT-exclusive base.
        $m = S::payeeAmounts(1070, 0, '3');
        $this->assertSame(1000.0, $m['taxable']);
        $this->assertSame(70.0, $m['vat']);
        $this->assertSame(30.0, $m['wht']);
        $this->assertSame(1040.0, $m['net']); // total 1070 − wht 30
    }

    public function test_deduction_after_tax_can_drive_net_negative_on_a_clawback(): void
    {
        // Clawback larger than the net: net goes negative (owed back), WHT still
        // computed on the gross entitlement.
        $m = S::payeeAmounts(2000, 500, '1');
        $this->assertSame(60.0, $m['wht']);           // 2000 × 3%
        $this->assertSame(1440.0, $m['net']);         // 2000 − 60 − 500
    }
}
