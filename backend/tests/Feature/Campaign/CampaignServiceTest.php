<?php

declare(strict_types=1);

namespace Tests\Feature\Campaign;

use App\Models\Agent;
use App\Models\Campaign;
use App\Models\Carrier;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Campaign\CampaignService;
use App\Support\CampaignMetric;
use App\Support\CampaignStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Campaign module step 3 — the entity, its state machine and its invariants.
 *
 * These assert the rules the spec is emphatic about and that the test matrix
 * (03_Test_Cases.xlsx) checks: self-approval ban (TC-26), write-once join
 * (TC-03), append-only audience (TC-04), the quota pair (TC-37..TC-41), and
 * the settlement clock not double-counting its 30 days.
 *
 * The qualification engine (TC-05..TC-18) and redeem/quota reservation
 * (TC-42..TC-47) are steps 5-6 and are not covered here.
 */
class CampaignServiceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $creator;

    private User $approver;

    private Agent $agent;

    private Product $product;

    private CampaignService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'cmp-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);
        $this->service = app(CampaignService::class);

        $this->creator = $this->makeUser('admin');
        $this->approver = $this->makeUser('admin');

        $this->agent = Agent::create([
            'tenant_id' => $this->tenant->id,
            'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG',
            'first_name' => 'ตัวแทน',
            'last_name' => 'ทดสอบ',
        ]);

        $carrier = Carrier::query()->create([
            'tenant_id' => $this->tenant->id,
            'code' => 'C'.substr(uniqid(), -5),
            'name' => 'บริษัททดสอบ',
        ]);
        $this->product = Product::query()->create([
            'tenant_id' => $this->tenant->id,
            'carrier_id' => $carrier->id,
            'code' => 'P'.substr(uniqid(), -6),
            'name' => 'ผลิตภัณฑ์ทดสอบ',
        ]);
    }

    private function makeUser(string $roleKey): User
    {
        return User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'ผู้ใช้ '.uniqid(),
            'email' => 'u-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => $roleKey,
            'role_id' => Role::query()->where('key', $roleKey)->value('id'),
        ]);
    }

    /** A complete, submittable draft. @param array<string,mixed> $overrides */
    private function completeDraft(array $overrides = []): Campaign
    {
        $campaign = $this->service->createDraft($this->tenant->id, $this->creator->id, array_merge([
            'name' => 'แคมเปญทดสอบ',
            'reward_name' => 'ทองคำ 1 บาท',
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-31',
            'date_basis' => 'submitted',
            'metric' => CampaignMetric::CASES,
            'target_cases' => 10,
            'unlimited' => false,
            'quota' => 5,
        ], $overrides));

        $campaign->campaignProducts()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $this->product->id,
        ]);
        $this->service->addAudience($campaign, [$this->agent->id], $this->creator->id);

        return $campaign->refresh();
    }

    public function test_draft_is_created_with_a_sequential_code_and_an_event(): void
    {
        $a = $this->service->createDraft($this->tenant->id, $this->creator->id, ['name' => 'ก']);
        $b = $this->service->createDraft($this->tenant->id, $this->creator->id, ['name' => 'ข']);

        $this->assertSame(CampaignStatus::DRAFT, $a->status);
        $this->assertMatchesRegularExpression('/^CMP-\d{4}-0001$/', $a->campaign_code);
        $this->assertMatchesRegularExpression('/^CMP-\d{4}-0002$/', $b->campaign_code);
        $this->assertSame('created', $a->events()->first()->type);
    }

    public function test_partial_draft_saves_but_cannot_be_submitted(): void
    {
        // "บันทึกร่างได้แม้กรอกไม่ครบ" — saving is fine...
        $campaign = $this->service->createDraft($this->tenant->id, $this->creator->id, ['name' => 'ยังไม่ครบ']);
        $this->assertSame(CampaignStatus::DRAFT, $campaign->status);

        // ...but submitting runs the completeness gate.
        $this->expectException(ValidationException::class);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
    }

    public function test_submit_requires_products_and_audience(): void
    {
        $campaign = $this->service->createDraft($this->tenant->id, $this->creator->id, [
            'name' => 'ครบแต่ไม่มีสินค้า',
            'reward_name' => 'ของรางวัล',
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-31',
            'date_basis' => 'submitted',
            'metric' => CampaignMetric::CASES,
            'target_cases' => 5,
            'unlimited' => true,
        ]);

        $errors = $this->service->completenessErrors($campaign);
        $this->assertArrayHasKey('products', $errors);
        $this->assertArrayHasKey('audience', $errors);
    }

    /** TC-26 — the creator may not approve their own campaign. */
    public function test_creator_cannot_approve_their_own_campaign(): void
    {
        $campaign = $this->completeDraft();
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);

        try {
            $this->service->approve($campaign->refresh(), $this->creator->id);
            $this->fail('Expected the self-approval ban to fire.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approve', $e->errors());
        }

        // Status must be unchanged — "ปฏิเสธและไม่เปลี่ยนสถานะ".
        $this->assertSame(CampaignStatus::PENDING_APPROVAL, $campaign->refresh()->status);
    }

    public function test_a_different_user_can_approve(): void
    {
        $campaign = $this->completeDraft();
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);

        $approved = $this->service->approve($campaign->refresh(), $this->approver->id);

        $this->assertSame(CampaignStatus::APPROVED, $approved->status);
        $this->assertSame($this->approver->id, (int) $approved->approved_by_user_id);
        $this->assertNotNull($approved->approved_at);
    }

    public function test_pending_can_be_returned_to_draft(): void
    {
        $campaign = $this->completeDraft();
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);

        $returned = $this->service->transition(
            $campaign->refresh(),
            CampaignStatus::DRAFT,
            $this->approver->id,
            'ข้อมูลไม่ครบ',
        );

        $this->assertSame(CampaignStatus::DRAFT, $returned->status);
    }

    public function test_publishing_before_the_start_date_schedules_and_on_the_day_activates(): void
    {
        // Future start → SCHEDULED.
        $future = $this->completeDraft(['start_date' => '2099-01-01', 'end_date' => '2099-12-31']);
        $this->service->transition($future, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($future->refresh(), $this->approver->id);
        $this->assertSame(
            CampaignStatus::SCHEDULED,
            $this->service->publish($future->refresh(), $this->approver->id)->status,
        );

        // Start date already reached → straight to ACTIVE.
        $past = $this->completeDraft(['start_date' => '2020-01-01', 'end_date' => '2099-12-31']);
        $this->service->transition($past, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($past->refresh(), $this->approver->id);
        $this->assertSame(
            CampaignStatus::ACTIVE,
            $this->service->publish($past->refresh(), $this->approver->id)->status,
        );
    }

    public function test_draft_fields_are_frozen_once_submitted(): void
    {
        $campaign = $this->completeDraft();
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);

        $this->expectException(ValidationException::class);
        $this->service->updateDraft($campaign->refresh(), $this->creator->id, ['name' => 'แก้ทีหลัง']);
    }

    /** TC-40 — ticking ไม่จำกัด must STORE NULL, not keep the typed number. */
    public function test_ticking_unlimited_nulls_the_quota(): void
    {
        $campaign = $this->completeDraft(['unlimited' => false, 'quota' => 5]);
        $this->assertSame(5, (int) $campaign->quota);

        $updated = $this->service->updateDraft($campaign, $this->creator->id, ['unlimited' => true]);

        $this->assertTrue($updated->unlimited);
        $this->assertNull($updated->quota);
        $this->assertNull($updated->remainingQuota());
    }

    /** TC-37 — quota 0 is legal and closes redemption. */
    public function test_quota_zero_is_valid_and_leaves_no_slots(): void
    {
        $campaign = $this->completeDraft(['unlimited' => false, 'quota' => 0]);

        $this->assertSame([], $this->service->completenessErrors($campaign));
        $this->assertSame(0, $campaign->remainingQuota());
    }

    /** TC-41 — unticking ไม่จำกัด with no number blocks submission. */
    public function test_limited_quota_requires_a_number(): void
    {
        $campaign = $this->completeDraft(['unlimited' => false, 'quota' => null]);

        $this->assertArrayHasKey('quota', $this->service->completenessErrors($campaign));
    }

    public function test_switching_metric_clears_the_other_target(): void
    {
        $campaign = $this->completeDraft();
        $this->assertSame(10, (int) $campaign->target_cases);

        $updated = $this->service->updateDraft($campaign, $this->creator->id, [
            'metric' => CampaignMetric::PREMIUM,
            'target_premium_satang' => 1_075_000,
        ]);

        $this->assertNull($updated->target_cases);
        $this->assertSame(1_075_000, (int) $updated->target_premium_satang);
    }

    /** TC-04 — adding agents never disturbs existing rows or join state. */
    public function test_audience_is_append_only_and_skips_duplicates(): void
    {
        $campaign = $this->completeDraft();
        $second = Agent::create([
            'tenant_id' => $this->tenant->id,
            'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG',
            'first_name' => 'สอง',
        ]);

        // Re-adding the existing agent plus one new one.
        $result = $this->service->addAudience($campaign, [$this->agent->id, $second->id], $this->creator->id);

        $this->assertSame(1, $result['added']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(2, $result['total']);
    }

    public function test_audience_cannot_be_removed_after_publish(): void
    {
        $campaign = $this->completeDraft(['start_date' => '2020-01-01', 'end_date' => '2099-12-31']);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);
        $this->service->publish($campaign->refresh(), $this->approver->id);

        $this->expectException(ValidationException::class);
        $this->service->removeAudience($campaign->refresh(), $this->agent->id, $this->creator->id);
    }

    /** TC-02 / TC-03 — visibility is not participation, and join is write-once. */
    public function test_join_is_write_once_and_requires_visibility(): void
    {
        $campaign = $this->completeDraft(['start_date' => '2020-01-01', 'end_date' => '2099-12-31']);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);
        $campaign = $this->service->publish($campaign->refresh(), $this->approver->id);

        // Being in the audience alone creates no participant row.
        $this->assertSame(0, $campaign->participants()->count());

        $first = $this->service->join($campaign, $this->agent->id);
        $joinedAt = $first->joined_at->toDateTimeString();

        // Pressing again returns the same row with the ORIGINAL timestamp.
        $again = $this->service->join($campaign->refresh(), $this->agent->id);
        $this->assertSame($first->id, $again->id);
        $this->assertSame($joinedAt, $again->joined_at->toDateTimeString());
        $this->assertSame(1, $campaign->refresh()->participants()->count());
    }

    /** TC-01 — an agent outside ผู้เห็นการ์ด cannot join. */
    public function test_agent_outside_the_audience_cannot_join(): void
    {
        $campaign = $this->completeDraft(['start_date' => '2020-01-01', 'end_date' => '2099-12-31']);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);
        $campaign = $this->service->publish($campaign->refresh(), $this->approver->id);

        $outsider = Agent::create([
            'tenant_id' => $this->tenant->id,
            'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG',
            'first_name' => 'นอกกลุ่ม',
        ]);

        $this->expectException(ValidationException::class);
        $this->service->join($campaign, $outsider->id);
    }

    public function test_join_is_refused_before_publish(): void
    {
        $campaign = $this->completeDraft();

        $this->expectException(ValidationException::class);
        $this->service->join($campaign, $this->agent->id);
    }

    /**
     * The settlement clock: cutoff = end_exclusive + 30 days, and the redeem
     * deadline is the SAME instant — the spec states twice that the two
     * 30-day periods are not added together.
     */
    public function test_settling_sets_a_cutoff_thirty_days_after_the_end(): void
    {
        $campaign = $this->completeDraft(['start_date' => '2020-01-01', 'end_date' => '2027-01-31']);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);
        $campaign = $this->service->publish($campaign->refresh(), $this->approver->id);

        $settling = $this->service->transition($campaign->refresh(), CampaignStatus::SETTLING, $this->approver->id);

        // Ends 31 Jan 2027 → end_exclusive 1 Feb 00:00 ICT → cutoff 3 Mar 00:00
        // ICT. Stored as the absolute instant (= 2 Mar 17:00 UTC), so convert
        // back to ICT to read the business deadline. Asserting the UTC value
        // too pins the storage convention — if someone later persists the ICT
        // wall-clock under the UTC label, this breaks.
        $this->assertSame(
            '2027-03-02 17:00:00',
            $settling->cutoff_at->copy()->setTimezone('UTC')->toDateTimeString(),
        );
        $this->assertSame(
            '2027-03-03 00:00:00',
            $settling->cutoff_at->copy()->setTimezone('Asia/Bangkok')->toDateTimeString(),
        );
    }

    public function test_terminating_requires_a_reason_and_is_terminal(): void
    {
        $campaign = $this->completeDraft(['start_date' => '2020-01-01', 'end_date' => '2099-12-31']);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);
        $campaign = $this->service->publish($campaign->refresh(), $this->approver->id);

        // No reason → refused.
        try {
            $this->service->transition($campaign->refresh(), CampaignStatus::TERMINATED, $this->approver->id);
            $this->fail('Expected a reason to be required.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $terminated = $this->service->transition(
            $campaign->refresh(),
            CampaignStatus::TERMINATED,
            $this->approver->id,
            'งบประมาณถูกตัด',
        );
        $this->assertSame('งบประมาณถูกตัด', $terminated->terminate_reason);
        $this->assertNotNull($terminated->terminated_at);

        // Terminal — nothing moves out of it.
        $this->expectException(ValidationException::class);
        $this->service->transition($terminated, CampaignStatus::ACTIVE, $this->approver->id);
    }

    public function test_illegal_transitions_are_refused(): void
    {
        $campaign = $this->completeDraft();

        // draft → active skips approval entirely.
        $this->expectException(ValidationException::class);
        $this->service->transition($campaign, CampaignStatus::ACTIVE, $this->creator->id);
    }

    public function test_every_mutation_leaves_an_event(): void
    {
        $campaign = $this->completeDraft();
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);

        $types = $campaign->refresh()->events()->orderBy('id')->pluck('type')->all();

        $this->assertContains('created', $types);
        $this->assertContains('audience_added', $types);
        $this->assertContains('status_changed', $types);
    }

    public function test_agent_visibility_excludes_unpublished_campaigns(): void
    {
        $this->assertFalse($this->completeDraft()->isAgentVisible());
        $this->assertTrue(in_array(CampaignStatus::ACTIVE, CampaignStatus::AGENT_VISIBLE, true));
        $this->assertFalse(in_array(CampaignStatus::DRAFT, CampaignStatus::AGENT_VISIBLE, true));
        $this->assertFalse(in_array(CampaignStatus::PENDING_APPROVAL, CampaignStatus::AGENT_VISIBLE, true));
    }
}
