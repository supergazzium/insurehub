<?php

declare(strict_types=1);

namespace Tests\Feature\Policy;

use App\Models\Policy;
use App\Models\PolicyEvent;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Policy\Concerns\BuildsPolicyFixtures;
use Tests\TestCase;

/**
 * POST /policies/{policy}/status — admin status override (ops request:
 * "switch from any status to any status manually"). Bypasses the single-step
 * transition matrix; records a detailsUpdated audit event.
 */
class PolicyStatusOverrideTest extends TestCase
{
    use BuildsPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacPermissionSeeder::class);
        $this->buildFixtures();
        $this->tenant->update(['policy_verify_required' => false]);
        Sanctum::actingAs($this->admin);
    }

    public function test_override_allows_a_non_adjacent_forward_jump(): void
    {
        // draft → active is NOT a single-step verb; the override sets it directly.
        $policy = $this->makePolicy(['status' => 'draft']);

        $this->postJson("/api/v1/policies/{$policy->id}/status", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertSame('active', $policy->fresh()->status);
    }

    public function test_override_allows_a_backward_jump(): void
    {
        // active → draft is impossible on the state machine; override permits it.
        $policy = $this->makePolicy(['status' => 'active']);

        $this->postJson("/api/v1/policies/{$policy->id}/status", ['status' => 'draft'])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft');

        $this->assertSame('draft', $policy->fresh()->status);
    }

    public function test_override_to_approved_stamps_approved_date(): void
    {
        // The Policy saving hook stamps approved_date when status becomes
        // approved with no date — so the fulfilment checkbox + override agree.
        $policy = $this->makePolicy(['status' => 'draft', 'approved_date' => null]);

        $this->postJson("/api/v1/policies/{$policy->id}/status", ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertNotNull($policy->fresh()->approved_date);
    }

    public function test_override_records_an_audit_event_with_from_and_to(): void
    {
        $policy = $this->makePolicy(['status' => 'issued']);

        $this->postJson("/api/v1/policies/{$policy->id}/status", ['status' => 'cancelled', 'note' => 'ยกเลิกโดยแอดมิน'])
            ->assertOk();

        $event = PolicyEvent::query()
            ->where('policy_id', $policy->id)
            ->where('type', 'detailsUpdated')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('issued', $event->payload['statusOverride']['from']);
        $this->assertSame('cancelled', $event->payload['statusOverride']['to']);
        $this->assertSame('ยกเลิกโดยแอดมิน', $event->payload['note']);
    }

    public function test_override_rejects_an_unknown_status(): void
    {
        $policy = $this->makePolicy(['status' => 'draft']);

        $this->postJson("/api/v1/policies/{$policy->id}/status", ['status' => 'bogus'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_override_to_same_status_is_a_noop_with_no_extra_event(): void
    {
        $policy = $this->makePolicy(['status' => 'active']);
        $before = PolicyEvent::where('policy_id', $policy->id)->count();

        $this->postJson("/api/v1/policies/{$policy->id}/status", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($before, PolicyEvent::where('policy_id', $policy->id)->count());
    }

    public function test_override_is_tenant_scoped(): void
    {
        // A policy belonging to ANOTHER tenant is invisible to this admin.
        $otherTenant = \App\Models\Tenant::create([
            'slug' => 'other-'.uniqid(), 'name' => 'Other Broker', 'active' => true,
            'payout_require_freelook' => false, 'payout_require_insurer_received' => false, 'payout_require_customer_paid' => false,
        ]);
        $policy = $this->makePolicy(['status' => 'draft']);
        $policy->forceFill(['tenant_id' => $otherTenant->id])->saveQuietly();

        $this->postJson("/api/v1/policies/{$policy->id}/status", ['status' => 'active'])
            ->assertNotFound();
    }
}
