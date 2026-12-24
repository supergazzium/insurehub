<?php

declare(strict_types=1);

namespace Tests\Feature\Campaign;

use App\Models\Agent;
use App\Models\Campaign;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Policy;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Campaign\CampaignQualification;
use App\Services\Campaign\CampaignService;
use App\Support\CampaignEligibility;
use App\Support\CampaignMetric;
use App\Support\CampaignStatus;
use Database\Seeders\RbacPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The qualification engine — step 5. Covers the counting rules from spec §04
 * and the matching rows of 03_Test_Cases.xlsx (TC-05..TC-18, TC-30..TC-32).
 *
 * Reward reservation / redeem (TC-42..TC-47) is step 6 and is not here.
 */
class CampaignQualificationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $creator;

    private User $approver;

    private Agent $agent;

    private Product $product;

    private Product $otherProduct;

    private Customer $customer;

    private Carrier $carrier;

    private CampaignService $service;

    private CampaignQualification $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::query()->create(['name' => 'T', 'slug' => 'q-'.uniqid()]);
        $this->seed(RbacPermissionSeeder::class);
        $this->service = app(CampaignService::class);
        $this->engine = app(CampaignQualification::class);

        $this->creator = $this->makeUser();
        $this->approver = $this->makeUser();

        $this->agent = Agent::create([
            'tenant_id' => $this->tenant->id,
            'agent_code' => 'AG'.substr(uniqid(), -6),
            'agent_type' => 'AG',
            'first_name' => 'ตัวแทน',
        ]);

        $this->carrier = Carrier::query()->create([
            'tenant_id' => $this->tenant->id,
            'code' => 'C'.substr(uniqid(), -5),
            'name' => 'บริษัท',
        ]);
        $this->product = Product::query()->create([
            'tenant_id' => $this->tenant->id, 'carrier_id' => $this->carrier->id,
            'code' => 'P'.substr(uniqid(), -6), 'name' => 'สินค้าร่วมรายการ',
        ]);
        $this->otherProduct = Product::query()->create([
            'tenant_id' => $this->tenant->id, 'carrier_id' => $this->carrier->id,
            'code' => 'X'.substr(uniqid(), -6), 'name' => 'สินค้านอกรายการ',
        ]);
        $this->customer = Customer::query()->create([
            'tenant_id' => $this->tenant->id,
            'customer_code' => 'CU'.substr(uniqid(), -6),
            'first_name' => 'ลูกค้า', 'last_name' => 'ทดสอบ',
        ]);
    }

    private function makeUser(): User
    {
        return User::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'u'.uniqid(),
            'email' => 'u-'.uniqid().'@insurehub.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
            'role_id' => Role::query()->where('key', 'admin')->value('id'),
        ]);
    }

    /**
     * A published, joined campaign ready to score. Window 2027-01-01..01-31.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function liveCampaign(array $overrides = [], bool $join = true): Campaign
    {
        $campaign = $this->service->createDraft($this->tenant->id, $this->creator->id, array_merge([
            'name' => 'แคมเปญ', 'reward_name' => 'รางวัล',
            // Start in the past so publish() lands in ACTIVE and join() is open.
            'start_date' => '2020-01-01', 'end_date' => '2099-12-31',
            'date_basis' => 'submitted',
            'metric' => CampaignMetric::CASES, 'target_cases' => 10,
            'unlimited' => true,
        ], $overrides));
        $campaign->campaignProducts()->create([
            'tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
        ]);
        $this->service->addAudience($campaign, [$this->agent->id], $this->creator->id);
        $this->service->transition($campaign, CampaignStatus::PENDING_APPROVAL, $this->creator->id);
        $this->service->approve($campaign->refresh(), $this->approver->id);
        $campaign = $this->service->publish($campaign->refresh(), $this->approver->id);

        if ($join) {
            $this->service->join($campaign, $this->agent->id);
        }

        return $campaign->refresh();
    }

    /**
     * A policy that qualifies on every axis unless overridden.
     *
     * @param  array<string,mixed>  $attrs
     */
    private function makePolicy(array $attrs = []): Policy
    {
        return Policy::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'product_id' => $this->product->id,
            'carrier_id' => $this->carrier->id,
            'writing_agent_id' => $this->agent->id,
            'status' => 'active',
            'create_date' => '2027-01-15',
            'effective_date' => '2027-01-20',
            'approved_date' => '2027-01-16',
            'premium_mode' => 'annual',
            'main_premium' => 10750,
            'total_premium_paid' => 10750,
            'annual_premium' => 10750,
        ], $attrs));
    }

    /** Record a full payment so PremiumDue reports `paid`. */
    private function payInFull(Policy $policy, float $amount = 10750.0, string $date = '2027-01-18'): void
    {
        $policy->payments()->create([
            'payment_date' => $date,
            'amount' => $amount,
            'method' => 'bankTransfer',
            'settled_at' => now(),
        ]);
    }

    private function judge(Campaign $campaign, Policy $policy): \App\Models\CampaignJob
    {
        return $this->engine->evaluateJob($campaign, $policy->refresh());
    }

    // ── Approval × payment matrix (TC-05..TC-09) ─────────────────────────

    public function test_not_approved_and_not_paid_does_not_count(): void
    {
        $campaign = $this->liveCampaign();
        $job = $this->judge($campaign, $this->makePolicy(['approved_date' => null]));

        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_NOT_APPROVED, $job->reason);
    }

    public function test_approved_but_not_paid_does_not_count(): void
    {
        $campaign = $this->liveCampaign();
        // No payment rows → unpaid.
        $job = $this->judge($campaign, $this->makePolicy());

        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_NOT_PAID, $job->reason);
    }

    public function test_paid_but_not_approved_does_not_count(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy(['approved_date' => null]);
        $this->payInFull($policy);

        $job = $this->judge($campaign, $policy);
        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_NOT_APPROVED, $job->reason);
    }

    public function test_approved_and_paid_counts_once(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy();
        $this->payInFull($policy);

        $job = $this->judge($campaign, $policy);
        $this->assertTrue($job->eligible);
        $this->assertNull($job->reason);
        $this->assertSame(1_075_000, (int) $job->gross_satang, 'TC-10: 10,750 บาท incl. tax, never re-added');
    }

    /** TC-11 — replaying the same payment event must not double-count. */
    public function test_re_evaluating_is_idempotent(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy();
        $this->payInFull($policy);

        for ($i = 0; $i < 3; $i++) {
            $this->engine->evaluateJob($campaign, $policy->refresh());
        }
        $progress = $this->engine->recalculateAgent($campaign, $this->agent->id);

        $this->assertSame(1, \App\Models\CampaignJob::query()->where('campaign_id', $campaign->id)->count());
        $this->assertSame(1, $progress->case_count);
        $this->assertSame(1_075_000, $progress->premium_satang);
    }

    // ── Join gate (TC-02, TC-30, TC-31) ──────────────────────────────────

    /** TC-30 — filed before joining never counts, however it is paid later. */
    public function test_a_job_filed_before_joining_never_counts(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy(['create_date' => '2020-06-01', 'approved_date' => '2020-06-02']);
        $this->payInFull($policy, 10750.0, '2020-06-03');

        $job = $this->judge($campaign, $policy);
        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_BEFORE_JOIN, $job->reason);
    }

    /** TC-31 — same calendar day as the join counts. */
    public function test_a_job_filed_on_the_join_date_counts(): void
    {
        $campaign = $this->liveCampaign();
        $joinedAt = \App\Models\CampaignParticipant::query()
            ->where('campaign_id', $campaign->id)->value('joined_at');
        $sameDay = \Illuminate\Support\Carbon::parse((string) $joinedAt, 'UTC')
            ->setTimezone('Asia/Bangkok')->toDateString();

        $policy = $this->makePolicy(['create_date' => $sameDay, 'approved_date' => $sameDay]);
        $this->payInFull($policy, 10750.0, $sameDay);

        $this->assertTrue($this->judge($campaign, $policy)->eligible);
    }

    /** TC-02 — visible but never joined: nothing counts. */
    public function test_an_agent_who_never_joined_scores_nothing(): void
    {
        $campaign = $this->liveCampaign([], join: false);
        $policy = $this->makePolicy();
        $this->payInFull($policy);

        $job = $this->judge($campaign, $policy);
        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_BEFORE_JOIN, $job->reason);
    }

    // ── Product (D10) and installments (D11) ─────────────────────────────

    /** TC-16 — approved + paid but the product is not in the campaign. */
    public function test_a_non_participating_product_does_not_count(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy(['product_id' => $this->otherProduct->id]);
        $this->payInFull($policy);

        $job = $this->judge($campaign, $policy);
        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_PRODUCT_NOT_IN_CAMPAIGN, $job->reason);
    }

    /** D10 — a rider in the campaign does NOT qualify the policy. */
    public function test_a_rider_only_match_does_not_count_and_says_so(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy(['product_id' => $this->otherProduct->id]);
        $policy->riders()->create([
            'name' => 'สัญญาเพิ่มเติม',
            'product_id' => $this->product->id,   // IS in the campaign
            'premium' => 5000,
        ]);
        $this->payInFull($policy);

        $job = $this->judge($campaign, $policy);
        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_RIDER_ONLY_MATCH, $job->reason);
    }

    /** D11 — a multi-งวด policy is excluded outright. */
    public function test_an_installment_policy_does_not_count(): void
    {
        $campaign = $this->liveCampaign();
        // installment_term makes PolicyObserver materialise a 12-row schedule.
        $policy = $this->makePolicy(['installment_term' => 12]);
        $this->payInFull($policy);

        $this->assertGreaterThan(1, $policy->installments()->count(), 'fixture must be a real ผ่อน');

        $job = $this->judge($campaign, $policy);
        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_INSTALLMENT, $job->reason);
    }

    /**
     * A single-row schedule is an annual payment, NOT ผ่อน — it must count.
     *
     * PolicyObserver materialises exactly one งวด for a plain annual policy, so
     * this is the DEFAULT shape of most of the book, not a contrived case. If
     * the installment predicate were `>= 1` instead of `> 1` this would fail.
     */
    public function test_a_single_row_schedule_still_counts(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy();
        $this->payInFull($policy);

        $this->assertSame(1, $policy->installments()->count(),
            'an annual policy gets a single-row schedule from PolicyObserver');

        $this->assertTrue($this->judge($campaign, $policy->refresh())->eligible);
    }

    // ── Dates (TC-15, TC-32) ─────────────────────────────────────────────

    /**
     * TC-15 — filed 30 Jan, coverage starts 2 Feb, campaign covers January.
     * Counts on the submitted basis; not on the coverage basis.
     */
    public function test_the_date_basis_decides_which_window_the_job_falls_in(): void
    {
        $attrs = [
            'create_date' => '2027-01-30',
            'effective_date' => '2027-02-02',
            'approved_date' => '2027-01-31',
        ];

        $submitted = $this->liveCampaign(['start_date' => '2020-01-01', 'end_date' => '2027-01-31']);
        $p1 = $this->makePolicy($attrs);
        $this->payInFull($p1, 10750.0, '2027-01-31');
        $this->assertTrue($this->judge($submitted, $p1)->eligible, 'submitted basis: 30 Jan is in January');

        $coverage = $this->liveCampaign([
            'start_date' => '2020-01-01', 'end_date' => '2027-01-31', 'date_basis' => 'coverage',
        ]);
        $p2 = $this->makePolicy($attrs);
        $this->payInFull($p2, 10750.0, '2027-01-31');
        $job = $this->judge($coverage, $p2);
        $this->assertFalse($job->eligible, 'coverage basis: 2 Feb is outside January');
        $this->assertSame(CampaignEligibility::REASON_OUTSIDE_WINDOW, $job->reason);
    }

    /** TC-32 — a job filed the day after the campaign ends does not count. */
    public function test_a_job_filed_after_the_end_date_does_not_count(): void
    {
        $campaign = $this->liveCampaign(['start_date' => '2020-01-01', 'end_date' => '2027-01-31']);
        $policy = $this->makePolicy(['create_date' => '2027-02-01', 'approved_date' => '2027-02-01']);
        $this->payInFull($policy, 10750.0, '2027-02-01');

        $job = $this->judge($campaign, $policy);
        $this->assertFalse($job->eligible);
        $this->assertSame(CampaignEligibility::REASON_OUTSIDE_WINDOW, $job->reason);
    }

    // ── Cancellation and amendment (TC-17, TC-18) ────────────────────────

    /** TC-18 — cancelling subtracts the job from the total, exactly once. */
    public function test_cancelling_a_counted_job_subtracts_it(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy();
        $this->payInFull($policy);

        $this->engine->syncPolicy($policy->refresh());
        $this->assertSame(1, $this->engine->recalculateAgent($campaign, $this->agent->id)->case_count);

        $policy->update(['status' => 'cancelled', 'cancel_date' => '2027-02-01']);
        $this->engine->syncPolicy($policy->refresh());

        $progress = \App\Models\CampaignProgress::query()
            ->where('campaign_id', $campaign->id)->where('agent_id', $this->agent->id)->first();
        $this->assertSame(0, (int) $progress->case_count);
        $this->assertSame(0, (int) $progress->premium_satang);
    }

    /** TC-17 — amending the gross updates the amount, not the case count. */
    public function test_amending_the_premium_updates_the_amount_only(): void
    {
        $campaign = $this->liveCampaign(['metric' => CampaignMetric::PREMIUM, 'target_premium_satang' => 1_000_000, 'target_cases' => null]);
        $policy = $this->makePolicy();
        $this->payInFull($policy);
        $this->engine->syncPolicy($policy->refresh());

        $policy->update(['total_premium_paid' => 11000, 'annual_premium' => 11000]);
        $this->engine->syncPolicy($policy->refresh());

        $progress = \App\Models\CampaignProgress::query()
            ->where('campaign_id', $campaign->id)->where('agent_id', $this->agent->id)->first();
        $this->assertSame(1_100_000, (int) $progress->premium_satang);
        $this->assertSame(1, (int) $progress->case_count);
    }

    // ── Multiple campaigns (TC-12, TC-13) ────────────────────────────────

    /** TC-12 — one job counts in every campaign it qualifies for. */
    public function test_one_job_counts_in_both_a_case_and_a_premium_campaign(): void
    {
        $monthly = $this->liveCampaign(['name' => 'รายเดือน']);
        $yearly = $this->liveCampaign([
            'name' => 'รายปี',
            'metric' => CampaignMetric::PREMIUM,
            'target_premium_satang' => 5_000_000,
            'target_cases' => null,
        ]);

        $policy = $this->makePolicy();
        $this->payInFull($policy);
        $this->engine->syncPolicy($policy->refresh());

        $m = $this->engine->recalculateAgent($monthly, $this->agent->id);
        $y = $this->engine->recalculateAgent($yearly, $this->agent->id);

        $this->assertSame(1, $m->case_count, 'รายเดือน: +1 เคส');
        $this->assertSame(1, (int) $m->actual, 'case metric → actual is the count');
        $this->assertSame(1_075_000, (int) $y->actual, 'รายปี: +10,750 บาท');
    }

    // ── Progress / target semantics (TC-19, TC-20) ───────────────────────

    public function test_progress_tracks_target_and_records_first_achievement(): void
    {
        $campaign = $this->liveCampaign(['target_cases' => 2]);

        $first = $this->makePolicy();
        $this->payInFull($first);
        $this->engine->syncPolicy($first->refresh());
        $progress = $this->engine->recalculateAgent($campaign, $this->agent->id);
        $this->assertFalse($progress->achieved, '1 of 2 is not achieved');
        $this->assertNull($progress->first_achieved_at);

        $second = $this->makePolicy(['create_date' => '2027-01-20']);
        $this->payInFull($second, 10750.0, '2027-01-21');
        $this->engine->syncPolicy($second->refresh());
        $progress = $this->engine->recalculateAgent($campaign, $this->agent->id);

        $this->assertTrue($progress->achieved);
        $this->assertNotNull($progress->first_achieved_at);
        $achievedAt = $progress->first_achieved_at->toDateTimeString();

        // Dropping back below target keeps ถึงเป้าครั้งแรก.
        $second->update(['status' => 'cancelled']);
        $this->engine->syncPolicy($second->refresh());
        $progress = \App\Models\CampaignProgress::query()
            ->where('campaign_id', $campaign->id)->where('agent_id', $this->agent->id)->first();

        $this->assertFalse((bool) $progress->achieved);
        $this->assertSame(1, (int) $progress->case_count);
        $this->assertSame($achievedAt, $progress->first_achieved_at->toDateTimeString(),
            'first_achieved_at must survive the total dropping below target');
    }

    /** TC-20 — exceeding the target is kept as the real figure. */
    public function test_exceeding_the_target_keeps_the_real_total(): void
    {
        $campaign = $this->liveCampaign(['target_cases' => 1]);

        foreach (['2027-01-10', '2027-01-11'] as $d) {
            $p = $this->makePolicy(['create_date' => $d, 'approved_date' => $d]);
            $this->payInFull($p, 10750.0, $d);
            $this->engine->syncPolicy($p->refresh());
        }
        $progress = $this->engine->recalculateAgent($campaign, $this->agent->id);

        $this->assertTrue($progress->achieved);
        $this->assertSame(2, $progress->case_count, 'actual is not capped at target');
    }

    // ── Whole-campaign recalculation ─────────────────────────────────────

    public function test_recalculate_campaign_rebuilds_everything(): void
    {
        $campaign = $this->liveCampaign();
        $policy = $this->makePolicy();
        $this->payInFull($policy);

        $result = $this->engine->recalculateCampaign($campaign);

        $this->assertSame(1, $result['jobs']);
        $this->assertSame(1, $result['agents']);
        $this->assertSame(
            1,
            (int) \App\Models\CampaignProgress::query()
                ->where('campaign_id', $campaign->id)->value('case_count'),
        );
    }
}
