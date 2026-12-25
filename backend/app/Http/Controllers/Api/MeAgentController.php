<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Resources\MyAgentResource;
use App\Http\Resources\PolicyResource;
use App\Models\Agent;
use App\Models\AuditEntry;
use App\Models\Policy;
use App\Models\EmailVerificationToken;
use App\Models\User;
use App\Models\CommissionPayoutBatch;
use App\Models\CommissionPayoutPayee;
use App\Models\RecruitmentLink;
use App\Services\Commission\CommissionPayoutService;
use App\Services\Commission\PayoutDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Me as an agent" — profile, referral link, downline, and PII upload
 * endpoints scoped to the currently-authenticated agent. Every write
 * runs through the Agent observer for audit logging (see AgentObserver).
 */
class MeAgentController extends ApiController
{
    // ── Read ─────────────────────────────────────────────────────────────

    public function show(Request $request): MyAgentResource
    {
        return new MyAgentResource($this->currentAgent($request));
    }

    /**
     * Read-only policy detail, scoped to the agent's OWN policies. Returns 404
     * for any policy the agent doesn't write (same shape as PolicyController@show,
     * but no mutation routes are exposed to agents). Backs the portal follow-up
     * row → read-only policy view.
     */
    /**
     * GET /me/agent/policies — the signed-in agent's OWN policies (lean list).
     *
     * Scoped to writing_agent_id = this agent, mirroring showPolicy's guard.
     * Deliberately lean (the internal list resource is far heavier): only the
     * columns the portal "กรมธรรม์ของฉัน" table renders. Sorted by expiry
     * ascending so the soonest-expiring — the actionable ones — surface first;
     * rows with no expiry date fall to the end.
     *
     * @return array<string,mixed>
     */
    public function policies(Request $request): array
    {
        $agent = $this->currentAgent($request);

        $rows = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            ->where('p.tenant_id', $agent->tenant_id)
            ->where('p.writing_agent_id', $agent->id)
            ->whereNull('p.deleted_at')
            ->when($request->filled('q'), function ($qq) use ($request): void {
                $like = '%'.$request->string('q').'%';
                $qq->where(function ($w) use ($like): void {
                    $w->where('p.policy_no', 'like', $like)
                        ->orWhere('p.application_no', 'like', $like)
                        ->orWhere('pr.name', 'like', $like)
                        ->orWhere('c.first_name', 'like', $like)
                        ->orWhere('c.last_name', 'like', $like)
                        ->orWhere('c.juristic_name', 'like', $like);
                });
            })
            // NULL expiry dates last, then soonest first.
            ->orderByRaw('p.expiry_date IS NULL, p.expiry_date ASC')
            ->select([
                'p.id', 'p.policy_no', 'p.application_no', 'p.status',
                'p.annual_premium', 'p.expiry_date',
                'pr.name as product_name',
                'c.customer_type', 'c.first_name', 'c.last_name', 'c.juristic_name',
            ])
            ->limit(500)
            ->get();

        return [
            'data' => $rows->map(fn ($r): array => [
                'id' => (string) $r->id,
                'policyNo' => $r->policy_no ?: $r->application_no,
                'productName' => $r->product_name,
                'customerName' => $r->customer_type === 'corporate'
                    ? trim((string) ($r->juristic_name ?? ''))
                    : trim(($r->first_name ?? '').' '.($r->last_name ?? '')),
                'expiryDate' => $r->expiry_date,
                'annualPremium' => (float) $r->annual_premium,
                'status' => $r->status,
            ])->all(),
        ];
    }

    public function showPolicy(Request $request, Policy $policy): PolicyResource
    {
        $agent = $this->currentAgent($request);
        abort_unless(
            (int) $policy->tenant_id === (int) $agent->tenant_id
                && (int) $policy->writing_agent_id === (int) $agent->id,
            404,
            'Policy not found.'
        );

        return new PolicyResource(
            $policy->load(['riders', 'beneficiaries', 'events', 'payments', 'documents', 'rebate', 'legacyStatus', 'product.productType'])
        );
    }

