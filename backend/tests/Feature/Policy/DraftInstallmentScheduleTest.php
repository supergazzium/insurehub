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

    private function makePolicy(array $attrs): \App\Models\Policy
    {
        return \App\Models\Policy::create(array_merge([
            'tenant_id' => $this->tenantId,
            'customer_id' => $this->customerId(),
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
}
