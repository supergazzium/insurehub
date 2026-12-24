<?php

declare(strict_types=1);

namespace Tests\Feature\Campaign;

use App\Models\Agent;
use App\Models\Campaign;
use App\Models\CampaignProgress;
use App\Models\CampaignRedemption;
use App\Models\Carrier;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Campaign\CampaignRedemptionService;
use App\Services\Campaign\CampaignService;
use App\Support\CampaignMetric;
use App\Support\CampaignStatus;
use App\Support\RedemptionStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Redemption and quota reservation — step 6. Covers spec §05/§5 and
 * TC-21..TC-25, TC-35..TC-37, TC-42..TC-47.
 *
 * NOTE on concurrency: sqlite (the test connection) serialises writes, so these
 * tests prove the LOGIC — the check-then-increment is inside one transaction
 * under a row lock, duplicates collapse to one row, and the counter never goes
 * negative. True parallel-connection behaviour is additionally exercised
 * against MySQL by hand (see the step-6 commit message).
 */
class CampaignRedemptionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $creator;

    private User $approver;

    private Product $product;

    private CampaignService $service;

    private CampaignRedemptionService $redemptions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'r-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);
        $this->service = app(CampaignService::class);
        $this->redemptions = app(CampaignRedemptionService::class);

        $this->creator = $this->makeUser();
        $this->approver = $this->makeUser();

        $carrier = Carrier::query()->create([
            'tenant_id' => $this->tenant->id,
            'code' => 'C'.substr(uniqid(), -5), 'name' => 'บริษัท',
        ]);
        $this->product = Product::query()->create([
            'tenant_id' => $this->tenant->id, 'carrier_id' => $carrier->id,
            'code' => 'P'.substr(uniqid(), -6), 'name' => 'สินค้า',
        ]);
    }

    private function makeUser(): User
    {
        return User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'u'.uniqid(),
            'email' => 'u-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
            'role_id' => Role::query()->where('key', 'admin')->value('id'),
        ]);
    }

    private function makeAgent(string $label = 'ตัวแทน'): Agent
    {
        return Agent::create([
            'tenant_id' => $this->tenant->id,
            'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG',
            'first_name' => $label,
        ]);
    }

    /**
     * A live campaign with the given agents joined. Target 1 case so a single
     * progress row is enough to qualify.
     *
     * @param  list<Agent>  $agents
     * @param  array<string,mixed>  $overrides
     */
    private function liveCampaign(array $agents, array $overrides = []): Campaign
    {
        $campaign = $this->service->createDraft($this->tenant->id, $this->creator->id, array_merge([
            'name' => 'แคมเปญ', 'reward_name' => 'ทองคำ',
            'start_date' => '2020-01-01', 'end_date' => '2099-12-31',
            'date_basis' => 'submitted',
            'metric' => CampaignMetric::CASES, 'target_cases' => 1,
            'unlimited' => false, 'quota' => 1,
        ], $overrides));
        $campaign->campaignProducts()->create([
            'tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
        ]);
        $this->service->addAudience($campaign, array_map(fn (Agent $a) => $a->id, $agents), $this->creator->id);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);
        $campaign = $this->service->publish($campaign->refresh(), $this->approver->id);
        foreach ($agents as $agent) {
            $this->service->join($campaign, $agent->id);
        }

        return $campaign->refresh();
    }

    /** Put an agent at/over target without running the whole engine. */
    private function achieve(Campaign $campaign, Agent $agent, int $actual = 1): void
    {
        CampaignProgress::query()->updateOrCreate(
            ['campaign_id' => $campaign->id, 'agent_id' => $agent->id],
            [
                'tenant_id' => $campaign->tenant_id,
                'actual' => $actual,
                'case_count' => $actual,
                'premium_satang' => 0,
                'achieved' => true,
                'first_achieved_at' => now(),
                'reached_at' => now(),
                'recalculated_at' => now(),
            ],
        );
    }


    /** A policy that genuinely qualifies, so recalculateCampaign() counts it. */
    private function writeQualifyingPolicy(Campaign $campaign, Agent $agent): \App\Models\Policy
    {
        $customer = \App\Models\Customer::query()->create([
            'tenant_id' => $this->tenant->id,
            'customer_code' => 'CU'.substr(uniqid(), -6),
            'first_name' => 'ลูกค้า', 'last_name' => 'ทดสอบ',
        ]);
        $today = now('Asia/Bangkok')->toDateString();
        $policy = \App\Models\Policy::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'product_id' => $this->product->id,
            'carrier_id' => $this->product->carrier_id,
            'writing_agent_id' => $agent->id,
            'status' => 'active',
            'create_date' => $today,
            'effective_date' => $today,
            'approved_date' => $today,
            'premium_mode' => 'annual',
            'main_premium' => 10000,
            'total_premium_paid' => 10000,
            'annual_premium' => 10000,
        ]);
        $policy->payments()->create([
            'payment_date' => $today,
            'amount' => 10000,
            'method' => 'bankTransfer',
            'settled_at' => now(),
        ]);

        return $policy->refresh();
    }

    // ── Eligibility gates ────────────────────────────────────────────────

    public function test_an_agent_below_target_cannot_redeem(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent]);
        // No progress row at all.

        try {
            $this->redemptions->redeem($campaign, $agent->id);
            $this->fail('expected NOT_ACHIEVED');
        } catch (ValidationException $e) {
            $this->assertSame('NOT_ACHIEVED', $e->errors()['code'][0] ?? null);
        }
        $this->assertSame(0, (int) $campaign->refresh()->reserved_count);
    }

    public function test_reaching_target_allows_one_redemption(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent]);
        $this->achieve($campaign, $agent);

        $r = $this->redemptions->redeem($campaign, $agent->id);

        $this->assertSame(RedemptionStatus::RESERVED, $r->status);
        $this->assertSame(1, $r->queue_no);
        $this->assertMatchesRegularExpression('/^RWD-\d{4}-00001$/', $r->request_no);
        $this->assertSame(1, (int) $campaign->refresh()->reserved_count);
    }

    /** TC-37 — quota 0 closes redemption outright. */
    public function test_quota_zero_blocks_redemption(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent], ['unlimited' => false, 'quota' => 0]);
        $this->achieve($campaign, $agent);

        try {
            $this->redemptions->redeem($campaign, $agent->id);
            $this->fail('expected QUOTA_FULL');
        } catch (ValidationException $e) {
            $this->assertSame('QUOTA_FULL', $e->errors()['code'][0] ?? null);
        }
    }

    // ── The race (TC-22, TC-42, TC-43, TC-44) ────────────────────────────

    /** TC-22 / TC-44 — pressing twice takes one slot and keeps the position. */
    public function test_pressing_twice_yields_one_request_and_one_slot(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent], ['quota' => 5]);
        $this->achieve($campaign, $agent);

        $first = $this->redemptions->redeem($campaign, $agent->id);
        $again = $this->redemptions->redeem($campaign->refresh(), $agent->id);

        $this->assertSame($first->id, $again->id);
        $this->assertSame($first->queue_no, $again->queue_no);
        $this->assertSame(1, CampaignRedemption::query()->where('campaign_id', $campaign->id)->count());
        $this->assertSame(1, (int) $campaign->refresh()->reserved_count, 'TC-44: only 1 slot consumed, 4 left');
        $this->assertSame(4, $campaign->refresh()->remainingQuota());
    }

    /**
     * TC-42 — one slot left; A reached target FIRST but B presses first.
     * B must win: order is the sequence the server accepts requests, never the
     * time the target was reached.
     */
    public function test_the_first_to_press_wins_not_the_first_to_achieve(): void
    {
        $a = $this->makeAgent('A');
        $b = $this->makeAgent('B');
        $campaign = $this->liveCampaign([$a, $b], ['quota' => 1]);

        // A achieves an hour earlier than B.
        $this->achieve($campaign, $a);
        CampaignProgress::query()->where('agent_id', $a->id)
            ->update(['first_achieved_at' => now()->subHour()]);
        $this->achieve($campaign, $b);

        // B presses first.
        $bReq = $this->redemptions->redeem($campaign, $b->id);
        $this->assertSame(1, $bReq->queue_no);

        try {
            $this->redemptions->redeem($campaign->refresh(), $a->id);
            $this->fail('expected QUOTA_FULL for A');
        } catch (ValidationException $e) {
            $this->assertSame('QUOTA_FULL', $e->errors()['code'][0] ?? null);
        }

        $this->assertSame(1, (int) $campaign->refresh()->reserved_count);
    }

    /** TC-43 — many agents, one slot: exactly one wins, counter never negative. */
    public function test_twenty_agents_one_slot_yields_exactly_one_winner(): void
    {
        $agents = [];
        for ($i = 0; $i < 20; $i++) {
            $agents[] = $this->makeAgent('A'.$i);
        }
        $campaign = $this->liveCampaign($agents, ['quota' => 1]);
        foreach ($agents as $agent) {
            $this->achieve($campaign, $agent);
        }

        $won = 0;
        $refused = 0;
        foreach ($agents as $agent) {
            try {
                $this->redemptions->redeem($campaign->refresh(), $agent->id);
                $won++;
            } catch (ValidationException) {
                $refused++;
            }
        }

        $this->assertSame(1, $won);
        $this->assertSame(19, $refused);
        $this->assertSame(1, (int) $campaign->refresh()->reserved_count);
        $this->assertSame(0, $campaign->refresh()->remainingQuota());
        $this->assertSame(1, CampaignRedemption::query()->where('campaign_id', $campaign->id)->count());
    }

    /** TC-21 — unlimited admits everyone who qualifies, no rank cutoff. */
    public function test_unlimited_admits_every_qualifying_agent(): void
    {
        $agents = [$this->makeAgent('x'), $this->makeAgent('y'), $this->makeAgent('z')];
        $campaign = $this->liveCampaign($agents, ['unlimited' => true, 'quota' => null]);
        foreach ($agents as $agent) {
            $this->achieve($campaign, $agent);
            $this->redemptions->redeem($campaign->refresh(), $agent->id);
        }

        $this->assertSame(3, CampaignRedemption::query()->where('campaign_id', $campaign->id)->count());
        $this->assertNull($campaign->refresh()->remainingQuota(), 'unlimited reports no remaining figure');
    }

    /** Queue numbers are dense and unique per campaign. */
    public function test_queue_numbers_are_sequential_and_unique(): void
    {
        $agents = [$this->makeAgent(), $this->makeAgent(), $this->makeAgent()];
        $campaign = $this->liveCampaign($agents, ['quota' => 10]);
        foreach ($agents as $agent) {
            $this->achieve($campaign, $agent);
            $this->redemptions->redeem($campaign->refresh(), $agent->id);
        }

        $this->assertSame(
            [1, 2, 3],
            CampaignRedemption::query()->where('campaign_id', $campaign->id)
                ->orderBy('queue_no')->pluck('queue_no')->map('intval')->all(),
        );
    }

    /** TC-45 — pieces per slot do not multiply quota consumption. */
    public function test_pieces_per_slot_do_not_consume_extra_quota(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent], ['quota' => 5, 'pieces_per_slot' => 3]);
        $this->achieve($campaign, $agent);

        $r = $this->redemptions->redeem($campaign, $agent->id);

        $this->assertSame(3, $r->pieces, '3 ชิ้นต่อสิทธิ์ reserved');
        $this->assertSame(4, $campaign->refresh()->remainingQuota(), 'but only 1 slot consumed');
    }

    /** TC-46 — a full campaign and an unlimited one are independent. */
    public function test_campaigns_are_independent(): void
    {
        $agent = $this->makeAgent();
        $full = $this->liveCampaign([$agent], ['name' => 'รายเดือน', 'quota' => 1]);
        $open = $this->liveCampaign([$agent], ['name' => 'รายปี', 'unlimited' => true, 'quota' => null]);
        $this->achieve($full, $agent);
        $this->achieve($open, $agent);

        // Fill the limited one with somebody else.
        $other = $this->makeAgent('อื่น');
        $this->service->addAudience($full, [$other->id], $this->creator->id);
        $this->service->join($full->refresh(), $other->id);
        $this->achieve($full, $other);
        $this->redemptions->redeem($full->refresh(), $other->id);

        // Our agent is shut out of the full one but still gets the open one.
        try {
            $this->redemptions->redeem($full->refresh(), $agent->id);
            $this->fail('expected QUOTA_FULL');
        } catch (ValidationException $e) {
            $this->assertSame('QUOTA_FULL', $e->errors()['code'][0] ?? null);
        }
        $this->assertSame(
            RedemptionStatus::RESERVED,
            $this->redemptions->redeem($open->refresh(), $agent->id)->status,
        );
    }

    // ── Lifecycle (TC-25, TC-35, TC-36) ──────────────────────────────────

    /** TC-35 — nothing is delivered during the settlement wait. */
    public function test_a_reserved_request_cannot_jump_straight_to_delivered(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent]);
        $this->achieve($campaign, $agent);
        $r = $this->redemptions->redeem($campaign, $agent->id);

        $this->expectException(ValidationException::class);
        $this->redemptions->transition($r, RedemptionStatus::DELIVERED, $this->approver->id);
    }

    public function test_verify_then_deliver_records_the_tracking_number(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent]);
        $this->achieve($campaign, $agent);
        $r = $this->redemptions->redeem($campaign, $agent->id);

        $r = $this->redemptions->transition($r, RedemptionStatus::VERIFIED, $this->approver->id);
        $this->assertNotNull($r->verified_at);

        $r = $this->redemptions->transition($r, RedemptionStatus::DELIVERED, $this->approver->id, null, [
            'tracking_no' => 'TH1234567890',
        ]);
        $this->assertSame('TH1234567890', $r->tracking_no);
        $this->assertNotNull($r->delivered_at);
        $this->assertTrue(RedemptionStatus::isTerminal($r->status));
    }

    public function test_holding_requires_a_reason(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent]);
        $this->achieve($campaign, $agent);
        $r = $this->redemptions->redeem($campaign, $agent->id);

        try {
            $this->redemptions->transition($r, RedemptionStatus::HELD, $this->approver->id);
            $this->fail('expected a reason to be required');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
    }

    /**
     * TC-25 — the total falls below target after redeeming but before delivery:
     * the settlement run must HOLD the request for review, not pay it and not
     * silently kill it.
     */
    public function test_settlement_holds_a_request_that_fell_below_target(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent], ['quota' => 5]);
        $this->achieve($campaign, $agent);
        $r = $this->redemptions->redeem($campaign, $agent->id);
        $this->assertSame(RedemptionStatus::RESERVED, $r->status);

        // A cancellation drops them back to zero.
        CampaignProgress::query()->where('campaign_id', $campaign->id)
            ->where('agent_id', $agent->id)
            ->update(['actual' => 0, 'case_count' => 0, 'achieved' => false]);

        $counts = $this->redemptions->settle($campaign->refresh(), $this->approver->id);

        $this->assertSame(1, $counts['held']);
        $this->assertSame(0, $counts['verified']);
        $r->refresh();
        $this->assertSame(RedemptionStatus::HELD, $r->status);
        $this->assertNotNull($r->hold_reason);
    }

    /**
     * TC-36 — re-running settlement must not verify (or pay) twice.
     *
     * Uses a REAL qualifying policy rather than a hand-set progress row:
     * settle() calls recalculateCampaign(), which rebuilds progress from
     * campaign_jobs, so a faked total would be (correctly) wiped.
     */
    public function test_settlement_is_re_runnable(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent], ['quota' => 5]);
        $this->writeQualifyingPolicy($campaign, $agent);
        app(\App\Services\Campaign\CampaignQualification::class)->recalculateCampaign($campaign->refresh());

        $this->redemptions->redeem($campaign->refresh(), $agent->id);

        $first = $this->redemptions->settle($campaign->refresh(), $this->approver->id);
        $second = $this->redemptions->settle($campaign->refresh(), $this->approver->id);

        $this->assertSame(1, $first['verified']);
        $this->assertSame(0, $second['verified'], 'an already-verified request is left alone');
        $this->assertSame(
            1,
            CampaignRedemption::query()->where('campaign_id', $campaign->id)
                ->where('status', RedemptionStatus::VERIFIED)->count(),
        );
    }

    /** Rejecting returns the slot while redemption is still open. */
    public function test_rejecting_releases_the_slot(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent], ['quota' => 1]);
        $this->achieve($campaign, $agent);
        $r = $this->redemptions->redeem($campaign, $agent->id);
        $this->assertSame(0, $campaign->refresh()->remainingQuota());

        $this->redemptions->transition($r, RedemptionStatus::REJECTED, $this->approver->id, 'ตรวจสอบไม่ผ่าน');

        $this->assertSame(1, $campaign->refresh()->remainingQuota(), 'slot returns to the pool');
        $this->assertSame(0, (int) $campaign->refresh()->reserved_count);
    }

    /** TC-47 — reaching target without pressing reserves nothing. */
    public function test_reaching_target_without_pressing_reserves_nothing(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent], ['quota' => 5]);
        $this->achieve($campaign, $agent);

        $this->assertSame(0, CampaignRedemption::query()->where('campaign_id', $campaign->id)->count());
        $this->assertSame(0, (int) $campaign->refresh()->reserved_count);
        $this->assertSame(5, $campaign->refresh()->remainingQuota());
    }

    public function test_every_redemption_change_leaves_an_event(): void
    {
        $agent = $this->makeAgent();
        $campaign = $this->liveCampaign([$agent]);
        $this->achieve($campaign, $agent);
        $r = $this->redemptions->redeem($campaign, $agent->id);
        $this->redemptions->transition($r, RedemptionStatus::VERIFIED, $this->approver->id);

        $types = $r->refresh()->events()->orderBy('id')->pluck('type')->all();
        $this->assertContains('reserved', $types);
        $this->assertContains('status_changed', $types);
    }
}
