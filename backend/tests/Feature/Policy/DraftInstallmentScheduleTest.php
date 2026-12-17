<?php

declare(strict_types=1);

namespace Tests\Feature\Policy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A policy created with an installment plan (จำนวนงวด ≥ 2) must materialise its
 * งวด schedule immediately — even as a draft — so the operator sees "รอชำระ" งวด
 * and can record payments against them without the payment modal re-creating the
 * plan each time (ops request / PolicyObserver::scheduleEligible).
 */
class DraftInstallmentScheduleTest extends TestCase
{
    use RefreshDatabase;

    private int $tenantId = 1;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('tenants')->insert([
            'id' => $this->tenantId, 'name' => 'Test', 'slug' => 'test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function customerId(): int
    {
        return (int) DB::table('customers')->insertGetId([
            'tenant_id' => $this->tenantId,
            'customer_code' => 'T'.str_pad((string) ++$this->seq, 6, '0', STR_PAD_LEFT),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A policy requires product_id/carrier_id/writing_agent_id (all NOT NULL FKs).
     *  Seed a carrier+product+agent and return [carrierId, productId, agentId]. */
    private function refs(): array
    {
        $carrierId = (int) DB::table('carriers')->insertGetId([
            'tenant_id' => $this->tenantId, 'code' => 'C'.(++$this->seq),
            'name' => 'Carrier', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = (int) DB::table('products')->insertGetId([
            'tenant_id' => $this->tenantId, 'carrier_id' => $carrierId,
            'code' => 'P'.str_pad((string) $this->seq, 6, '0', STR_PAD_LEFT),
            'name' => 'Product', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $agentId = (int) DB::table('agents')->insertGetId([
            'tenant_id' => $this->tenantId, 'agent_code' => 'AG'.str_pad((string) $this->seq, 4, '0', STR_PAD_LEFT),
            'agent_type' => 'AG', 'first_name' => 'Agent', 'last_name' => (string) $this->seq,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$carrierId, $productId, $agentId];
    }

    private function makePolicy(array $attrs): \App\Models\Policy
    {
        [$carrierId, $productId, $agentId] = $this->refs();

        return \App\Models\Policy::create(array_merge([
            'tenant_id' => $this->tenantId,
            'customer_id' => $this->customerId(),
            'product_id' => $productId,
            'carrier_id' => $carrierId,
            'writing_agent_id' => $agentId,
            'status' => 'draft',
            'main_premium' => 12000,
            'net_premium' => 12000,
            'premium_mode' => 'annual',
            'effective_date' => '2026-12-05',
            'first_due_inst_date' => '2026-12-05',
        ], $attrs));
    }

    public function test_draft_with_twelve_installments_gets_its_schedule_on_create(): void
    {
        $policy = $this->makePolicy(['installment_term' => 12]);

        $this->assertSame(12, $policy->installments()->count(),
            'a 12-งวด draft must have its 12 งวด materialised at creation');
        $this->assertSame(
            ['pending'],
            $policy->installments()->reorder()->pluck('status')->unique()->values()->all(),
            'all งวด start as รอชำระ (pending)',
        );
    }

    public function test_annual_draft_gets_no_schedule(): void
    {
        $policy = $this->makePolicy(['installment_term' => null]);

        $this->assertSame(0, $policy->installments()->count(),
            'a single-payment (annual) draft must NOT get an installment schedule');
    }

    public function test_setting_installment_term_on_an_existing_draft_materialises_the_schedule(): void
    {
        $policy = $this->makePolicy(['installment_term' => null]);
        $this->assertSame(0, $policy->installments()->count());

        $policy->update(['installment_term' => 6]);

        $this->assertSame(6, $policy->fresh()->installments()->count(),
            'raising จำนวนงวด on a draft must (re)build the schedule');
    }

    public function test_installment_base_includes_rider_premiums(): void
    {
        // main 1,000 + two riders 300 + 200 = 1,500 gross, split over 3 งวด = 500 each.
        [$carrierId, $productId, $agentId] = $this->refs();
        $policy = \App\Models\Policy::create([
            'tenant_id' => $this->tenantId,
            'customer_id' => $this->customerId(),
            'product_id' => $productId,
            'carrier_id' => $carrierId,
            'writing_agent_id' => $agentId,
            'status' => 'active',
            'main_premium' => 1000,
            'net_premium' => 1000,
            'premium_mode' => 'annual',
            'installment_term' => 3,
            'effective_date' => '2026-12-05',
            'first_due_inst_date' => '2026-12-05',
        ]);
        // No schedule yet (created before riders exist for this assertion path):
        $policy->installments()->delete();
        DB::table('policy_riders')->insert([
            ['policy_id' => $policy->id, 'name' => 'Rider A', 'premium' => 300, 'created_at' => now(), 'updated_at' => now()],
            ['policy_id' => $policy->id, 'name' => 'Rider B', 'premium' => 200, 'created_at' => now(), 'updated_at' => now()],
        ]);

        app(\App\Services\Policy\InstallmentSchedule::class)->sync($policy->fresh());

        $sched = $policy->fresh()->installments()->get();
        $this->assertSame(3, $sched->count());
        $this->assertEqualsWithDelta(1500.0, (float) $sched->sum('amount_due'), 0.01,
            'schedule must divide main + riders (1,500), not main alone (1,000)');
        $this->assertEqualsWithDelta(500.0, (float) $sched->first()->amount_due, 0.01);
    }
}
