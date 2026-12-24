<?php

declare(strict_types=1);

namespace App\Services\Campaign;

use App\Models\Campaign;
use App\Models\CampaignJob;
use App\Models\CampaignProgress;
use App\Models\Policy;
use App\Services\Policy\PolicyPaymentService;
use App\Services\Policy\PremiumDue;
use App\Support\CampaignDateBasis;
use App\Support\CampaignEligibility;
use App\Support\CampaignMetric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The qualification engine — the single place that decides whether a policy
 * counts toward a campaign, and the only writer of campaign_jobs /
 * campaign_progress.
 *
 * Spec §04 ("วิธีนับผลงานและป้องกันยอดซ้ำ"). The rules it applies were settled
 * in docs/campaign-field-mapping.md §10; this class does not re-decide them —
 * it reads them from App\Support\CampaignEligibility.
 *
 * Design constraints the spec is explicit about:
 *
 *  • ONE shared calculation. The card, the ranking table, the jobs list and the
 *    redeem check all read campaign_progress, so they cannot drift apart
 *    ("ทำชุดคำนวณกลางให้การ์ด รายงาน อันดับ และ Redeem ใช้ผลชุดเดียวกัน").
 *  • IDEMPOTENT and ORDER-INDEPENDENT. Re-running must not double-count, and a
 *    duplicate or late event must not overwrite newer data. Every write is an
 *    upsert of a freshly-derived verdict, never an increment, so replaying any
 *    event in any order converges to the same answer (TC-08, TC-09, TC-11).
 *  • Re-evaluation covers BOTH campaigns that match a policy now AND campaigns
 *    that previously counted it — otherwise a cancellation could never be
 *    subtracted (TC-18).
 *  • first_achieved_at is never cleared once set, even if the total later drops
 *    below target.
 *
 * Not handled here: reward reservation / redeem (step 6). This class answers
 * "how much has this agent done", nothing about slots.
 */
class CampaignQualification
{
    /**
     * Re-evaluate one policy against every campaign that could be affected,
     * and refresh the touched agents' rollups.
     *
     * Call this from the payment / approval / cancellation paths. Safe to call
     * repeatedly and in any order.
     *
     * @return list<int> campaign ids that were re-evaluated
     */
    public function syncPolicy(Policy $policy): array
    {
        $campaignIds = $this->campaignsToReevaluate($policy);
        if ($campaignIds === []) {
            return [];
        }

        foreach ($campaignIds as $campaignId) {
            $campaign = Campaign::query()->find($campaignId);
            if ($campaign === null) {
                continue;
            }
            DB::transaction(function () use ($campaign, $policy): void {
                $this->evaluateJob($campaign, $policy);
                // The credited agent may have changed; refresh both the current
                // agent and whoever the stored job row pointed at.
                foreach ($this->agentsTouchedBy($campaign, $policy) as $agentId) {
                    $this->recalculateAgent($campaign, $agentId);
                }
            });
        }

        return $campaignIds;
    }

    /**
     * Campaigns whose total this policy could move: the ones it matches now,
     * UNION the ones that already hold a row for it. The union is what lets a
     * cancellation (or a product change) subtract from a campaign the policy no
     * longer qualifies for.
     *
     * @return list<int>
     */
    private function campaignsToReevaluate(Policy $policy): array
    {
        $already = CampaignJob::query()
            ->where('policy_id', $policy->id)
            ->pluck('campaign_id')
            ->map('intval')
            ->all();

        // Candidates: live campaigns in this tenant whose product set contains
        // the policy's MAIN product (D10) and whose window could contain it.
        // Deliberately broad — evaluateJob() applies the real rules.
        $candidates = Campaign::query()
            ->where('tenant_id', $policy->tenant_id)
            ->whereIn('status', ['active', 'settling'])
            ->whereExists(function ($q) use ($policy): void {
                $q->select(DB::raw(1))
                    ->from('campaign_products')
                    ->whereColumn('campaign_products.campaign_id', 'campaigns.id')
                    ->where('campaign_products.product_id', $policy->product_id);
            })
            ->pluck('id')
            ->map('intval')
            ->all();

        return array_values(array_unique(array_merge($already, $candidates)));
    }

