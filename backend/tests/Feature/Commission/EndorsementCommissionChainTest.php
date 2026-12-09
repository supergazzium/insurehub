<?php

declare(strict_types=1);

namespace Tests\Feature\Commission;

use App\Models\CommissionLedger;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Services\Commission\MgmCommissionEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Commission\Concerns\BuildsPayoutScenario;
use Tests\Feature\Policy\Concerns\BuildsPolicyFixtures;
use Tests\TestCase;

/**
 * A สลักหลัง (เพิ่ม/ลดเบี้ย) commission must flow the SAME way a normal sale
 * does — to the seller (direct) AND the upline (referral + management
 * differential) — but on the endorsement's signed net: เพิ่มเบี้ย pays the
 * whole chain, ลดเบี้ย/refund claws it back from the whole chain.
 */
class EndorsementCommissionChainTest extends TestCase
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

    private function endorsementLedgers(Policy $p): \Illuminate\Support\Collection
    {
        return CommissionLedger::query()
            ->where('policy_id', $p->id)
            ->where('payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
            ->get();
    }

    public function test_increase_pays_seller_and_upline_decrease_claws_both_back(): void
    {
        // Upline Lv5 over a seller Lv1 — the mgmt grid gives the upline a
        // differential, and TIER_FULL gives the upline a 1% referral fee.
        $upline = $this->payoutAgent(5);
        $seller = $this->payoutAgent(1, $upline);

        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id,
            'product_id' => $this->mgmProduct->id,
            'net_premium' => 10000,
            'comm_hub_to_agent_rate' => 0.10,
            'status' => 'active',
        ]);

        // ── เพิ่มเบี้ย net 1000 ─────────────────────────────────────────────
        $payment = PolicyPayment::create([
            'policy_id' => $policy->id, 'payment_date' => now()->toDateString(),
            'amount' => 1070, 'net_amount' => 1000, 'adjustment_kind' => PolicyPayment::ADJ_ENDORSEMENT,
            'method' => 'transfer',
        ]);
        app(MgmCommissionEngine::class)->accrueEndorsementDelta($policy->fresh(), $payment, 1000);

        $rows = $this->endorsementLedgers($policy);
        $byAgent = $rows->groupBy('beneficiary_agent_id');

        $this->assertTrue($byAgent->has($seller->id), 'seller (direct) gets an endorsement commission');
        $this->assertTrue($byAgent->has($upline->id), 'upline gets an endorsement commission (referral/differential)');

        // Every amount is positive on an increase, and each beneficiary's total
        // is base(1000) × their rate.
        foreach ($rows as $r) {
            $this->assertGreaterThan(0, (float) $r->amount, 'เพิ่มเบี้ย → commission is positive');
            $this->assertSame(1000.0, (float) $r->base_premium);
        }
        // Seller's own rate includes the hub→agent rate (0.10) + L1 mgmt fee (0).
        $sellerAmt = (float) $byAgent[$seller->id]->sum('amount');
        $this->assertEqualsWithDelta(100.0, $sellerAmt, 0.01, 'seller 1000 × 0.10 = 100');

        // ── ลดเบี้ย net −500 → every chain member is clawed back (negative) ──
        $refund = PolicyPayment::create([
            'policy_id' => $policy->id, 'payment_date' => now()->toDateString(),
            'amount' => -535, 'net_amount' => -500, 'adjustment_kind' => PolicyPayment::ADJ_ENDORSEMENT,
            'method' => 'transfer',
        ]);
        app(MgmCommissionEngine::class)->accrueEndorsementDelta($policy->fresh(), $refund, -500);

        $refundRows = CommissionLedger::query()
            ->where('policy_payment_id', $refund->id)
            ->where('payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
            ->get();
        $this->assertTrue($refundRows->count() >= 2, 'refund claws back from seller + upline');
        foreach ($refundRows as $r) {
            $this->assertLessThan(0, (float) $r->amount, 'ลดเบี้ย/refund → commission is negative (หักคืน)');
        }
    }

    public function test_is_idempotent_per_payment(): void
    {
        $upline = $this->payoutAgent(5);
        $seller = $this->payoutAgent(1, $upline);
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'net_premium' => 10000, 'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);
        $payment = PolicyPayment::create([
            'policy_id' => $policy->id, 'payment_date' => now()->toDateString(),
            'amount' => 1070, 'net_amount' => 1000, 'adjustment_kind' => PolicyPayment::ADJ_ENDORSEMENT, 'method' => 'transfer',
        ]);

        $engine = app(MgmCommissionEngine::class);
        $engine->accrueEndorsementDelta($policy->fresh(), $payment, 1000);
        $first = $this->endorsementLedgers($policy)->count();
        $engine->accrueEndorsementDelta($policy->fresh(), $payment, 1000);
        $this->assertSame($first, $this->endorsementLedgers($policy)->count(), 'replay does not duplicate rows');
    }
}
