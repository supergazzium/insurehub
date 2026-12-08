<?php

declare(strict_types=1);

namespace Tests\Feature\Commission;

use App\Models\Agent;
use App\Models\CommissionLedger;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\RankPromotion;
use App\Services\Commission\MgmCommissionEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Commission\Concerns\BuildsPayoutScenario;
use Tests\Feature\Policy\Concerns\BuildsPolicyFixtures;
use Tests\TestCase;

/**
 * The commission engine must resolve an agent's rank — which drives the
 * management fee / differential — AS OF the policy's application date
 * (create_date / วันที่สมัคร), NOT the agent's current rank. A promotion or
 * demotion that takes effect AFTER the application was made must not change
 * that policy's payout.
 */
class MgmRankAsOfApplicationDateTest extends TestCase
{
    use BuildsPayoutScenario;
    use BuildsPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFixtures();
        $this->seedMgm();
    }

    /** Record an APPROVED promotion that took effect on $promotedAt. */
    private function promote(Agent $agent, int $toLevel, string $promotedAt): void
    {
        RankPromotion::create([
            'agent_id' => $agent->id,
            'from_rank_id' => $agent->rank_id,
            'to_rank_id' => $this->rankId($toLevel),
            'qualifying_rolling_3_month_volume' => 0,
            'qualifying_period_year_month' => Carbon::parse($promotedAt)->format('Y-m'),
            'trigger' => 'manual',
            'status' => 'approved',
            'promoted_at' => $promotedAt,
            'decided_at' => $promotedAt,
        ]);
    }

    private function accrue(Policy $policy): void
    {
        $payment = PolicyPayment::where('policy_id', $policy->id)->firstOrFail();
        app(MgmCommissionEngine::class)->accrueForPayment($payment->fresh());
    }

    private function mgmtDiffRateFor(Policy $policy, Agent $upline): float
    {
        return (float) CommissionLedger::query()
            ->where('policy_id', $policy->id)
            ->where('payout_type', CommissionLedger::TYPE_MANAGEMENT_DIFFERENTIAL)
            ->where('beneficiary_agent_id', $upline->id)
            ->value('mgmt_fee_rate');
    }

    public function test_upline_promotion_BEFORE_application_date_applies_to_the_policy(): void
    {
        // Seller is L1 under an upline who started L1.
        $upline = $this->payoutAgent(1);
        $seller = $this->payoutAgent(1, $upline);

        // Upline promoted to L5 on 2026-01-01 — BEFORE the application.
        $this->promote($upline, 5, '2026-01-01 10:00:00');

        // Application made 2026-06-01 → upline's rank as of then is L5.
        $policy = $this->sellAndPay($seller, policyAttrs: ['create_date' => '2026-06-01']);
        $this->accrue($policy);

        // L5 mgmt fee in TIER_FULL = 0.05 (per CommissionTierSeeder grid).
        $this->assertSame(0.05, $this->mgmtDiffRateFor($policy, $upline),
            'upline promoted before the application date should bill at the promoted (L5) mgmt fee');
    }

    public function test_upline_promotion_AFTER_application_date_does_NOT_apply(): void
    {
        $upline = $this->payoutAgent(1);
        $seller = $this->payoutAgent(1, $upline);

        // Application made 2026-01-01 …
        $policy = $this->sellAndPay($seller, policyAttrs: ['create_date' => '2026-01-01']);

        // … then the upline is promoted to L5 LATER, on 2026-06-01.
        $this->promote($upline, 5, '2026-06-01 10:00:00');

        $this->accrue($policy);

        // As of the application date the upline was still L1 (mgmt fee 0.00),
        // so the later L5 promotion must not inflate this policy's payout.
        $this->assertSame(0.0, $this->mgmtDiffRateFor($policy, $upline),
            'a promotion after the application date must not change this policy');
    }

    public function test_falls_back_to_current_rank_when_no_promotion_history(): void
    {
        // No promotion rows at all (the migrated-data case). The upline's
        // current rank_id is the only signal and must be used.
        $upline = $this->payoutAgent(5);           // current rank L5, no history
        $seller = $this->payoutAgent(1, $upline);

        $policy = $this->sellAndPay($seller, policyAttrs: ['create_date' => '2026-06-01']);
        $this->accrue($policy);

        $this->assertSame(0.05, $this->mgmtDiffRateFor($policy, $upline),
            'with no promotion history the current rank_id is the fallback');
    }
}
