<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Resources\SupportCaseResource;
use App\Models\SupportCase;
use App\Models\SupportCaseInsurer;
use App\Models\User;
use App\Services\Support\SupportCaseService;
use App\Support\SupportCaseNumbering;
use App\Support\SupportCaseStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Support cases — docs/support-case-spec.md Phase 2.
 *
 * Status changes are NOT accepted here as a plain field on update(); they go
 * through `transition()` so the state machine in App\Support\SupportCaseStatus
 * is always consulted. That is deliberate: the previous frontend-only
 * implementation allowed arbitrary jumps.
 */
class SupportCaseController extends ApiController
{
    public function __construct(private readonly SupportCaseService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('support_cases.view');
        $request->validate([
            'status' => ['sometimes', Rule::in(SupportCaseStatus::all())],
            'ownerUserId' => ['sometimes', 'integer'],
            'overdueOnly' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);

        $query = $this->scopeTenant(SupportCase::query(), $request)
            ->with(['owner', 'agent', 'insurers.carrier']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('ownerUserId')) {
            $query->where('owner_user_id', (int) $request->input('ownerUserId'));
        }
        if ($request->boolean('overdueOnly')) {
            $query->whereNotNull('next_action_due')
                ->whereDate('next_action_due', '<', now()->toDateString());
        }
        if ($request->filled('search')) {
            $term = '%'.$request->string('search')->toString().'%';
            $query->where(function ($q) use ($term): void {
                $q->where('case_no', 'like', $term)
                    ->orWhere('customer_name', 'like', $term)
                    ->orWhere('product_note', 'like', $term);
            });
        }

        // Unassigned first (they need an owner before anything can happen),
        // then by soonest next action, then newest.
        $cases = $query
            ->orderByRaw('CASE WHEN owner_user_id IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN next_action_due IS NULL THEN 1 ELSE 0 END')
            ->orderBy('next_action_due')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return SupportCaseResource::collection($cases);
    }

    public function show(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.view');
        $this->assertTenant($request, $supportCase);
        $supportCase->load(['owner', 'agent', 'insurers.carrier', 'events.user']);

        return new SupportCaseResource($supportCase);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('support_cases.create');
        $data = $request->validate([
            'customerId' => ['nullable', 'integer', 'exists:customers,id'],
            'customerName' => ['required', 'string', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:32'],
            'customerEmail' => ['nullable', 'email', 'max:255'],
            'agentId' => ['nullable', 'integer', 'exists:agents,id'],
            'ownerUserId' => ['nullable', 'integer', 'exists:users,id'],
            'productNote' => ['required', 'string', 'max:255'],
            'targetPremium' => ['nullable', 'numeric', 'min:0'],
            'requirements' => ['nullable', 'string'],
            'nextAction' => ['nullable', 'string', 'max:255'],
            'nextActionDue' => ['nullable', 'date'],
            'carrierIds' => ['sometimes', 'array'],
            'carrierIds.*' => ['integer', 'exists:carriers,id'],
        ]);

        $tenantId = $this->tenantId($request);
        $userId = (int) $request->user()->id;

        $case = DB::transaction(function () use ($data, $tenantId, $userId, $request) {
            $case = SupportCase::create([
                'tenant_id' => $tenantId,
                'case_no' => SupportCaseNumbering::next($tenantId),
                'customer_id' => $data['customerId'] ?? null,
                'customer_name' => $data['customerName'],
                'customer_phone' => $data['customerPhone'] ?? null,
                'customer_email' => $data['customerEmail'] ?? null,
                'agent_id' => $data['agentId'] ?? null,
                'owner_user_id' => $data['ownerUserId'] ?? null,
                'product_note' => $data['productNote'],
                'target_premium' => $data['targetPremium'] ?? null,
                'requirements' => $data['requirements'] ?? null,
                'next_action' => $data['nextAction'] ?? null,
                'next_action_due' => $data['nextActionDue'] ?? null,
                'status' => SupportCaseStatus::NEW,
                'status_changed_at' => now(),
                'created_by_user_id' => $userId,
            ]);

            $this->syncInsurers($case, $data['carrierIds'] ?? [], $request);
            $this->service->recordEvent($case, 'created', $userId);

            return $case;
        });

        $case->load(['owner', 'agent', 'insurers.carrier', 'events.user']);

        return (new SupportCaseResource($case))->response()->setStatusCode(201);
    }

    public function update(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);

        $data = $request->validate([
            'customerId' => ['nullable', 'integer', 'exists:customers,id'],
            'customerName' => ['sometimes', 'string', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:32'],
            'customerEmail' => ['nullable', 'email', 'max:255'],
            'agentId' => ['nullable', 'integer', 'exists:agents,id'],
            'productNote' => ['sometimes', 'string', 'max:255'],
            'targetPremium' => ['nullable', 'numeric', 'min:0'],
            'requirements' => ['nullable', 'string'],
            'nextAction' => ['nullable', 'string', 'max:255'],
            'nextActionDue' => ['nullable', 'date'],
            'carrierIds' => ['sometimes', 'array'],
            'carrierIds.*' => ['integer', 'exists:carriers,id'],
        ]);

        $map = [
            'customerId' => 'customer_id',
            'customerName' => 'customer_name',
            'customerPhone' => 'customer_phone',
            'customerEmail' => 'customer_email',
            'agentId' => 'agent_id',
            'productNote' => 'product_note',
            'targetPremium' => 'target_premium',
            'requirements' => 'requirements',
            'nextAction' => 'next_action',
            'nextActionDue' => 'next_action_due',
        ];
        foreach ($map as $input => $column) {
            if (array_key_exists($input, $data)) {
                $supportCase->{$column} = $data[$input];
            }
        }
        $supportCase->save();

        if (array_key_exists('carrierIds', $data)) {
            $this->syncInsurers($supportCase, $data['carrierIds'], $request);
        }

        $supportCase->load(['owner', 'agent', 'insurers.carrier', 'events.user']);

        return new SupportCaseResource($supportCase);
    }

    /** POST /support-cases/{case}/assign — set the responsible internal user. */
    public function assign(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.assign');
        $this->assertTenant($request, $supportCase);
        $data = $request->validate([
            'ownerUserId' => ['present', 'nullable', 'integer', 'exists:users,id'],
        ]);

        $this->service->assign(
            $supportCase,
            $data['ownerUserId'] !== null ? (int) $data['ownerUserId'] : null,
            (int) $request->user()->id,
        );

        $supportCase->load(['owner', 'agent', 'insurers.carrier', 'events.user']);

        return new SupportCaseResource($supportCase);
    }

    /** POST /support-cases/{case}/transition — the only way to change status. */
    public function transition(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.transition');
        $this->assertTenant($request, $supportCase);

        $data = $request->validate([
            'status' => ['required', Rule::in(SupportCaseStatus::all())],
            'reason' => ['nullable', 'string', 'max:500'],
            'lostReason' => ['nullable', Rule::in(SupportCaseStatus::LOST_REASONS)],
            'lostNote' => ['nullable', 'string'],
            'wonCarrierId' => ['nullable', 'integer', 'exists:carriers,id'],
            'wonAttachmentId' => ['nullable', 'integer', 'exists:mail_attachments,id'],
        ]);

        $extra = [];
        if ($data['status'] === SupportCaseStatus::LOST) {
            $extra['lost_reason'] = $data['lostReason'] ?? null;
            $extra['lost_note'] = $data['lostNote'] ?? null;
        }
        if ($data['status'] === SupportCaseStatus::WON) {
            $extra['won_carrier_id'] = $data['wonCarrierId'] ?? $supportCase->won_carrier_id;
            $extra['won_attachment_id'] = $data['wonAttachmentId'] ?? $supportCase->won_attachment_id;
        }

        $this->service->transition(
            $supportCase,
            $data['status'],
            (int) $request->user()->id,
            $data['reason'] ?? null,
            $extra,
        );

        $supportCase->load(['owner', 'agent', 'insurers.carrier', 'events.user']);

        return new SupportCaseResource($supportCase);
    }

    /** POST /support-cases/{case}/notes — append a note to the timeline. */
    public function addNote(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $this->service->recordEvent(
            $supportCase,
            'note',
            (int) $request->user()->id,
            $data['body'],
        );

        $supportCase->load(['owner', 'agent', 'insurers.carrier', 'events.user']);

        return new SupportCaseResource($supportCase);
    }

    /**
     * GET /support-cases/assignable-users — internal users who can own a case.
     *
     * /admin/users is gated behind `admin.users`, which support staff do not
     * have, so they could not populate an owner dropdown. This returns the
     * minimum needed (id + name) to anyone who may assign.
     *
     * @return array{data: list<array{id: string, name: string}>}
     */
    public function assignableUsers(Request $request): array
    {
        Gate::authorize('support_cases.assign');

        $users = User::query()
            ->where('tenant_id', $this->tenantId($request))
            ->whereHas('roleRel', fn ($q) => $q->whereNotIn('key', ['agent']))
            ->orderBy('name')
            ->get(['id', 'name']);

        return [
            'data' => $users->map(fn (User $u) => [
                'id' => (string) $u->id,
                'name' => $u->name,
            ])->all(),
        ];
    }

    public function destroy(Request $request, SupportCase $supportCase): JsonResponse
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);
        $supportCase->delete();

        return response()->json(null, 204);
    }

    /**
     * Replace the set of insurers being shopped. Existing rows are kept so
     * their asked_at / replied_at history survives a re-pick.
     *
     * @param  list<int>  $carrierIds
     */
    private function syncInsurers(SupportCase $case, array $carrierIds, Request $request): void
    {
        $tenantId = $this->tenantId($request);
        $keep = array_values(array_unique(array_map('intval', $carrierIds)));

        SupportCaseInsurer::query()
            ->where('support_case_id', $case->id)
            ->when($keep !== [], fn ($q) => $q->whereNotIn('carrier_id', $keep))
            ->delete();

        foreach ($keep as $carrierId) {
            SupportCaseInsurer::query()->firstOrCreate(
                ['support_case_id' => $case->id, 'carrier_id' => $carrierId],
                ['tenant_id' => $tenantId, 'state' => 'pending'],
            );
        }
    }

    private function assertTenant(Request $request, SupportCase $case): void
    {
        abort_unless((int) $case->tenant_id === $this->tenantId($request), 404);
    }
}