    // ── Sectioned updates ────────────────────────────────────────────────

    /**
     * Per-section update maps: request key (camelCase) → DB column (snake_case).
     * Anything not in the map for the section is silently dropped, so a client
     * can't sneak `approval_status` into a profile update.
     *
     * @var array<string, array<string, string>>
     */
    private const SECTION_MAPS = [
        'profile' => [
            'firstName' => 'first_name',
            'lastName' => 'last_name',
            'firstNameEn' => 'first_name_en',
            'lastNameEn' => 'last_name_en',
            'nickname' => 'nickname',
            'gender' => 'gender',
            'phone' => 'phone',
            'lineId' => 'line_id',
            'facebookName' => 'facebook_name',
            'birthDate' => 'birth_date',
        ],
        'idDocument' => [
            'idCard' => 'id_card',
        ],
        'license' => [
            'licenseLifeNo' => 'license_life_no',
            'licenseLifeExpiry' => 'license_life_expiry',
            'licenseNonLifeNo' => 'license_non_life_no',
            'licenseNonLifeExpiry' => 'license_non_life_expiry',
            'hasLifeLicense' => 'has_life_license',
            'hasNonLifeLicense' => 'has_non_life_license',
        ],
        'bank' => [
            'bankId' => 'bank_id',
            'bankAccountNo' => 'bank_account_no',
            'bankAccountName' => 'bank_account_name',
            'bankNameText' => 'bank_name_text',
        ],
        'address' => [
            'address' => 'address',
            'subDistrict' => 'sub_district',
            'district' => 'district',
            'province' => 'province',
            'postcode' => 'postcode',
        ],
        // Second address (document delivery). Includes a "same as tax" flag
        // so the UI can present a single toggle.
        'delivery' => [
            'deliverySameAsTax' => 'delivery_same_as_tax',
            'deliveryAddress' => 'delivery_address',
            'deliverySubDistrict' => 'delivery_sub_district',
            'deliveryDistrict' => 'delivery_district',
            'deliveryProvince' => 'delivery_province',
            'deliveryPostcode' => 'delivery_postcode',
        ],
    ];

    /**
     * Validation rules per section. Keys match request payload (camelCase).
     * All `sometimes|nullable` — partial updates.
     *
     * @var array<string, array<string, mixed>>
     */
    private const SECTION_RULES = [
        'profile' => [
            'firstName' => ['sometimes', 'string', 'max:120'],
            'lastName' => ['sometimes', 'string', 'max:120'],
            'firstNameEn' => ['sometimes', 'nullable', 'string', 'max:120'],
            'lastNameEn' => ['sometimes', 'nullable', 'string', 'max:120'],
            'nickname' => ['sometimes', 'nullable', 'string', 'max:64'],
            'gender' => ['sometimes', 'nullable', 'string', 'in:male,female,other,'],
            'phone' => ['sometimes', 'string', 'max:32'],
            'lineId' => ['sometimes', 'nullable', 'string', 'max:64'],
            'facebookName' => ['sometimes', 'nullable', 'string', 'max:120'],
            'birthDate' => ['sometimes', 'nullable', 'date', 'before:today'],
        ],
        'idDocument' => [
            'idCard' => ['sometimes', 'string', 'min:5', 'max:32'],
        ],
        'license' => [
            'licenseLifeNo' => ['sometimes', 'nullable', 'string', 'max:32'],
            'licenseLifeExpiry' => ['sometimes', 'nullable', 'date'],
            'licenseNonLifeNo' => ['sometimes', 'nullable', 'string', 'max:32'],
            'licenseNonLifeExpiry' => ['sometimes', 'nullable', 'date'],
            'hasLifeLicense' => ['sometimes', 'boolean'],
            'hasNonLifeLicense' => ['sometimes', 'boolean'],
        ],
        'bank' => [
            'bankId' => ['sometimes', 'nullable', 'integer', 'exists:banks,id'],
            'bankAccountNo' => ['sometimes', 'nullable', 'string', 'max:64'],
            'bankAccountName' => ['sometimes', 'nullable', 'string', 'max:255'],
            'bankNameText' => ['sometimes', 'nullable', 'string', 'max:255'],
        ],
        'address' => [
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subDistrict' => ['sometimes', 'nullable', 'string', 'max:120'],
            'district' => ['sometimes', 'nullable', 'string', 'max:120'],
            'province' => ['sometimes', 'nullable', 'string', 'max:120'],
            'postcode' => ['sometimes', 'nullable', 'string', 'max:16'],
        ],
        'delivery' => [
            'deliverySameAsTax' => ['sometimes', 'boolean'],
            'deliveryAddress' => ['sometimes', 'nullable', 'string', 'max:255'],
            'deliverySubDistrict' => ['sometimes', 'nullable', 'string', 'max:120'],
            'deliveryDistrict' => ['sometimes', 'nullable', 'string', 'max:120'],
            'deliveryProvince' => ['sometimes', 'nullable', 'string', 'max:120'],
            'deliveryPostcode' => ['sometimes', 'nullable', 'string', 'max:16'],
        ],
    ];

