<?php

namespace Tests\Unit\Policy;

use App\Services\Policy\PremiumDue;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for PremiumDue::due() — the "เบี้ยที่ต้องชำระ" calculation.
 *
 * Regression guard for the bug where a premium-change endorsement was dropped
 * from `due` whenever total_premium_paid was 0 (no สูตร run / legacy row),
 * understating the balance and wrongly flagging the policy as overpaid.
 */
class PremiumDueCalcTest extends TestCase
{
    private function empty(): Collection
    {
        return new Collection();
    }

    /**
     * Build a PolicyInstallment carrying just `amount_due`, WITHOUT booting
     * Eloquent against a DB (a pure unit test has no connection). `due()` only
     * reads `$i->amount_due`, so a no-DB model with that attribute suffices.
     */
    private function installment(float $amountDue): \App\Models\PolicyInstallment
    {
        $m = new \App\Models\PolicyInstallment();
        $m->setRawAttributes(['amount_due' => $amountDue], true);

        return $m;
    }

    public function test_due_is_base_when_no_total_and_no_endorsement(): void
    {
        // main 1000 + compulsory 0, no gross, no endorsement → base.
        $this->assertSame(1000.0, PremiumDue::due(1000, 0, 0, $this->empty(), 0));
    }

    public function test_due_uses_gross_when_total_present(): void
    {
        // total 10000 + endorse 500 → 10500 (> base 9000).
        $this->assertSame(10500.0, PremiumDue::due(9000, 0, 10000, $this->empty(), 500));
    }

    /**
     * Policy 21903 regression: main_premium (8000) ALREADY includes the stamp
     * (net 7446.64 + vat 523.36 + อากร 30 = 8000) and total_premium_paid is the
     * same 8000 gross. due() must NOT re-add the อากร on top — it was returning
     * 8030 (max(8000+30, 8000)), which made the payment field overcharge by 30.
     */
    public function test_due_does_not_readd_stamp_when_total_already_gross(): void
    {
        // main 8000 (stamp-inclusive), total 8000, อากร 30, no endorsement.
        $this->assertSame(8000.0, PremiumDue::due(8000, 0, 8000, $this->empty(), 0, 30));
    }

    /**
     * Policy 21886 shape: main_premium (120000) EXCLUDES the stamp and
     * total_premium_paid (120480) is the gross incl. อากร 480. due() uses the
     * authoritative total — still 120480, no regression from the old max() form.
     */
    public function test_due_uses_total_gross_when_stamp_is_outside_main(): void
    {
        $this->assertSame(120480.0, PremiumDue::due(120000, 0, 120480, $this->empty(), 0, 480));
    }

    public function test_endorsement_counts_even_when_total_premium_paid_is_zero(): void
    {
        // The bug: main 3515, total 0, endorse 4133.
        // Old code → max(3515, 0) = 3515 (endorsement dropped).
        // Fixed    → max(3515, 3515 + 4133) = 7648.
        $this->assertSame(7648.0, PremiumDue::due(3515, 0, 0, $this->empty(), 4133));
    }

    public function test_endorsement_folds_onto_base_when_total_zero_with_compulsory(): void
    {
        // main 1000 + compulsory 500 = base 1500; total 0; endorse 200 → 1700.
        $this->assertSame(1700.0, PremiumDue::due(1000, 500, 0, $this->empty(), 200));
    }

    // The installments-override branch (due = Σ amount_due) is exercised by the
    // DB-backed InstallmentScheduleTest; it needs real PolicyInstallment models
    // (the closure type-hints that class).

    /**
     * F-ENDO-1 — a ปรับเบี้ย endorsement does NOT move main_premium/the schedule
     * (those stay the base figures); its delta is carried in endorsementTotal and
     * added ON TOP of the schedule floor. Base main 3000 (frozen schedule Σ 3000)
     * + endorsement 500 → due 3500.
     */
    public function test_installment_due_adds_endorsement_on_top_of_the_schedule_floor(): void
    {
        $installments = new Collection([
            $this->installment(1000),
            $this->installment(1000),
            $this->installment(1000),
        ]); // Σ = 3000 = base main
        $this->assertSame(3500.0, PremiumDue::due(3000, 0, 0, $installments, 500));
    }

    /**
     * The schedule floor (max(Σ, main)) only RESCUES a frozen/under-sized
     * schedule — it never double-counts the endorsement: here Σ == main == 3000,
     * so the floor is a no-op and due is still main 3000 + endorsement 500 = 3500.
     */
    public function test_installment_due_floor_does_not_double_count(): void
    {
        $installments = new Collection([
            $this->installment(1000),
            $this->installment(1000),
            $this->installment(1000),
        ]); // Σ = 3000 = base main (floor is a no-op)
        $this->assertSame(3500.0, PremiumDue::due(3000, 0, 0, $installments, 500));
    }

    /** No endorsement, schedule == main → installment due is the schedule sum. */
    public function test_installment_due_without_endorsement_is_schedule_sum(): void
    {
        $installments = new Collection([
            $this->installment(1200.50),
            $this->installment(1200.50),
        ]);
        $this->assertSame(2401.0, PremiumDue::due(2401, 0, 0, $installments, 0));
    }
}
