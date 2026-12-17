<?php

declare(strict_types=1);

namespace Tests\Feature\Commission;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * commission:backfill-receivables — materialises commission_receivables from the
 * source-reconciled policies.comm_carrier_to_hub_amount (fixes the zeroed
 * migration shell). Inserts policy rows directly (the command reads at the
 * SQL/query-builder layer, so no model factory is needed).
 */
class BackfillCommissionReceivablesTest extends TestCase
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
        DB::table('carriers')->insert([
            'id' => 1, 'tenant_id' => $this->tenantId, 'code' => 'C1', 'name' => 'Carrier 1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // policies.product_id / writing_agent_id are NOT NULL FKs — seed one each.
        DB::table('products')->insert([
            'id' => 1, 'tenant_id' => $this->tenantId, 'carrier_id' => 1,
            'code' => 'P000001', 'name' => 'Product 1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('agents')->insert([
            'id' => 1, 'tenant_id' => $this->tenantId, 'agent_code' => 'AG0001',
            'agent_type' => 'AG', 'first_name' => 'Agent', 'last_name' => '1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function policy(array $attrs): int
    {
        return (int) DB::table('policies')->insertGetId(array_merge([
            'tenant_id' => $this->tenantId,
            'customer_id' => DB::table('customers')->insertGetId([
                'tenant_id' => $this->tenantId,
                'customer_code' => 'T'.str_pad((string) ++$this->seq, 6, '0', STR_PAD_LEFT),
                'created_at' => now(), 'updated_at' => now(),
            ]),
            'imported_from_legacy' => true,
            'carrier_id' => 1,
            'product_id' => 1,
            'writing_agent_id' => 1,
            'policy_year' => 1,
            'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    public function test_inserts_a_received_receivable_from_the_carrier_amount(): void
    {
        $pid = $this->policy(['comm_carrier_to_hub_amount' => 1234.56]);

        $this->artisan('commission:backfill-receivables')->assertSuccessful();

        $row = DB::table('commission_receivables')
            ->where('policy_id', $pid)->where('commission_type', 'MAIN')->where('line_no', 0)->first();

        $this->assertNotNull($row);
        $this->assertSame('Received', $row->status);
        $this->assertSame('legacy', $row->source);
        $this->assertEquals(1234.56, (float) $row->expected_amount);
        $this->assertEquals(1234.56, (float) $row->received_amount);
    }

    public function test_skips_non_commissionable_and_deleted_policies(): void
    {
        $zero = $this->policy(['comm_carrier_to_hub_amount' => 0]);
        $deleted = $this->policy(['comm_carrier_to_hub_amount' => 500, 'deleted_at' => now()]);
        $noCarrier = $this->policy(['comm_carrier_to_hub_amount' => 500, 'carrier_id' => null]);

        $this->artisan('commission:backfill-receivables')->assertSuccessful();

        foreach ([$zero, $deleted, $noCarrier] as $pid) {
            $this->assertDatabaseMissing('commission_receivables', [
                'policy_id' => $pid, 'commission_type' => 'MAIN', 'line_no' => 0,
            ]);
        }
    }

    public function test_is_idempotent(): void
    {
        $pid = $this->policy(['comm_carrier_to_hub_amount' => 777.0]);

        $this->artisan('commission:backfill-receivables')->assertSuccessful();
        $this->artisan('commission:backfill-receivables')->assertSuccessful();

        $this->assertSame(1, DB::table('commission_receivables')
            ->where('policy_id', $pid)->where('commission_type', 'MAIN')->where('line_no', 0)->count());
    }

    public function test_refills_a_zeroed_shell_but_preserves_a_human_edited_row(): void
    {
        $shellPid = $this->policy(['comm_carrier_to_hub_amount' => 900.0]);
        $humanPid = $this->policy(['comm_carrier_to_hub_amount' => 900.0]);

        // Pre-existing zeroed shell (what the broken migration left).
        DB::table('commission_receivables')->insert([
            'tenant_id' => $this->tenantId, 'policy_id' => $shellPid, 'insurer_id' => 1,
            'policy_year' => 1, 'commission_type' => 'MAIN', 'line_no' => 0,
            'expected_amount' => 0, 'received_amount' => 0, 'status' => 'Pending',
            'source' => 'system', 'version' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Human-entered row — a real figure an operator keyed. Must NOT be overwritten.
        DB::table('commission_receivables')->insert([
            'tenant_id' => $this->tenantId, 'policy_id' => $humanPid, 'insurer_id' => 1,
            'policy_year' => 1, 'commission_type' => 'MAIN', 'line_no' => 0,
            'expected_amount' => 111.11, 'received_amount' => 111.11, 'status' => 'Received',
            'source' => 'manual', 'version' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('commission:backfill-receivables')->assertSuccessful();

        $shell = DB::table('commission_receivables')->where('policy_id', $shellPid)->first();
        $this->assertEquals(900.0, (float) $shell->expected_amount, 'zeroed shell refilled');
        $this->assertSame('Received', $shell->status);

        $human = DB::table('commission_receivables')->where('policy_id', $humanPid)->first();
        $this->assertEquals(111.11, (float) $human->expected_amount, 'human row preserved');
        $this->assertSame('manual', $human->source);
    }
}