    public function updateProfile(Request $request): MyAgentResource
    {
        return $this->applySection($request, 'profile');
    }

    public function updateIdDocument(Request $request): MyAgentResource
    {
        return $this->applySection($request, 'idDocument');
    }

    public function updateLicense(Request $request): MyAgentResource
    {
        return $this->applySection($request, 'license');
    }

    public function updateBank(Request $request): MyAgentResource
    {
        return $this->applySection($request, 'bank');
    }

    public function updateAddress(Request $request): MyAgentResource
    {
        return $this->applySection($request, 'address');
    }

    public function updateDelivery(Request $request): MyAgentResource
    {
        return $this->applySection($request, 'delivery');
    }

    /**
     * Save all sections in one shot. Frontend calls this from the "Save All"
     * button. The body is a flat object with any of the section keys; each
     * section is validated + saved independently (partial updates allowed).
     */
    public function updateAll(Request $request): MyAgentResource
    {
        $agent = $this->currentAgent($request);
        foreach (array_keys(self::SECTION_RULES) as $section) {
            $rules = self::SECTION_RULES[$section];
            $keys = array_keys($rules);
            $incoming = $request->only($keys);
            if ($incoming === []) continue;
            $data = validator($incoming, $rules)->validate();
            $map = self::SECTION_MAPS[$section];
            $updates = [];
            foreach ($map as $camel => $snake) {
                if (array_key_exists($camel, $data)) $updates[$snake] = $data[$camel];
            }
            if ($updates !== []) $agent->update($updates);
        }
        return new MyAgentResource($agent->fresh());
    }

    // ── Photos ───────────────────────────────────────────────────────────

    public function uploadProfilePhoto(Request $request): MyAgentResource
    {
        return $this->handlePhotoUpload($request, 'profile', 'profile_photo_path', 'photo');
    }

    public function uploadIdPhoto(Request $request): MyAgentResource
    {
        return $this->handlePhotoUpload($request, 'id', 'id_card_photo_path', 'photo');
    }

    public function uploadBankBookPhoto(Request $request): MyAgentResource
    {
        return $this->handlePhotoUpload($request, 'bank', 'bank_book_photo_path', 'photo');
    }

    // ── ID unmask (writes an audit row) ──────────────────────────────────

    public function unmaskIdCard(Request $request): JsonResponse
    {
        $agent = $this->currentAgent($request);
        AuditEntry::create([
            'tenant_id' => $agent->tenant_id,
            'user_id' => $request->user()->id,
            'occurred_at' => now(),
            'actor' => $request->user()->name,
            'action' => 'agent.id_card_unmasked',
            'target' => 'agent:'.$agent->id,
            'ip' => $request->ip(),
            'result' => 'success',
            'metadata' => ['self' => true],
        ]);
        return response()->json(['idCard' => $agent->id_card]);
    }

    // ── Referral link + downline ─────────────────────────────────────────

