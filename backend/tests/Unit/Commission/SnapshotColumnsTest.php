<?php

declare(strict_types=1);

namespace Tests\Unit\Commission;

use App\Services\Commission\CommissionPayoutService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit coverage for CommissionPayoutService::snapshotColumns() — the PDF
 * premium / rate / note columns.
 *
 * Regression guards for the payout-PDF report bugs:
 *  - base line printed main_premium (gross, stamp-inclusive) as เบี้ยสุทธิ and
 *    back-solved a wrong rate (8000 → 11.17% instead of net 7446.64 → 12%);
 *  - endorsement rows showed เบี้ยสุทธิ == เบี้ยทั้งหมด (no gross) and had no
 *    note to tell them apart from the base row of the same policy_no.
 */
class SnapshotColumnsTest extends TestCase
{
    /** @return array<string,mixed> */
    private function snapshot(object $row, array $amt, string $lineType): array
    {
        $svc = new CommissionPayoutService();
        $m = new ReflectionMethod($svc, 'snapshotColumns');
        $m->setAccessible(true);

        return $m->invoke($svc, $row, $amt, $lineType);
    }

    private function row(array $attrs): object
    {
        return (object) array_merge([
            'net_premium' => null, 'main_premium' => null, 'total_premium_paid' => null, 'annual_premium' => null,
            'ledger_base_premium' => null, 'ledger_rate_applied' => null, 'endorsement_gross' => null,
            'rider_rate_ag' => null, 'discount_amount' => 0, 'credit_card_fee' => 0,
            'customer_name' => 'QA', 'rider_names' => null,
        ], $attrs);
    }

    public function test_base_line_uses_true_net_premium_and_derives_the_business_rate(): void
    {
        // Policy 21903: net 7446.64 + vat 523.36 + อากร 30 = main/total 8000.
        // commission 893.60 ⇒ rate must be 12% off the NET, not 11.17% off 8000.
        $out = $this->snapshot(
            $this->row(['net_premium' => 7446.64, 'main_premium' => 8000, 'total_premium_paid' => 8000]),
            ['main' => 893.60, 'rider' => 0],
            'base',
        );

        $this->assertSame(7446.64, $out['snapshot_net_premium']);
        $this->assertSame(8000.0, $out['snapshot_total_premium']);
        $this->assertSame(0.12, $out['snapshot_main_rate']);
        $this->assertNull($out['snapshot_note']);
    }

    public function test_base_line_falls_back_to_main_premium_when_net_is_missing(): void
    {
        // Legacy row without net_premium — behave as before (main is the net).
        $out = $this->snapshot(
            $this->row(['net_premium' => null, 'main_premium' => 10000, 'total_premium_paid' => 10000]),
            ['main' => 3000, 'rider' => 0],
            'base',
        );

        $this->assertSame(10000.0, $out['snapshot_net_premium']);
        $this->assertSame(0.3, $out['snapshot_main_rate']);
    }

    public function test_endorsement_line_shows_gross_greater_than_net_and_tags_the_note(): void
    {
        // +12,000 สลักหลัง: net 12000 (ledger base), gross 12048 (net + อากร 48).
        $out = $this->snapshot(
            $this->row(['ledger_base_premium' => 12000, 'ledger_rate_applied' => 0.30, 'endorsement_gross' => 12048]),
            ['main' => 3600, 'rider' => 0],
            'endorsement',
        );

        $this->assertSame(12000.0, $out['snapshot_net_premium']);
        $this->assertSame(12048.0, $out['snapshot_total_premium']);
        $this->assertLessThan($out['snapshot_total_premium'], $out['snapshot_net_premium']);
        $this->assertSame(0.3, $out['snapshot_main_rate']);
        $this->assertSame('ค่าเบี้ยสลักหลัง', $out['snapshot_note']);
    }

    public function test_negative_endorsement_keeps_net_not_exceeding_total_in_magnitude(): void
    {
        // ลดเบี้ย clawback: net −6000, gross −6024. abs(net) < abs(total).
        $out = $this->snapshot(
            $this->row(['ledger_base_premium' => -6000, 'ledger_rate_applied' => 0.30, 'endorsement_gross' => -6024]),
            ['main' => -1800, 'rider' => 0],
            'endorsement',
        );

        $this->assertSame(-6000.0, $out['snapshot_net_premium']);
        $this->assertSame(-6024.0, $out['snapshot_total_premium']);
        $this->assertLessThanOrEqual(abs($out['snapshot_total_premium']), abs($out['snapshot_net_premium']));
        $this->assertSame('ค่าเบี้ยสลักหลัง', $out['snapshot_note']);
    }

    public function test_endorsement_falls_back_to_net_when_no_gross_is_linked(): void
    {
        // No endorsement payment gross on the ledger — net == total (no worse
        // than before), and still tagged.
        $out = $this->snapshot(
            $this->row(['ledger_base_premium' => 5000, 'ledger_rate_applied' => 0.30, 'endorsement_gross' => null]),
            ['main' => 1500, 'rider' => 0],
            'endorsement',
        );

        $this->assertSame(5000.0, $out['snapshot_net_premium']);
        $this->assertSame(5000.0, $out['snapshot_total_premium']);
        $this->assertSame('ค่าเบี้ยสลักหลัง', $out['snapshot_note']);
    }

    public function test_non_endorsement_ledger_line_is_not_tagged(): void
    {
        // override / referral ledger lines carry a ledger base but no note.
        $out = $this->snapshot(
            $this->row(['ledger_base_premium' => 7446.64, 'ledger_rate_applied' => 0.01, 'endorsement_gross' => null]),
            ['main' => 74.47, 'rider' => 0],
            'referral',
        );

        $this->assertSame(7446.64, $out['snapshot_net_premium']);
        $this->assertSame(0.01, $out['snapshot_main_rate']);
        $this->assertNull($out['snapshot_note']);
    }
}
