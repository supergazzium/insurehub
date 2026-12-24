<?php

declare(strict_types=1);

namespace Tests\Feature\Campaign;

use App\Models\Agent;
use App\Models\Campaign;
use App\Models\CampaignProgress;
use App\Models\Carrier;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Campaign\CampaignService;
use App\Support\CampaignMetric;
use App\Support\CampaignStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The HTTP layer — step 4. What matters here is the BOUNDARY, not the business
 * rules (those are covered by the service tests):
 *
 *   • every endpoint refuses a user lacking its specific permission tick
 *   • campaigns.contact.view gates the phone number inside the payload
 *   • an agent reaches the portal endpoints and NOTHING else (TC-28)
 *   • an agent outside ผู้เห็นการ์ด gets 404, not 403 (no probing)
 */
class CampaignApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1';

    private Tenant $tenant;

    private Product $product;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'api-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);

        $carrier = Carrier::query()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'C'.substr(uniqid(), -5), 'name' => 'บ',
        ]);
        $this->product = Product::query()->create([
            'tenant_id' => $this->tenant->id, 'carrier_id' => $carrier->id,
            'code' => 'P'.substr(uniqid(), -6), 'name' => 'สินค้า',
        ]);
        $this->agent = Agent::create([
            'tenant_id' => $this->tenant->id, 'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG', 'first_name' => 'ตัวแทน', 'phone' => '0812345678',
        ]);
    }

    /** @param list<string> $permissionKeys */
    private function staff(array $permissionKeys): User
    {
        // A role with EXACTLY the listed permissions — not admin, which is a
        // wildcard and would prove nothing about gating.
        $role = Role::query()->create([
            'key' => 'r'.substr(uniqid(), -8), 'name_th' => 'ทดสอบ', 'name_en' => 'Test',
        ]);
        if ($permissionKeys !== []) {
            $role->permissions()->sync(Permission::query()->whereIn('key', $permissionKeys)->pluck('id')->all());
        }

        return User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'staff', 'email' => 's-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'), 'role' => $role->key, 'role_id' => $role->id,
        ]);
    }

    private function agentUser(): User
    {
        return User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'agent', 'email' => 'a-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'agent', 'role_id' => Role::query()->where('key', 'agent')->value('id'),
            'agent_id' => $this->agent->id,
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function liveCampaign(array $overrides = [], bool $join = true): Campaign
    {
        $svc = app(CampaignService::class);
        $creator = $this->staff(['campaigns.create']);
        $approver = $this->staff(['campaigns.approve']);

        $campaign = $svc->createDraft($this->tenant->id, $creator->id, array_merge([
            'name' => 'แคมเปญ', 'reward_name' => 'ทองคำ',
            'start_date' => '2020-01-01', 'end_date' => '2099-12-31',
            'date_basis' => 'submitted', 'metric' => CampaignMetric::CASES,
            'target_cases' => 1, 'unlimited' => true,
        ], $overrides));
        $campaign->campaignProducts()->create([
            'tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
        ]);
        $svc->addAudience($campaign, [$this->agent->id], $creator->id);
        $svc->transition($campaign, CampaignStatus::PENDING_APPROVAL, $creator->id);
        $svc->approve($campaign->refresh(), $approver->id);
        $campaign = $svc->publish($campaign->refresh(), $approver->id);
        if ($join) {
            $svc->join($campaign, $this->agent->id);
        }

        return $campaign->refresh();
    }

    // ── Staff permission gating ──────────────────────────────────────────

    public function test_listing_requires_campaigns_view(): void
    {
        Sanctum::actingAs($this->staff([]));
        $this->getJson(self::BASE.'/campaigns')->assertForbidden();

        Sanctum::actingAs($this->staff(['campaigns.view']));
        $this->getJson(self::BASE.'/campaigns')->assertOk();
    }

    public function test_creating_requires_campaigns_create(): void
    {
        Sanctum::actingAs($this->staff(['campaigns.view']));
        $this->postJson(self::BASE.'/campaigns', ['name' => 'x'])->assertForbidden();

        Sanctum::actingAs($this->staff(['campaigns.create']));
        $this->postJson(self::BASE.'/campaigns', ['name' => 'แคมเปญใหม่'])
            ->assertCreated()
            ->assertJsonPath('data.status', CampaignStatus::DRAFT);
    }

    public function test_each_action_needs_its_own_permission(): void
    {
        $campaign = $this->liveCampaign();

        // A user with view only cannot terminate.
        Sanctum::actingAs($this->staff(['campaigns.view']));
        $this->postJson(self::BASE."/campaigns/{$campaign->id}/actions", [
            'action' => 'terminate', 'reason' => 'ลอง',
        ])->assertForbidden();

        Sanctum::actingAs($this->staff(['campaigns.terminate']));
        $this->postJson(self::BASE."/campaigns/{$campaign->id}/actions", [
            'action' => 'terminate', 'reason' => 'งบถูกตัด',
        ])->assertOk()->assertJsonPath('data.status', CampaignStatus::TERMINATED);
    }

    /** TC-26 over HTTP — the creator is refused even holding campaigns.approve. */
    public function test_creator_cannot_approve_their_own_campaign_via_api(): void
    {
        $creator = $this->staff(['campaigns.create', 'campaigns.submit', 'campaigns.approve']);
        Sanctum::actingAs($creator);

        $id = $this->postJson(self::BASE.'/campaigns', [
            'name' => 'ของฉัน', 'rewardName' => 'รางวัล',
            'startDate' => '2020-01-01', 'endDate' => '2099-12-31',
            'metric' => 'cases', 'targetCases' => 1, 'unlimited' => true,
        ])->assertCreated()->json('data.id');

        $campaign = Campaign::query()->findOrFail($id);
        $campaign->campaignProducts()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id]);
        app(CampaignService::class)->addAudience($campaign, [$this->agent->id], $creator->id);

        $this->postJson(self::BASE."/campaigns/{$id}/actions", ['action' => 'submit'])->assertOk();
        $this->postJson(self::BASE."/campaigns/{$id}/actions", ['action' => 'approve'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('approve');

        $this->assertSame(CampaignStatus::PENDING_APPROVAL, Campaign::query()->find($id)->status);
    }

    /** The phone number is gated by its own tick — omitted, not masked. */
    public function test_phone_is_only_returned_with_contact_view(): void
    {
        $campaign = $this->liveCampaign();

        Sanctum::actingAs($this->staff(['campaigns.performance.view']));
        $without = $this->getJson(self::BASE."/campaigns/{$campaign->id}/performance")->assertOk();
        $without->assertJsonPath('summary.contactVisible', false);
        $this->assertArrayNotHasKey('phone', $without->json('data.0'));

        Sanctum::actingAs($this->staff(['campaigns.performance.view', 'campaigns.contact.view']));
        $with = $this->getJson(self::BASE."/campaigns/{$campaign->id}/performance")->assertOk();
        $with->assertJsonPath('summary.contactVisible', true);
        $this->assertSame('0812345678', $with->json('data.0.phone'));
    }

    /**
     * Regression (E2E BUG-1): the performance rows must come back ORDERED BY
     * RANK — "อันดับปัจจุบันเรียงตามยอดจริงจากมากไปน้อย". They were returned in
     * audience order, so the ranking table rendered 2,1,3.
     */
    public function test_performance_rows_are_ordered_by_rank(): void
    {
        $campaign = $this->liveCampaign();

        // A second agent who outperforms the first.
        $strong = Agent::create([
            'tenant_id' => $this->tenant->id, 'agent_code' => 'ZZ'.substr(uniqid(), -6),
            'agent_type' => 'AG', 'first_name' => 'เก่ง',
        ]);
        app(CampaignService::class)->addAudience($campaign, [$strong->id], $this->staff(['campaigns.create'])->id);
        app(CampaignService::class)->join($campaign->refresh(), $strong->id);

        foreach ([[$this->agent->id, 1], [$strong->id, 9]] as [$agentId, $actual]) {
            CampaignProgress::query()->create([
                'tenant_id' => $this->tenant->id, 'campaign_id' => $campaign->id,
                'agent_id' => $agentId, 'actual' => $actual, 'case_count' => $actual,
                'premium_satang' => 0, 'achieved' => $actual >= 1,
                'first_achieved_at' => now(), 'recalculated_at' => now(),
            ]);
        }

        Sanctum::actingAs($this->staff(['campaigns.performance.view']));
        $rows = $this->getJson(self::BASE."/campaigns/{$campaign->id}/performance")
            ->assertOk()->json('data');

        $ranks = array_column($rows, 'rank');
        $sorted = $ranks;
        usort($sorted, fn ($a, $b) => ($a ?? PHP_INT_MAX) <=> ($b ?? PHP_INT_MAX));
        $this->assertSame($sorted, $ranks, 'rows must arrive ordered by rank');
        // The stronger agent ranks first; non-joiners (null) sort last.
        $this->assertSame(1, $rows[0]['rank']);
        $this->assertSame($strong->agent_code, $rows[0]['agentCode']);
    }

    public function test_jobs_and_events_have_separate_permissions(): void
    {
        $campaign = $this->liveCampaign();

        Sanctum::actingAs($this->staff(['campaigns.view']));
        $this->getJson(self::BASE."/campaigns/{$campaign->id}/jobs")->assertForbidden();
        $this->getJson(self::BASE."/campaigns/{$campaign->id}/events")->assertForbidden();

        Sanctum::actingAs($this->staff(['campaigns.jobs.view']));
        $this->getJson(self::BASE."/campaigns/{$campaign->id}/jobs")->assertOk();

        Sanctum::actingAs($this->staff(['campaigns.audit.view']));
        $this->getJson(self::BASE."/campaigns/{$campaign->id}/events")->assertOk();
    }

    public function test_quota_validation_rejects_bad_values(): void
    {
        Sanctum::actingAs($this->staff(['campaigns.create']));

        foreach ([-1, 1.5, 100000000] as $bad) {
            $this->postJson(self::BASE.'/campaigns', ['name' => 'x', 'unlimited' => false, 'quota' => $bad])
                ->assertStatus(422)
                ->assertJsonValidationErrors('quota');
        }

        // 0 and the max are both legal.
        $this->postJson(self::BASE.'/campaigns', ['name' => 'x', 'unlimited' => false, 'quota' => 0])->assertCreated();
        $this->postJson(self::BASE.'/campaigns', ['name' => 'y', 'unlimited' => false, 'quota' => 99999999])->assertCreated();
    }

    public function test_a_campaign_from_another_tenant_is_not_found(): void
    {
        $campaign = $this->liveCampaign();
        $other = Tenant::query()->create(['name' => 'O', 'slug' => 'o-'.uniqid()]);
        $outsider = User::query()->create([
            'tenant_id' => $other->id, 'name' => 'x', 'email' => 'x-'.uniqid().'@t.test',
            'password' => bcrypt('secret'), 'role' => 'admin',
            'role_id' => Role::query()->where('key', 'admin')->value('id'),
        ]);

        Sanctum::actingAs($outsider);
        $this->getJson(self::BASE."/campaigns/{$campaign->id}")->assertNotFound();
    }

    // ── Agent portal boundary ────────────────────────────────────────────

    /** TC-28 — an agent calling staff endpoints gets nothing. */
    public function test_an_agent_cannot_reach_the_staff_endpoints(): void
    {
        $campaign = $this->liveCampaign();
        Sanctum::actingAs($this->agentUser());

        $this->getJson(self::BASE.'/campaigns')->assertForbidden();
        $this->getJson(self::BASE."/campaigns/{$campaign->id}")->assertForbidden();
        $this->getJson(self::BASE."/campaigns/{$campaign->id}/performance")->assertForbidden();
        $this->getJson(self::BASE."/campaigns/{$campaign->id}/rewards")->assertForbidden();
        $this->postJson(self::BASE."/campaigns/{$campaign->id}/actions", ['action' => 'approve'])->assertForbidden();
    }

    public function test_an_agent_sees_their_own_cards(): void
    {
        $campaign = $this->liveCampaign();
        Sanctum::actingAs($this->agentUser());

        $this->getJson(self::BASE.'/me/campaigns')
            ->assertOk()
            ->assertJsonPath('data.0.id', (string) $campaign->id)
            ->assertJsonPath('data.0.joined', true);
    }

    /** TC-01 — outside ผู้เห็นการ์ด: 404, so campaigns can't be probed. */
    public function test_an_agent_outside_the_audience_gets_404(): void
    {
        $campaign = $this->liveCampaign(join: false);
        $campaign->audiences()->delete();

        Sanctum::actingAs($this->agentUser());
        $this->getJson(self::BASE."/me/campaigns/{$campaign->id}")->assertNotFound();
        $this->postJson(self::BASE."/me/campaigns/{$campaign->id}/join")->assertNotFound();
    }

    /** A draft is never visible to an agent, even one in the audience. */
    public function test_an_agent_cannot_see_an_unpublished_campaign(): void
    {
        $creator = $this->staff(['campaigns.create']);
        $draft = app(CampaignService::class)->createDraft($this->tenant->id, $creator->id, ['name' => 'ร่าง']);
        app(CampaignService::class)->addAudience($draft, [$this->agent->id], $creator->id);

        Sanctum::actingAs($this->agentUser());
        $this->getJson(self::BASE.'/me/campaigns')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::BASE."/me/campaigns/{$draft->id}")->assertNotFound();
    }

    public function test_join_is_idempotent_over_http(): void
    {
        $campaign = $this->liveCampaign(join: false);
        Sanctum::actingAs($this->agentUser());

        $first = $this->postJson(self::BASE."/me/campaigns/{$campaign->id}/join")->assertOk()->json('joinedAt');
        $again = $this->postJson(self::BASE."/me/campaigns/{$campaign->id}/join")->assertOk()->json('joinedAt');

        $this->assertSame($first, $again, 'joined_at is write-once');
        $this->assertSame(1, $campaign->participants()->count());
    }

    public function test_redeem_requires_reaching_target(): void
    {
        $campaign = $this->liveCampaign();
        Sanctum::actingAs($this->agentUser());

        $this->postJson(self::BASE."/me/campaigns/{$campaign->id}/redeem")
            ->assertStatus(422)
            ->assertJsonValidationErrors('redeem');
    }

    public function test_redeem_returns_a_queue_position(): void
    {
        $campaign = $this->liveCampaign();
        CampaignProgress::query()->create([
            'tenant_id' => $this->tenant->id, 'campaign_id' => $campaign->id,
            'agent_id' => $this->agent->id, 'actual' => 5, 'case_count' => 5,
            'premium_satang' => 0, 'achieved' => true, 'first_achieved_at' => now(),
            'reached_at' => now(), 'recalculated_at' => now(),
        ]);

        Sanctum::actingAs($this->agentUser());
        $this->postJson(self::BASE."/me/campaigns/{$campaign->id}/redeem")
            ->assertOk()
            ->assertJsonPath('queueNo', 1)
            ->assertJsonPath('status', 'reserved')
            ->assertJsonStructure(['requestNo', 'pieces', 'remainingQuota']);
    }

    /** Before joining, the card exposes no performance at all. */
    public function test_an_unjoined_card_hides_performance(): void
    {
        $this->liveCampaign(join: false);
        Sanctum::actingAs($this->agentUser());

        $card = $this->getJson(self::BASE.'/me/campaigns')->assertOk()->json('data.0');
        $this->assertFalse($card['joined']);
        $this->assertNull($card['actual']);
        $this->assertFalse($card['canRedeem']);
        $this->assertTrue($card['canJoin']);
    }
}
