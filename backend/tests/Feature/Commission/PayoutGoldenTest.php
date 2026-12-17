<?php

declare(strict_types=1);

namespace Tests\Feature\Commission;

use App\Models\Agent;
use App\Models\CommissionPayoutBatch;
use App\Models\CommissionPayoutPayee;
use App\Services\Commission\CommissionPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Commission\Concerns\BuildsPayoutScenario;
use Tests\Feature\Policy\Concerns\BuildsPolicyFixtures;
use Tests\TestCase;

class PayoutGoldenTest extends TestCase
{
    use BuildsPayoutScenario;
    use BuildsPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFixtures();
        $this->seedMgm();

        // P2 (payee materialization) is built — these golden cases are the
        // exact-amount oracle for per-payee gross/deduction/taxable/vat/wht/net/form.
    }

    public static function cases(): array
    {
        $rows = array_map(
            fn (string $line): array => str_getcsv($line, ',', '"', ''),
            file(dirname(__DIR__, 2).'/fixtures/payout-golden.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        );
        $header = array_shift($rows);
        $cases = [];
        foreach ($rows as $row) {
            $r = array_combine($header, $row);
            $cases[$r['case']][$r['case']] ??= [];
            $cases[$r['case']][$r['case']][] = $r;
        }

        return array_map(fn ($c) => array_values($c), $cases);
    }

    #[DataProvider('cases')]
    public function test_golden_case(array $expected): void
    {
        $first = $expected[0];
        $service = app(CommissionPayoutService::class);
        $roles = $first['structure'] === 'clawback'
            ? $this->runClawbackCase($first)
            : $this->runStructureCase($first);

        // Direct (own-sale) and referral/override lines are now separate payout
        // KINDS, so a scenario with an upline produces TWO batches. Approve every
        // batch the scenario created, then find each role's payee across them —
        // the seller lands in the direct batch, uplines in the referral batch.
        $batches = CommissionPayoutBatch::query()->orderBy('id')->get();
        foreach ($batches as $b) {
            if (in_array($b->status, [CommissionPayoutBatch::STATUS_DRAFT, CommissionPayoutBatch::STATUS_GENERATED], true)) {
                $service->approveBatch($b, $this->staff->id);
            }
        }

        foreach ($expected as $row) {
            $agent = $roles[$row['role']];
            // Newest payee for this agent — the clawback case pays a first round,
            // then a second round that carries the deduction; the golden amounts
            // (incl. deduction) are the SECOND round, i.e. the latest payee row.
            $payee = CommissionPayoutPayee::query()->where('agent_id', $agent->id)
                ->orderByDesc('id')->firstOrFail();
            $label = "{$row['case']} {$row['role']}";
            $this->assertSame($row['gross'], number_format((float) $payee->gross_amount, 2, '.', ''), "{$label} gross");
            $this->assertSame($row['deduction'], number_format((float) $payee->deduction_amount, 2, '.', ''), "{$label} deduction");
            $this->assertSame($row['taxable'], number_format((float) $payee->taxable_amount, 2, '.', ''), "{$label} taxable");
            $this->assertSame($row['vat_amount'], number_format((float) $payee->vat_amount, 2, '.', ''), "{$label} vat");
            $this->assertSame($row['total'], number_format((float) $payee->total_amount, 2, '.', ''), "{$label} total");
            $this->assertSame($row['wht_rate'], number_format((float) $payee->wht_rate, 2, '.', ''), "{$label} wht rate");
            $this->assertSame($row['wht'], number_format((float) $payee->wht_amount, 2, '.', ''), "{$label} wht");
            $this->assertSame($row['net'], number_format((float) $payee->net_amount, 2, '.', ''), "{$label} net");
            $this->assertSame($row['wht_form'], $payee->wht_form, "{$label} form");
        }
    }

    private function runStructureCase(array $c): array
    {
        $kind = $c['kind'];
        $vat = $c['vat'];
        $roles = [];
        if ($c['structure'] === 'line2') {
            $roles['upline2'] = $this->payoutAgent(5, null, $kind, $vat);
            $roles['upline1'] = $this->payoutAgent(3, $roles['upline2'], $kind, $vat);
        } elseif ($c['structure'] === 'referral') {
            $roles['upline1'] = $this->payoutAgent(1, null, $kind, $vat);
        }
        $roles['seller'] = $this->payoutAgent(1, $roles['upline1'] ?? null, $kind, $vat);
        $this->sellAndPay($roles['seller']);

        $service = app(CommissionPayoutService::class);
        $tid = (int) $this->tenant->id;
        // Direct batch (seller own-sale) always; referral batch too when the
        // structure has uplines (their override/referral lines are a separate kind).
        $service->createBatch($tid, null, null, $this->admin->id, null, null, null, null, CommissionPayoutService::KIND_DIRECT);
        if (isset($roles['upline1'])) {
            $service->createBatch($tid, null, null, $this->admin->id, null, null, null, null, CommissionPayoutService::KIND_REFERRAL);
        }

        return $roles;
    }

    private function runClawbackCase(array $c): array
    {
        $service = app(CommissionPayoutService::class);
        $upline = $this->payoutAgent(1);
        $seller = $this->payoutAgent(1, $upline);
        $old = $this->sellAndPay($seller);
        $tid = (int) $this->tenant->id;
        // Pay out the first round (direct + referral) so there is a settled
        // history for the clawback to net against.
        $first = $service->createBatch($tid, null, null, $this->admin->id, null, null, null, null, CommissionPayoutService::KIND_DIRECT);
        $service->markPaid($service->approveBatch($first, $this->staff->id), now()->toDateString(), 'TRF-1', $this->admin->id);
        $firstRef = $service->createBatch($tid, null, null, $this->admin->id, null, null, null, null, CommissionPayoutService::KIND_REFERRAL);
        $service->markPaid($service->approveBatch($firstRef, $this->staff->id), now()->toDateString(), 'TRF-1R', $this->admin->id);

        $old->update(['status' => 'cancelled', 'cancel_date' => now()->toDateString()]);
        $this->actingAsAdmin();
        $this->patchJson("/api/v1/policies/{$old->id}/cancellation-review", [
            'clawbackAmount' => 500, 'checks' => ['refund' => 'na', 'clawback' => 'done', 'carrierDeduct' => 'done'], 'markReviewed' => true,
        ])->assertOk()->assertJsonPath('data.uplineRatio', 0.25);

        // Second round carries the clawback deductions against the new sale.
        $this->sellAndPay($seller);
        $service->createBatch($tid, null, null, $this->admin->id, null, null, null, null, CommissionPayoutService::KIND_DIRECT);
        $service->createBatch($tid, null, null, $this->admin->id, null, null, null, null, CommissionPayoutService::KIND_REFERRAL);

        return ['seller' => $seller, 'upline1' => $upline];
    }
}
