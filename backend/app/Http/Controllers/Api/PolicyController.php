<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\PolicyRequest;
use App\Support\SqlDialect;
use App\Http\Resources\PolicyListResource;
use App\Http\Resources\PolicyResource;
use App\Mail\PolicyRenewalNoticeMail;
use App\Mail\RenewalQuoteRequestMail;
use App\Mail\RenewalQuoteToCustomerMail;
use App\Models\PendingChange;
use App\Models\Policy;
use App\Models\PolicyEvent;
use App\Services\Commission\CommissionBandCoverage;
use App\Services\Policy\PolicyVerification;
use App\Services\Policy\RenewalBlueprint;
use App\Services\Policy\RenewalService;
use App\Support\PolicyNumbering;
use App\Support\PolicyPeriodLabel;
use App\Support\PolicyYears;
use App\Support\PremiumMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PolicyController extends ApiController
{
    /**
     * Paginated policy list — supports server-side search and filters, and
     * joins in customer/agent/carrier/product display columns so the client
     * needs no follow-up lookups. Returns lean PolicyListResource rows
     * (not the heavy PolicyResource used by show/store/update).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $tenantId = $this->tenantId($request);

        $q = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'p.carrier_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            // Status label resolves two ways: by the current status code
            // (10-code enum after C-1/C-2) and by legacy_policy_status_id.
            // These MUST be two separate joins — a single `orOn` fans out
            // every row whose code AND legacy id both match (different) rows,
            // double-counting the list. Harmless pre-migration (only ~7 rows
            // had a legacy id); after the legacy import fills the legacy id on
            // most rows it duplicated ~17.5k policies. Pick one label in the
            // select via COALESCE. Post-C-20 drops legacy_policy_status_id and
            // this collapses back to the code-only join.
            ->leftJoin('policy_statuses as ps', 'ps.code', '=', 'p.status')
            ->leftJoin('policy_statuses as psl', 'psl.id', '=', 'p.legacy_policy_status_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->select([
                'p.id', 'p.quote_no', 'p.application_no', 'p.policy_no',
                'p.customer_id', 'p.product_id', 'p.carrier_id', 'p.writing_agent_id',
                'p.status', 'p.legacy_policy_status_id', 'p.new_or_renew',
                'p.policy_year', 'p.customer_year', 'p.ref_app_to_id', 'p.installment_term',
                'p.coverage', 'p.annual_premium', 'p.premium_mode',
                // #16 — ระยะชำระเบี้ย / ระยะคุ้มครอง (15/90). policy overrides, product defaults.
                'p.premium_paying_term', 'p.coverage_to_age', 'p.insured_person_birth_date',
                'pr.pay_years as product_pay_years', 'pr.coverage_to_age as product_coverage_to_age',
                'p.app_date', 'p.create_date', 'p.approved_date', 'p.effective_date', 'p.expiry_date',
                'p.issue_date', 'p.cancel_date',
                'p.freelook_active', 'p.premium_check',
                // Motor columns surfaced on the list so the UI can show
                // license plate + brand/model without an N+1 detail fetch.
                'p.motor_license_no', 'p.motor_vehicle_brand', 'p.motor_vehicle_model',
                'c.customer_code',
                'c.customer_type as customer_type',
                'c.first_name as customer_first_name',
                'c.last_name as customer_last_name',
                'c.juristic_name as customer_juristic_name',
                'a.agent_code',
                'a.first_name as agent_first_name',
                'a.last_name as agent_last_name',
                'ca.code as carrier_code',
                'ca.name as carrier_name',
                'pr.code as product_code',
                'pr.name as product_name',
                // D9 — prefer the COMPUTED status label (from p.status, derived
                // from the actual coverage dates), falling back to the legacy
                // label only when there is no computed status. The legacy label
                // was captured at migration time and goes stale: every one of the
                // 13,320 expired policies still carried its old 'คุ้มครองอยู่'
                // (in-force) legacy label, so legacy-first showed expired policies
                // as active. Computed-first keeps the list honest and matching the
                // detail page.
                DB::raw('COALESCE(ps.name_th, psl.name_th) as status_label'),
                DB::raw('COALESCE(ps.group_name_th, psl.group_name_th) as status_group'),
            ]);

        if ($search = $request->string('q')->toString()) {
            $like = "%{$search}%";
            $q->where(function ($w) use ($like): void {
                // Identifiers
                $w->where('p.policy_no', 'like', $like)
                    ->orWhere('p.application_no', 'like', $like)
                    ->orWhere('p.quote_no', 'like', $like)
                    // Customer identity + contact
                    ->orWhere('c.customer_code', 'like', $like)
                    ->orWhere('c.first_name', 'like', $like)
                    ->orWhere('c.last_name', 'like', $like)
                    ->orWhereRaw("CONCAT_WS(' ', c.first_name, c.last_name) LIKE ?", [$like])
                    ->orWhere('c.juristic_name', 'like', $like)
                    ->orWhere('c.tax_id', 'like', $like)
                    ->orWhere('c.id_card', 'like', $like)
                    ->orWhere('c.passport', 'like', $like)
                    ->orWhere('c.phone', 'like', $like)
                    ->orWhere('c.tel_phone', 'like', $like)
                    ->orWhere('c.contact_phone', 'like', $like)
                    // Agent + motor plate
                    ->orWhere('a.agent_code', 'like', $like)
                    ->orWhere('p.motor_license_no', 'like', $like);
            });
        }
        // Customer type filter (individual / corporate / foreign)
        if ($customerType = $request->input('customerType')) {
            $q->where('c.customer_type', $customerType);
        }
        // Insurance type filter (life / non-life / tax) via the joined carrier row.
        if ($insureType = $request->input('insureType')) {
            $q->where('ca.insure_type', $insureType);
        }
        // Create date range filter (distinct from effective-date range).
        if ($createdFrom = $request->input('createdFrom')) {
            $q->where('p.created_at', '>=', $createdFrom.' 00:00:00');
        }
        if ($createdTo = $request->input('createdTo')) {
            $q->where('p.created_at', '<=', $createdTo.' 23:59:59');
        }
        if ($status = $request->input('status')) {
            $q->where('p.status', $status);
        }
        if ($customerId = $request->input('customerId')) {
            $q->where('p.customer_id', $customerId);
        }
        if ($writingAgentId = $request->input('writingAgentId')) {
            $q->where('p.writing_agent_id', $writingAgentId);
        }
        if ($carrierId = $request->input('carrierId')) {
            $q->where('p.carrier_id', $carrierId);
        }
        if ($productId = $request->input('productId')) {
            $q->where('p.product_id', $productId);
        }
        if ($newOrRenew = $request->input('newOrRenew')) {
            $q->where('p.new_or_renew', $newOrRenew);
        }
        if ($from = $request->input('fromDate')) {
            $q->where('p.effective_date', '>=', $from);
        }
        if ($to = $request->input('toDate')) {
            $q->where('p.effective_date', '<=', $to);
        }
        if ($request->boolean('renewable')) {
            $q->whereIn('p.status', Policy::RENEWABLE_STATUSES)
                ->whereNotExists(function ($s): void {
                    $s->select(DB::raw(1))
                        ->from('policies as rn')
                        ->whereColumn('rn.ref_app_to_id', 'p.id')
                        ->whereNull('rn.deleted_at')
                        ->whereNotIn('rn.status', Policy::DEAD_STATUSES);
                })
                ->orderByRaw('ABS('.SqlDialect::dateDiff('p.expiry_date', SqlDialect::currentDate()).')');
        }

        // Tier-1 #5 — the list UI offers a "200 ต่อหน้า" option; honour it instead
        // of the shared 100 cap, which silently returned 100 rows and made staff
        // think records were missing.
        $paginator = $q->orderBy('p.id', 'desc')->paginate($this->perPage($request, 25, 200));
        $labels = PolicyPeriodLabel::forListRows($paginator->items());
        foreach ($paginator->items() as $row) {
            $row->period_label = $labels[(string) $row->id] ?? null;
        }

        return PolicyListResource::collection($paginator);
    }

    public function store(PolicyRequest $request): JsonResponse
    {
        $target = $request->toModel()['status'] ?? null;
        $verify = PolicyVerification::enabled($this->tenantId($request))
            && $target !== null && ! in_array($target, PolicyVerification::NON_CREATE_TARGETS, true);

        $policy = DB::transaction(function () use ($request, $verify) {
            $tenantId = $this->tenantId($request);
            $model = $request->toModel();
            if ($verify) {
                $model['status'] = 'draft';
            }
            $source = ($model['ref_app_to_id'] ?? null) !== null
                ? RenewalService::assertCanLink($tenantId, $model['ref_app_to_id'])
                : null;
            // Assign directly (not via array-union `+`, which keeps a client-sent
            // null and discards the mint). Only mint when the client did not
            // supply a value.
            if (empty($model['application_no'])) {
                $model['application_no'] = PolicyNumbering::nextApplicationNo($tenantId);
            }
            if (empty($model['job_no'])) {
                $model['job_no'] = PolicyNumbering::nextJobNo($tenantId);
            }
            $payload = $model + ['tenant_id' => $tenantId];
            $policy = new Policy($payload);
            PolicyYears::resolve($policy, $request->user(), $request->yearsOverride());
            $policy->save();
            $this->syncChildren($request, $policy);
            if ($source !== null) {
                RenewalService::recordLink($source, $policy, $request->user()?->id);
            }

            return $policy->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType']);
        });

        if ($verify) {
            $change = PolicyVerification::submit($policy, 'create', ['status' => $target], [], $request->user());

            return PolicyVerification::pendingResponse($policy, $change);
        }

        return $this->withBandWarning(new PolicyResource($policy))->response()->setStatusCode(201);
    }

    public function renewalDraft(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        RenewalService::assertRenewable($policy, null, $request->input('exceptId'));
        ['policy' => $draft, 'meta' => $meta] = RenewalBlueprint::build($policy);

        return (new PolicyResource($draft))->additional(['meta' => $meta])->response();
    }

    private function saveWithRenewalGuard(PolicyRequest $request, Policy $policy, ?array $model = null): void
    {
        DB::transaction(function () use ($request, $policy, $model): void {
            $policy->fill($model ?? $request->toModel());
            $source = RenewalService::needsCheck($policy)
                ? RenewalService::assertCanLink((int) $policy->tenant_id, $policy->ref_app_to_id, $policy)
                : null;
            PolicyYears::resolve($policy, $request->user(), $request->yearsOverride());
            $policy->save();
            $this->syncChildren($request, $policy);
            if ($source !== null) {
                RenewalService::recordLink($source, $policy, $request->user()?->id);
            }
        });
    }

    public function show(Request $request, Policy $policy): PolicyResource
    {
        $this->authorizeTenant($request, $policy);

        return new PolicyResource(
            $policy->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    public function update(PolicyRequest $request, Policy $policy): PolicyResource|JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        PolicyVerification::assertNotLocked($policy);
        if (PolicyVerification::enabled((int) $policy->tenant_id)) {
            $change = $this->interceptUpdate($request, $policy);
            if ($change !== null) {
                return PolicyVerification::pendingResponse($policy, $change);
            }
        }
        $this->saveWithRenewalGuard($request, $policy);

        return new PolicyResource(
            $policy->fresh()->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    private function interceptUpdate(PolicyRequest $request, Policy $policy): ?PendingChange
    {
        $model = $request->toModel();
        $target = $model['status'] ?? null;
        if (PolicyVerification::isCreateTransition($policy, $target)) {
            unset($model['status']);
            $this->saveWithRenewalGuard($request, $policy, $model);

            return PolicyVerification::submit($policy->fresh(), 'create', ['status' => $target], [], $request->user());
        }
        if (in_array($policy->status, PolicyVerification::CREATE_FROM, true)) {
            return null;
        }
        $keys = PolicyVerification::keyChanges($policy, $model);
        if ($keys === []) {
            return null;
        }
        $this->saveWithRenewalGuard($request, $policy, array_diff_key($model, $keys));

        return PolicyVerification::submit($policy->fresh(), 'update', $keys, [], $request->user());
    }

    public function destroy(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        PolicyVerification::assertNotLocked($policy);

        if ($policy->status !== 'draft' && PolicyVerification::enabled((int) $policy->tenant_id)) {
            $reason = trim((string) $request->input('reason', ''));
            if ($reason === '') {
                throw ValidationException::withMessages(['reason' => 'กรุณาระบุเหตุผลที่ขอลบกรมธรรม์']);
            }
            $change = PolicyVerification::submit($policy, 'delete', [], [], $request->user(), $reason);

            return PolicyVerification::pendingResponse($policy, $change);
        }

        // C-11: only drafts are truly deletable. Non-draft rows go through
        // the Cancel workflow so the audit trail and refund pipeline stay
        // authoritative. Prevents accidental delete of an in-force policy.
        if ($policy->status !== 'draft') {
            abort(response()->json([
                'code' => 'delete_non_draft',
                'message' => 'Only draft policies can be deleted. Cancel this policy instead.',
                'currentStatus' => $policy->status,
            ], 409));
        }

        $policy->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    // ── C-11: Draft endpoints ─────────────────────────────────────────────
    //
    // The 5-step wizard (C-14) needs a way to auto-save partial state without
    // consuming a quote_no or application_no serial. These endpoints back
    // the wizard's "Save draft" action + the resume-from-drafts flow. See
    // docs/audit-2026-08-21/B3-wizard-ia.md §7.

    /**
     * POST /policies/draft — permissive create for the wizard's auto-save.
     *
     * Any subset of PolicyRequest fields accepted; status defaults to
     * 'draft'. Emits a draftCreated PolicyEvent so the audit trail records
     * the wizard opening. Mints application_no (เลขที่ใบสมัคร) + job_no
     * (เลขงาน) here so the auto-run numbers are visible in the wizard the
     * moment the draft is first saved.
     */
    public function storeDraft(PolicyRequest $request): JsonResponse
    {
        $policy = DB::transaction(function () use ($request) {
            $tenantId = $this->tenantId($request);
            $model = $request->toModel();
            $source = ($model['ref_app_to_id'] ?? null) !== null
                ? RenewalService::assertCanLink($tenantId, $model['ref_app_to_id'])
                : null;
            // F-RENEW-1: a renewal is, by definition, the SAME product as its
            // source. The wizard sends productId (from the renewal-draft
            // blueprint), but defend any client that links a renewal without
            // one — inherit the source's product rather than storing a NULL
            // product_id (which breaks premium/commission and renders as misc).
            if ($source !== null && empty($model['product_id'])) {
                $model['product_id'] = $source->product_id;
            }
            // Assign directly (not via array-union `+`, which keeps a
            // client-sent null and discards the mint). Only mint when the
            // client did not supply a value (edit-draft re-save keeps it).
            if (empty($model['application_no'])) {
                $model['application_no'] = PolicyNumbering::nextApplicationNo($tenantId);
            }
            if (empty($model['job_no'])) {
                $model['job_no'] = PolicyNumbering::nextJobNo($tenantId);
            }
            $payload = $model + [
                'tenant_id' => $tenantId,
                'status' => 'draft',
                'writing_agent_id' => $request->input('writingAgentId')
                    ?? $request->user()?->agent_id
                    ?? null,
            ];
            $policy = new Policy($payload);
            PolicyYears::resolve($policy, $request->user(), $request->yearsOverride());
            $policy->save();
            $this->syncChildren($request, $policy);
            PolicyEvent::create([
                'policy_id' => $policy->id,
                'type' => 'draftCreated',
                'occurred_at' => now(),
                'by_user_id' => $request->user()?->id,
                'payload' => ['source' => 'wizard'],
            ]);

            // Renewal draft: this is the moment the renewal actually STARTS, so
            // fire renewalStarted on the SOURCE policy — that flips its renewal
            // stage to "renewed" in the expiring-soon pipeline.
            if ($source !== null) {
                RenewalService::recordLink($source, $policy, $request->user()?->id);
            }

            return $policy->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType']);
        });

        return $this->withBandWarning(new PolicyResource($policy))->response()->setStatusCode(201);
    }

    /**
     * PATCH /policies/{policy}/draft — permissive update for the wizard's
     * auto-save. 409 if the row already promoted past draft (racing wizard
     * autosave vs a manual promote button).
     */
    public function updateDraft(PolicyRequest $request, Policy $policy): PolicyResource|JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        PolicyVerification::assertNotLocked($policy);
        if ($policy->status !== 'draft') {
            abort(response()->json([
                'code' => 'not_draft',
                'message' => 'Only draft policies can be updated via /draft.',
                'currentStatus' => $policy->status,
            ], 409));
        }
        if (PolicyVerification::enabled((int) $policy->tenant_id)) {
            $change = $this->interceptUpdate($request, $policy);
            if ($change !== null) {
                return PolicyVerification::pendingResponse($policy, $change);
            }
        }
        $this->saveWithRenewalGuard($request, $policy);

        return new PolicyResource(
            $policy->fresh()->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    /**
     * POST /policies/{policy}/promote-to-quotation — flips draft → quotation
     * and mints a quote_no via the shared PolicyNumbering allocator.
     *
     * Emits a quotationMinted event so the audit trail records who
     * committed the draft. The state-machine matrix (B1 §2) rejects any
     * other source state at this transition.
     */
    public function promoteToQuotation(Request $request, Policy $policy): PolicyResource
    {
        $this->authorizeTenant($request, $policy);
        if ($policy->status !== 'draft') {
            abort(response()->json([
                'code' => 'invalid_transition',
                'message' => 'Only draft policies can promote to quotation.',
                'currentStatus' => $policy->status,
            ], 409));
        }

        // Bug 9 — a quotation must have a product, a writing agent and a premium.
        // The endpoint is directly callable (the UI disables the button without a
        // product, but the API bypassed that), so validate server-side.
        $missing = [];
        if ($policy->product_id === null) {
            $missing['productId'] = ['กรุณาเลือกสินค้า (product) ก่อนออกใบเสนอราคา'];
        }
        if ($policy->writing_agent_id === null) {
            $missing['writingAgentId'] = ['กรุณาระบุตัวแทนผู้ขาย (writing agent) ก่อนออกใบเสนอราคา'];
        }
        if ((float) ($policy->annual_premium ?? 0) <= 0 && (float) ($policy->main_premium ?? 0) <= 0) {
            $missing['premium'] = ['กรุณาระบุเบี้ยประกัน (premium) ก่อนออกใบเสนอราคา'];
        }
        if ($missing !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($missing);
        }

        $quoteNo = PolicyNumbering::nextQuoteNo($policy->tenant_id);

        DB::transaction(function () use ($policy, $quoteNo, $request): void {
            $policy->update([
                'status' => 'quotation',
                'quote_no' => $quoteNo,
                'quote_date' => now()->toDateString(),
            ]);
            PolicyEvent::create([
                'policy_id' => $policy->id,
                'type' => 'quotationMinted',
                'occurred_at' => now(),
                'by_user_id' => $request->user()?->id,
                'payload' => ['quoteNo' => $quoteNo, 'source' => 'wizard'],
            ]);
        });

        return new PolicyResource(
            $policy->fresh()->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    /**
     * POST /policies/{policy}/promote-to-submitted — flips draft → submitted
     * OR quotation → submitted (state machine handles both source states).
     * Mints application_no via the shared allocator.
     *
     * The wizard's "Submit to carrier" button hits this on both the draft
     * short-path and the two-step draft → quotation → submit path.
     */
    public function promoteToSubmitted(Request $request, Policy $policy): PolicyResource|JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        PolicyVerification::assertNotLocked($policy);
        if (! in_array($policy->status, ['draft', 'quotation', 'quote'], true)) {
            abort(response()->json([
                'code' => 'invalid_transition',
                'message' => 'Only draft or quotation policies can promote to submitted.',
                'currentStatus' => $policy->status,
                'allowedFrom' => ['draft', 'quotation'],
            ], 409));
        }

        // C-23: for banded products, refuse to finalize a policy whose insured
        // age / sum-assured falls outside every RATED commission band — that
        // would silently accrue zero agent commission. Operator can override
        // with ?allowNoCommission=1 after a conscious decision.
        if (! $request->boolean('allowNoCommission')) {
            $cov = CommissionBandCoverage::check($policy->loadMissing('product'));
            if ($cov['banded'] && ! $cov['covered']) {
                abort(response()->json([
                    'code' => 'commission_band_gap',
                    'message' => 'ไม่พบอัตราค่าคอมมิชชั่นสำหรับกรมธรรม์นี้ — '.$cov['reason'],
                    'reason' => $cov['reason'],
                    'entryAge' => $cov['entryAge'],
                    'sumAssured' => $cov['sumAssured'],
                    'overridable' => true,
                ], 422));
            }
        }

        $isRenewal = $policy->ref_app_to_id !== null;
        if ($isRenewal && ! $request->boolean('renewalTermsConfirmed')) {
            abort(response()->json([
                'code' => 'renewal_terms_unconfirmed',
                'message' => 'กรุณายืนยันเบี้ยประกัน / ทุนประกัน / ส่วนลด และวันคุ้มครองของปีต่ออายุก่อนส่งพิจารณา',
                'errors' => ['renewalTermsConfirmed' => ['กรุณายืนยันเบี้ยและทุนประกันของปีต่ออายุ']],
            ], 422));
        }

        $applicationNo = $policy->application_no
            ?? PolicyNumbering::nextApplicationNo($policy->tenant_id);
        $appDate = now()->toDateString();
        $verb = $policy->status === 'draft' ? 'submittedFromDraft' : 'convertedToApplication';

        if (PolicyVerification::enabled((int) $policy->tenant_id)) {
            $events = [];
            if ($isRenewal) {
                $events[] = ['type' => 'renewalTermsConfirmed', 'payload' => [
                    'mainPremium' => $policy->main_premium !== null ? (float) $policy->main_premium : null,
                    'netPremium' => $policy->net_premium !== null ? (float) $policy->net_premium : null,
                    'totalPremiumPaid' => $policy->total_premium_paid !== null ? (float) $policy->total_premium_paid : null,
                    'coverage' => $policy->coverage !== null ? (float) $policy->coverage : null,
                    'discountAmount' => $policy->discount_amount !== null ? (float) $policy->discount_amount : null,
                    'effectiveDate' => $policy->effective_date?->toDateString(),
                    'expiryDate' => $policy->expiry_date?->toDateString(),
                ]];
            }
            $events[] = ['type' => $verb, 'payload' => ['applicationNo' => $applicationNo, 'appDate' => $appDate, 'source' => 'wizard']];
            $change = PolicyVerification::submit($policy, 'create', [
                'status' => 'submitted', 'application_no' => $applicationNo, 'app_date' => $appDate,
            ], $events, $request->user());

            return PolicyVerification::pendingResponse($policy, $change);
        }

        DB::transaction(function () use ($policy, $applicationNo, $appDate, $verb, $request, $isRenewal): void {
            if ($isRenewal) {
                PolicyEvent::create([
                    'policy_id' => $policy->id,
                    'type' => 'renewalTermsConfirmed',
                    'occurred_at' => now(),
                    'by_user_id' => $request->user()?->id,
                    'payload' => [
                        'mainPremium' => $policy->main_premium !== null ? (float) $policy->main_premium : null,
                        'netPremium' => $policy->net_premium !== null ? (float) $policy->net_premium : null,
                        'totalPremiumPaid' => $policy->total_premium_paid !== null ? (float) $policy->total_premium_paid : null,
                        'coverage' => $policy->coverage !== null ? (float) $policy->coverage : null,
                        'discountAmount' => $policy->discount_amount !== null ? (float) $policy->discount_amount : null,
                        'effectiveDate' => $policy->effective_date?->toDateString(),
                        'expiryDate' => $policy->expiry_date?->toDateString(),
                    ],
                ]);
            }
            $policy->update([
                'status' => 'submitted',
                'application_no' => $applicationNo,
                'app_date' => $appDate,
            ]);
            PolicyEvent::create([
                'policy_id' => $policy->id,
                'type' => $verb,
                'occurred_at' => now(),
                'by_user_id' => $request->user()?->id,
                'payload' => ['applicationNo' => $applicationNo, 'appDate' => $appDate, 'source' => 'wizard'],
            ]);
        });

        return new PolicyResource(
            $policy->fresh()->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    // ── Phase 6: sectioned edit ──────────────────────────────────────────

    /**
     * Fields protected once a policy reaches `issued` or later. These are
     * the core commercial terms — customer, product, premium — which should
     * only change through the endorsement flow (Phase 9), not silent edits.
     *
     * Access lets you edit any field at any status; the new system takes the
     * stricter path so the audit trail reflects real commercial history.
     */
    private const LOCKED_AFTER_ISSUED = [
        'customer_id', 'product_id', 'carrier_id', 'writing_agent_id',
        'net_premium', 'main_premium', 'vat', 'duty_stamp', 'total_premium_paid',
        'coverage', 'effective_date', 'expiry_date',
    ];

    // Statuses that gate LOCKED_AFTER_ISSUED fields (see PATCH section
    // handlers). Per B1 §3: add `approved` + `rejected`; retire
    // `reinstated`. Approved locks financial fields; issued/active/
    // terminal states lock everything except notes + mailing.
    private const LOCK_TRIGGER_STATUSES = ['approved', 'issued', 'active', 'expired', 'cancelled', 'rejected', 'lapsed'];

    /**
     * Per-section update maps: request key (camelCase) → DB column (snake_case).
     * Whitelist per section — anything outside its map is silently dropped
     * so a stray key can't sneak through (mirrors MeAgentController's shape).
     *
     * @var array<string, array<string, string>>
     */
    private const SECTION_MAPS = [
        'dates' => [
            'effectiveDate' => 'effective_date',
            'expiryDate' => 'expiry_date',
            'policyEnd' => 'policy_end',
            'periodPaidEnd' => 'period_paid_end',
            'mailingDate' => 'mailing_date',
            'appDate' => 'app_date',
            'createDate' => 'create_date',
            'policyYear' => 'policy_year',
            'customerYear' => 'customer_year',
            'actYear' => 'act_year',
            'newOrRenew' => 'new_or_renew',
        ],
        'premium' => [
            'netPremium' => 'net_premium',
            'mainPremium' => 'main_premium',
            'dutyStamp' => 'duty_stamp',
            'vat' => 'vat',
            'compulsoryPremium' => 'compulsory_premium',
            'totalPremiumPaid' => 'total_premium_paid',
            'annualPremium' => 'annual_premium',
            'coverage' => 'coverage',
            'creditCardFee' => 'credit_card_fee',
            'discountAmount' => 'discount_amount',
            'whtAmt' => 'wht_amt',
            'whtStatus' => 'wht_status',
            'frontEndFee' => 'front_end_fee',
        ],
        'payment' => [
            'paymentMethodId' => 'payment_method_id',
            'typeOfPaid' => 'type_of_paid',
            'typeOfPaidNote' => 'type_of_paid_note',
            'financeCompany' => 'finance_company',
            'installmentTerm' => 'installment_term',
            'installmentMode' => 'installment_mode',
            'firstDueInst' => 'first_due_inst',
            'nextDueInst' => 'next_due_inst',
            'firstDueInstDate' => 'first_due_inst_date',
            'lastDueInstDate' => 'last_due_inst_date',
            'premiumMode' => 'premium_mode',
            'subsidiseFromAgent' => 'subsidise_from_agent',
            'subsidiseToFinance' => 'subsidise_to_finance',
        ],
        'notes' => [
            'internalNote' => 'internal_note',
            'mailingNote' => 'mailing_note',
            'statusNote' => 'status_note',
        ],
        'identifiers' => [
            'policyNo' => 'policy_no',
            'notionNo' => 'notion_no',
        ],
        // Phase 6b — motor-specific vehicle fields (all under the motor_* prefix).
        'motor' => [
            'motorTypeVehicle' => 'motor_type_vehicle',
            'motorTypeDriver' => 'motor_type_driver',
            'motorVehicleBrand' => 'motor_vehicle_brand',
            'motorVehicleModel' => 'motor_vehicle_model',
            'motorLicenseNo' => 'motor_license_no',
            'motorEngineNo' => 'motor_engine_no',
            'motorChassisNo' => 'motor_chassis_no',
            'motorRegisterYear' => 'motor_register_year',
            'motorNoPassenger' => 'motor_no_passenger',
            'motorNotes' => 'motor_notes',
        ],
    ];

    /**
     * @var array<string, array<string, mixed>>
     */
    private const SECTION_RULES = [
        'dates' => [
            'effectiveDate' => ['sometimes', 'nullable', 'date'],
            'expiryDate' => ['sometimes', 'nullable', 'date'],
            'policyEnd' => ['sometimes', 'nullable', 'date'],
            'periodPaidEnd' => ['sometimes', 'nullable', 'date'],
            'mailingDate' => ['sometimes', 'nullable', 'date'],
            'appDate' => ['sometimes', 'nullable', 'date'],
            'policyYear' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'customerYear' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:99'],
            'actYear' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'newOrRenew' => ['sometimes', 'nullable', 'string', 'in:new,renew'],
        ],
        'premium' => [
            'netPremium' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'mainPremium' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'dutyStamp' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'vat' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'compulsoryPremium' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'totalPremiumPaid' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'annualPremium' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'coverage' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'creditCardFee' => ['sometimes', 'nullable', 'numeric'],
            'discountAmount' => ['sometimes', 'nullable', 'numeric'],
            'whtAmt' => ['sometimes', 'nullable', 'numeric'],
            'whtStatus' => ['sometimes', 'nullable', 'string', 'max:32'],
            'frontEndFee' => ['sometimes', 'nullable', 'numeric'],
        ],
        'payment' => [
            'paymentMethodId' => ['sometimes', 'nullable', 'integer'],
            'typeOfPaid' => ['sometimes', 'nullable', 'string', 'max:64'],
            'typeOfPaidNote' => ['sometimes', 'nullable', 'string', 'max:255'],
            'financeCompany' => ['sometimes', 'nullable', 'string', 'max:128'],
            'installmentTerm' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
            'installmentMode' => ['sometimes', 'nullable', 'string', 'in:A,B,C,D'],
            'firstDueInst' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'nextDueInst' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'firstDueInstDate' => ['sometimes', 'nullable', 'date'],
            'lastDueInstDate' => ['sometimes', 'nullable', 'date'],
            'premiumMode' => ['sometimes', 'nullable', 'string', 'in:monthly,quarterly,semiannual,annual,single'],
            'subsidiseFromAgent' => ['sometimes', 'nullable', 'numeric'],
            'subsidiseToFinance' => ['sometimes', 'nullable', 'numeric'],
        ],
        'notes' => [
            'internalNote' => ['sometimes', 'nullable', 'string'],
            'mailingNote' => ['sometimes', 'nullable', 'string'],
            'statusNote' => ['sometimes', 'nullable', 'string'],
        ],
        'identifiers' => [
            'policyNo' => ['sometimes', 'nullable', 'string', 'max:64'],
            'notionNo' => ['sometimes', 'nullable', 'string', 'max:64'],
        ],
        'motor' => [
            'motorTypeVehicle' => ['sometimes', 'nullable', 'string', 'max:64'],
            'motorTypeDriver' => ['sometimes', 'nullable', 'string', 'max:64'],
            'motorVehicleBrand' => ['sometimes', 'nullable', 'string', 'max:255'],
            'motorVehicleModel' => ['sometimes', 'nullable', 'string', 'max:255'],
            'motorLicenseNo' => ['sometimes', 'nullable', 'string', 'max:32'],
            'motorEngineNo' => ['sometimes', 'nullable', 'string', 'max:64'],
            'motorChassisNo' => ['sometimes', 'nullable', 'string', 'max:64'],
            'motorRegisterYear' => ['sometimes', 'nullable', 'string', 'max:8'],
            'motorNoPassenger' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:200'],
            'motorNotes' => ['sometimes', 'nullable', 'string'],
        ],
    ];

    public function patchSection(Request $request, Policy $policy, string $section): PolicyResource|JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        PolicyVerification::assertNotLocked($policy);

        $rules = self::SECTION_RULES[$section] ?? abort(404, "Unknown section: {$section}");
        $map = self::SECTION_MAPS[$section];

        $v = Validator::make($request->all(), $rules)->validate();

        $yearsOverride = null;
        if (array_key_exists('policyYear', $v) || array_key_exists('customerYear', $v)) {
            if (PolicyYears::canOverride($request->user())) {
                $yearsOverride = array_filter([
                    'policy_year' => $v['policyYear'] ?? null,
                    'customer_year' => $v['customerYear'] ?? null,
                ], fn ($y) => $y !== null);
            }
            unset($v['policyYear'], $v['customerYear']);
        }

        if (isset($v['premiumMode']) && $v['premiumMode'] !== $policy->premium_mode) {
            PremiumMode::assertAllowed($policy->product()->with('carrier')->first(), $v['premiumMode']);
        }

        $updates = [];
        foreach ($map as $camel => $snake) {
            if (! array_key_exists($camel, $v)) {
                continue;
            }
            // Q4 lock — reject writes to locked columns once the policy is in force.
            if (in_array($policy->status, self::LOCK_TRIGGER_STATUSES, true)
                && in_array($snake, self::LOCKED_AFTER_ISSUED, true)) {
                throw ValidationException::withMessages([
                    $camel => ["Field is locked because policy status is '{$policy->status}'. Use an endorsement to change it."],
                ]);
            }
            $updates[$snake] = $v[$camel];
        }

        $keys = [];
        if (PolicyVerification::enabled((int) $policy->tenant_id) && ! in_array($policy->status, PolicyVerification::CREATE_FROM, true)) {
            $keys = PolicyVerification::keyChanges($policy, $updates);
            $updates = array_diff_key($updates, $keys);
        }

        $policy->fill($updates);
        if ($yearsOverride !== null && $yearsOverride !== []) {
            PolicyYears::resolve($policy, $request->user(), $yearsOverride);
        }
        if ($policy->isDirty()) {
            $policy->save();
        }
        if ($keys !== []) {
            return PolicyVerification::pendingResponse($policy, PolicyVerification::submit($policy->fresh(), 'update', $keys, [], $request->user()));
        }

        return new PolicyResource(
            $policy->fresh()->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    /**
     * Phase 6b — sync riders (replace-all shape). Client sends the full
     * desired list; server deletes existing + inserts fresh. Simpler than
     * per-row diff, matches the syncChildren pattern already used by the
     * giant PolicyRequest.
     */
    public function syncRiders(Request $request, Policy $policy): PolicyResource
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'riders' => ['present', 'array'],
            'riders.*.name' => ['required', 'string', 'max:255'],
            'riders.*.premium' => ['required', 'numeric', 'min:0'],
            'riders.*.slot' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:20'],
            'riders.*.productId' => ['sometimes', 'nullable', 'integer'],
            'riders.*.comRateInh' => ['sometimes', 'nullable', 'numeric'],
            'riders.*.comRateAg' => ['sometimes', 'nullable', 'numeric'],
            'riders.*.comAmtInh' => ['sometimes', 'nullable', 'numeric'],
            'riders.*.comAmtAg' => ['sometimes', 'nullable', 'numeric'],
            'riders.*.notes' => ['sometimes', 'nullable', 'string'],
        ]);

        DB::transaction(function () use ($policy, $data): void {
            $policy->riders()->delete();
            foreach ($data['riders'] as $i => $r) {
                $policy->riders()->create([
                    'slot' => $r['slot'] ?? ($i + 1),
                    'product_id' => $r['productId'] ?? null,
                    'name' => $r['name'],
                    'premium' => $r['premium'],
                    'com_rate_inh' => $r['comRateInh'] ?? null,
                    'com_rate_ag' => $r['comRateAg'] ?? null,
                    'com_amt_inh' => $r['comAmtInh'] ?? null,
                    'com_amt_ag' => $r['comAmtAg'] ?? null,
                    'notes' => $r['notes'] ?? null,
                ]);
            }
        });

        return new PolicyResource(
            $policy->fresh()->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    /**
     * Phase 6b — sync beneficiaries (replace-all shape). Shares must sum to
     * ≤100 (Access allowed >100 with warnings — we enforce it here so the
     * data is legally sound).
     */
    public function syncBeneficiaries(Request $request, Policy $policy): PolicyResource
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'beneficiaries' => ['present', 'array'],
            'beneficiaries.*.name' => ['required', 'string', 'max:255'],
            'beneficiaries.*.relation' => ['sometimes', 'nullable', 'string', 'max:32'],
            'beneficiaries.*.share' => ['required', 'numeric', 'min:0', 'max:100'],
            'beneficiaries.*.slot' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:20'],
        ]);

        $totalShare = array_sum(array_column($data['beneficiaries'], 'share'));
        if ($totalShare > 100.001) {
            throw ValidationException::withMessages([
                'beneficiaries' => ["Beneficiary shares must sum to 100 or less (got {$totalShare})."],
            ]);
        }

        DB::transaction(function () use ($policy, $data): void {
            $policy->beneficiaries()->delete();
            foreach ($data['beneficiaries'] as $i => $b) {
                $policy->beneficiaries()->create([
                    'slot' => $b['slot'] ?? ($i + 1),
                    'name' => $b['name'],
                    'relation' => $b['relation'] ?? null,
                    'share' => $b['share'],
                ]);
            }
        });

        return new PolicyResource(
            $policy->fresh()->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    /**
     * C-23: attach a NON-blocking commission-band warning to a policy resource
     * response (used on draft/create). The wizard reads
     * `commissionBandWarning` to alert the operator that this policy currently
     * resolves to no agent commission — without blocking the save. Finalize
     * (promoteToSubmitted) turns the same gap into a hard 422.
     */
    private function withBandWarning(PolicyResource $resource): PolicyResource
    {
        $cov = CommissionBandCoverage::check($resource->resource->loadMissing('product'));
        if ($cov['banded'] && ! $cov['covered']) {
            $resource->additional(['commissionBandWarning' => [
                'reason' => $cov['reason'],
                'entryAge' => $cov['entryAge'],
                'sumAssured' => $cov['sumAssured'],
            ]]);
        }

        return $resource;
    }

    private function syncChildren(PolicyRequest $request, Policy $policy): void
    {
        $data = $request->validated();
        if (array_key_exists('riders', $data)) {
            // The wizard edits riders from risk_data, which holds premium + rate
            // but NOT the commission AMOUNT (com_amt_* live only on policy_riders).
            // So a plain delete+recreate would null out migrated rider commission
            // on every save. Snapshot the existing amounts by premium first and
            // carry them forward when the submitted rider omits them.
            $existingByPremium = [];
            foreach ($policy->riders()->get(['premium', 'com_amt_inh', 'com_amt_ag']) as $old) {
                $key = (string) round((float) $old->premium, 2);
                // keep the first non-null commission seen for a given premium
                if (! isset($existingByPremium[$key])
                    && ($old->com_amt_inh !== null || $old->com_amt_ag !== null)) {
                    $existingByPremium[$key] = [
                        'inh' => $old->com_amt_inh,
                        'ag' => $old->com_amt_ag,
                    ];
                }
            }

            $policy->riders()->delete();
            foreach ($data['riders'] as $r) {
                $premKey = (string) round((float) ($r['premium'] ?? 0), 2);
                $carried = $existingByPremium[$premKey] ?? null;
                $amtInh = $r['comAmtInh'] ?? $carried['inh'] ?? null;
                $amtAg = $r['comAmtAg'] ?? $carried['ag'] ?? null;
                $policy->riders()->create([
                    'name' => $r['name'],
                    'premium' => $r['premium'],
                    'slot' => $r['slot'] ?? null,
                    'product_id' => $r['productId'] ?? null,
                    'com_rate_inh' => $r['comRateInh'] ?? null,
                    'com_rate_ag' => $r['comRateAg'] ?? null,
                    'com_amt_inh' => $amtInh,
                    'com_amt_ag' => $amtAg,
                    'notes' => $r['notes'] ?? null,
                ]);
            }
        }
        if (array_key_exists('beneficiaries', $data)) {
            $policy->beneficiaries()->delete();
            foreach ($data['beneficiaries'] as $b) {
                $policy->beneficiaries()->create([
                    'name' => $b['name'],
                    'relation' => $b['relation'] ?? null,
                    'share' => $b['share'],
                    'slot' => $b['slot'] ?? null,
                ]);
            }
        }
        // OV reconciliation fields live on policy_rebates (one row per policy),
        // but the operator edits them from the policy page's OV box. Upsert only
        // the keys the request actually sent so an edit to one field never nulls
        // the others. comm_carrier_to_hub_ov_* (the calculated OV rate+amount)
        // live on `policies` and are handled by toModel()/fill() already.
        if (array_key_exists('rebateOv', $data) && is_array($data['rebateOv'])) {
            $ov = $data['rebateOv'];
            $updates = [];
            if (array_key_exists('actualOv', $ov)) {
                $updates['actual_ov'] = $ov['actualOv'];
            }
            if (array_key_exists('ovStatus', $ov)) {
                $updates['ov_status'] = $ov['ovStatus'] !== '' ? $ov['ovStatus'] : null;
            }
            if (array_key_exists('ovDate', $ov)) {
                $updates['ov_date'] = $ov['ovDate'] ?: null;
            }
            if ($updates !== []) {
                $policy->rebate()->updateOrCreate(
                    ['policy_id' => $policy->id],
                    array_merge($updates, ['tenant_id' => $policy->tenant_id]),
                );
            }
        }
    }

    private function authorizeTenant(Request $request, Policy $policy): void
    {
        if ((int) $policy->tenant_id !== $this->tenantId($request)) {
            abort(404);
        }
    }

    // ── Phase 8b — renewal actions ───────────────────────────────────────

    /**
     * Log a "renewal contacted" event on the policy. No status change on
     * the policy itself — this is a lightweight touchpoint marker. The
     * renewal pipeline UI computes "last contacted N days ago" from the
     * most recent event of this type.
     */
    public function markRenewalContacted(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'channel' => ['sometimes', 'nullable', 'string', 'in:phone,line,email,inperson,other'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $event = PolicyEvent::create([
            'policy_id' => $policy->id,
            'type' => 'renewalContacted',
            'occurred_at' => now(),
            'by_user_id' => $request->user()->id,
            'payload' => [
                'channel' => $data['channel'] ?? 'other',
                'note' => $data['note'] ?? null,
            ],
        ]);

        return response()->json([
            'message' => 'Contact logged.',
            'event' => [
                'id' => (string) $event->id,
                'type' => $event->type,
                'occurredAt' => $event->occurred_at?->toIso8601String(),
                'payload' => $event->payload,
            ],
        ]);
    }

    /**
     * Mark policy as "we're renewing this" — log the event, and (optionally)
     * return a hint payload the frontend uses to jump to /quotes/new with the
     * customer/product pre-filled. Sets `ref_app_to_id` if a new_policy_id is
     * provided (rare — usually the new quote gets created and links itself).
     */
    public function markRenewalStarted(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);

        PolicyEvent::create([
            'policy_id' => $policy->id,
            'type' => 'renewalStarted',
            'occurred_at' => now(),
            'by_user_id' => $request->user()->id,
            'payload' => [
                'oldPolicyNo' => $policy->policy_no,
                'expiryDate' => $policy->expiry_date?->toDateString(),
            ],
        ]);

        return response()->json([
            'message' => 'Renewal started.',
            'quoteHint' => [
                'customerId' => $policy->customer_id !== null ? (string) $policy->customer_id : null,
                'productId' => $policy->product_id !== null ? (string) $policy->product_id : null,
                'carrierId' => $policy->carrier_id !== null ? (string) $policy->carrier_id : null,
                'writingAgentId' => $policy->writing_agent_id !== null ? (string) $policy->writing_agent_id : null,
                'refAppToId' => (string) $policy->id,
                'newOrRenew' => 'renew',
            ],
        ]);
    }

    /**
     * Send the renewal notice email. Falls back to the writing agent when the
     * customer has no email. Refuses if there's nowhere to send.
     */
    public function sendRenewalNotice(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $policy->loadMissing(['customer', 'writingAgent']);

        $customerEmail = $policy->customer?->email;
        $agentEmail = $policy->writingAgent?->email;
        $sentToAgent = false;
        $to = null;

        if (! empty($customerEmail)) {
            $to = $customerEmail;
        } elseif (! empty($agentEmail)) {
            $to = $agentEmail;
            $sentToAgent = true;
        } else {
            throw ValidationException::withMessages([
                'email' => ['ไม่มีอีเมลของลูกค้าหรือตัวแทนในระบบ จึงส่งแจ้งเตือนไม่ได้'],
            ]);
        }

        try {
            Mail::to($to)
                ->send(new PolicyRenewalNoticeMail($policy, $sentToAgent));
        } catch (\Throwable $e) {
            Log::warning('Renewal notice send failed', [
                'policy_id' => $policy->id, 'to' => $to, 'error' => $e->getMessage(),
            ]);
            throw ValidationException::withMessages([
                'email' => ['Failed to send email: '.$e->getMessage()],
            ]);
        }

        PolicyEvent::create([
            'policy_id' => $policy->id,
            'type' => 'renewalNoticeSent',
            'occurred_at' => now(),
            'by_user_id' => $request->user()->id,
            'payload' => [
                'sentTo' => $to,
                'sentToAgent' => $sentToAgent,
            ],
        ]);

        return response()->json([
            'message' => $sentToAgent
                ? 'Notice sent to the agent (customer has no email on file).'
                : 'Notice sent to the customer.',
            'sentTo' => $to,
            'sentToAgent' => $sentToAgent,
        ]);
    }

    /**
     * Request a next-term renewal quotation (Phase B of the renewal quotation
     * pipeline). The operator chooses the recipient:
     *   - `carrier` → the insurance company (uses the carrier's email on file)
     *   - `agent`   → the writing agent, to relay the request off-system
     * An optional custom message overrides the default body. On success a
     * `renewalQuoteRequested` event is logged, advancing the derived
     * renewalStage to `quote_requested` on the pipeline UI.
     */
    public function requestRenewalQuote(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'recipient' => ['required', 'string', 'in:carrier,agent'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // 'system' = the app sends the email; 'manual' = the operator sent it
            // themselves via their own mail app and is just logging that it's done.
            'mode' => ['sometimes', 'string', 'in:system,manual'],
        ]);
        $mode = $data['mode'] ?? 'system';
        $policy->loadMissing(['customer', 'writingAgent', 'carrier', 'product']);

        // Resolve the target address from the chosen recipient. Fail with a
        // clear per-recipient message so the UI can tell the operator exactly
        // what's missing rather than a generic "no email".
        if ($data['recipient'] === 'carrier') {
            $to = $policy->carrier?->email;
        } else {
            $to = $policy->writingAgent?->email;
        }

        // In system mode we must have a deliverable address; in manual mode the
        // operator handles delivery, so a missing address is fine (we still log).
        if ($mode === 'system' && empty($to)) {
            throw ValidationException::withMessages([
                'recipient' => [$data['recipient'] === 'carrier'
                    ? 'บริษัทประกันนี้ยังไม่มีอีเมลติดต่อในระบบ — ใช้ “ส่งเอง” แทน หรือเพิ่มอีเมลบริษัทก่อน'
                    : 'ตัวแทนผู้เขียนกรมธรรม์ยังไม่มีอีเมลในระบบ — ใช้ “ส่งเอง” แทน'],
            ]);
        }

        if ($mode === 'system') {
            try {
                Mail::to($to)->send(new RenewalQuoteRequestMail(
                    $policy,
                    $data['recipient'],
                    $data['message'] ?? null,
                    $data['subject'] ?? null,
                ));
            } catch (\Throwable $e) {
                Log::warning('Renewal quote request send failed', [
                    'policy_id' => $policy->id, 'to' => $to, 'error' => $e->getMessage(),
                ]);
                throw ValidationException::withMessages([
                    'email' => ['ส่งอีเมลไม่สำเร็จ: '.$e->getMessage()],
                ]);
            }
        }

        PolicyEvent::create([
            'policy_id' => $policy->id,
            'type' => 'renewalQuoteRequested',
            'occurred_at' => now(),
            'by_user_id' => $request->user()->id,
            'payload' => [
                'recipient' => $data['recipient'],
                'sentTo' => $to,
                'subject' => $data['subject'] ?? null,
                'message' => $data['message'] ?? null,
                'mode' => $mode,
            ],
        ]);

        $who = $data['recipient'] === 'carrier' ? 'บริษัทประกัน' : 'ตัวแทน';

        return response()->json([
            'message' => $mode === 'manual'
                ? "บันทึกว่าส่งคำขอถึง{$who}เองแล้ว"
                : "ส่งคำขอใบเสนอราคาถึง{$who}แล้ว",
            'sentTo' => $to,
            'recipient' => $data['recipient'],
            'mode' => $mode,
        ]);
    }

    /**
     * Send the generated InsureHub quotation to the customer (Phase E). Attaches
     * the most recent `renewal_quote_insurehub` document and logs a
     * `renewalQuoteSent` event (stage: quote_sent). Refuses if no InsureHub
     * quote has been generated yet, or the customer has no email on file.
     */
    public function sendRenewalQuote(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // Operator can override the destination (e.g. an alternate customer
            // email); falls back to the customer's email on file.
            'to' => ['sometimes', 'nullable', 'email', 'max:255'],
        ]);
        $policy->loadMissing(['customer', 'product']);

        $to = ! empty($data['to']) ? $data['to'] : $policy->customer?->email;
        if (empty($to)) {
            throw ValidationException::withMessages([
                'email' => ['ลูกค้ายังไม่มีอีเมลในระบบ — กรุณาระบุอีเมลปลายทาง'],
            ]);
        }

        // The quote to attach = the latest generated InsureHub quotation.
        $quoteDoc = $policy->documents()
            ->where('type', 'renewal_quote_insurehub')
            ->orderByDesc('uploaded_at')
            ->first();
        if ($quoteDoc === null) {
            throw ValidationException::withMessages([
                'quote' => ['ยังไม่มีใบเสนอราคา InsureHub ที่จัดทำไว้'],
            ]);
        }

        try {
            Mail::to($to)->send(new RenewalQuoteToCustomerMail(
                $policy,
                $quoteDoc,
                $data['message'] ?? null,
            ));
        } catch (\Throwable $e) {
            Log::warning('Renewal quote to customer send failed', [
                'policy_id' => $policy->id, 'to' => $to, 'error' => $e->getMessage(),
            ]);
            throw ValidationException::withMessages([
                'email' => ['ส่งอีเมลไม่สำเร็จ: '.$e->getMessage()],
            ]);
        }

        PolicyEvent::create([
            'policy_id' => $policy->id,
            'type' => 'renewalQuoteSent',
            'occurred_at' => now(),
            'by_user_id' => $request->user()->id,
            'payload' => [
                'sentTo' => $to,
                'documentId' => (string) $quoteDoc->id,
            ],
        ]);

        return response()->json([
            'message' => 'ส่งใบเสนอราคาถึงลูกค้าแล้ว',
            'sentTo' => $to,
        ]);
    }

    /**
     * Mark a renewal as declined/lost (Phase E). Terminal off-track stage.
     * Records an optional reason for reporting. Logs a `renewalDeclined` event
     * (stage: declined).
     */
    public function declineRenewal(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        PolicyEvent::create([
            'policy_id' => $policy->id,
            'type' => 'renewalDeclined',
            'occurred_at' => now(),
            'by_user_id' => $request->user()->id,
            'payload' => [
                'reason' => $data['reason'] ?? null,
            ],
        ]);

        return response()->json([
            'message' => 'บันทึกว่าลูกค้าปฏิเสธการต่ออายุแล้ว',
        ]);
    }

    /**
     * Manually mark a renewal as having reached a given stage — the "I did this
     * outside the system, just log it" escape hatch on every step. Writes the
     * event that drives the derived renewalStage, WITHOUT performing the real
     * side-effect (no email sent, no document required). Lets an operator move
     * a policy forward when the concrete action happened elsewhere.
     */
    public function markRenewalStage(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'stage' => ['required', 'string', 'in:contacted,quote_requested,quote_received,quote_prepared,quote_sent,declined'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        // Map each pipeline stage to the event type the derivation reads.
        $eventType = [
            'contacted' => 'renewalContacted',
            'quote_requested' => 'renewalQuoteRequested',
            'quote_received' => 'renewalQuoteReceived',
            'quote_prepared' => 'renewalQuotePrepared',
            'quote_sent' => 'renewalQuoteSent',
            'declined' => 'renewalDeclined',
        ][$data['stage']];

        PolicyEvent::create([
            'policy_id' => $policy->id,
            'type' => $eventType,
            'occurred_at' => now(),
            'by_user_id' => $request->user()->id,
            'payload' => [
                'manual' => true,
                'note' => $data['note'] ?? null,
            ],
        ]);

        return response()->json([
            'message' => 'บันทึกสถานะแล้ว',
            'stage' => $data['stage'],
        ]);
    }
}
