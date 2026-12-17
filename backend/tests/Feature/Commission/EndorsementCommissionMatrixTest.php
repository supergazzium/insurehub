<?php

declare(strict_types=1);

namespace Tests\Feature\Commission;

use App\Models\CommissionLedger;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Services\Commission\CommissionPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Commission\Concerns\BuildsPayoutScenario;
use Tests\Feature\Policy\Concerns\BuildsPolicyFixtures;
use Tests\TestCase;

/**
 * Full test-case matrix for a สลักหลัง (เพิ่ม/ลดเบี้ย) and its commission:
 * the signed payment, the signed commission to BOTH the seller (direct) and the
 * upline (referral), and which payout tab each lands on.
 */
class EndorsementCommissionMatrixTest extends TestCase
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

    /** Record a ปรับเบี้ย endorsement via the controller, return the event id. */
    private function endorse(Policy $p, string $direction, float $net, float $duty = 0, float $vat = 0): array
    {
        $this->actingAsAdmin();
        $res = $this->postJson("/api/v1/policies/{$p->id}/endorsements/premium", [
            'reason' => "TC {$direction}", 'effectiveDate' => now()->toDateString(),
            'direction' => $direction, 'additionalPremium' => $net, 'additionalDutyStamp' => $duty, 'additionalVat' => $vat,
        ])->assertCreated();

        return $res->json('data');
    }

    private function endoPayment(Policy $p): ?PolicyPayment
    {
        return PolicyPayment::query()
            ->where('policy_id', $p->id)->where('adjustment_kind', PolicyPayment::ADJ_ENDORSEMENT)
            ->orderByDesc('id')->first();
    }

    /** Settle an endorsement payment so its commission accrues (Bug 4: endorsement
     *  commission is created only when the สลักหลัง premium is actually collected). */
    private function settleEndo(Policy $p, PolicyPayment $pay): void
    {
        $this->actingAsAdmin();
        $this->postJson("/api/v1/policies/{$p->id}/payments/{$pay->id}/settle", [
            'settledDate' => now()->toDateString(), 'method' => 'transfer',
        ])->assertOk();
    }

    private function endoCommission(Policy $p, int $agentId): float
    {
        return (float) CommissionLedger::query()
            ->where('policy_id', $p->id)->where('payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
            ->where('beneficiary_agent_id', $agentId)->sum('amount');
    }

    public function test_increase_adds_signed_payment_plus_commission_to_seller_and_upline(): void
    {
        // Lv5 upline over a Lv1 seller: TIER_FULL referral 1% to the upline; the
        // upline's mgmt fee also drives a differential. Seller hub→agent = 10%.
        $upline = $this->payoutAgent(5);
        $seller = $this->payoutAgent(1, $upline);
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'net_premium' => 20000, 'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);

        // เพิ่มเบี้ย net 2000 (+10 duty +140 vat → +2150 total).
        $this->endorse($policy, 'increase', 2000, 10, 140);

        // Payment: signed + pending.
        $pay = $this->endoPayment($policy);
        $this->assertNotNull($pay);
        $this->assertSame(2150.0, (float) $pay->amount, 'เพิ่มเบี้ย → +total collected');
        $this->assertSame(2000.0, (float) $pay->net_amount);
        $this->assertNull($pay->settled_at, 'starts pending (รอเก็บ)');

        // Commission accrues only once the สลักหลัง is collected (Bug 4). Settle it.
        $this->settleEndo($policy, $pay);

        // Commission: seller (direct) positive = 2000 × 0.10.
        $this->assertEqualsWithDelta(200.0, $this->endoCommission($policy, $seller->id), 0.01,
            'seller endorsement commission = net × hub→agent rate');
        // Upline gets a positive endorsement commission (referral + differential).
        $this->assertGreaterThan(0, $this->endoCommission($policy, $upline->id),
            'upline also earns on an increase');
    }

    public function test_decrease_subtracts_signed_payment_and_claws_commission_from_both(): void
    {
        $upline = $this->payoutAgent(5);
        $seller = $this->payoutAgent(1, $upline);
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'net_premium' => 20000, 'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);

        // ลดเบี้ย net 1000 (+70 vat) → refund.
        $this->endorse($policy, 'decrease', 1000, 0, 70);

        $pay = $this->endoPayment($policy);
        $this->assertSame(-1070.0, (float) $pay->amount, 'ลดเบี้ย → negative payment (คืนลูกค้า)');
        $this->assertNull($pay->settled_at, 'starts pending (รอคืน)');

        // The clawback accrues once the refund สลักหลัง is settled (Bug 4).
        $this->settleEndo($policy, $pay);

        $this->assertEqualsWithDelta(-100.0, $this->endoCommission($policy, $seller->id), 0.01,
            'seller commission clawed back −1000 × 0.10');
        $this->assertLessThan(0, $this->endoCommission($policy, $upline->id),
            'upline commission clawed back too');
    }

    public function test_seller_endorsement_shows_on_direct_tab_upline_on_referral(): void
    {
        $upline = $this->payoutAgent(5);
        $seller = $this->payoutAgent(1, $upline);
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'net_premium' => 20000, 'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);
        $this->endorse($policy, 'increase', 2000);
        // Commission is only payable once the สลักหลัง is collected, so settle it
        // before asserting tab placement (routing only matters when it's on the list).
        $pay = $this->endoPayment($policy);
        $this->postJson("/api/v1/policies/{$policy->id}/payments/{$pay->id}/settle", [
            'settledDate' => now()->toDateString(), 'method' => 'transfer',
        ])->assertOk();

        $service = app(CommissionPayoutService::class);
        $tid = (int) $this->tenant->id;

        $sellerDirect = $service->agentDetail($tid, (int) $seller->id, null, null, CommissionPayoutService::KIND_DIRECT);
        $sellerReferral = $service->agentDetail($tid, (int) $seller->id, null, null, CommissionPayoutService::KIND_REFERRAL);
        $uplineReferral = $service->agentDetail($tid, (int) $upline->id, null, null, CommissionPayoutService::KIND_REFERRAL);
        $uplineDirect = $service->agentDetail($tid, (int) $upline->id, null, null, CommissionPayoutService::KIND_DIRECT);

        $hasEndo = fn (array $d) => collect($d['items'] ?? [])->contains(fn ($i) => ($i['lineType'] ?? '') === 'endorsement');

        $this->assertTrue($hasEndo($sellerDirect), "seller's endorsement commission is on the DIRECT tab (ค่าคอมขายเอง)");
        $this->assertFalse($hasEndo($sellerReferral), "seller's endorsement is NOT on the referral tab");
        $this->assertTrue($hasEndo($uplineReferral), "upline's endorsement commission is on the REFERRAL tab (ค่าแนะนำ/ทีม)");
        $this->assertFalse($hasEndo($uplineDirect), "upline's endorsement is NOT on the direct tab");
    }

    public function test_void_reverses_payment_and_commission_for_the_whole_chain(): void
    {
        $upline = $this->payoutAgent(5);
        $seller = $this->payoutAgent(1, $upline);
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'net_premium' => 20000, 'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);
        $ev = $this->endorse($policy, 'increase', 2000);

        // Settle so the endorsement commission actually accrues (Bug 4), THEN void.
        $this->settleEndo($policy, $this->endoPayment($policy));
        $this->assertGreaterThan(0, CommissionLedger::query()
            ->where('policy_id', $policy->id)->where('payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
            ->where('status', '!=', CommissionLedger::STATUS_REVERSED)->count());

        $this->postJson("/api/v1/policies/{$policy->id}/endorsements/{$ev['id']}/void", ['reason' => 'ยกเลิก'])->assertOk();

        $liveComm = CommissionLedger::query()
            ->where('policy_id', $policy->id)->where('payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)->count();
        $livePay = PolicyPayment::query()
            ->where('policy_id', $policy->id)->where('adjustment_kind', PolicyPayment::ADJ_ENDORSEMENT)
            ->whereNull('voided_at')->count();
        $this->assertSame(0, $liveComm, 'void removes the whole-chain endorsement commission');
        $this->assertSame(0, $livePay, 'void reverses the endorsement payment');
    }

    public function test_endorsement_commission_is_held_off_payout_until_the_payment_is_settled(): void
    {
        $upline = $this->payoutAgent(5);
        $seller = $this->payoutAgent(1, $upline);
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'net_premium' => 20000, 'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);
        $this->endorse($policy, 'increase', 2000);

        $service = app(CommissionPayoutService::class);
        $tid = (int) $this->tenant->id;
        $hasEndo = fn (int $agentId, string $kind) => collect(
            $service->agentDetail($tid, $agentId, null, null, $kind)['items'] ?? []
        )->contains(fn ($i) => ($i['lineType'] ?? '') === 'endorsement');

        // Pending payment → NOT yet payable (invisible on the payout list).
        $this->assertFalse($hasEndo((int) $seller->id, CommissionPayoutService::KIND_DIRECT),
            'before settle: seller endorsement commission is NOT on the payout');
        $this->assertFalse($hasEndo((int) $upline->id, CommissionPayoutService::KIND_REFERRAL),
            'before settle: upline endorsement commission is NOT on the payout');

        // Record the collection → now it appears.
        $pay = $this->endoPayment($policy);
        $this->postJson("/api/v1/policies/{$policy->id}/payments/{$pay->id}/settle", [
            'settledDate' => now()->toDateString(), 'method' => 'transfer',
        ])->assertOk();

        $this->assertTrue($hasEndo((int) $seller->id, CommissionPayoutService::KIND_DIRECT),
            'after settle: seller endorsement commission appears on ค่าคอมขายเอง');
        $this->assertTrue($hasEndo((int) $upline->id, CommissionPayoutService::KIND_REFERRAL),
            'after settle: upline endorsement commission appears on ค่าแนะนำ/ทีม');
    }

    public function test_endorsement_moves_the_policy_premium_summary(): void
    {
        $seller = $this->payoutAgent(1);
        // duty_stamp 0: this test is about how an endorsement moves the premium
        // SUMMARY (due/paid/outstanding), not tax. PremiumDue includes อากร in the
        // bill (Bug 3), so the fixture's default ฿45 duty would otherwise skew the
        // round baseline — zero it here to keep the summary math about the งวด only.
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'main_premium' => 10000, 'total_premium_paid' => 10000, 'net_premium' => 10000,
            'duty_stamp' => 0, 'vat' => 0,
            'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);

        // Collect the base premium first so the baseline is fully paid.
        $this->actingAsAdmin();
        $this->postJson("/api/v1/policies/{$policy->id}/payments", [
            'payMode' => 'full', 'payee' => 'insurehub',
            'payments' => [['paymentDate' => now()->toDateString(), 'amount' => 10000, 'method' => 'transfer']],
        ])->assertCreated();

        $due0 = \App\Services\Policy\PremiumDue::forPolicy($policy->fresh());
        $this->assertEqualsWithDelta(10000.0, $due0['due'], 0.01);
        $this->assertEqualsWithDelta(10000.0, $due0['paid'], 0.01);
        $this->assertEqualsWithDelta(0.0, $due0['outstanding'], 0.01, 'baseline is fully paid');

        // เพิ่มเบี้ย net 1000 (+70 vat → +1070) → due AND outstanding rise by 1070;
        // paid unchanged (endorsement payment still pending).
        $this->endorse($policy, 'increase', 1000, 0, 70);
        $due1 = \App\Services\Policy\PremiumDue::forPolicy($policy->fresh());
        $this->assertEqualsWithDelta(11070.0, $due1['due'], 0.01, 'เพิ่มเบี้ย raises due');
        $this->assertEqualsWithDelta(10000.0, $due1['paid'], 0.01, 'paid unchanged while endorsement is pending');
        $this->assertEqualsWithDelta(1070.0, $due1['outstanding'], 0.01, 'the uncollected endorsement is outstanding');

        // Settle the endorsement collection → paid catches up, outstanding clears.
        $pay = $this->endoPayment($policy);
        $this->postJson("/api/v1/policies/{$policy->id}/payments/{$pay->id}/settle", [
            'settledDate' => now()->toDateString(), 'method' => 'transfer',
        ])->assertOk();
        $due2 = \App\Services\Policy\PremiumDue::forPolicy($policy->fresh());
        $this->assertEqualsWithDelta(11070.0, $due2['paid'], 0.01, 'after settle: paid includes the collected endorsement');
        $this->assertEqualsWithDelta(0.0, $due2['outstanding'], 0.01, 'settled → nothing outstanding');

        // ลดเบี้ย net 500 (+35 vat → −535 refund) → due drops; the refund owed
        // back to the customer shows as negative outstanding until paid.
        $this->endorse($policy, 'decrease', 500, 0, 35);
        $due3 = \App\Services\Policy\PremiumDue::forPolicy($policy->fresh());
        $this->assertEqualsWithDelta(10535.0, $due3['due'], 0.01, 'ลดเบี้ย lowers due');
        $this->assertEqualsWithDelta(-535.0, $due3['outstanding'], 0.01, 'the un-refunded amount is owed back (negative outstanding)');
    }

    /**
     * An endorsement affects BOTH the direct (seller) and the mgm (referral +
     * differential) streams — and every relevant row is created even at a 0 rate
     * (฿0), so each upline sees the endorsement reflected ("computed, nothing
     * owed") instead of an absent row. Chain: Lv5 top → Lv5 mid → Lv1 seller. The
     * mid Lv5 upline sets max-passed to the Lv5 mgmt fee, so the top Lv5's
     * differential is max(0, fee − fee) = 0 — that ฿0 diff row must still exist.
     */
    public function test_endorsement_creates_referral_and_all_mgm_diff_rows_even_at_zero(): void
    {
        $top = $this->payoutAgent(5);
        $mid = $this->payoutAgent(5, $top);
        $seller = $this->payoutAgent(1, $mid);
        $policy = $this->makePolicy([
            'writing_agent_id' => $seller->id, 'product_id' => $this->mgmProduct->id,
            'net_premium' => 20000, 'comm_hub_to_agent_rate' => 0.10, 'status' => 'active',
        ]);

        $this->endorse($policy, 'increase', 2000, 10, 140);

        // Endorsement commission accrues on settle (Bug 4) — collect it first.
        $this->settleEndo($policy, $this->endoPayment($policy));

        $rows = CommissionLedger::query()
            ->where('policy_id', $policy->id)
            ->where('payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
            ->get();

        // Seller (direct) row exists and is positive.
        $sellerRow = $rows->firstWhere('beneficiary_agent_id', $seller->id);
        $this->assertNotNull($sellerRow, 'seller direct endorsement row exists');
        $this->assertGreaterThan(0, (float) $sellerRow->amount);

        // The direct-vs-mgm split is already handled by source==beneficiary on the
        // seller row; the mgm rows (referral + diff) go to the uplines.
        $midRows = $rows->where('beneficiary_agent_id', $mid->id);
        $topRows = $rows->where('beneficiary_agent_id', $top->id);
        $this->assertTrue($midRows->isNotEmpty(), 'mid upline receives mgm endorsement rows (referral + diff)');
        $this->assertTrue($topRows->isNotEmpty(), 'top upline receives an mgm endorsement row');

        // The ฿0 differential for the top Lv5 (diff = fee − fee = 0) must EXIST,
        // not be skipped — the whole point of this change.
        $topDiffZero = $topRows->first(fn ($r) => abs((float) $r->amount) < 0.005);
        $this->assertNotNull($topDiffZero,
            'the top upline\'s ฿0 differential row is created (shown as 0, not omitted)');
    }
}
