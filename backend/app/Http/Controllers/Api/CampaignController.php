<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Resources\CampaignResource;
use App\Models\Agent;
use App\Models\Campaign;
use App\Models\CampaignFollowup;
use App\Models\CampaignJob;
use App\Models\CampaignProgress;
use App\Models\CampaignRedemption;
use App\Models\Product;
use App\Services\Campaign\CampaignQualification;
use App\Services\Campaign\CampaignRedemptionService;
use App\Services\Campaign\CampaignService;
use App\Support\CampaignCallOutcome;
use App\Support\CampaignDateBasis;
use App\Support\CampaignMetric;
use App\Support\CampaignStatus;
use App\Support\RedemptionStatus;
use App\Support\RewardDeliveryMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Campaigns — staff side. Spec §3 of 02_Technical_Spec.md.
 *
 * Two conventions this controller follows deliberately:
 *
 *  • Status changes are NOT accepted as a field on update(). They go through
 *    POST /{id}/actions so App\Support\CampaignStatus is always consulted —
 *    the same reason SupportCaseController routes them through transition().
 *  • Each of the 24 permission ticks gates exactly the endpoint it names, and
 *    nothing is implied by role. `campaigns.contact.view` in particular gates
 *    the phone number INSIDE the performance payload: without it the field is
 *    omitted rather than masked, so it cannot leak through a client bug.
 */