    public function referralLink(Request $request): JsonResponse
    {
        $agent = $this->currentAgent($request);
        $link = RecruitmentLink::query()
            ->where('tenant_id', $agent->tenant_id)
            ->where('agent_id', $agent->id)
            ->where('revoked', false)
            ->orderByDesc('id')
            ->first();

        if ($link === null) {
            $link = RecruitmentLink::create([
                'tenant_id' => $agent->tenant_id,
                'agent_id' => $agent->id,
                'token' => Str::random(32),
                'generated_at' => now(),
                'clicks' => 0,
                'signups' => 0,
                'pending_signups' => 0,
                'revoked' => false,
            ]);
        }

        $base = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:5173/insurehub')), '/');
        return response()->json([
            'token' => $link->token,
            'url' => $base.'/r/'.$link->token,
            'clicks' => (int) $link->clicks,
            'signups' => (int) $link->signups,
            'pendingSignups' => (int) $link->pending_signups,
            'generatedAt' => $link->generated_at?->toIso8601String(),
        ]);
    }

    public function downline(Request $request): AnonymousResourceCollection
    {
        $agent = $this->currentAgent($request);
        $rows = Agent::query()
            ->where('tenant_id', $agent->tenant_id)
            ->where('parent_agent_id', $agent->id)
            ->orderByDesc('joined_at')
            ->orderByDesc('id')
            ->get();
        return MyAgentResource::collection($rows);
    }

    /**
     * GET /me/agent/relations — the signed-in agent's own สายงาน: the upline
     * chain (self → top) and the direct downline. Portal-scoped mirror of
     * AgentHierarchyController::relations, limited to the current agent.
     *
     * @return JsonResponse
     */
    public function relations(Request $request): JsonResponse
    {
        $agent = $this->currentAgent($request);
        $tenantId = (int) $agent->tenant_id;
        $fields = ['id', 'agent_code', 'first_name', 'last_name', 'level', 'active', 'parent_agent_id'];

        // Upline chain: walk parent_agent_id up to the top (cycle-guarded).
        $upline = [];
        $seen = [];
        $cur = $agent->parent_agent_id;
        while ($cur !== null && ! isset($seen[$cur])) {
            $seen[$cur] = true;
            $up = Agent::query()->where('tenant_id', $tenantId)->whereKey($cur)->first($fields);
            if ($up === null) {
                break;
            }
            $upline[] = $this->relRow($up);
            $cur = $up->parent_agent_id;
        }

        $downline = Agent::query()
            ->where('tenant_id', $tenantId)
            ->where('parent_agent_id', $agent->id)
            ->orderBy('agent_code')
            ->get($fields)
            ->map(fn (Agent $a): array => $this->relRow($a))
            ->values();

        return response()->json([
            'self' => $this->relRow($agent),
            'upline' => $upline,
            'downline' => $downline,
        ]);
    }

    /** @return array<string, mixed> */
    private function relRow(Agent $a): array
    {
        return [
            'id' => (string) $a->id,
            'agentCode' => $a->agent_code,
            'name' => trim(($a->first_name ?? '') . ' ' . ($a->last_name ?? '')),
            'level' => $a->level,
            'active' => (bool) $a->active,
        ];
    }

