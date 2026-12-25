<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Agent;
use App\Models\Campaign;
use App\Models\CampaignProgress;
use App\Models\CampaignRedemption;
use App\Services\Campaign\CampaignQualification;
use App\Services\Campaign\CampaignRedemptionService;
use App\Services\Campaign\CampaignService;
use App\Support\CampaignMetric;
use App\Support\CampaignStatus;
use App\Support\RedemptionStatus;
use App\Support\RewardDeliveryMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Campaigns — agent portal side.
 *
 * Agents hold NONE of the staff `campaigns.*` permissions by design, exactly as
 * MeSupportCaseController does for support cases. Authorization here is
 * OWNERSHIP-based:
 *
 *   • the agent id comes from the session (`users.agent_id`), never the request
 *   • a campaign is only visible if the agent is in ผู้เห็นการ์ด for it AND the
 *     campaign has reached a status agents may see (never draft / pending)
 *
 * That pairing is what satisfies TC-01 (an agent outside the audience cannot
 * see or join) and TC-28 (an agent calling a staff endpoint gets nothing).
 */
class MeCampaignController extends ApiController
{
    public function __construct(
        private readonly CampaignService $service,
        private readonly CampaignQualification $qualification,
        private readonly CampaignRedemptionService $redemptions,
    ) {}