class CampaignController extends ApiController
{
    public function __construct(
        private readonly CampaignService $service,
        private readonly CampaignQualification $qualification,
        private readonly CampaignRedemptionService $redemptions,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('campaigns.view');
        $request->validate([
            'status' => ['sometimes', Rule::in(CampaignStatus::all())],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);

        $query = $this->scopeTenant(Campaign::query(), $request)
            ->withCount(['audiences', 'participants', 'campaignProducts']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.$request->string('search')->toString().'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('campaign_code', 'like', $term));
        }

        return CampaignResource::collection(
            $query->orderByDesc('id')->paginate($this->perPage($request)),
        );
    }

    public function show(Request $request, Campaign $campaign): CampaignResource
    {
        Gate::authorize('campaigns.view');
        $this->authorizeTenant($request, $campaign);

        $campaign->loadCount(['audiences', 'participants', 'campaignProducts'])->load('products');

        return new CampaignResource($campaign);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('campaigns.create');
        $data = $this->validatePayload($request, creating: true);

        $campaign = $this->service->createDraft($this->tenantId($request), $request->user()->id, $data);

        return (new CampaignResource($campaign))->response()->setStatusCode(201);
    }

    public function update(Request $request, Campaign $campaign): CampaignResource
    {
        Gate::authorize('campaigns.edit');
        $this->authorizeTenant($request, $campaign);
        $data = $this->validatePayload($request, creating: false);

        return new CampaignResource(
            $this->service->updateDraft($campaign, $request->user()->id, $data),
        );
    }

    /**
     * State transitions. One endpoint, one permission per action — the spec
     * keeps submit / return / approve / publish / terminate as separate ticks.
     */
    public function actions(Request $request, Campaign $campaign): CampaignResource
    {
        $this->authorizeTenant($request, $campaign);
        $validated = $request->validate([
            'action' => ['required', Rule::in(['submit', 'return', 'approve', 'publish', 'terminate'])],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $action = $validated['action'];
        $reason = $validated['reason'] ?? null;
        $userId = $request->user()->id;

        $campaign = match ($action) {
            'submit' => $this->gateAnd('campaigns.submit', fn () => $this->service->transition(
                $campaign, CampaignStatus::PENDING_APPROVAL, $userId, $reason,
            )),
            'return' => $this->gateAnd('campaigns.return', fn () => $this->service->transition(
                $campaign, CampaignStatus::DRAFT, $userId, $reason,
            )),
            // approve() enforces the self-approval ban itself — holding
            // campaigns.approve is not enough (TC-26).
            'approve' => $this->gateAnd('campaigns.approve', fn () => $this->service->approve($campaign, $userId)),
            'publish' => $this->gateAnd('campaigns.publish', fn () => $this->service->publish($campaign, $userId)),
            'terminate' => $this->gateAnd('campaigns.terminate', fn () => $this->service->transition(
                $campaign, CampaignStatus::TERMINATED, $userId, $reason,
            )),
        };

        return new CampaignResource($campaign);
    }

    /** @template T */
    private function gateAnd(string $permission, \Closure $fn): mixed
    {
        Gate::authorize($permission);

        return $fn();
    }

    // ── Products ─────────────────────────────────────────────────────────

    public function setProducts(Request $request, Campaign $campaign): CampaignResource
    {
        Gate::authorize('campaigns.products.select');
        $this->authorizeTenant($request, $campaign);

        if (! CampaignStatus::isEditable((string) $campaign->status)) {
            throw ValidationException::withMessages([
                'products' => 'แก้ไขผลิตภัณฑ์ได้เฉพาะแบบร่างเท่านั้น',
            ]);
        }

        $validated = $request->validate([
            'productIds' => ['required', 'array', 'min:1'],
            'productIds.*' => ['integer'],
        ]);

        // Only products in this tenant; dedupe. Silently dropping foreign ids
        // beats a 422 that a Select-All across a stale page would trigger.
        $ids = Product::query()
            ->where('tenant_id', $campaign->tenant_id)
            ->whereIn('id', array_unique($validated['productIds']))
            ->pluck('id');

        DB::transaction(function () use ($campaign, $ids): void {
            $campaign->campaignProducts()->delete();
            foreach ($ids as $productId) {
                $campaign->campaignProducts()->create([
                    'tenant_id' => $campaign->tenant_id,
                    'product_id' => $productId,
                ]);
            }
        });

        $this->service->recordEvent($campaign, 'products_set', $request->user()->id, null, [
            'count' => $ids->count(),
        ]);

        return new CampaignResource($campaign->refresh()->loadCount('campaignProducts')->load('products'));
    }

    // ── Audience ─────────────────────────────────────────────────────────

    /** ผู้เห็นการ์ด — list with join status. */
    public function audience(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.audience.view');
        $this->authorizeTenant($request, $campaign);

        $rows = DB::table('campaign_audiences as aud')
            ->join('agents as a', 'a.id', '=', 'aud.agent_id')
            ->leftJoin('campaign_participants as p', function ($join) use ($campaign): void {
                $join->on('p.agent_id', '=', 'aud.agent_id')
                    ->where('p.campaign_id', '=', $campaign->id);
            })
            ->where('aud.campaign_id', $campaign->id)
            ->select([
                'a.id', 'a.agent_code', 'a.first_name', 'a.last_name', 'a.level',
                'aud.added_at', 'p.joined_at',
            ])
            ->orderBy('a.agent_code')
            ->get()
            ->map(fn ($r) => [
                'agentId' => (string) $r->id,
                'agentCode' => $r->agent_code,
                'agentName' => trim($r->first_name.' '.($r->last_name ?? '')),
                'level' => $r->level,
                'addedAt' => $r->added_at,
                'joinedAt' => $r->joined_at,
                'joined' => $r->joined_at !== null,
            ]);

        return response()->json([
            'data' => $rows,
            'summary' => [
                'visible' => $rows->count(),
                'joined' => $rows->where('joined', true)->count(),
                'notJoined' => $rows->where('joined', false)->count(),
            ],
        ]);
    }

    /** Add agents. Append-only after publish; the service enforces that. */
    public function addAudience(Request $request, Campaign $campaign): JsonResponse
    {
        // Draft edits use audience.edit; adding after publish needs the
        // separate audience.add tick. Either is sufficient for its own stage.
        $permission = CampaignStatus::isEditable((string) $campaign->status)
            ? 'campaigns.audience.edit'
            : 'campaigns.audience.add';
        Gate::authorize($permission);
        $this->authorizeTenant($request, $campaign);

        $validated = $request->validate([
            'agentIds' => ['required', 'array', 'min:1'],
            'agentIds.*' => ['integer'],
        ]);

        $ids = Agent::query()
            ->where('tenant_id', $campaign->tenant_id)
            ->whereIn('id', array_unique($validated['agentIds']))
            ->pluck('id')
            ->all();

        return response()->json(
            $this->service->addAudience($campaign, $ids, $request->user()->id),
        );
    }

    public function removeAudience(Request $request, Campaign $campaign, int $agentId): JsonResponse
    {
        Gate::authorize('campaigns.audience.edit');
        $this->authorizeTenant($request, $campaign);

        $this->service->removeAudience($campaign, $agentId, $request->user()->id);

        return response()->json(['removed' => true]);
    }

    // ── Performance ──────────────────────────────────────────────────────

    /**
     * สรุปผลงาน — ranking and the follow-up list.
     *
     * Phone numbers are included ONLY with campaigns.contact.view. The spec is
     * explicit: "ห้ามส่งเบอร์หากไม่มี contact.view".
     */
    public function performance(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.performance.view');
        $this->authorizeTenant($request, $campaign);

        $request->validate([
            'group' => ['sometimes', Rule::in(['all', 'joined', 'not_joined', 'near', 'achieved', 'redeemed'])],
            'search' => ['sometimes', 'string', 'max:120'],
            'level' => ['sometimes', 'array'],
        ]);

        $canSeeContact = Gate::allows('campaigns.contact.view');
        $target = $this->qualification->target($campaign);

        $rows = DB::table('campaign_audiences as aud')
            ->join('agents as a', 'a.id', '=', 'aud.agent_id')
            ->leftJoin('campaign_participants as part', function ($join) use ($campaign): void {
                $join->on('part.agent_id', '=', 'aud.agent_id')->where('part.campaign_id', '=', $campaign->id);
            })
            ->leftJoin('campaign_progress as pr', function ($join) use ($campaign): void {
                $join->on('pr.agent_id', '=', 'aud.agent_id')->where('pr.campaign_id', '=', $campaign->id);
            })
            ->leftJoin('campaign_redemptions as red', function ($join) use ($campaign): void {
                $join->on('red.agent_id', '=', 'aud.agent_id')->where('red.campaign_id', '=', $campaign->id);
            })
            ->where('aud.campaign_id', $campaign->id)
            ->select([
                'a.id', 'a.agent_code', 'a.first_name', 'a.last_name', 'a.level', 'a.phone',
                'part.joined_at', 'pr.actual', 'pr.case_count', 'pr.premium_satang',
                'pr.achieved', 'pr.first_achieved_at',
                'red.status as redemption_status', 'red.queue_no', 'red.request_no',
            ])
            ->get();

        if ($request->filled('search')) {
            $term = mb_strtolower($request->string('search')->toString());
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower((string) $r->agent_code), $term)
                || str_contains(mb_strtolower(trim($r->first_name.' '.($r->last_name ?? ''))), $term));
        }
        if ($request->filled('level')) {
            $levels = (array) $request->input('level');
            $rows = $rows->filter(fn ($r) => in_array($r->level, $levels, true));
        }

        $mapped = $rows->map(function ($r) use ($target, $canSeeContact) {
            $joined = $r->joined_at !== null;
            $actual = $joined ? (int) ($r->actual ?? 0) : null;
            $remaining = ($joined && $target > 0) ? max($target - (int) ($r->actual ?? 0), 0) : null;

            $row = [
                'agentId' => (string) $r->id,
                'agentCode' => $r->agent_code,
                'agentName' => trim($r->first_name.' '.($r->last_name ?? '')),
                'level' => $r->level,
                'joined' => $joined,
                'joinedAt' => $r->joined_at,
                // Non-joiners show "–" rather than 0: they have no performance,
                // which is a different statement from "zero performance".
                'actual' => $actual,
                'caseCount' => $joined ? (int) ($r->case_count ?? 0) : null,
                'premiumSatang' => $joined ? (int) ($r->premium_satang ?? 0) : null,
                'remaining' => $remaining,
                'progressPercent' => ($joined && $target > 0)
                    ? round(((int) ($r->actual ?? 0)) * 100 / $target, 1)
                    : null,
                'achieved' => (bool) ($r->achieved ?? false),
                'firstAchievedAt' => $r->first_achieved_at,
                'redemptionStatus' => $r->redemption_status,
                'queueNo' => $r->queue_no === null ? null : (int) $r->queue_no,
                'requestNo' => $r->request_no,
            ];
            if ($canSeeContact) {
                $row['phone'] = $r->phone;
            }

            return $row;
        })->values();

        // Current rank: ยอดมากไปน้อย, ties broken by who got there first, then
        // agent code. Computed over the WHOLE campaign so filtering the list
        // does not renumber it.
        $ranked = $mapped->where('joined', true)->sortBy([
            fn ($a, $b) => ($b['actual'] ?? 0) <=> ($a['actual'] ?? 0),
            fn ($a, $b) => ($a['firstAchievedAt'] ?? '9999') <=> ($b['firstAchievedAt'] ?? '9999'),
            fn ($a, $b) => $a['agentCode'] <=> $b['agentCode'],
        ])->values();
        $rankByAgent = [];
        foreach ($ranked as $i => $row) {
            $rankByAgent[$row['agentId']] = $i + 1;
        }
        $mapped = $mapped->map(function (array $row) use ($rankByAgent) {
            $row['rank'] = $rankByAgent[$row['agentId']] ?? null;

            return $row;
        });

        $group = $request->string('group', 'all')->toString();
        $filtered = match ($group) {
            'joined' => $mapped->where('joined', true),
            'not_joined' => $mapped->where('joined', false),
            'achieved' => $mapped->where('achieved', true),
            'redeemed' => $mapped->filter(fn ($r) => $r['redemptionStatus'] !== null),
            // ใกล้ถึงเป้า — 1 short, or ≥80% but not there yet.
            'near' => $mapped->filter(function (array $r) use ($target) {
                if (! $r['joined'] || $r['achieved'] || $target <= 0) {
                    return false;
                }

                return $r['remaining'] === 1 || ($r['progressPercent'] ?? 0) >= 80.0;
            })->sortBy('remaining'),
            default => $mapped,
        };

        // Default ordering is BY RANK — "อันดับปัจจุบันเรียงตามยอดจริงจากมาก
        // ไปน้อย". Without this the rows came back in audience order and the
        // ranking table rendered 2,1,3. Non-joiners (rank null) sort last, as
        // they have no performance to rank. The `near` group keeps its own
        // smallest-gap-first ordering, which is what that screen is for.
        if ($group !== 'near') {
            $filtered = $filtered->sortBy([
                fn ($a, $b) => ($a['rank'] ?? PHP_INT_MAX) <=> ($b['rank'] ?? PHP_INT_MAX),
                fn ($a, $b) => $a['agentCode'] <=> $b['agentCode'],
            ]);
        }

        return response()->json([
            'data' => $filtered->values(),
            'summary' => [
                'visible' => $mapped->count(),
                'joined' => $mapped->where('joined', true)->count(),
                'notJoined' => $mapped->where('joined', false)->count(),
                'achieved' => $mapped->where('achieved', true)->count(),
                'redeemed' => $mapped->filter(fn ($r) => $r['redemptionStatus'] !== null)->count(),
                'target' => $target,
                'metric' => $campaign->metric,
                'contactVisible' => $canSeeContact,
            ],
            'updatedAt' => now()->toIso8601String(),
        ]);
    }

    /** รายการงานที่ใช้คำนวณยอด — including the rejects, with their reasons. */
    public function jobs(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.jobs.view');
        $this->authorizeTenant($request, $campaign);
        $request->validate([
            'agentId' => ['sometimes', 'integer'],
            'eligible' => ['sometimes', 'boolean'],
        ]);

        $query = CampaignJob::query()
            ->where('campaign_id', $campaign->id)
            ->with(['policy:id,policy_no,application_no,job_no,status', 'agent:id,agent_code,first_name,last_name']);

        if ($request->filled('agentId')) {
            $query->where('agent_id', $request->integer('agentId'));
        }
        if ($request->has('eligible')) {
            $query->where('eligible', $request->boolean('eligible'));
        }

        $jobs = $query->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($jobs->items())->map(fn (CampaignJob $j) => [
                'id' => (string) $j->id,
                'policyId' => (string) $j->policy_id,
                // job_no is display-only (0.09% populated) — fall back.
                'jobNo' => $j->policy?->job_no ?? $j->policy?->policy_no ?? $j->policy?->application_no,
                'policyStatus' => $j->policy?->status,
                'agentCode' => $j->agent?->agent_code,
                'eligible' => (bool) $j->eligible,
                'reason' => $j->reason,
                'grossSatang' => (int) $j->gross_satang,
                'basisDate' => $j->basis_date?->toDateString(),
                'dateBasis' => $j->date_basis,
                'snapshot' => $j->snapshot,
                'evaluatedAt' => $j->evaluated_at?->toIso8601String(),
            ]),
            'meta' => ['total' => $jobs->total(), 'perPage' => $jobs->perPage(), 'currentPage' => $jobs->currentPage()],
        ]);
    }

    /** Force a recalculation. Idempotent — safe to press repeatedly. */
    public function recalculate(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.performance.view');
        $this->authorizeTenant($request, $campaign);

        return response()->json($this->qualification->recalculateCampaign($campaign));
    }

    // ── Rewards ──────────────────────────────────────────────────────────

    public function rewards(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.rewards.view');
        $this->authorizeTenant($request, $campaign);

        $rows = CampaignRedemption::query()
            ->where('campaign_id', $campaign->id)
            ->with('agent:id,agent_code,first_name,last_name')
            ->orderBy('queue_no')
            ->get()
            ->map(fn (CampaignRedemption $r) => [
                'id' => (string) $r->id,
                'requestNo' => $r->request_no,
                'queueNo' => (int) $r->queue_no,
                'agentCode' => $r->agent?->agent_code,
                'agentName' => trim(($r->agent?->first_name ?? '').' '.($r->agent?->last_name ?? '')),
                'status' => $r->status,
                'statusLabel' => RedemptionStatus::label((string) $r->status),
                'allowedTransitions' => RedemptionStatus::allowedFrom((string) $r->status),
                'pieces' => (int) $r->pieces,
                'actualAtRequest' => (int) $r->actual_at_request,
                'targetAtRequest' => (int) $r->target_at_request,
                'requestedAt' => $r->requested_at?->toIso8601String(),
                'verifiedAt' => $r->verified_at?->toIso8601String(),
                'deliveredAt' => $r->delivered_at?->toIso8601String(),
                'holdReason' => $r->hold_reason,
                'rejectReason' => $r->reject_reason,
                'trackingNo' => $r->tracking_no,
                'deliveryMethod' => $r->delivery_method,
                'deliveryMethodLabel' => $r->delivery_method === null
                    ? null
                    : RewardDeliveryMethod::label((string) $r->delivery_method),
                'deliveryNote' => $r->delivery_note,
                'hasProof' => $r->hasProof(),
                'proofFileName' => $r->proof_file_name,
                'proofUploadedAt' => $r->proof_uploaded_at?->toIso8601String(),
            ]);

        return response()->json([
            'data' => $rows,
            'summary' => [
                'total' => $rows->count(),
                'quota' => $campaign->quota === null ? null : (int) $campaign->quota,
                'unlimited' => (bool) $campaign->unlimited,
                'remainingQuota' => $campaign->remainingQuota(),
            ],
        ]);
    }

    /** verify / hold / deliver / reject — one permission per action. */
    public function rewardAction(Request $request, Campaign $campaign, CampaignRedemption $redemption): JsonResponse
    {
        $this->authorizeTenant($request, $campaign);
        abort_if((int) $redemption->campaign_id !== (int) $campaign->id, 404);

        $isDeliver = $request->input('action') === 'deliver';
        $validated = $request->validate([
            'action' => ['required', Rule::in(['verify', 'hold', 'deliver', 'reject', 'release'])],
            'reason' => ['nullable', 'string', 'max:1000'],
            'trackingNo' => ['nullable', 'string', 'max:64'],
            // Delivery evidence. The method is required on deliver so a
            // handover always records HOW it happened — a tracking number
            // alone cannot describe cash or an in-person pickup.
            'deliveryMethod' => [
                Rule::requiredIf($isDeliver),
                'nullable', Rule::in(RewardDeliveryMethod::all()),
            ],
            'deliveryNote' => ['nullable', 'string', 'max:'.RewardDeliveryMethod::NOTE_MAX],
        ], [
            'deliveryMethod.required' => 'กรุณาเลือกวิธีการส่งมอบ',
        ]);
        $userId = $request->user()->id;
        $reason = $validated['reason'] ?? null;

        [$permission, $to, $extra] = match ($validated['action']) {
            'verify' => ['campaigns.rewards.verify', RedemptionStatus::VERIFIED, []],
            'release' => ['campaigns.rewards.verify', RedemptionStatus::VERIFIED, []],
            'hold' => ['campaigns.rewards.hold', RedemptionStatus::HELD, []],
            'reject' => ['campaigns.rewards.hold', RedemptionStatus::REJECTED, []],
            'deliver' => ['campaigns.rewards.deliver', RedemptionStatus::DELIVERED, [
                'tracking_no' => $validated['trackingNo'] ?? null,
                'delivery_method' => $validated['deliveryMethod'] ?? null,
                'delivery_note' => $validated['deliveryNote'] ?? null,
            ]],
        };
        Gate::authorize($permission);

        $updated = $this->redemptions->transition($redemption, $to, $userId, $reason, $extra);

        return response()->json([
            'id' => (string) $updated->id,
            'status' => $updated->status,
            'statusLabel' => RedemptionStatus::label((string) $updated->status),
        ]);
    }

    /**
     * Settlement run — recalculate, then confirm or hold every outstanding
     * request. Re-runnable; already-verified requests are left alone.
     */
    public function settle(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.rewards.verify');
        $this->authorizeTenant($request, $campaign);

        return response()->json($this->redemptions->settle($campaign, $request->user()->id));
    }

    /**
     * Attach delivery evidence (photo / receipt) to a reward request.
     *
     * Separate from the deliver action because staff often have the handover
     * photo only after the fact, and because a multipart upload does not
     * belong in the JSON status endpoint.
     */
    public function uploadProof(Request $request, Campaign $campaign, CampaignRedemption $redemption): JsonResponse
    {
        Gate::authorize('campaigns.rewards.deliver');
        $this->authorizeTenant($request, $campaign);
        abort_if((int) $redemption->campaign_id !== (int) $campaign->id, 404);

        $request->validate([
            'proof' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf'],
        ], [
            'proof.max' => 'ไฟล์ต้องไม่เกิน 10 MB',
            'proof.mimes' => 'รองรับเฉพาะไฟล์ภาพ (jpg/png/webp) หรือ PDF',
        ]);

        $file = $request->file('proof');
        $dir = sprintf('campaign-rewards/%d/%d', $campaign->tenant_id, $campaign->id);
        $storedPath = $file->store($dir, 'local');

        // Replacing evidence keeps the OLD file on disk. A reward payout proof
        // is a financial record — the row points at the current one, but
        // nothing silently deletes what it replaced.
        $redemption->update([
            'proof_file_path' => $storedPath,
            'proof_file_name' => $file->getClientOriginalName(),
            'proof_uploaded_at' => now(),
            'proof_uploaded_by_user_id' => $request->user()->id,
        ]);

        $this->redemptions->recordEvent($redemption, 'proof_uploaded', $request->user()->id, null, [
            'fileName' => $file->getClientOriginalName(),
        ]);

        return response()->json([
            'hasProof' => true,
            'proofFileName' => $redemption->proof_file_name,
            'proofUploadedAt' => $redemption->proof_uploaded_at?->toIso8601String(),
        ], 201);
    }

    /** Download the delivery evidence. Gated on rewards.view, not deliver. */
    public function downloadProof(Request $request, Campaign $campaign, CampaignRedemption $redemption): StreamedResponse
    {
        Gate::authorize('campaigns.rewards.view');
        $this->authorizeTenant($request, $campaign);
        abort_if((int) $redemption->campaign_id !== (int) $campaign->id, 404);
        abort_if($redemption->proof_file_path === null, 404, 'No proof attached.');
        abort_unless(Storage::disk('local')->exists($redemption->proof_file_path), 404, 'Proof file missing.');

        return Storage::disk('local')->download(
            $redemption->proof_file_path,
            $redemption->proof_file_name ?: 'proof',
        );
    }

    // ── Call log (spec §03 "รายชื่อที่ทีมแคมเปญควรโทรติดตาม") ─────────────

    /** ประวัติการติดตาม — the call log for this campaign. */
    public function calls(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.calls.view');
        $this->authorizeTenant($request, $campaign);
        $request->validate([
            'agentId' => ['sometimes', 'integer'],
            'dueOnly' => ['sometimes', 'boolean'],
        ]);

        $query = CampaignFollowup::query()
            ->where('campaign_id', $campaign->id)
            ->with(['agent:id,agent_code,first_name,last_name', 'createdBy:id,name']);

        if ($request->filled('agentId')) {
            $query->where('agent_id', $request->integer('agentId'));
        }
        // Callbacks that have come due — the queue the desk works from.
        if ($request->boolean('dueOnly')) {
            $query->whereNotNull('next_call_at')->where('next_call_at', '<=', now());
        }

        $rows = $query->orderByDesc('id')->limit(200)->get();

        return response()->json([
            'data' => $rows->map(fn (CampaignFollowup $f) => [
                'id' => (string) $f->id,
                'agentId' => (string) $f->agent_id,
                'agentCode' => $f->agent?->agent_code,
                'agentName' => trim(($f->agent?->first_name ?? '').' '.($f->agent?->last_name ?? '')),
                'outcome' => $f->outcome,
                'outcomeLabel' => CampaignCallOutcome::label((string) $f->outcome),
                'note' => $f->note,
                'nextCallAt' => $f->next_call_at?->toIso8601String(),
                'actualAtCall' => $f->actual_at_call === null ? null : (int) $f->actual_at_call,
                'targetAtCall' => $f->target_at_call === null ? null : (int) $f->target_at_call,
                'callerName' => $f->createdBy?->name,
                'createdAt' => $f->created_at?->toIso8601String(),
            ]),
            'summary' => [
                'total' => $rows->count(),
                'dueCallbacks' => CampaignFollowup::query()
                    ->where('campaign_id', $campaign->id)
                    ->whereNotNull('next_call_at')
                    ->where('next_call_at', '<=', now())
                    ->count(),
            ],
        ]);
    }

    /**
     * บันทึกผลการโทร. The caller and the time are stamped from the session —
     * never accepted from the request.
     */
    public function logCall(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.calls.write');
        $this->authorizeTenant($request, $campaign);

        $validated = $request->validate([
            'agentId' => ['required', 'integer'],
            'outcome' => ['required', Rule::in(CampaignCallOutcome::all())],
            'note' => ['nullable', 'string', 'max:'.CampaignCallOutcome::NOTE_MAX],
            // Required and must be in the future when the outcome is โทรกลับ —
            // a callback scheduled in the past is not a callback.
            'nextCallAt' => [
                Rule::requiredIf(fn () => CampaignCallOutcome::requiresNextCall((string) $request->input('outcome'))),
                'nullable', 'date', 'after:now',
            ],
        ], [
            'nextCallAt.required' => 'กรุณาระบุวันเวลาที่จะโทรกลับ',
            'nextCallAt.after' => 'วันเวลาที่จะโทรกลับต้องเป็นอนาคต',
            'note.max' => 'หมายเหตุยาวได้ไม่เกิน '.CampaignCallOutcome::NOTE_MAX.' ตัวอักษร',
        ]);

        // The agent must be in this campaign's audience — logging a call
        // against someone who cannot see the campaign is meaningless.
        $inAudience = DB::table('campaign_audiences')
            ->where('campaign_id', $campaign->id)
            ->where('agent_id', $validated['agentId'])
            ->exists();
        if (! $inAudience) {
            throw ValidationException::withMessages([
                'agentId' => 'ตัวแทนรายนี้ไม่ได้อยู่ในรายชื่อผู้เห็นการ์ดของแคมเปญนี้',
            ]);
        }

        // Snapshot the figures the conversation was about, so reading the log
        // later does not re-interpret it against a number that has moved.
        $progress = CampaignProgress::query()
            ->where('campaign_id', $campaign->id)
            ->where('agent_id', $validated['agentId'])
            ->first();

        $followup = CampaignFollowup::create([
            'tenant_id' => $campaign->tenant_id,
            'campaign_id' => $campaign->id,
            'agent_id' => $validated['agentId'],
            'outcome' => $validated['outcome'],
            'note' => $validated['note'] ?? null,
            'next_call_at' => CampaignCallOutcome::requiresNextCall($validated['outcome'])
                ? ($validated['nextCallAt'] ?? null)
                : null,
            'actual_at_call' => $progress?->actual,
            'target_at_call' => $this->qualification->target($campaign),
            'created_by_user_id' => $request->user()->id,
        ]);

        return response()->json([
            'id' => (string) $followup->id,
            'outcome' => $followup->outcome,
            'outcomeLabel' => CampaignCallOutcome::label((string) $followup->outcome),
            'nextCallAt' => $followup->next_call_at?->toIso8601String(),
        ], 201);
    }

    // ── Accounting export (spec §03 "รางวัลและบัญชี") ─────────────────────

    /**
     * ส่งออกข้อมูลรางวัลสำหรับทำบัญชี.
     *
     * Confirmed rewards ONLY — the spec is explicit that accounting receives
     * "เฉพาะรายการที่ยืนยันแล้ว", so RESERVED (still waiting on settlement),
     * HELD and REJECTED are all excluded. Shipping a reserved row would invite
     * finance to pay for something settlement has not confirmed.
     *
     * Export requires BOTH accounting.view and accounting.export (TC-27):
     * "หากเลือกส่งออกโดยยังไม่เลือกดูรายงาน ให้แจ้งว่าต้องเลือกสิทธิ์ดูรายงานด้วย".
     */
    public function accountingExport(Request $request, Campaign $campaign): StreamedResponse
    {
        Gate::authorize('campaigns.accounting.view');
        Gate::authorize('campaigns.accounting.export');
        $this->authorizeTenant($request, $campaign);

        $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);

        $query = CampaignRedemption::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', [RedemptionStatus::VERIFIED, RedemptionStatus::DELIVERED])
            ->with('agent:id,agent_code,first_name,last_name')
            ->orderBy('queue_no');

        // Range filters on the confirmation date, which is what accounting
        // reconciles against.
        if ($request->filled('from')) {
            $query->whereDate('verified_at', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('verified_at', '<=', $request->date('to'));
        }

        $rows = $query->get();
        $filename = sprintf('campaign-rewards-%s.csv', $campaign->campaign_code);

        return response()->streamDownload(function () use ($rows, $campaign): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads Thai
            fputcsv($out, [
                'รหัสแคมเปญ', 'ชื่อแคมเปญ', 'เลขคำขอ', 'ลำดับ',
                'รหัสตัวแทน', 'ชื่อตัวแทน', 'ชื่อรางวัล', 'จำนวนชิ้น',
                'วันที่ยืนยัน', 'สถานะจ่าย', 'วันที่ส่งมอบ', 'เลขติดตาม',
            ]);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $campaign->campaign_code,
                    $campaign->name,
                    $r->request_no,
                    $r->queue_no,
                    $r->agent?->agent_code,
                    trim(($r->agent?->first_name ?? '').' '.($r->agent?->last_name ?? '')),
                    $campaign->reward_name,
                    $r->pieces,
                    $r->verified_at?->setTimezone('Asia/Bangkok')->format('d/m/Y'),
                    RedemptionStatus::label((string) $r->status),
                    $r->delivered_at?->setTimezone('Asia/Bangkok')->format('d/m/Y'),
                    $r->tracking_no,
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** ประวัติการเปลี่ยนแปลง. */
    public function events(Request $request, Campaign $campaign): JsonResponse
    {
        Gate::authorize('campaigns.audit.view');
        $this->authorizeTenant($request, $campaign);

        return response()->json([
            'data' => $campaign->events()->with('user:id,name')->orderByDesc('id')->limit(200)->get()
                ->map(fn ($e) => [
                    'id' => (string) $e->id,
                    'type' => $e->type,
                    'fromStatus' => $e->from_status,
                    'toStatus' => $e->to_status,
                    'body' => $e->body,
                    'meta' => $e->meta,
                    'userName' => $e->user?->name,
                    'createdAt' => $e->created_at?->toIso8601String(),
                ]),
        ]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function validatePayload(Request $request, bool $creating): array
    {
        $rules = [
            'name' => [$creating ? 'nullable' : 'sometimes', 'nullable', 'string', 'max:120'],
            'rewardName' => ['sometimes', 'nullable', 'string', 'max:120'],
            'piecesPerSlot' => ['sometimes', 'integer', 'min:1', 'max:9999'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'unlimited' => ['sometimes', 'boolean'],
            // 0..99,999,999 — rejects blank/negative/decimal/over-range with
            // the spec's INVALID_QUOTA semantics (TC-39).
            'quota' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:99999999'],
            'startDate' => ['sometimes', 'nullable', 'date'],
            'endDate' => ['sometimes', 'nullable', 'date'],
            'dateBasis' => ['sometimes', Rule::in(CampaignDateBasis::all())],
            'metric' => ['sometimes', 'nullable', Rule::in(CampaignMetric::all())],
            'targetCases' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'targetPremiumSatang' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
        $validated = $request->validate($rules);

        $map = [
            'name' => 'name',
            'rewardName' => 'reward_name',
            'piecesPerSlot' => 'pieces_per_slot',
            'description' => 'description',
            'unlimited' => 'unlimited',
            'quota' => 'quota',
            'startDate' => 'start_date',
            'endDate' => 'end_date',
            'dateBasis' => 'date_basis',
            'metric' => 'metric',
            'targetCases' => 'target_cases',
            'targetPremiumSatang' => 'target_premium_satang',
        ];

        $out = [];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $validated)) {
                $out[$col] = $validated[$in];
            }
        }

        return $out;
    }

    private function authorizeTenant(Request $request, Campaign $campaign): void
    {
        abort_if((int) $campaign->tenant_id !== $this->tenantId($request), 404);
    }
}