    public function earnings(Request $request, CommissionPayoutService $payouts): JsonResponse
    {
        $agent = $this->currentAgent($request);
        $detail = $payouts->agentDetail((int) $agent->tenant_id, (int) $agent->id);

        $paidV2 = CommissionPayoutPayee::query()
            ->join('commission_payout_batches as b', 'b.id', '=', 'commission_payout_payees.batch_id')
            ->where('commission_payout_payees.agent_id', $agent->id)
            ->where('b.status', CommissionPayoutBatch::STATUS_PAID)
            ->orderByDesc('b.payment_date')
            ->orderByDesc('b.id')
            ->limit(36)
            ->get(['commission_payout_payees.*', 'b.payment_date as batch_payment_date', 'b.payment_reference as batch_reference'])
            ->map(fn ($p): array => [
                'batchId' => (string) $p->batch_id,
                'version' => 2,
                'paymentDate' => $p->batch_payment_date ? substr((string) $p->batch_payment_date, 0, 10) : null,
                'base' => (float) $p->base_amount,
                'selfMgmt' => (float) $p->self_mgmt_amount,
                'referral' => (float) $p->referral_amount,
                'override' => (float) $p->override_amount,
                'gross' => (float) $p->gross_amount,
                'deduction' => (float) $p->deduction_amount,
                'vat' => (float) $p->vat_amount,
                'wht' => (float) $p->wht_amount,
                'net' => (float) $p->net_amount,
                'certificate' => $p->certificateLabel(),
            ]);

        $paidV1 = DB::table('commission_payout_batch_items as bi')
            ->join('commission_payout_batches as b', 'b.id', '=', 'bi.batch_id')
            ->where('bi.agent_id', $agent->id)
            ->where('b.status', CommissionPayoutBatch::STATUS_PAID)
            ->where('b.calc_version', CommissionPayoutBatch::CALC_V1)
            ->groupBy('b.id', 'b.payment_date')
            ->orderByDesc('b.payment_date')
            ->limit(36)
            ->selectRaw('b.id, b.payment_date, SUM(bi.snapshot_agent_commission + bi.snapshot_rider_commission) as gross')
            ->get()
            ->map(fn ($r): array => [
                'batchId' => (string) $r->id,
                'version' => 1,
                'paymentDate' => $r->payment_date ? substr((string) $r->payment_date, 0, 10) : null,
                'base' => round((float) $r->gross, 2),
                'selfMgmt' => 0.0, 'referral' => 0.0, 'override' => 0.0,
                'gross' => round((float) $r->gross, 2),
                'deduction' => 0.0, 'vat' => 0.0, 'wht' => 0.0,
                'net' => round((float) $r->gross, 2),
                'certificate' => null,
            ]);

        $history = $paidV2->concat($paidV1)->sortByDesc('paymentDate')->values();
        $byMonth = $history->groupBy(fn ($h) => substr((string) $h['paymentDate'], 0, 7))
            ->map(fn ($rows, $month): array => [
                'month' => $month,
                'gross' => round($rows->sum('gross'), 2),
                'wht' => round($rows->sum('wht'), 2),
                'net' => round($rows->sum('net'), 2),
                'count' => $rows->count(),
            ])->values();
        $year = now('Asia/Bangkok')->format('Y');

        // The 3-stage agentDetail() returns a lean totals shape
        // ({itemCount, totalAmount}); the richer v2 keys (netAmount, waiting*,
        // pendingDeduction) may be absent, so default them to keep this
        // endpoint resilient regardless of which payout engine produced $detail.
        $totals = $detail['totals'] ?? [];

        return response()->json([
            'summary' => [
                'readyAmount' => $totals['totalAmount'] ?? 0,
                'readyNet' => $totals['netAmount'] ?? ($totals['totalAmount'] ?? 0),
                'waitingAmount' => $totals['waitingAmount'] ?? 0,
                'pendingDeduction' => $totals['pendingDeduction'] ?? 0,
                'paidThisYear' => round($history->filter(fn ($h) => str_starts_with((string) $h['paymentDate'], $year))->sum('net'), 2),
                'whtThisYear' => round($history->filter(fn ($h) => str_starts_with((string) $h['paymentDate'], $year))->sum('wht'), 2),
                'paidTotal' => round($history->sum('net'), 2),
            ],
            'agent' => $detail['agent'] ?? null,
            'ready' => $detail['items'] ?? [],
            'waiting' => $detail['waiting'] ?? [],
            'deductions' => $detail['pendingDeductions'] ?? [],
            'totals' => $totals,
            'history' => $history->all(),
            'byMonth' => $byMonth->all(),
        ]);
    }

