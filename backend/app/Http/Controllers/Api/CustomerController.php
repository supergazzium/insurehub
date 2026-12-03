<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\CustomerRequest;
use App\Http\Resources\CustomerListResource;
use App\Http\Resources\CustomerResource;
use App\Models\Agent;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Tenant;
use App\Support\CustomerTier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CustomerController extends ApiController
{
    /**
     * Paginated customer list — server-side search + filters, with joined
     * assigned-agent display columns. Returns the lean CustomerListResource
     * shape (heavy detail stays on CustomerResource for show/update).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $tenantId = $this->tenantId($request);
        $tiers = CustomerTier::forTenant(Tenant::query()->find($tenantId));
        $totalSql = CustomerTier::totalPremiumSql('c.id');
        [$tierCase, $tierBindings] = CustomerTier::caseSql($totalSql, $tiers);

        // Live policy counts via correlated subqueries. The customers table
        // *does* store denormalized `active_policy_count` / `total_policy_count`
        // fields, but they were never backfilled and drift out of sync — see
        // customer C9901503 which had 2 policies but stored 0/0. Computing
        // here on every list read is O(N) subqueries per page (25–100 rows)
        // and the customers/policies indexes make each subquery ~1ms, so the
        // simpler approach beats a stale denormalized counter.
        $q = DB::table('customers as c')
            ->leftJoin('agents as a', 'a.id', '=', 'c.assigned_agent_id')
            ->where('c.tenant_id', $tenantId)
            ->whereNull('c.deleted_at')
            ->select([
                'c.id', 'c.customer_code', 'c.customer_type',
                'c.title_th', 'c.first_name', 'c.last_name', 'c.nickname',
                // juristic + tax + passport are needed so the list row can
                // render corporate / foreign customer names + identity numbers.
                'c.juristic_name', 'c.tax_id', 'c.passport',
                'c.id_card', 'c.phone', 'c.tel_phone', 'c.email', 'c.province', 'c.gender', 'c.birth_date',
                'c.assigned_agent_id',
                'c.active', 'c.registered_at',
                'a.agent_code as assigned_agent_code',
                'a.first_name as assigned_agent_first_name',
                'a.last_name as assigned_agent_last_name',
                DB::raw("(SELECT COUNT(*) FROM policies p WHERE p.customer_id = c.id AND p.deleted_at IS NULL) AS total_policy_count"),
                DB::raw("(SELECT COUNT(*) FROM policies p WHERE p.customer_id = c.id AND p.deleted_at IS NULL AND p.status = 'active') AS active_policy_count"),
                DB::raw("{$totalSql} AS total_premium"),
            ])
            ->selectRaw("{$tierCase} AS tier", $tierBindings);

        if ($search = $request->string('q')->toString()) {
            $like = "%{$search}%";
            $q->where(function ($w) use ($like): void {
                $w->where('c.customer_code', 'like', $like)
                    ->orWhere('c.first_name', 'like', $like)
                    ->orWhere('c.last_name', 'like', $like)
                    ->orWhere('c.nickname', 'like', $like)
                    // Corporate & foreign customers weren't matchable by name
                    // or identity number before — the filter now hits every
                    // identifier the list column falls back to.
                    ->orWhere('c.juristic_name', 'like', $like)
                    ->orWhere('c.id_card', 'like', $like)
                    ->orWhere('c.tax_id', 'like', $like)
                    ->orWhere('c.passport', 'like', $like)
                    ->orWhere('c.email', 'like', $like)
                    ->orWhere('c.phone', 'like', $like)
                    ->orWhere('c.tel_phone', 'like', $like)
                    ->orWhere('c.contact_phone', 'like', $like);
            });
        }
        if ($gender = $request->input('gender')) {
            $gender === 'none'
                ? $q->where(fn ($w) => $w->whereNull('c.gender')->orWhere('c.gender', ''))
                : $q->where('c.gender', $gender);
        }
        if ($tier = $request->input('tier')) {
            $tier === 'none'
                ? $q->whereRaw("({$tierCase}) IS NULL", $tierBindings)
                : $q->whereRaw("({$tierCase}) = ?", [...$tierBindings, $tier]);
        }
        if ($agentId = $request->input('assignedAgentId')) {
            $q->where('c.assigned_agent_id', $agentId);
        }
        if ($request->boolean('unassigned')) {
            $q->whereNull('c.assigned_agent_id');
        }
        if ($request->has('active')) {
            $q->where('c.active', $request->boolean('active'));
        }
        if ($request->boolean('withPolicies')) {
            // Real check — the denormalized counter is unreliable (see the
            // subquery above), so we probe the policies table directly.
            $q->whereExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('policies')
                    ->whereColumn('policies.customer_id', 'c.id')
                    ->whereNull('policies.deleted_at');
            });
        }
        if ($ctype = $request->input('customerType')) {
            $q->where('c.customer_type', $ctype);
        }

        // Sortable columns — whitelisted so callers can't order by arbitrary
        // SQL. Default preserves the "newly-created rows on page 1" behavior.
        $sortMap = [
            'customerCode' => 'c.customer_code',
            'firstName' => 'c.first_name',
            'lastName' => 'c.last_name',
            'province' => 'c.province',
            'gender' => 'c.gender',
            'totalPremium' => 'total_premium',
            'registeredAt' => 'c.registered_at',
            'newest' => 'c.id',
        ];
        $sortBy = $sortMap[$request->input('sortBy', 'newest')] ?? 'c.id';
        $defaultDir = in_array($sortBy, ['c.id', 'total_premium'], true) ? 'desc' : 'asc';
        $sortDir = strtolower((string) $request->input('sortDir', $defaultDir)) === 'desc' ? 'desc' : 'asc';

        $paginator = $q->orderBy($sortBy, $sortDir)
            ->orderBy('c.id', 'desc') // deterministic tiebreak
            ->paginate($this->perPage($request));
        foreach ($paginator->items() as $row) {
            $row->tier_label = CustomerTier::label($row->tier, $tiers);
        }

        return CustomerListResource::collection($paginator);
    }

    /**
     * GET /customers/next-code — return the next available customer_code
     * following the `C0000000` scheme (max numeric suffix + 1, zero-padded
     * to 7 digits). Mirrors the legacy Access `GetNextClientCode()` VBA.
     *
     * Scans both active and soft-deleted rows so codes never collide with
     * previously-deleted customers. Padding grows naturally past 9,999,999.
     */
    public function nextCode(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        // Match only strict `C\d+` codes; ignore historical rows with
        // legacy schemes like `CUS-2020-042` so max() picks the right one.
        $maxNum = (int) DB::table('customers')
            ->where('tenant_id', $tenantId)
            ->where('customer_code', 'like', 'C%')
            ->whereRaw("SUBSTRING(customer_code, 2) REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(SUBSTRING(customer_code, 2) AS UNSIGNED)'));

        $next = $maxNum + 1;
        $padded = str_pad((string) $next, 7, '0', STR_PAD_LEFT);

        return response()->json([
            'code' => 'C'.$padded,
            'next' => $next,
        ]);
    }

    public function store(CustomerRequest $request): JsonResponse
    {
        $payload = $request->toModel() + ['tenant_id' => $this->tenantId($request)];
        if (! array_key_exists('registered_at', $payload)) {
            $payload['registered_at'] = now();
        }
        // Stamp the creator so the detail drawer's "Created by" row is never
        // empty. Agent-linked users fill `created_by_agent_id`; everyone else
        // (Platform Admin, back-office) falls back to `created_by_user_id`.
        // The two columns are mutually exclusive and the resource picks the
        // populated one at read time.
        $user = $request->user();
        if ($user !== null) {
            if (! array_key_exists('created_by_agent_id', $payload) && $user->agent_id !== null) {
                $payload['created_by_agent_id'] = $user->agent_id;
            }
            if (! array_key_exists('created_by_user_id', $payload) && ($payload['created_by_agent_id'] ?? null) === null) {
                $payload['created_by_user_id'] = $user->id;
            }
        }
        $customer = Customer::create($payload);
        return (new CustomerResource($customer))->response()->setStatusCode(201);
    }

    public const DETAIL_RELATIONS = ['kycDocs', 'assignmentHistory.fromAgent', 'assignmentHistory.toAgent', 'assignmentHistory.user', 'assignedAgent', 'createdByAgent', 'createdByUser'];

    public function show(Request $request, Customer $customer): CustomerResource
    {
        $this->authorizeTenant($request, $customer);
        return new CustomerResource($customer->load(self::DETAIL_RELATIONS));
    }

    public function update(CustomerRequest $request, Customer $customer): CustomerResource
    {
        $this->authorizeTenant($request, $customer);
        Gate::authorize('customers.update');
        $customer->update($request->toModel());
        return new CustomerResource($customer->fresh()->load(self::DETAIL_RELATIONS));
    }

    public function destroy(Request $request, Customer $customer): JsonResponse
    {
        $this->authorizeTenant($request, $customer);
        Gate::authorize('customers.delete');
        $policyCount = $customer->policies()->whereNull('deleted_at')->count();
        if ($policyCount > 0) {
            return response()->json([
                'code' => 'customer_has_policies',
                'message' => "ลบไม่ได้ เพราะลูกค้ารายนี้มีกรมธรรม์ {$policyCount} ฉบับ — ให้ปิดการใช้งานแทน",
                'policyCount' => $policyCount,
            ], 409);
        }
        $customer->delete();
        return response()->json(['message' => 'Deleted.']);
    }

    public function audit(Request $request, Customer $customer): JsonResponse
    {
        $this->authorizeTenant($request, $customer);
        $rows = AuditEntry::query()
            ->where('tenant_id', $customer->tenant_id)
            ->where('target', 'customer:'.$customer->id)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $agentIds = $rows->flatMap(fn (AuditEntry $a) => array_values(array_filter([
            $a->metadata['changes']['assigned_agent_id']['from'] ?? null,
            $a->metadata['changes']['assigned_agent_id']['to'] ?? null,
        ], fn ($v) => $v !== null && $v !== '')))->unique()->values();
        $agentLabels = $agentIds->isEmpty() ? collect() : Agent::query()
            ->where('tenant_id', $customer->tenant_id)
            ->whereIn('id', $agentIds)
            ->get(['id', 'agent_code', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Agent $ag) => [(string) $ag->id => trim($ag->agent_code.' · '.trim(($ag->first_name ?? '').' '.($ag->last_name ?? '')), ' ·')]);

        return response()->json(['data' => $rows->map(function (AuditEntry $a) use ($agentLabels) {
            $changes = $a->metadata['changes'] ?? [];
            if (isset($changes['assigned_agent_id']) && is_array($changes['assigned_agent_id'])) {
                foreach (['from', 'to'] as $side) {
                    $id = $changes['assigned_agent_id'][$side] ?? null;
                    if ($id !== null && $id !== '') {
                        $changes['assigned_agent_id'][$side] = $agentLabels[(string) $id] ?? $id;
                    }
                }
            }

            return [
                'id' => (string) $a->id,
                'occurredAt' => $a->occurred_at?->toIso8601String(),
                'actor' => $a->actor,
                'action' => $a->action,
                'changes' => $changes,
            ];
        })->values()]);
    }

    /**
     * POST /customers/:id/merge — fold a duplicate customer into this one.
     * The duplicate's KYC docs are re-parented; counts are summed; the
     * duplicate is soft-deleted.
     */
    public function merge(Request $request, Customer $customer): CustomerResource
    {
        $this->authorizeTenant($request, $customer);
        $tenantId = $this->tenantId($request);
        $data = $request->validate([
            'duplicateId' => [
                'required',
                Rule::exists('customers', 'id')->where('tenant_id', $tenantId),
            ],
        ]);
        $dup = Customer::where('tenant_id', $tenantId)->findOrFail($data['duplicateId']);
        if ((int) $dup->id === (int) $customer->id) {
            abort(422, 'Cannot merge a customer with itself.');
        }

        DB::transaction(function () use ($customer, $dup): void {
            // Re-parent KYC docs + history to the primary.
            $dup->kycDocs()->update(['customer_id' => $customer->id]);
            $dup->assignmentHistory()->update(['customer_id' => $customer->id]);
            // Sum policy counts.
            $customer->update([
                'active_policy_count' => $customer->active_policy_count + $dup->active_policy_count,
                'total_policy_count' => $customer->total_policy_count + $dup->total_policy_count,
                'notes' => trim(($customer->notes ?? '')."\n— merged from {$dup->customer_code} —\n".($dup->notes ?? '')),
            ]);
            $dup->delete();
        });

        return new CustomerResource($customer->fresh()->load(['kycDocs', 'assignmentHistory']));
    }

    /**
     * C-12 — GET /customers/{customer}/prior-assets?kind=motor
     *
     * Returns the customer's distinct asset blocks for the requested
     * `kind`, de-duplicated by the schema-declared `dedupe_keys`. Feeds
     * the wizard Step 3 "Reuse from prior policy" dropdown (B3-wizard-ia
     * §4).
     *
     * Reads risk_data first (shim path); falls back to the legacy
     * top-level columns via PolicyRiskShim::readerAll. Terminal states
     * are included (Expired / Cancelled) because an old cancelled motor
     * policy on the same car is still valuable prior-asset data.
     *
     * Dedup key comes from the tenant's product_type.risk_schema for the
     * matching kind → sections[].dedupe_keys. Falls back to a sensible
     * per-kind default when the schema isn't authored.
     */
    public function priorAssets(Request $request, Customer $customer): JsonResponse
    {
        $this->authorizeTenant($request, $customer);
        $kind = \App\Support\PolicyRiskShim::canonicalKind((string) $request->input('kind', ''));
        if (! in_array($kind, \App\Support\PolicyRiskShim::knownKinds(), true)) {
            return response()->json([
                'kind' => $kind,
                'assets' => [],
                'message' => 'Unknown or unsupported kind.',
            ], 422);
        }

        $dedupeKeys = $this->resolveDedupeKeys($customer->tenant_id, $kind);

        $policies = \App\Models\Policy::query()
            ->with('product.productType')
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->limit(200)  // enough for even the busiest customer; wizard shows top ~10
            ->get();

        $seen = [];  // dedupe key → true
        $assets = [];
        foreach ($policies as $policy) {
            $policyKind = $policy->product?->productType?->kind
                ?? \App\Support\ProductKind::derive(
                    $policy->product->type ?? '',
                    $policy->product->category ?? '',
                    $policy->product->sub_category_2 ?? '',
                    $policy->product->sub_category ?? '',
                );
            if ($policyKind === null) {
                continue;
            }
            $policyKind = \App\Support\PolicyRiskShim::canonicalKind($policyKind);
            if ($policyKind !== $kind) {
                continue;
            }

            $fields = \App\Support\PolicyRiskShim::readerAll($policy, $kind);
            // Include the top-level-only motor columns so callers see the
            // full asset block (PolicyRiskShim skips these because they
            // stay as columns per B2 §3).
            if ($kind === 'motor') {
                foreach ([
                    'license_no' => 'motor_license_no',
                    'vehicle_brand' => 'motor_vehicle_brand',
                    'vehicle_model' => 'motor_vehicle_model',
                ] as $key => $col) {
                    if ($policy->{$col} !== null) {
                        $fields[$key] = $policy->{$col};
                    }
                }
            }
            if ($fields === []) {
                continue;  // policy of this kind exists but has no field data
            }

            $dedupeKey = $this->buildDedupeKey($fields, $dedupeKeys);
            if ($dedupeKey === '' || isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $assets[] = [
                'dedupeKey' => $dedupeKey,
                'lastUsedPolicyNo' => $policy->policy_no,
                'lastUsedApplicationNo' => $policy->application_no,
                'lastUsedAt' => $policy->effective_date?->toDateString(),
                'fields' => $fields,
            ];
        }

        return response()->json([
            'kind' => $kind,
            'dedupeKeys' => $dedupeKeys,
            'assets' => $assets,
        ]);
    }

    /**
     * Read dedupe_keys from any product_type whose kind matches. Multiple
     * types share a schema (all motor product_types point at the same
     * `motor.json`); we take the first and cache per-request via a static.
     *
     * @return list<string>
     */
    private function resolveDedupeKeys(int $tenantId, string $kind): array
    {
        static $cache = [];
        $ck = "{$tenantId}:{$kind}";
        if (isset($cache[$ck])) {
            return $cache[$ck];
        }
        $type = \App\Models\ProductType::query()
            ->where('tenant_id', $tenantId)
            ->where('kind', $kind)
            ->whereNotNull('risk_schema')
            ->first(['risk_schema']);
        $keys = [];
        if ($type !== null) {
            foreach ((array) ($type->risk_schema['sections'] ?? []) as $section) {
                foreach ((array) ($section['dedupe_keys'] ?? []) as $k) {
                    $keys[] = (string) $k;
                }
                if ($keys !== []) break;
            }
        }
        // Sensible per-kind default when the admin hasn't authored a schema.
        if ($keys === []) {
            $keys = match ($kind) {
                'motor' => ['license_no', 'chassis_no'],
                'travel' => ['traveler_passport'],
                'health', 'life' => ['id_card'],
                'fire' => ['insured_address'],
                default => [],
            };
        }
        $cache[$ck] = $keys;

        return $keys;
    }

    /** Concatenate the dedupe key values from a fields dict. Empty
     *  segments are kept as empty strings so two records that share every
     *  key EXCEPT one aren't collapsed. */
    private function buildDedupeKey(array $fields, array $dedupeKeys): string
    {
        if ($dedupeKeys === []) return '';
        $parts = [];
        foreach ($dedupeKeys as $k) {
            $parts[] = (string) ($fields[$k] ?? '');
        }
        $joined = trim(implode('|', $parts), '|');
        return $joined === '' ? '' : $joined;
    }

    private function authorizeTenant(Request $request, Customer $customer): void
    {
        if ((int) $customer->tenant_id !== $this->tenantId($request)) {
            abort(404);
        }
    }
}
