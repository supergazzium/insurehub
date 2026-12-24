<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Agent;
use App\Models\Customer;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CustomerNumbering;
use App\Support\SupportCaseStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 6 of docs/support-case-spec.md — the agent-portal half.
 *
 * The boundary is what matters: an agent sees only their OWN cases, holds
 * none of the staff support_cases.* permissions, and may drive exactly one
 * state change (reporting the customer's decision).
 */
class PortalSupportCaseTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Agent $agent;

    private User $agentUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'psc-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);

        $this->agent = Agent::create([
            'tenant_id' => $this->tenant->id,
            'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG',
            'first_name' => 'ตัวแทน',
            'last_name' => 'ทดสอบ',
        ]);
        $this->agentUser = User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'ตัวแทน ทดสอบ',
            'email' => 'agent-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'agent',
            'role_id' => Role::query()->where('key', 'agent')->value('id'),
            'agent_id' => $this->agent->id,
        ]);
        Sanctum::actingAs($this->agentUser);
    }

    /** @param array<string,mixed> $overrides */
    private function makeCase(array $overrides = []): SupportCase
    {
        return SupportCase::query()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'case_no' => 'CASE-2026-'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT),
            'customer_name' => 'ลูกค้าของตัวแทน',
            'product_note' => 'ประกันชีวิต',
            'agent_id' => $this->agent->id,
            'status' => SupportCaseStatus::NEW,
            'status_changed_at' => now(),
        ], $overrides));
    }

    public function test_an_agent_can_open_a_case(): void
    {
        $res = $this->postJson('/api/v1/me/support-cases', [
            'customerName' => 'ภัทรา จันทร์เพ็ญ',
            'productNote' => 'ประกันสุขภาพ',
            'targetPremium' => 30000,
        ])->assertCreated();

        $res->assertJsonPath('data.status', SupportCaseStatus::NEW);
        $case = SupportCase::query()->firstOrFail();
        $this->assertSame($this->agent->id, (int) $case->agent_id);
        $this->assertSame($this->agent->id, (int) $case->created_by_agent_id);
        // No owner yet — assignment is an internal decision.
        $this->assertNull($case->owner_user_id);
    }

    public function test_an_agent_sees_only_their_own_cases(): void
    {
        $this->makeCase(['customer_name' => 'ของฉัน']);

        $otherAgent = Agent::create([
            'tenant_id' => $this->tenant->id,
            'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG', 'first_name' => 'อื่น', 'last_name' => 'คน',
        ]);
        $foreign = $this->makeCase(['customer_name' => 'ของคนอื่น', 'agent_id' => $otherAgent->id]);

        $res = $this->getJson('/api/v1/me/support-cases')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $res->assertJsonPath('data.0.customerName', 'ของฉัน');

        $this->getJson("/api/v1/me/support-cases/{$foreign->id}")->assertNotFound();
        $this->postJson("/api/v1/me/support-cases/{$foreign->id}/outcome", [
            'outcome' => SupportCaseStatus::WON,
        ])->assertNotFound();
    }

    public function test_an_agent_cannot_reach_the_staff_endpoints(): void
    {
        $case = $this->makeCase();

        // Agents hold no support_cases.* permission, so the staff surface is
        // closed to them even for their own case.
        $this->getJson('/api/v1/support-cases')->assertForbidden();
        $this->getJson("/api/v1/support-cases/{$case->id}")->assertForbidden();
        $this->postJson("/api/v1/support-cases/{$case->id}/assign", [
            'ownerUserId' => null,
        ])->assertForbidden();
        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::REQUESTING,
        ])->assertForbidden();
    }

    public function test_reporting_won_moves_the_case(): void
    {
        $case = $this->makeCase(['status' => SupportCaseStatus::SENT_TO_AGENT]);

        $this->postJson("/api/v1/me/support-cases/{$case->id}/outcome", [
            'outcome' => SupportCaseStatus::WON,
            'note' => 'ลูกค้าตกลงแล้ว',
        ])->assertOk()->assertJsonPath('data.status', SupportCaseStatus::WON);

        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id,
            'type' => 'status_changed',
            'to_status' => SupportCaseStatus::WON,
        ]);
    }

    public function test_reporting_lost_requires_a_reason(): void
    {
        $case = $this->makeCase(['status' => SupportCaseStatus::SENT_TO_AGENT]);

        $this->postJson("/api/v1/me/support-cases/{$case->id}/outcome", [
            'outcome' => SupportCaseStatus::LOST,
        ])->assertStatus(422)->assertJsonValidationErrors('lost_reason');

        $this->postJson("/api/v1/me/support-cases/{$case->id}/outcome", [
            'outcome' => SupportCaseStatus::LOST,
            'lostReason' => 'price_too_high',
        ])->assertOk()->assertJsonPath('data.lostReason', 'price_too_high');
    }

    public function test_an_agent_cannot_report_before_the_quote_was_sent(): void
    {
        // Still being shopped — there is nothing for the customer to decide on.
        $case = $this->makeCase(['status' => SupportCaseStatus::REQUESTING]);

        $this->postJson("/api/v1/me/support-cases/{$case->id}/outcome", [
            'outcome' => SupportCaseStatus::WON,
        ])->assertStatus(422)->assertJsonValidationErrors('outcome');

        $this->assertSame(SupportCaseStatus::REQUESTING, $case->refresh()->status);
    }

    public function test_an_agent_cannot_report_an_arbitrary_status(): void
    {
        $case = $this->makeCase(['status' => SupportCaseStatus::SENT_TO_AGENT]);

        // Only won/lost are offered — an agent must not drive the pipeline.
        $this->postJson("/api/v1/me/support-cases/{$case->id}/outcome", [
            'outcome' => SupportCaseStatus::QUOTES_RECEIVED,
        ])->assertStatus(422)->assertJsonValidationErrors('outcome');
    }

    // ── Customer picker (agent-scoped) ───────────────────────────────────

    /** @param array<string,mixed> $attrs */
    private function makeCustomer(array $attrs = []): Customer
    {
        return Customer::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'customer_code' => CustomerNumbering::next((int) $this->tenant->id),
            'customer_type' => 'individual',
            'first_name' => 'ลูกค้า',
            'last_name' => 'ทดสอบ',
        ], $attrs));
    }

    public function test_an_agent_only_searches_their_own_customers(): void
    {
        $mine = $this->makeCustomer(['first_name' => 'ของฉัน', 'assigned_agent_id' => $this->agent->id]);
        $this->makeCustomer(['first_name' => 'ของคนอื่น']); // unassigned → not theirs

        $res = $this->getJson('/api/v1/me/customers')->assertOk();
        $ids = array_column($res->json('data'), 'id');
        $this->assertSame([(string) $mine->id], $ids);
    }

    public function test_the_picker_accepts_an_empty_query(): void
    {
        // ConvertEmptyStringsToNull turns `?q=` into null, and the picker sends
        // an empty query when it opens on focus.
        $this->getJson('/api/v1/me/customers?q=')->assertOk();
    }

    public function test_an_agent_can_add_a_customer_from_the_portal(): void
    {
        $res = $this->postJson('/api/v1/me/customers', [
            'firstName' => 'สมหญิง',
            'lastName' => 'ใจดี',
            'phone' => '081-111-2222',
        ])->assertCreated();

        $id = $res->json('data.id');
        $customer = Customer::findOrFail($id);
        // Assigned to the creator, so it is immediately searchable above.
        $this->assertSame($this->agent->id, (int) $customer->assigned_agent_id);
        $this->assertSame($this->agent->id, (int) $customer->created_by_agent_id);
        $this->assertStringStartsWith('C', (string) $customer->customer_code);

        // urlencode: the test client does not encode a raw multibyte query
        // string, so the Thai term never reaches the validator.
        $this->getJson('/api/v1/me/customers?q='.urlencode('สมหญิง'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_a_case_can_be_linked_to_an_owned_customer(): void
    {
        $mine = $this->makeCustomer(['assigned_agent_id' => $this->agent->id]);

        $res = $this->postJson('/api/v1/me/support-cases', [
            'customerId' => $mine->id,
            'customerName' => 'ลูกค้า ทดสอบ',
            'productNote' => 'ประกันชีวิต',
        ])->assertCreated();

        $this->assertSame((string) $mine->id, $res->json('data.customerId'));
    }

    public function test_a_case_cannot_be_linked_to_another_agents_customer(): void
    {
        // Without this guard the picker could be bypassed to attach someone
        // else's customer by posting a raw id.
        $foreign = $this->makeCustomer(['first_name' => 'ของคนอื่น']);

        $this->postJson('/api/v1/me/support-cases', [
            'customerId' => $foreign->id,
            'customerName' => 'แอบผูก',
            'productNote' => 'x',
        ])->assertNotFound();

        $this->assertSame(0, SupportCase::query()->count());
    }

    public function test_a_user_with_no_agent_record_gets_404(): void
    {
        $staff = User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'เจ้าหน้าที่',
            'email' => 'staff-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'sales_support',
            'role_id' => Role::query()->where('key', 'sales_support')->value('id'),
        ]);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/me/support-cases')->assertNotFound();
    }
}