    public function payoutStatement(Request $request, CommissionPayoutBatch $batch, CommissionPayoutService $payouts, PayoutDocuments $docs, ?string $doc = null)
    {
        $agent = $this->currentAgent($request);
        abort_unless((int) $batch->tenant_id === (int) $agent->tenant_id && $batch->status === CommissionPayoutBatch::STATUS_PAID, 404);
        $data = $payouts->buildAgentPdfData($batch, (int) $agent->id, null, $doc);
        abort_if($data === null, 404);

        return $docs->respond($request, $docs->statement($data), $docs->statementFilename($batch, $data));
    }

    /** Own-sale (direct) commission statement only. */
    public function payoutStatementDirect(Request $request, CommissionPayoutBatch $batch, CommissionPayoutService $payouts, PayoutDocuments $docs)
    {
        return $this->payoutStatement($request, $batch, $payouts, $docs, 'direct');
    }

    /** Referral + position commission statement only. */
    public function payoutStatementReferral(Request $request, CommissionPayoutBatch $batch, CommissionPayoutService $payouts, PayoutDocuments $docs)
    {
        return $this->payoutStatement($request, $batch, $payouts, $docs, 'referral');
    }

    public function payoutCertificate(Request $request, CommissionPayoutBatch $batch, PayoutDocuments $docs)
    {
        $agent = $this->currentAgent($request);
        abort_unless((int) $batch->tenant_id === (int) $agent->tenant_id, 404);
        $payee = $batch->payees()->where('agent_id', $agent->id)->whereNotNull('cert_no')->first();
        abort_if($payee === null, 404);

        return $docs->respond($request, $docs->certificate($payee), $docs->certificateFilename($payee));
    }