    /** การ์ดบนหน้า Agent — only campaigns this agent may see. */
    public function index(Request $request): JsonResponse
    {
        $agent = $this->currentAgent($request);

        $campaigns = Campaign::query()
            ->where('tenant_id', $agent->tenant_id)
            ->whereIn('status', CampaignStatus::AGENT_VISIBLE)
            ->whereExists(function ($q) use ($agent): void {
                $q->select(DB::raw(1))
                    ->from('campaign_audiences')
                    ->whereColumn('campaign_audiences.campaign_id', 'campaigns.id')
                    ->where('campaign_audiences.agent_id', $agent->id);
            })
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $campaigns->map(fn (Campaign $c) => $this->card($c, $agent)),
        ]);
    }

    public function show(Request $request, Campaign $campaign): JsonResponse
    {
        $agent = $this->currentAgent($request);
        $this->authorizeVisible($campaign, $agent);

        $card = $this->card($campaign, $agent);
        // Detail view adds the product list — the spec lets an agent read the
        // รายละเอียด and see which products participate BEFORE joining.
        $card['products'] = $campaign->products()->get(['products.id', 'code', 'name'])
            ->map(fn ($p) => ['id' => (string) $p->id, 'code' => $p->code, 'name' => $p->name]);

        return response()->json(['data' => $card]);
    }

    /** กดเข้าร่วม. Idempotent — pressing twice keeps the first joined_at. */
    public function join(Request $request, Campaign $campaign): JsonResponse
    {
        $agent = $this->currentAgent($request);
        $this->authorizeVisible($campaign, $agent);

        $participant = $this->service->join($campaign, $agent->id);

        return response()->json([
            'joinedAt' => $participant->joined_at?->toIso8601String(),
        ]);
    }

    /** กด Redeem. */
    public function redeem(Request $request, Campaign $campaign): JsonResponse
    {
        $agent = $this->currentAgent($request);
        $this->authorizeVisible($campaign, $agent);

        $redemption = $this->redemptions->redeem($campaign, $agent->id);

        return response()->json([
            'requestId' => (string) $redemption->id,
            'requestNo' => $redemption->request_no,
            'status' => $redemption->status,
            'statusLabel' => RedemptionStatus::label((string) $redemption->status),
            'queueNo' => (int) $redemption->queue_no,
            'pieces' => (int) $redemption->pieces,
            'remainingQuota' => $campaign->refresh()->remainingQuota(),
        ]);
    }

    /**
     * The card payload. Performance is only present once the agent has joined —
     * before that the spec shows name / reward / period / basis / target only.
     *
     * @return array<string,mixed>
     */
    private function card(Campaign $campaign, Agent $agent): array
    {
        $joinedAt = DB::table('campaign_participants')
            ->where('campaign_id', $campaign->id)
            ->where('agent_id', $agent->id)
            ->value('joined_at');
        $joined = $joinedAt !== null;

        $target = $this->qualification->target($campaign);
        $metric = (string) $campaign->metric;

        $card = [
            'id' => (string) $campaign->id,
            'campaignCode' => $campaign->campaign_code,
            'name' => $campaign->name,
            'rewardName' => $campaign->reward_name,
            'piecesPerSlot' => (int) $campaign->pieces_per_slot,
            'description' => $campaign->description,
            'startDate' => $campaign->start_date?->toDateString(),
            'endDate' => $campaign->end_date?->toDateString(),
            'dateBasis' => $campaign->date_basis,
            'metric' => $metric,
            'metricUnit' => $metric === '' ? null : CampaignMetric::unit($metric),
            'target' => $target,
            'status' => $campaign->status,
            'statusLabel' => CampaignStatus::label((string) $campaign->status),
            // Deadline for both the settlement wait and Redeem — the same
            // instant, never two stacked 30-day windows.
            'redeemDeadline' => $campaign->cutoff_at?->toIso8601String(),
            'unlimited' => (bool) $campaign->unlimited,
            'remainingQuota' => $campaign->remainingQuota(),
            'joined' => $joined,
            'joinedAt' => $joinedAt,
            'canJoin' => ! $joined && CampaignStatus::acceptsJoins((string) $campaign->status),
        ];

        if (! $joined) {
            // No performance, no rank, no redeem rights until they press join.
            return $card + ['actual' => null, 'remaining' => null, 'progressPercent' => null,
                'achieved' => false, 'canRedeem' => false, 'redemption' => null];
        }

        $progress = CampaignProgress::query()
            ->where('campaign_id', $campaign->id)
            ->where('agent_id', $agent->id)
            ->first();
        $actual = (int) ($progress->actual ?? 0);
        $achieved = (bool) ($progress->achieved ?? false);

        $redemption = CampaignRedemption::query()
            ->where('campaign_id', $campaign->id)
            ->where('agent_id', $agent->id)
            ->first();

        // Ask the service whether the window/quota gates are open, so the
        // button state cannot disagree with what redeem() would actually do.
        $redeemOpen = true;
        try {
            $this->redemptions->assertRedeemable($campaign);
        } catch (ValidationException) {
            $redeemOpen = false;
        }

        return $card + [
            'actual' => $actual,
            'caseCount' => (int) ($progress->case_count ?? 0),
            'premiumSatang' => (int) ($progress->premium_satang ?? 0),
            'remaining' => $target > 0 ? max($target - $actual, 0) : null,
            // The bar caps at 100% but the figure does not (TC-20 shows 120%).
            'progressPercent' => $target > 0 ? round($actual * 100 / $target, 1) : null,
            'achieved' => $achieved,
            'firstAchievedAt' => $progress?->first_achieved_at?->toIso8601String(),
            'canRedeem' => $achieved && $redemption === null && $redeemOpen,
            'redemption' => $redemption === null ? null : [
                'requestNo' => $redemption->request_no,
                'queueNo' => (int) $redemption->queue_no,
                'status' => $redemption->status,
                'statusLabel' => RedemptionStatus::label((string) $redemption->status),
                'pieces' => (int) $redemption->pieces,
                'trackingNo' => $redemption->tracking_no,
                // "พร้อมข้อมูลจัดส่งเมื่อส่งแล้ว" — the agent sees HOW it was
                // delivered and any note, but never the internal proof file.
                'deliveryMethod' => $redemption->delivery_method,
                'deliveryMethodLabel' => $redemption->delivery_method === null
                    ? null
                    : RewardDeliveryMethod::label((string) $redemption->delivery_method),
                'deliveryNote' => $redemption->delivery_note,
                'holdReason' => $redemption->hold_reason,
                'rejectReason' => $redemption->reject_reason,
                'deliveredAt' => $redemption->delivered_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * A campaign is reachable only when this agent is in its audience AND it
     * has reached an agent-visible status. 404 rather than 403 — an agent
     * should not be able to probe which campaigns exist.
     */
    private function authorizeVisible(Campaign $campaign, Agent $agent): void
    {
        abort_if((int) $campaign->tenant_id !== (int) $agent->tenant_id, 404);
        abort_unless(in_array((string) $campaign->status, CampaignStatus::AGENT_VISIBLE, true), 404);
        abort_unless(
            DB::table('campaign_audiences')
                ->where('campaign_id', $campaign->id)
                ->where('agent_id', $agent->id)
                ->exists(),
            404,
        );
    }

    private function currentAgent(Request $request): Agent
    {
        $agentId = $request->user()->agent_id;
        if ($agentId === null) {
            abort(404, 'This account is not linked to an agent record.');
        }
        $agent = Agent::query()
            ->where('id', $agentId)
            ->where('tenant_id', $request->user()->tenant_id)
            ->first();
        abort_if($agent === null, 404, 'Agent record not found.');

        return $agent;
    }
}