    /** @return list<int> */
    private function agentsTouchedBy(Campaign $campaign, Policy $policy): array
    {
        $ids = [];
        if ($policy->writing_agent_id !== null) {
            $ids[] = (int) $policy->writing_agent_id;
        }
        $stored = CampaignJob::query()
            ->where('campaign_id', $campaign->id)
            ->where('policy_id', $policy->id)
            ->value('agent_id');
        if ($stored !== null) {
            $ids[] = (int) $stored;
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Decide one (campaign, policy) and persist the verdict.
     *
     * Always writes a row — an ineligible policy is recorded with a reason
     * rather than omitted, so the jobs screen can explain the total.
     */
    public function evaluateJob(Campaign $campaign, Policy $policy): CampaignJob
    {
        [$eligible, $reason, $grossSatang, $basisDate, $snapshot] = $this->judge($campaign, $policy);

        return CampaignJob::updateOrCreate(
            ['campaign_id' => $campaign->id, 'policy_id' => $policy->id],
            [
                'tenant_id' => $campaign->tenant_id,
                'agent_id' => $policy->writing_agent_id,
                'eligible' => $eligible,
                'reason' => $reason,
                'gross_satang' => $grossSatang,
                'basis_date' => $basisDate,
                'date_basis' => $campaign->date_basis,
                'snapshot' => $snapshot,
                'evaluated_at' => now(),
            ],
        );
    }

    /**
     * The decision itself. Pure apart from reading the policy's payment state.
     *
     * Order matters only for which reason is reported — the outcome is the same
     * whichever check fires first. Cheap/structural checks run before the
     * payment-state query.
     *
     * @return array{0:bool,1:?string,2:int,3:?string,4:array<string,mixed>}
     */
    private function judge(Campaign $campaign, Policy $policy): array
    {
        $gross = CampaignEligibility::grossSatang(
            $policy->total_premium_paid !== null ? (float) $policy->total_premium_paid : null,
            $policy->annual_premium !== null ? (float) $policy->annual_premium : null,
        );

        $basisColumn = CampaignDateBasis::column((string) $campaign->date_basis);
        $basisDate = $policy->{$basisColumn}?->toDateString();

        $installmentRows = (int) DB::table('policy_installments')
            ->where('policy_id', $policy->id)
            ->count();

        $snapshot = [
            'policyStatus' => (string) $policy->status,
            'productId' => $policy->product_id === null ? null : (int) $policy->product_id,
            'installmentRows' => $installmentRows,
            'basisColumn' => $basisColumn,
        ];

        $fail = static fn (string $reason) => [false, $reason, $gross, $basisDate, $snapshot];

        // 1. Disqualifying policy status (draft / quotation / submitted /
        //    cancelled / rejected). Soft-deleted policies never reach here.
        if (CampaignEligibility::isExcludedStatus((string) $policy->status)) {
            return $fail(CampaignEligibility::REASON_EXCLUDED_STATUS);
        }

        // 2. D10 — main product only. A rider whose product participates does
        //    NOT qualify the policy.
        $productInCampaign = $policy->product_id !== null
            && DB::table('campaign_products')
                ->where('campaign_id', $campaign->id)
                ->where('product_id', $policy->product_id)
                ->exists();

        if (! $productInCampaign) {
            // Distinguish "a rider matched but the main product didn't" from
            // "nothing matched" — the first is the one staff will query.
            $riderMatched = DB::table('policy_riders')
                ->join('campaign_products', 'campaign_products.product_id', '=', 'policy_riders.product_id')
                ->where('policy_riders.policy_id', $policy->id)
                ->whereNull('policy_riders.deleted_at')
                ->where('campaign_products.campaign_id', $campaign->id)
                ->exists();

            return $fail($riderMatched
                ? CampaignEligibility::REASON_RIDER_ONLY_MATCH
                : CampaignEligibility::REASON_PRODUCT_NOT_IN_CAMPAIGN);
        }

        // 3. D11 — installments never count. A SINGLE-row schedule is one
        //    annual payment, not ผ่อน; only a multi-row schedule is ผ่อน.
        if (CampaignEligibility::isInstallment($installmentRows)) {
            return $fail(CampaignEligibility::REASON_INSTALLMENT);
        }

        // 4. The agent must have joined, and the job must be filed at or after
        //    that moment. A job filed before joining never counts, however it
        //    is approved or paid later (TC-30).
        $joinedAt = DB::table('campaign_participants')
            ->where('campaign_id', $campaign->id)
            ->where('agent_id', $policy->writing_agent_id)
            ->value('joined_at');

        if ($policy->writing_agent_id === null || $joinedAt === null) {
            return $fail(CampaignEligibility::REASON_BEFORE_JOIN);
        }
        $snapshot['joinedAt'] = (string) $joinedAt;

        if ($basisDate === null) {
            return $fail(CampaignEligibility::REASON_OUTSIDE_WINDOW);
        }

        // Business dates are timezone-free DATE columns holding Thai dates;
        // joined_at is a UTC timestamp. Compare both as absolute instants in
        // ICT, taking the basis date as the START of that day — so a job filed
        // on the same calendar day the agent joined counts (TC-31).
        $basisStart = Carbon::parse($basisDate, 'Asia/Bangkok')->startOfDay();
        $joinedIct = Carbon::parse((string) $joinedAt, 'UTC')->setTimezone('Asia/Bangkok');
        if ($basisStart->lt($joinedIct->copy()->startOfDay())) {
            return $fail(CampaignEligibility::REASON_BEFORE_JOIN);
        }

        // 5. Inside the campaign window: [start_date, end_exclusive).
        $start = $campaign->start_date?->toDateString();
        $endExclusive = $campaign->endExclusive();
        if ($start === null || $endExclusive === null) {
            return $fail(CampaignEligibility::REASON_OUTSIDE_WINDOW);
        }
        if ($basisDate < $start || $basisStart->gte($endExclusive)) {
            return $fail(CampaignEligibility::REASON_OUTSIDE_WINDOW);
        }

        // 6. Approved. `approved_date` is a DATE, so the cutoff comparison is
        //    date-level for approvals (see the mapping doc §4).
        $approvedDate = $policy->approved_date?->toDateString();
        if ($approvedDate === null) {
            return $fail(CampaignEligibility::REASON_NOT_APPROVED);
        }
        $snapshot['approvedDate'] = $approvedDate;

        // 7. Paid. Derived — there is no stored payment status, and
        //    "amount > 0" is explicitly NOT the test (`partial` exists).
        $paymentStatus = PolicyPaymentService::paymentStatus(PremiumDue::forPolicy($policy));
        $snapshot['paymentStatus'] = $paymentStatus;
        if (! CampaignEligibility::isPaid($paymentStatus)) {
            return $fail(CampaignEligibility::REASON_NOT_PAID);
        }

        // 8. Both approval and payment must land before the settlement cutoff,
        //    when one is set. Order between them is irrelevant (TC-08, TC-09).
        if ($campaign->cutoff_at !== null) {
            $cutoffDate = $campaign->cutoff_at->copy()->setTimezone('Asia/Bangkok')->toDateString();
            if ($approvedDate >= $cutoffDate) {
                return $fail(CampaignEligibility::REASON_NOT_APPROVED);
            }
            $firstPaid = DB::table('policy_payments')
                ->where('policy_id', $policy->id)
                ->whereNull('voided_at')
                ->min('payment_date');
            if ($firstPaid !== null && (string) $firstPaid >= $cutoffDate) {
                return $fail(CampaignEligibility::REASON_NOT_PAID);
            }
        }

        // Counted. A zero gross is still counted for the case metric; the
        // reason code keeps it auditable for the premium metric.
        if ($gross === 0) {
            return [true, CampaignEligibility::REASON_NO_PREMIUM_FIGURE, 0, $basisDate, $snapshot];
        }

        return [true, null, $gross, $basisDate, $snapshot];
    }

    /**
     * Rebuild one agent's rollup from their campaign_jobs rows.
     *
     * Derived, never incremented — this is what makes replaying events in any
     * order converge (TC-11). first_achieved_at is preserved once set.
     */
    public function recalculateAgent(Campaign $campaign, int $agentId): CampaignProgress
    {
        $totals = DB::table('campaign_jobs')
            ->selectRaw('COUNT(*) AS case_count, COALESCE(SUM(gross_satang),0) AS premium_satang')
            ->where('campaign_id', $campaign->id)
            ->where('agent_id', $agentId)
            ->where('eligible', true)
            ->first();

        $caseCount = (int) ($totals->case_count ?? 0);
        $premiumSatang = (int) ($totals->premium_satang ?? 0);

        $metric = (string) $campaign->metric;
        $actual = $metric === CampaignMetric::PREMIUM ? $premiumSatang : $caseCount;
        $target = $this->target($campaign);
        $achieved = $target > 0 && $actual >= $target;

        $progress = CampaignProgress::query()->firstOrNew([
            'campaign_id' => $campaign->id,
            'agent_id' => $agentId,
        ]);
        $progress->tenant_id = $campaign->tenant_id;
        $progress->actual = $actual;
        $progress->case_count = $caseCount;
        $progress->premium_satang = $premiumSatang;
        $progress->achieved = $achieved;
        if ($achieved) {
            // Set once, never cleared — the spec keeps ถึงเป้าครั้งแรก even if
            // the total later falls back below target.
            if ($progress->first_achieved_at === null) {
                $progress->first_achieved_at = now();
            }
            $progress->reached_at = now();
        }
        $progress->recalculated_at = now();
        $progress->save();

        return $progress;
    }

    /** The campaign's target in the metric's own unit. */
    public function target(Campaign $campaign): int
    {
        return (string) $campaign->metric === CampaignMetric::PREMIUM
            ? (int) ($campaign->target_premium_satang ?? 0)
            : (int) ($campaign->target_cases ?? 0);
    }

    /**
     * Full recalculation of one campaign. Used by the settlement run and by
     * "recalculate now" — re-evaluates every candidate policy, then every
     * participant's rollup (including participants who now have nothing, so a
     * subtraction is reflected).
     *
     * @return array{jobs:int,agents:int}
     */
    public function recalculateCampaign(Campaign $campaign): array
    {
        $policyIds = DB::table('policies as p')
            ->join('campaign_products as cp', function ($join) use ($campaign): void {
                $join->on('cp.product_id', '=', 'p.product_id')
                    ->where('cp.campaign_id', '=', $campaign->id);
            })
            ->join('campaign_participants as part', function ($join) use ($campaign): void {
                $join->on('part.agent_id', '=', 'p.writing_agent_id')
                    ->where('part.campaign_id', '=', $campaign->id);
            })
            ->where('p.tenant_id', $campaign->tenant_id)
            ->whereNull('p.deleted_at')
            ->pluck('p.id');

        $jobs = 0;
        foreach ($policyIds as $policyId) {
            $policy = Policy::query()->find($policyId);
            if ($policy !== null) {
                $this->evaluateJob($campaign, $policy);
                $jobs++;
            }
        }

        $agentIds = DB::table('campaign_participants')
            ->where('campaign_id', $campaign->id)
            ->pluck('agent_id');
        foreach ($agentIds as $agentId) {
            $this->recalculateAgent($campaign, (int) $agentId);
        }

        return ['jobs' => $jobs, 'agents' => $agentIds->count()];
    }
}