    // ── Change password ──────────────────────────────────────────────────

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();
        if (! \Illuminate\Support\Facades\Hash::check($data['currentPassword'], $user->password)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'currentPassword' => ['Current password is incorrect.'],
            ]);
        }

        $user->forceFill([
            'password' => \Illuminate\Support\Facades\Hash::make($data['newPassword']),
        ])->save();

        // Revoke all other tokens; keep the current one so this request's caller
        // isn't logged out mid-response.
        $currentTokenId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentTokenId, fn ($q) => $q->where('id', '<>', $currentTokenId))->delete();

        AuditEntry::create([
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
            'occurred_at' => now(),
            'actor' => $user->name,
            'action' => 'user.password_changed',
            'target' => 'user:'.$user->id,
            'ip' => $request->ip(),
            'result' => 'success',
            'metadata' => ['self' => true],
        ]);

        return response()->json(['message' => 'Password updated.']);
    }

    /**
     * Set / change the agent's login email. Needed especially for agents created
     * via LINE (they start with a synthetic line_<id>@line.local placeholder) so
     * they can put in their real email — but any agent can change it. The new
     * email must be verified via the same email-OTP flow as registration, and
     * must be unique. Updates BOTH the login user and the agent record.
     */
    public function changeEmail(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id, 'unique:agents,email,'.($user->agent_id ?? 0)],
            'emailOtpToken' => ['required', 'string', 'size:64'],
        ]);

        // The OTP token must exist, be unconsumed + unexpired, and be bound to
        // the SAME email being set (mirrors AgentRegisterRequest).
        $email = strtolower(trim($data['email']));
        $row = EmailVerificationToken::query()->where('token', $data['emailOtpToken'])->first();
        if ($row === null || $row->consumed_at !== null || $row->expires_at->isPast() || strtolower($row->email) !== $email) {
            throw ValidationException::withMessages([
                'emailOtpToken' => ['ยืนยันอีเมลไม่สำเร็จหรือหมดอายุ กรุณายืนยันอีเมลอีกครั้ง'],
            ]);
        }

        DB::transaction(function () use ($user, $data, $row, $request): void {
            $user->forceFill(['email' => $data['email'], 'email_verified_at' => now()])->save();
            if ($user->agent_id !== null) {
                Agent::query()->whereKey($user->agent_id)->update(['email' => $data['email']]);
            }
            $row->update(['consumed_at' => now()]);

            AuditEntry::create([
                'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'occurred_at' => now(),
                'actor' => $user->name, 'action' => 'user.email_changed',
                'target' => 'user:'.$user->id, 'ip' => $request->ip(), 'result' => 'success',
                'metadata' => ['self' => true, 'email' => $data['email']],
            ]);
        });

        return response()->json(['message' => 'อัปเดตอีเมลเรียบร้อยแล้ว', 'email' => $data['email']]);
    }

    // ── Internal helpers ─────────────────────────────────────────────────

    /**
     * Resolve the current user's Agent record, 404 if the user isn't tied
     * to one. Approved-status enforcement lives on the login path
     * (via users.active); once logged in the portal is available.
     */
    /**
     * GET /me/agent/commission-detail — the signed-in agent's own commission
     * ledger, in the SAME shape as the back-office agents/{code}/commission-detail.
     *
     * Delegates to AgentCommissionController@show with the agent's own code, so
     * the portal renders the identical internal-style ledger (stream totals +
     * ฐาน×เรท + tier + per-installment rows) with zero query duplication. The
     * delegate scopes everything by the authenticated user's tenant and we pass
     * only the caller's OWN agent_code, so an agent can never read another's.
     */
    public function commissionDetail(
        Request $request,
        AgentCommissionController $delegate,
        CommissionPayoutService $payouts,
    ): JsonResponse {
        $agent = $this->currentAgent($request);

        return $delegate->show($request, (string) $agent->agent_code, $payouts);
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
        if ($agent === null) {
            abort(404, 'Agent record not found.');
        }
        return $agent;
    }

    private function applySection(Request $request, string $section): MyAgentResource
    {
        $rules = self::SECTION_RULES[$section] ?? abort(500, "Unknown section: {$section}");
        $map = self::SECTION_MAPS[$section];

        $validated = Validator::make($request->all(), $rules)->validate();

        $updates = [];
        foreach ($map as $camel => $snake) {
            if (array_key_exists($camel, $validated)) {
                $updates[$snake] = $validated[$camel];
            }
        }

        $agent = $this->currentAgent($request);
        if ($updates !== []) {
            $agent->update($updates);
        }

        return new MyAgentResource($agent->fresh());
    }

    private function handlePhotoUpload(Request $request, string $section, string $column, string $field): MyAgentResource
    {
        $request->validate([
            $field => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],  // 5 MB cap
        ]);

        /** @var UploadedFile $file */
        $file = $request->file($field);
        $agent = $this->currentAgent($request);

        // Segregate by tenant + agent so a leaked path can't reveal cross-tenant files.
        // Uses the `local` (private) disk — files are read back through the
        // authenticated photo() endpoint below, never via a public /storage URL.
        $dir = "agent-uploads/{$agent->tenant_id}/{$agent->id}/{$section}";
        $storedPath = $file->store($dir, 'local');

        // Remove the previous file if one exists (best-effort — never let a
        // stale-file cleanup crash the upload).
        $old = $agent->{$column};
        if ($old && Storage::disk('local')->exists($old)) {
            try { Storage::disk('local')->delete($old); } catch (\Throwable) { /* ignore */ }
        }

        $agent->update([$column => $storedPath]);
        return new MyAgentResource($agent->fresh());
    }

    /**
     * Stream one of the agent's own photos (profile / id / bank-book) back
     * to the browser. Files are stored on the private `local` disk, so this
     * route authenticates the session, verifies the requested photo belongs
     * to the current agent, and streams it inline for <img> display.
     */
    public function photo(Request $request, string $kind): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $columnMap = [
            'profile' => 'profile_photo_path',
            'id' => 'id_card_photo_path',
            'bank' => 'bank_book_photo_path',
        ];
        if (! array_key_exists($kind, $columnMap)) {
            abort(404);
        }
        $agent = $this->currentAgent($request);
        $path = $agent->{$columnMap[$kind]};
        if (! $path || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }
        $mime = Storage::disk('local')->mimeType($path) ?: 'application/octet-stream';
        return Storage::disk('local')->response($path, basename($path), [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.addslashes(basename($path)).'"',
            'Cache-Control' => 'private, max-age=60',
        ]);
    }
}
