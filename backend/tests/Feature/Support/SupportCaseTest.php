<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Carrier;
use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SupportCaseStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 2 of docs/support-case-spec.md — the case entity and its server-side
 * state machine. The previous implementation kept cases in browser memory and
 * enforced transitions only in the UI (which also let callers bypass them with
 * allowIrregular=true), so these tests pin the rules down server-side.
 */
class SupportCaseTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'sc-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);
        // Deliberately sales_support, not admin: this proves ordinary support
        // staff can run the desk without a wildcard role.
        $this->user = User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'เจ้าหน้าที่สนับสนุนงานขาย',
            'email' => 'staff-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'sales_support',
            'role_id' => Role::query()->where('key', 'sales_support')->value('id'),
        ]);
        Sanctum::actingAs($this->user);
    }

    private function carrier(string $code): Carrier
    {
        return Carrier::query()->create([
            'tenant_id' => $this->tenant->id,
            'code' => $code,
            'name' => $code.' Life',
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function createCase(array $overrides = []): SupportCase
    {
        return SupportCase::query()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'case_no' => 'CASE-2026-'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT),
            'customer_name' => 'ภัทรา จันทร์เพ็ญ',
            'product_note' => 'ประกันชีวิตตลอดชีพ',
            'status' => SupportCaseStatus::NEW,
            'status_changed_at' => now(),
        ], $overrides));
    }

    // ── Creation ─────────────────────────────────────────────────────────

    public function test_creating_a_case_allocates_a_case_number_and_logs_an_event(): void
    {
        $aia = $this->carrier('AIA');
        $tli = $this->carrier('TLI');

        $response = $this->postJson('/api/v1/support-cases', [
            'customerName' => 'ภัทรา จันทร์เพ็ญ',
            'customerPhone' => '081-987-1234',
            'productNote' => 'ประกันชีวิตตลอดชีพ',
            'targetPremium' => 45000,
            'carrierIds' => [$aia->id, $tli->id],
        ])->assertCreated();

        $response->assertJsonPath('data.status', SupportCaseStatus::NEW);
        $response->assertJsonPath('data.caseNo', 'CASE-'.now()->format('Y').'-0001');
        $this->assertCount(2, $response->json('data.insurers'));

        $case = SupportCase::query()->firstOrFail();
        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id,
            'type' => 'created',
        ]);
    }

    public function test_case_numbers_increment_per_tenant_per_year(): void
    {
        $this->createCase(['case_no' => 'CASE-'.now()->format('Y').'-0001']);
        $this->createCase(['case_no' => 'CASE-'.now()->format('Y').'-0007']);

        $this->postJson('/api/v1/support-cases', [
            'customerName' => 'ลูกค้าใหม่',
            'productNote' => 'ประกันสุขภาพ',
        ])->assertCreated()
            ->assertJsonPath('data.caseNo', 'CASE-'.now()->format('Y').'-0008');
    }

    // ── State machine ────────────────────────────────────────────────────

    public function test_legal_transition_is_accepted_and_recorded(): void
    {
        $case = $this->createCase();

        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::REQUESTING,
            'reason' => 'ส่งอีเมลขอใบเสนอราคาแล้ว',
        ])->assertOk()->assertJsonPath('data.status', SupportCaseStatus::REQUESTING);

        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id,
            'type' => 'status_changed',
            'from_status' => SupportCaseStatus::NEW,
            'to_status' => SupportCaseStatus::REQUESTING,
        ]);
    }

    public function test_illegal_transition_is_rejected(): void
    {
        // new → won skips the entire pipeline.
        $case = $this->createCase();

        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::WON,
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        $this->assertSame(SupportCaseStatus::NEW, $case->refresh()->status);
    }

    public function test_won_is_terminal(): void
    {
        $case = $this->createCase(['status' => SupportCaseStatus::WON]);

        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::REQUESTING,
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        $this->assertSame(SupportCaseStatus::WON, $case->refresh()->status);
    }

    public function test_losing_a_case_requires_a_reason(): void
    {
        $case = $this->createCase(['status' => SupportCaseStatus::SENT_TO_AGENT]);

        // Without a reason the win/loss analysis is worthless, so reject it.
        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::LOST,
        ])->assertStatus(422)->assertJsonValidationErrors('lost_reason');

        $this->assertSame(SupportCaseStatus::SENT_TO_AGENT, $case->refresh()->status);
    }

    public function test_insurer_declined_is_distinct_from_customer_declined(): void
    {
        $case = $this->createCase(['status' => SupportCaseStatus::SENT_TO_AGENT]);

        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::LOST,
            'lostReason' => 'insurer_declined',
            'lostNote' => 'underwriter ไม่รับเพราะประวัติสุขภาพ',
        ])->assertOk()->assertJsonPath('data.lostReason', 'insurer_declined');

        $this->assertSame('insurer_declined', $case->refresh()->lost_reason);
    }

    public function test_an_unknown_lost_reason_is_rejected(): void
    {
        $case = $this->createCase(['status' => SupportCaseStatus::SENT_TO_AGENT]);

        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::LOST,
            'lostReason' => 'because_i_said_so',
        ])->assertStatus(422)->assertJsonValidationErrors('lostReason');
    }

    public function test_reopening_a_lost_case_clears_the_loss(): void
    {
        $case = $this->createCase([
            'status' => SupportCaseStatus::LOST,
            'lost_reason' => 'no_response',
            'lost_note' => 'ติดต่อไม่ได้',
        ]);

        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::REQUESTING,
            'reason' => 'ลูกค้ากลับมาติดต่อ',
        ])->assertOk();

        $case->refresh();
        $this->assertSame(SupportCaseStatus::REQUESTING, $case->status);
        $this->assertNull($case->lost_reason, 'a reopened case must not keep a stale loss reason');
        $this->assertNull($case->lost_note);
    }

    public function test_won_records_the_chosen_insurer(): void
    {
        $aia = $this->carrier('AIA');
        $case = $this->createCase(['status' => SupportCaseStatus::SENT_TO_AGENT]);

        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::WON,
            'wonCarrierId' => $aia->id,
        ])->assertOk()->assertJsonPath('data.wonCarrierId', (string) $aia->id);
    }

    public function test_allowed_transitions_are_exposed_to_the_client(): void
    {
        $case = $this->createCase(['status' => SupportCaseStatus::QUOTES_RECEIVED]);

        $this->getJson("/api/v1/support-cases/{$case->id}")
            ->assertOk()
            ->assertJsonPath('data.allowedTransitions', [
                SupportCaseStatus::SENT_TO_AGENT,
                SupportCaseStatus::REQUESTING,
                SupportCaseStatus::LOST,
            ]);
    }

    // ── Assignment + notes ───────────────────────────────────────────────

    public function test_assigning_an_owner_logs_an_event(): void
    {
        $case = $this->createCase();

        $this->postJson("/api/v1/support-cases/{$case->id}/assign", [
            'ownerUserId' => $this->user->id,
        ])->assertOk()->assertJsonPath('data.ownerUserId', (string) $this->user->id);

        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id,
            'type' => 'assigned',
        ]);
    }

    public function test_notes_land_on_the_timeline(): void
    {
        $case = $this->createCase();

        $this->postJson("/api/v1/support-cases/{$case->id}/notes", [
            'body' => 'โทรหาลูกค้าแล้ว ขอเวลาตัดสินใจ 3 วัน',
        ])->assertOk();

        $event = SupportCaseEvent::query()->where('type', 'note')->firstOrFail();
        $this->assertSame('โทรหาลูกค้าแล้ว ขอเวลาตัดสินใจ 3 วัน', $event->body);
        $this->assertSame($this->user->id, $event->user_id);
    }

    // ── Listing + tenancy ────────────────────────────────────────────────

    public function test_unassigned_cases_sort_first(): void
    {
        $this->createCase(['customer_name' => 'มีเจ้าของ', 'owner_user_id' => $this->user->id]);
        $this->createCase(['customer_name' => 'ยังไม่มอบหมาย']);

        $this->getJson('/api/v1/support-cases')
            ->assertOk()
            ->assertJsonPath('data.0.customerName', 'ยังไม่มอบหมาย');
    }

    public function test_overdue_filter_returns_only_past_due_cases(): void
    {
        $this->createCase(['customer_name' => 'เลยกำหนด', 'next_action_due' => now()->subDay()->toDateString()]);
        $this->createCase(['customer_name' => 'ยังไม่ถึง', 'next_action_due' => now()->addWeek()->toDateString()]);

        $response = $this->getJson('/api/v1/support-cases?overdueOnly=1')->assertOk();
        $this->assertCount(1, $response->json('data'));
        $response->assertJsonPath('data.0.customerName', 'เลยกำหนด');
    }

    public function test_cases_from_another_tenant_are_not_visible(): void
    {
        $other = Tenant::query()->create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $foreign = $this->createCase(['tenant_id' => $other->id, 'customer_name' => 'ของ tenant อื่น']);

        $this->getJson('/api/v1/support-cases')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/support-cases/{$foreign->id}")->assertNotFound();
        $this->postJson("/api/v1/support-cases/{$foreign->id}/transition", [
            'status' => SupportCaseStatus::REQUESTING,
        ])->assertNotFound();
    }

    public function test_status_cannot_be_changed_through_a_plain_update(): void
    {
        $case = $this->createCase();

        $this->patchJson("/api/v1/support-cases/{$case->id}", [
            'status' => SupportCaseStatus::WON,
            'customerName' => 'ชื่อใหม่',
        ])->assertOk();

        $case->refresh();
        $this->assertSame('ชื่อใหม่', $case->customer_name);
        $this->assertSame(SupportCaseStatus::NEW, $case->status, 'PATCH must never move status — /transition owns that');
    }

    public function test_a_user_without_support_permissions_is_denied(): void
    {
        // `finance` has no support_cases permission — the gates must bite.
        $outsider = User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'การเงิน',
            'email' => 'fin-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'finance',
            'role_id' => Role::query()->where('key', 'finance')->value('id'),
        ]);
        $case = $this->createCase();
        Sanctum::actingAs($outsider);

        $this->getJson('/api/v1/support-cases')->assertForbidden();
        $this->getJson("/api/v1/support-cases/{$case->id}")->assertForbidden();
        $this->postJson('/api/v1/support-cases', [
            'customerName' => 'x', 'productNote' => 'y',
        ])->assertForbidden();
        $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::REQUESTING,
        ])->assertForbidden();
        $this->postJson("/api/v1/support-cases/{$case->id}/assign", [
            'ownerUserId' => null,
        ])->assertForbidden();
    }

    public function test_reselecting_insurers_keeps_existing_reply_history(): void
    {
        $aia = $this->carrier('AIA');
        $tli = $this->carrier('TLI');
        $case = $this->createCase();

        $this->patchJson("/api/v1/support-cases/{$case->id}", [
            'carrierIds' => [$aia->id, $tli->id],
        ])->assertOk();

        // AIA already replied; re-picking the set must not wipe that.
        $case->insurers()->where('carrier_id', $aia->id)
            ->update(['state' => 'quoted', 'replied_at' => now()]);

        $this->patchJson("/api/v1/support-cases/{$case->id}", [
            'carrierIds' => [$aia->id],
        ])->assertOk();

        $this->assertSame('quoted', $case->insurers()->where('carrier_id', $aia->id)->firstOrFail()->state);
        $this->assertSame(0, $case->insurers()->where('carrier_id', $tli->id)->count());
    }
}
