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
     * F-ENDO-1 — installment due is floored at (main + compulsory) so an
     * endorsement on an ALREADY-BILLED (frozen) schedule is still collected.
     * Here Σ amount_due = 3000 (frozen) but main rose to 3500 via a +500
     * endorsement → due = 3500, not the stale 3000.
     */
    public function test_installment_due_floors_at_main_when_schedule_frozen(): void
    {
        $installments = new Collection([
            $this->installment(1000),
            $this->installment(1000),
            $this->installment(1000),
        ]);
        $this->assertSame(3500.0, PremiumDue::due(3500, 0, 0, $installments, 500));
    }

    /**
     * Unbilled schedule already reflects the endorsement (Σ amount_due == main),
     * so the floor is a no-op and there is NO double-count: schedule 3500 +
     * endorsementTotal 500 would be the bug; correct result is 3500.
     */
    public function test_installment_due_no_double_count_when_schedule_rebuilt(): void
    {
        $installments = new Collection([
            $this->installment(1166.67),
            $this->installment(1166.67),
            $this->installment(1166.66),
        ]); // Σ = 3500, same as main (endorsement already in the rebuilt schedule)
        $this->assertSame(3500.0, PremiumDue::due(3500, 0, 0, $installments, 500));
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
