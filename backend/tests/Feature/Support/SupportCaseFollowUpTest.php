<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Carrier;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\SupportCaseInsurer;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SupportCaseFollowUp;
use App\Support\SupportCaseStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 8 of docs/support-case-spec.md — ติดตามงาน.
 *
 * The bug these tests exist for: a case sitting ten days with a silent insurer
 * was invisible to `overdueOnly`, because that filter only looked at a
 * hand-typed `next_action_due`. Staleness is now derived.
 */
class SupportCaseFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'fu-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);
        $this->user = User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'เจ้าหน้าที่',
            'email' => 'fu-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'sales_support',
            'role_id' => Role::query()->where('key', 'sales_support')->value('id'),
        ]);
        Sanctum::actingAs($this->user);
    }

    /** @param array<string,mixed> $overrides */
    private function makeCase(array $overrides = []): SupportCase
    {
        return SupportCase::query()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'case_no' => 'CASE-2026-'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT),
            'customer_name' => 'ลูกค้าทดสอบ',
            'product_note' => 'ประกันชีวิต',
            'status' => SupportCaseStatus::NEW,
            'status_changed_at' => now(),
        ], $overrides));
    }

    private function carrier(): Carrier
    {
        return Carrier::query()->create([
            'tenant_id' => $this->tenant->id,
            'code' => 'C'.substr(uniqid(), -4),
            'name' => 'Test Life',
        ]);
    }

    // ── The original bug ─────────────────────────────────────────────────

    public function test_a_case_with_a_silent_insurer_needs_follow_up(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
            'status_changed_at' => now()->subDays(10),
        ]);
        SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $this->carrier()->id,
            'state' => 'asked',
            'asked_at' => now()->subDays(10),
        ]);

        // No next_action_due typed anywhere — this was invisible before.
        $this->assertNull($case->next_action_due);

        $case->load(['tenant', 'insurers']);
        $verdict = SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant));

        $this->assertTrue($verdict['needsFollowUp']);
        $this->assertContains(SupportCaseFollowUp::REASON_INSURER_SILENT, $verdict['reasons']);
        $this->assertSame(10, $verdict['daysWaiting']);
    }

    public function test_the_overdue_filter_returns_a_silent_case(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
        ]);
        SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $this->carrier()->id,
            'state' => 'asked',
            'asked_at' => now()->subDays(10),
        ]);

        $res = $this->getJson('/api/v1/support-cases?overdueOnly=1')->assertOk();
        $ids = array_column($res->json('data'), 'id');
        $this->assertContains((string) $case->id, $ids, 'a 10-day-silent case must appear in the follow-up queue');
        $res->assertJsonPath('data.0.needsFollowUp', true);
    }

    public function test_an_insurer_still_inside_the_sla_is_not_chased(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
        ]);
        SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $this->carrier()->id,
            'state' => 'asked',
            'asked_at' => now()->subDay(),
        ]);

        $case->load(['tenant', 'insurers']);
        $this->assertFalse(
            SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant))['needsFollowUp'],
        );
    }

    public function test_an_insurer_that_replied_is_not_chased(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
        ]);
        SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $this->carrier()->id,
            'state' => 'quoted',
            'asked_at' => now()->subDays(20),
            'replied_at' => now()->subDays(15),
        ]);

        $case->load(['tenant', 'insurers']);
        $this->assertFalse(
            SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant))['needsFollowUp'],
        );
    }

    // ── Other derived reasons ────────────────────────────────────────────

    public function test_an_unassigned_case_is_surfaced(): void
    {
        $case = $this->makeCase(['created_at' => now()->subDays(3)]);
        $case->load(['tenant', 'insurers']);

        $verdict = SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant));
        $this->assertTrue($verdict['needsFollowUp']);
        $this->assertContains(SupportCaseFollowUp::REASON_UNASSIGNED, $verdict['reasons']);
    }

    public function test_a_held_quotation_is_surfaced(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::QUOTES_RECEIVED,
            'owner_user_id' => $this->user->id,
            'status_changed_at' => now()->subDays(7),
        ]);
        $case->load(['tenant', 'insurers']);

        $verdict = SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant));
        $this->assertContains(SupportCaseFollowUp::REASON_QUOTE_NOT_SENT, $verdict['reasons']);
    }

    public function test_a_silent_agent_is_surfaced(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::SENT_TO_AGENT,
            'owner_user_id' => $this->user->id,
            'status_changed_at' => now()->subDays(5),
        ]);
        $case->load(['tenant', 'insurers']);

        $verdict = SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant));
        $this->assertContains(SupportCaseFollowUp::REASON_AGENT_SILENT, $verdict['reasons']);
    }

    public function test_terminal_cases_are_never_chased(): void
    {
        foreach ([SupportCaseStatus::WON, SupportCaseStatus::LOST] as $status) {
            $case = $this->makeCase([
                'status' => $status,
                'status_changed_at' => now()->subDays(90),
                'next_action_due' => now()->subDays(60)->toDateString(),
            ]);
            $case->load(['tenant', 'insurers']);
            $this->assertFalse(
                SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant))['needsFollowUp'],
                "{$status} must never appear in the follow-up queue",
            );
        }
    }

    public function test_a_manually_typed_past_due_date_still_counts(): void
    {
        // The manual override must keep working alongside the derived signal.
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
            'next_action' => 'โทรหา underwriter',
            'next_action_due' => now()->subDays(2)->toDateString(),
        ]);
        $case->load(['tenant', 'insurers']);

        $verdict = SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant));
        $this->assertTrue($verdict['needsFollowUp']);
        $this->assertContains(SupportCaseFollowUp::REASON_ACTION_DUE, $verdict['reasons']);
    }

    public function test_the_sla_is_configurable_per_tenant(): void
    {
        $this->tenant->update(['case_insurer_sla_days' => 14]);
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
        ]);
        SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $this->carrier()->id,
            'state' => 'asked',
            'asked_at' => now()->subDays(10),
        ]);

        $case->load(['tenant', 'insurers']);
        // 10 days < the tenant's 14-day threshold.
        $this->assertFalse(
            SupportCaseFollowUp::evaluate($case, SupportCaseFollowUp::thresholds($this->tenant->fresh()))['needsFollowUp'],
        );
    }

    public function test_the_queue_reports_counts_by_reason(): void
    {
        $this->makeCase(['created_at' => now()->subDays(5)]); // unassigned
        $sent = $this->makeCase([
            'status' => SupportCaseStatus::SENT_TO_AGENT,
            'owner_user_id' => $this->user->id,
            'status_changed_at' => now()->subDays(9),
        ]);

        $res = $this->getJson('/api/v1/support-cases')->assertOk();
        $this->assertSame(2, $res->json('meta.followUp.total'));
        $this->assertSame(1, $res->json('meta.followUp.'.SupportCaseFollowUp::REASON_UNASSIGNED));
        $this->assertSame(1, $res->json('meta.followUp.'.SupportCaseFollowUp::REASON_AGENT_SILENT));
        $this->assertNotNull($sent->id);
    }

    // ── P3: the chase log (ทวง) ──────────────────────────────────────────

    public function test_a_phone_chase_is_logged_and_counted(): void
    {
        $case = $this->makeCase(['owner_user_id' => $this->user->id]);

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/chases", [
            'target' => 'insurer',
            'channel' => 'phone',
            'note' => 'โทรตามแล้ว',
        ])->assertOk();

        // Phone/LINE chases were invisible before — only email left a trace.
        $this->assertSame(1, $res->json('data.chaseCount'));
        $this->assertNotNull($res->json('data.lastChasedAt'));
        $this->assertSame('phone', $res->json('data.chases.0.channel'));
        $this->assertDatabaseHas('support_case_events', [
            'support_case_id' => $case->id, 'type' => 'chased',
        ]);
    }

    public function test_chasing_restarts_the_follow_up_clock(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::SENT_TO_AGENT,
            'owner_user_id' => $this->user->id,
            'status_changed_at' => now()->subDays(9),
            'next_action_due' => now()->subDays(4)->toDateString(),
        ]);

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/chases", [
            'target' => 'agent', 'channel' => 'line', 'note' => 'ทักไลน์แล้ว',
        ])->assertOk();

        // The due date must move forward; otherwise the queue keeps nagging
        // for a chase that was just done.
        $this->assertGreaterThanOrEqual(
            now()->toDateString(),
            (string) $res->json('data.nextActionDue'),
        );
        // The snapshot records how long we had waited at the time.
        $this->assertSame(9, $res->json('data.chases.0.daysWaiting'));
    }

    public function test_chasing_an_insurer_clears_the_silence_flag(): void
    {
        // Regression: pushing next_action_due alone left `insurer_silent` set,
        // because that reason reads asked_at — which a phone chase never
        // touches. The case stayed flagged however hard it was chased.
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
        ]);
        $carrier = $this->carrier();
        SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $carrier->id,
            'state' => 'asked',
            'asked_at' => now()->subDays(8),
        ]);

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/chases", [
            'target' => 'insurer',
            'channel' => 'phone',
            'note' => 'โทรตามแล้ว',
            'carrierId' => $carrier->id,
        ])->assertOk();

        $this->assertFalse(
            $res->json('data.needsFollowUp'),
            'a case just chased must drop out of the follow-up queue',
        );
        $this->assertNotContains('insurer_silent', $res->json('data.followUpReasons'));
    }

    public function test_chasing_does_not_restamp_an_insurer_that_replied(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
        ]);
        $carrier = $this->carrier();
        $insurer = SupportCaseInsurer::query()->create([
            'tenant_id' => $this->tenant->id,
            'support_case_id' => $case->id,
            'carrier_id' => $carrier->id,
            'state' => 'quoted',
            'asked_at' => now()->subDays(20),
            'replied_at' => now()->subDays(15),
        ]);
        $before = $insurer->asked_at;

        $this->postJson("/api/v1/support-cases/{$case->id}/chases", [
            'target' => 'agent', 'channel' => 'line',
        ])->assertOk();

        // Only unanswered insurers are re-stamped; a quoted one keeps its history.
        $this->assertEquals($before, $insurer->refresh()->asked_at);
    }

    public function test_an_unknown_channel_is_rejected(): void
    {
        $case = $this->makeCase();

        $this->postJson("/api/v1/support-cases/{$case->id}/chases", [
            'target' => 'insurer', 'channel' => 'telepathy',
        ])->assertStatus(422)->assertJsonValidationErrors('channel');
    }

    // ── P4: งานของฉันวันนี้ ───────────────────────────────────────────────

    public function test_my_work_buckets_by_urgency(): void
    {
        // Mine + stale → overdue.
        $this->makeCase([
            'status' => SupportCaseStatus::SENT_TO_AGENT,
            'owner_user_id' => $this->user->id,
            'status_changed_at' => now()->subDays(9),
        ]);
        // Mine + due today.
        $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
            'next_action_due' => now()->toDateString(),
        ]);

        $res = $this->getJson('/api/v1/support-cases/my-work')->assertOk();
        $this->assertSame(1, $res->json('meta.counts.overdue'));
        $this->assertSame(1, $res->json('meta.counts.today'));
        $this->assertSame((string) $this->user->id, $res->json('meta.ownerUserId'));
    }

    public function test_my_work_includes_unassigned_but_excludes_other_owners(): void
    {
        $other = User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'คนอื่น',
            'email' => 'other-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'sales_support',
            'role_id' => Role::query()->where('key', 'sales_support')->value('id'),
        ]);
        $this->makeCase(['customer_name' => 'ไม่มีเจ้าของ']);               // unassigned
        $this->makeCase(['customer_name' => 'ของคนอื่น', 'owner_user_id' => $other->id]);

        $res = $this->getJson('/api/v1/support-cases/my-work')->assertOk();
        $names = [];
        foreach ($res->json('data') as $bucket) {
            foreach ($bucket as $row) {
                $names[] = $row['customerName'];
            }
        }
        // Unassigned work belongs to nobody yet, so it must be visible.
        $this->assertContains('ไม่มีเจ้าของ', $names);
        $this->assertNotContains('ของคนอื่น', $names);
    }

    public function test_my_work_excludes_terminal_cases(): void
    {
        $this->makeCase(['status' => SupportCaseStatus::WON, 'owner_user_id' => $this->user->id]);
        $this->makeCase(['status' => SupportCaseStatus::LOST, 'owner_user_id' => $this->user->id]);

        $res = $this->getJson('/api/v1/support-cases/my-work')->assertOk();
        $this->assertSame(0, array_sum($res->json('meta.counts')));
    }

    // ── P5: the ageing sweep ─────────────────────────────────────────────

    public function test_the_ageing_command_marks_a_stale_case_once_per_day(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::SENT_TO_AGENT,
            'owner_user_id' => $this->user->id,
            'status_changed_at' => now()->subDays(9),
        ]);

        $this->artisan('support:age-cases')->assertSuccessful();
        $this->assertSame(1, $case->events()->where('type', 'aged')->count());

        // Re-running must not spam the timeline.
        $this->artisan('support:age-cases')->assertSuccessful();
        $this->assertSame(1, $case->events()->where('type', 'aged')->count());
    }

    public function test_the_ageing_command_ignores_healthy_cases(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::REQUESTING,
            'owner_user_id' => $this->user->id,
            'next_action_due' => now()->addDays(3)->toDateString(),
        ]);

        $this->artisan('support:age-cases')->assertSuccessful();
        $this->assertSame(0, $case->events()->where('type', 'aged')->count());
    }

    // ── P2: the next action is set automatically ─────────────────────────

    public function test_creating_a_case_seeds_the_next_action(): void
    {
        $res = $this->postJson('/api/v1/support-cases', [
            'customerName' => 'ภัทรา',
            'productNote' => 'ประกันชีวิต',
        ])->assertCreated();

        // Previously both were null, so a new case was invisible until a human
        // typed something.
        $this->assertNotNull($res->json('data.nextAction'));
        $this->assertNotNull($res->json('data.nextActionDue'));
        $this->assertSame('มอบหมายผู้รับผิดชอบ', $res->json('data.nextAction'));
    }

    public function test_each_transition_updates_the_next_action(): void
    {
        $case = $this->makeCase(['owner_user_id' => $this->user->id]);

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::REQUESTING,
        ])->assertOk();
        $this->assertSame('ติดตามใบเสนอราคาจากบริษัทประกัน', $res->json('data.nextAction'));

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::QUOTES_RECEIVED,
        ])->assertOk();
        $this->assertSame('ส่งใบเสนอราคาให้ตัวแทน', $res->json('data.nextAction'));

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::SENT_TO_AGENT,
        ])->assertOk();
        $this->assertSame('ติดตามผลการตัดสินใจจากตัวแทน', $res->json('data.nextAction'));
    }

    public function test_a_terminal_transition_clears_the_clock(): void
    {
        $case = $this->makeCase([
            'status' => SupportCaseStatus::SENT_TO_AGENT,
            'owner_user_id' => $this->user->id,
        ]);

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/transition", [
            'status' => SupportCaseStatus::WON,
        ])->assertOk();

        // Nothing is owed on a won case — a stale due date would keep nagging.
        $this->assertNull($res->json('data.nextAction'));
        $this->assertNull($res->json('data.nextActionDue'));
    }

    public function test_assigning_an_owner_advances_the_next_action(): void
    {
        $case = $this->makeCase();

        $res = $this->postJson("/api/v1/support-cases/{$case->id}/assign", [
            'ownerUserId' => $this->user->id,
        ])->assertOk();

        $this->assertSame('ส่งอีเมลขอใบเสนอราคา', $res->json('data.nextAction'));
    }

    public function test_an_explicit_next_action_is_not_overwritten(): void
    {
        $case = $this->makeCase(['owner_user_id' => $this->user->id]);

        $this->patchJson("/api/v1/support-cases/{$case->id}", [
            'nextAction' => 'โทรหา underwriter คุณสมชาย',
            'nextActionDue' => now()->addDays(2)->toDateString(),
        ])->assertOk()->assertJsonPath('data.nextAction', 'โทรหา underwriter คุณสมชาย');
    }
}
