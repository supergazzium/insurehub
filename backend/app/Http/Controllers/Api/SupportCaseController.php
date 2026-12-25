<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Resources\SupportCaseResource;
use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Models\MailThread;
use App\Models\Policy;
use App\Models\SupportCase;
use App\Models\SupportCaseInsurer;
use App\Models\User;
use App\Services\Support\SupportCaseMailService;
use App\Services\Support\SupportCaseService;
use App\Support\SupportCaseFollowUp;
use App\Support\SupportCaseNumbering;
use App\Support\SupportCaseStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
    public function __construct(
        private readonly SupportCaseService $service,
        private readonly SupportCaseMailService $mail,
    ) {}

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
            ->with(['tenant', 'owner', 'agent', 'insurers.carrier']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('ownerUserId')) {
            $query->where('owner_user_id', (int) $request->input('ownerUserId'));
        }
        // `overdueOnly` is applied AFTER the fetch, because staleness is
        // derived (insurer silent / quote unsent / agent silent), not just a
        // typed due date. Filtering in SQL would reproduce the original bug
        // where a case silent for 10 days was invisible.
        $needsFollowUpOnly = $request->boolean('overdueOnly');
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

        if ($needsFollowUpOnly) {
            $sla = SupportCaseFollowUp::thresholds($cases->first()?->tenant);
            $cases->setCollection(
                $cases->getCollection()
                    ->filter(fn (SupportCase $c) => SupportCaseFollowUp::evaluate($c, $sla)['needsFollowUp'])
                    ->values()
            );
        }

        return SupportCaseResource::collection($cases)->additional([
            'meta' => ['followUp' => $this->followUpSummary($request)],
        ]);
    }

    /**
     * Counts for the ติดตามงาน chips: how much work is waiting, by reason.
     *
     * Computed over open cases only (terminal ones are never chased), so the
     * query stays bounded without a per-reason SQL branch.
     *
     * @return array<string,int>
     */
    private function followUpSummary(Request $request): array
    {
        $open = $this->scopeTenant(SupportCase::query(), $request)
            ->whereNotIn('status', [SupportCaseStatus::WON, SupportCaseStatus::LOST])
            ->with(['tenant', 'insurers'])
            ->get();

        $sla = SupportCaseFollowUp::thresholds($open->first()?->tenant);
        $counts = [
            'total' => 0,
            SupportCaseFollowUp::REASON_UNASSIGNED => 0,
            SupportCaseFollowUp::REASON_INSURER_SILENT => 0,
            SupportCaseFollowUp::REASON_QUOTE_NOT_SENT => 0,
            SupportCaseFollowUp::REASON_AGENT_SILENT => 0,
            SupportCaseFollowUp::REASON_ACTION_DUE => 0,
        ];
        foreach ($open as $case) {
            $verdict = SupportCaseFollowUp::evaluate($case, $sla);
            if (! $verdict['needsFollowUp']) {
                continue;
            }
            $counts['total']++;
            foreach ($verdict['reasons'] as $reason) {
                if (array_key_exists($reason, $counts)) {
                    $counts[$reason]++;
                }
            }
        }

        return $counts;
    }

    public function show(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.view');
        $this->assertTenant($request, $supportCase);
        $supportCase->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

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
                // An internal user who opens a case owns it by default — they
                // are the person in charge. Agent-opened cases (the portal
                // controller) leave this null, so assignment is prompted only
                // there. An explicit ownerUserId on the form still wins.
                'owner_user_id' => $data['ownerUserId'] ?? $userId,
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
            // Seed the follow-up clock unless the caller set one explicitly,
            // so a brand-new case is never blank in the ติดตามงาน queue.
            if (($data['nextAction'] ?? null) === null) {
                $case->loadMissing('tenant');
                $this->service->applyDefaultNextAction($case);
                // The creator owns the case, so "มอบหมายผู้รับผิดชอบ" is already
                // done — the next thing owed is emailing the insurers, exactly
                // as assign() seeds it. (Only when we auto-assigned the owner;
                // an explicitly-unassigned case keeps the มอบหมาย prompt.)
                if ($case->owner_user_id !== null) {
                    $case->next_action = 'ส่งอีเมลขอใบเสนอราคา';
                }
                $case->save();
            }
            $this->service->recordEvent($case, 'created', $userId);

            return $case;
        });

        $case->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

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

        $supportCase->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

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

        $supportCase->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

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

        $supportCase->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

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

        $supportCase->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

        return new SupportCaseResource($supportCase);
    }

    /**
     * POST /support-cases/{case}/chases — log a chase (ทวง).
     *
     * Phone/LINE chases were previously invisible: only emails left a trace,
     * so there was no way to see how hard a silent insurer had been pushed.
     */
    public function addChase(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);

        $data = $request->validate([
            'target' => ['required', Rule::in(['insurer', 'agent', 'customer'])],
            'channel' => ['required', Rule::in(['phone', 'line', 'email', 'sms', 'inperson', 'other'])],
            'note' => ['nullable', 'string', 'max:1000'],
            'carrierId' => ['nullable', 'integer', 'exists:carriers,id'],
        ]);

        $supportCase->loadMissing(['tenant', 'insurers']);
        $verdict = SupportCaseFollowUp::evaluate(
            $supportCase,
            SupportCaseFollowUp::thresholds($supportCase->tenant),
        );

        $this->service->recordChase(
            $supportCase,
            $data['target'],
            $data['channel'],
            $data['note'] ?? null,
            isset($data['carrierId']) ? (int) $data['carrierId'] : null,
            (int) $request->user()->id,
            $verdict['daysWaiting'],
        );

        return $this->fresh($supportCase);
    }

    /**
     * POST /support-cases/{case}/insurers/{insurer}/request-quote
     *
     * Email one insurer asking for a quotation. Attachments are Zoho handles
     * already obtained from POST /mail/attachments.
     */
    public function requestQuote(
        Request $request,
        SupportCase $supportCase,
        SupportCaseInsurer $insurer,
    ): SupportCaseResource {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);
        abort_unless((int) $insurer->support_case_id === (int) $supportCase->id, 404);

        $data = $request->validate([
            'to' => ['required', 'string', 'max:2000'],
            'cc' => ['nullable', 'string', 'max:2000'],
            'subject' => ['required', 'string', 'max:900'],
            'body' => ['required', 'string'],
            'attachments' => ['nullable', 'array'],
            'attachments.*.storeName' => ['required_with:attachments', 'string'],
            'attachments.*.attachmentName' => ['required_with:attachments', 'string'],
            'attachments.*.attachmentPath' => ['required_with:attachments', 'string'],
        ]);

        try {
            $this->mail->requestQuote(
                $supportCase,
                $insurer,
                $data['to'],
                $data['cc'] ?? '',
                $data['subject'],
                $data['body'],
                $data['attachments'] ?? [],
                (int) $request->user()->id,
            );
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['to' => $e->getMessage()]);
        }

        return $this->fresh($supportCase);
    }

    /**
     * POST /support-cases/{case}/request-quotes — ask SEVERAL insurers at once.
     *
     * The whole point of the desk is shopping a quotation across carriers, so
     * asking them one at a time was busywork. Each insurer still gets its OWN
     * thread and its own recipient list (their contact groups differ), which is
     * what keeps a reply routable back to the right carrier.
     *
     * Failures are isolated per insurer: one carrier's bad address must not
     * abort the others. The response reports what went out and what didn't.
     *
     * @return array<string,mixed>
     */
    public function requestQuotes(Request $request, SupportCase $supportCase): array
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);

        $data = $request->validate([
            'sends' => ['required', 'array', 'min:1'],
            'sends.*.insurerId' => ['required', 'integer'],
            'sends.*.to' => ['required', 'string', 'max:2000'],
            'sends.*.cc' => ['nullable', 'string', 'max:2000'],
            'sends.*.subject' => ['required', 'string', 'max:900'],
            'sends.*.body' => ['required', 'string'],
            'attachments' => ['nullable', 'array'],
            'attachments.*.storeName' => ['required_with:attachments', 'string'],
            'attachments.*.attachmentName' => ['required_with:attachments', 'string'],
            'attachments.*.attachmentPath' => ['required_with:attachments', 'string'],
            // Optional: schedule instead of sending now (#6).
            'sendAt' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);

        $sendAt = ($data['sendAt'] ?? null) !== null
            ? \Illuminate\Support\Carbon::parse($data['sendAt'])
            : null;
        $userId = (int) $request->user()->id;
        $attachments = $data['attachments'] ?? [];
        $sent = [];
        $failed = [];

        foreach ($data['sends'] as $send) {
            $insurer = SupportCaseInsurer::query()
                ->where('support_case_id', $supportCase->id)
                ->find((int) $send['insurerId']);
            if ($insurer === null) {
                $failed[] = ['insurerId' => (string) $send['insurerId'], 'error' => 'ไม่พบบริษัทประกันในเคสนี้'];

                continue;
            }

            try {
                $this->mail->requestQuote(
                    $supportCase,
                    $insurer,
                    $send['to'],
                    $send['cc'] ?? '',
                    $send['subject'],
                    $send['body'],
                    $attachments,
                    $userId,
                    $sendAt,
                );
                $sent[] = ['insurerId' => (string) $insurer->id, 'carrierCode' => $insurer->carrier?->code];
            } catch (\Throwable $e) {
                $failed[] = [
                    'insurerId' => (string) $insurer->id,
                    'carrierCode' => $insurer->carrier?->code,
                    'error' => $e->getMessage(),
                ];
            }
        }

        // Every send failing is a real failure, not a partial success.
        if ($sent === [] && $failed !== []) {
            throw ValidationException::withMessages([
                'sends' => $failed[0]['error'] ?? 'ส่งอีเมลไม่สำเร็จทั้งหมด',
            ]);
        }

        $supportCase->refresh()->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

        return [
            'data' => (new SupportCaseResource($supportCase))->toArray($request),
            'meta' => ['sent' => $sent, 'failed' => $failed],
        ];
    }

    /**
     * POST /support-cases/{case}/forward-quote
     *
     * Forward stored insurer PDFs to the agent/customer, byte-for-byte.
     */
    public function forwardQuote(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);

        $data = $request->validate([
            'to' => ['required', 'string', 'max:2000'],
            'cc' => ['nullable', 'string', 'max:2000'],
            'subject' => ['required', 'string', 'max:900'],
            'body' => ['required', 'string'],
            'attachmentIds' => ['required', 'array', 'min:1'],
            'attachmentIds.*' => ['integer'],
        ]);

        try {
            $this->mail->forwardQuote(
                $supportCase,
                $data['to'],
                $data['cc'] ?? '',
                $data['subject'],
                $data['body'],
                array_map('intval', $data['attachmentIds']),
                (int) $request->user()->id,
            );
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['attachmentIds' => $e->getMessage()]);
        }

        return $this->fresh($supportCase);
    }

    /**
     * GET /support-cases/{case}/mail — threads with their messages and the
     * stored attachments, for the case page.
     *
     * @return array<string,mixed>
     */
    public function mail(Request $request, SupportCase $supportCase): array
    {
        Gate::authorize('support_cases.view');
        $this->assertTenant($request, $supportCase);

        $threads = MailThread::query()
            ->where('support_case_id', $supportCase->id)
            ->with(['carrier:id,code,name', 'messages.attachments'])
            ->orderBy('first_message_at')
            ->get();

        return [
            'data' => $threads->map(fn (MailThread $t): array => [
                'id' => (string) $t->id,
                'threadId' => $t->thread_id,
                'subject' => $t->subject,
                'carrierId' => $t->carrier_id !== null ? (string) $t->carrier_id : null,
                'carrierCode' => $t->carrier?->code,
                'carrierName' => $t->carrier?->name,
                'firstMessageAt' => $t->first_message_at?->toIso8601String(),
                'lastMessageAt' => $t->last_message_at?->toIso8601String(),
                'messages' => $t->messages->map(fn (MailMessage $m): array => [
                    'id' => (string) $m->id,
                    'direction' => $m->direction,
                    'fromAddress' => $m->from_address,
                    'fromName' => $m->from_name,
                    'toAddresses' => $m->to_addresses,
                    'subject' => $m->subject,
                    'content' => $m->content,
                    'status' => $m->status,
                    'error' => $m->error,
                    'sentAt' => $m->sent_at?->toIso8601String(),
                    'receivedAt' => $m->received_at?->toIso8601String(),
                    'attachments' => $m->attachments->map(fn (MailAttachment $a): array => [
                        'id' => (string) $a->id,
                        'name' => $a->attachment_name,
                        'sizeBytes' => $a->size_bytes,
                        'mimeType' => $a->mime_type,
                        'direction' => $a->direction,
                        // Only downloaded inbound files can be forwarded or read.
                        'available' => $a->downloaded_at !== null && $a->stored_path !== null,
                    ])->all(),
                ])->all(),
            ])->all(),
        ];
    }

    /** GET /support-cases/{case}/attachments/{attachment} — stream a stored file. */
    public function downloadAttachment(
        Request $request,
        SupportCase $supportCase,
        MailAttachment $attachment,
    ): StreamedResponse {
        Gate::authorize('support_cases.view');
        $this->assertTenant($request, $supportCase);
        abort_unless((int) $attachment->tenant_id === $this->tenantId($request), 404);

        // The attachment must belong to a thread on THIS case, otherwise a
        // valid case id could be used to read another case's documents.
        $belongs = MailThread::query()
            ->where('support_case_id', $supportCase->id)
            ->whereHas('messages', fn ($q) => $q->where('id', $attachment->mail_message_id))
            ->exists();
        abort_unless($belongs, 404);

        $path = (string) $attachment->stored_path;
        $disk = Storage::disk($attachment->disk ?? 'local');
        abort_unless($path !== '' && $disk->exists($path), 404);

        return $disk->response($path, (string) $attachment->attachment_name, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes((string) $attachment->attachment_name).'"',
            'Cache-Control' => 'private, max-age=60',
        ]);
    }

    /**
     * GET /support-cases/my-work — P4, the cross-case "งานของฉันวันนี้" queue.
     *
     * Answers "what do I owe today?", which the per-case view cannot. Grouped
     * by urgency rather than by case, and defaulting to the caller so the
     * common question needs no filter.
     *
     * @return array<string,mixed>
     */
    public function myWork(Request $request): array
    {
        Gate::authorize('support_cases.view');

        $ownerId = $request->filled('ownerUserId')
            ? (int) $request->input('ownerUserId')
            : (int) $request->user()->id;

        $cases = $this->scopeTenant(SupportCase::query(), $request)
            ->whereNotIn('status', [SupportCaseStatus::WON, SupportCaseStatus::LOST])
            ->where(function ($q) use ($ownerId): void {
                // Unassigned work is nobody's yet — surface it to everyone so
                // it cannot sit unclaimed.
                $q->where('owner_user_id', $ownerId)->orWhereNull('owner_user_id');
            })
            ->with(['tenant', 'owner', 'agent', 'insurers.carrier'])
            ->get();

        $sla = SupportCaseFollowUp::thresholds($cases->first()?->tenant);
        $today = now()->startOfDay();
        $buckets = ['overdue' => [], 'today' => [], 'thisWeek' => [], 'later' => []];

        foreach ($cases as $case) {
            $verdict = SupportCaseFollowUp::evaluate($case, $sla);
            $due = $case->next_action_due;

            if ($verdict['needsFollowUp']) {
                $buckets['overdue'][] = $case;
            } elseif ($due === null) {
                $buckets['later'][] = $case;
            } elseif ($due->startOfDay()->eq($today)) {
                $buckets['today'][] = $case;
            } elseif ($due->startOfDay()->lte($today->copy()->addDays(7))) {
                $buckets['thisWeek'][] = $case;
            } else {
                $buckets['later'][] = $case;
            }
        }

        return [
            'data' => array_map(
                static fn (array $rows) => SupportCaseResource::collection(collect($rows)),
                $buckets,
            ),
            'meta' => [
                'ownerUserId' => (string) $ownerId,
                'counts' => array_map('count', $buckets),
            ],
        ];
    }

    /**
     * GET /support-cases/{case}/policy-draft
     *
     * Prefill values for the policy wizard, mirroring how
     * /policies/{policy}/renewal-draft feeds `?renewFrom=`.
     *
     * Nothing is persisted here: `policies.customer_id` is NOT NULL, and a
     * case may hold only a customer *name* (a cold lead never got a customer
     * row), so the wizard collects what is missing. `needsCustomer` tells the
     * UI to make that explicit rather than silently dropping the name.
     *
     * @return array<string,mixed>
     */
    public function policyDraft(Request $request, SupportCase $supportCase): array
    {
        Gate::authorize('support_cases.view');
        $this->assertTenant($request, $supportCase);

        if (! in_array((string) $supportCase->status, [SupportCaseStatus::WON, SupportCaseStatus::DRAFTING], true)) {
            throw ValidationException::withMessages([
                'status' => 'สร้างกรมธรรม์ได้เฉพาะเคสที่ลูกค้าตัดสินใจทำแล้วเท่านั้น',
            ]);
        }
        if ($supportCase->converted_policy_id !== null) {
            throw ValidationException::withMessages([
                'status' => 'เคสนี้สร้างกรมธรรม์ไปแล้ว',
            ]);
        }

        $supportCase->loadMissing(['agent', 'wonCarrier', 'wonAttachment']);

        return [
            'data' => [
                'caseId' => (string) $supportCase->id,
                'caseNo' => $supportCase->case_no,
                // Null when the case is a cold lead — the wizard must create
                // or pick a customer before it can save.
                'customerId' => $supportCase->customer_id !== null ? (string) $supportCase->customer_id : null,
                'customerName' => $supportCase->customer_name,
                'customerPhone' => $supportCase->customer_phone,
                'customerEmail' => $supportCase->customer_email,
                'needsCustomer' => $supportCase->customer_id === null,
                'writingAgentId' => $supportCase->agent_id !== null ? (string) $supportCase->agent_id : null,
                'agentCode' => $supportCase->agent?->agent_code,
                'carrierId' => $supportCase->won_carrier_id !== null ? (string) $supportCase->won_carrier_id : null,
                'carrierCode' => $supportCase->wonCarrier?->code,
                // The product isn't known until the insurer quotes, so the
                // wizard still has to pick one; the note carries the intent.
                'productNote' => $supportCase->product_note,
                'annualPremium' => $supportCase->target_premium !== null ? (float) $supportCase->target_premium : null,
                'newOrRenew' => 'new',
                'status' => 'draft',
                'quotationFile' => $supportCase->wonAttachment === null ? null : [
                    'id' => (string) $supportCase->wonAttachment->id,
                    'name' => $supportCase->wonAttachment->attachment_name,
                ],
            ],
        ];
    }

    /**
     * POST /support-cases/{case}/send-to-draft — hand a won case off to the
     * policy wizard. Moves WON → DRAFTING ("ส่งร่างกรมธรรม์แล้ว") so the queue
     * shows that a DIFFERENT internal user is now expected to finish and spot-
     * check the policy. Idempotent: calling it while already drafting is a
     * no-op, so re-opening the wizard doesn't error.
     */
    public function sendToDraft(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);

        if ((string) $supportCase->status === SupportCaseStatus::DRAFTING) {
            return $this->fresh($supportCase);
        }
        if ($supportCase->converted_policy_id !== null) {
            throw ValidationException::withMessages([
                'status' => 'เคสนี้ผูกกับกรมธรรม์ไปแล้ว',
            ]);
        }

        $this->service->transition(
            $supportCase,
            SupportCaseStatus::DRAFTING,
            (int) $request->user()->id,
        );

        return $this->fresh($supportCase);
    }

    /**
     * POST /support-cases/{case}/link-policy — record the policy the wizard
     * created, closing the loop so a won case can't be converted twice.
     */
    public function linkPolicy(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);

        $data = $request->validate([
            'policyId' => ['required', 'integer', 'exists:policies,id'],
        ]);

        if ($supportCase->converted_policy_id !== null) {
            throw ValidationException::withMessages([
                'policyId' => 'เคสนี้ผูกกับกรมธรรม์ไปแล้ว',
            ]);
        }

        $policy = Policy::query()
            ->where('tenant_id', $this->tenantId($request))
            ->findOr((int) $data['policyId'], fn () => abort(404));

        $supportCase->update(['converted_policy_id' => $policy->id]);
        // Back-reference so the policy draft can point to the case it came from
        // (the intern finishing the draft is not the case-manager).
        $policy->forceFill(['support_case_id' => $supportCase->id])->save();
        $this->service->recordEvent($supportCase, 'converted', (int) $request->user()->id, null, [
            'policy_id' => (string) $policy->id,
            'policy_no' => $policy->policy_no,
            'application_no' => $policy->application_no,
        ]);

        return $this->fresh($supportCase);
    }

    /**
     * GET /support-cases/{case}/files — stored files on this case, so the
     * composer can re-attach one instead of forcing a fresh upload (#5).
     *
     * Covers both directions: a PDF an insurer sent us (forwardable onward)
     * and a document we previously attached outbound.
     *
     * @return array<string,mixed>
     */
    public function files(Request $request, SupportCase $supportCase): array
    {
        Gate::authorize('support_cases.view');
        $this->assertTenant($request, $supportCase);

        // Map each message id to the carrier + date on its thread, so a file
        // can say WHICH insurer it came from without a second query per row.
        $threads = MailThread::query()
            ->where('support_case_id', $supportCase->id)
            ->with(['carrier:id,code,name', 'messages:id,mail_thread_id,direction,sent_at,received_at'])
            ->get();

        $context = [];
        foreach ($threads as $t) {
            foreach ($t->messages as $m) {
                $context[(int) $m->id] = [
                    'carrierCode' => $t->carrier?->code,
                    'carrierName' => $t->carrier?->name,
                    // Inbound files are dated by receipt, outbound by send.
                    'dateAt' => ($m->direction === 'inbound' ? $m->received_at : $m->sent_at)
                        ?->toIso8601String(),
                ];
            }
        }

        $wonId = $supportCase->won_attachment_id !== null
            ? (int) $supportCase->won_attachment_id
            : null;

        // Two ways a file belongs to the case: linked to one of its mail
        // messages (quotations in/out), OR uploaded directly against the case
        // (direction 'upload' — agent/internal documents, no email).
        $rows = MailAttachment::query()
            ->where('tenant_id', $supportCase->tenant_id)
            ->whereNotNull('stored_path')
            ->whereNotNull('downloaded_at')
            ->where(function ($q) use ($context, $supportCase): void {
                $q->whereIn('mail_message_id', array_keys($context))
                    ->orWhere('support_case_id', $supportCase->id);
            })
            ->orderByDesc('id')
            ->get();

        return [
            'data' => $rows->map(function (MailAttachment $a) use ($context, $wonId): array {
                $ctx = $context[(int) $a->mail_message_id] ?? [];

                return [
                    'id' => (string) $a->id,
                    'name' => $a->attachment_name,
                    'sizeBytes' => $a->size_bytes,
                    'mimeType' => $a->mime_type,
                    'direction' => $a->direction,
                    // Which insurer this document belongs to (null for uploads /
                    // files not tied to a carrier thread).
                    'carrierCode' => $ctx['carrierCode'] ?? null,
                    'carrierName' => $ctx['carrierName'] ?? null,
                    'dateAt' => $ctx['dateAt'] ?? $a->created_at?->toIso8601String(),
                    // The quotation the customer chose, marked when the case was won.
                    'isWon' => $wonId !== null && (int) $a->id === $wonId,
                    // The internal user's multi-file "สำคัญ" flag.
                    'isSelected' => (bool) $a->is_selected,
                ];
            })->all(),
        ];
    }

    /**
     * POST /support-cases/{case}/documents — upload a case document directly
     * (no email). Internal users attach reference files; the agent portal has
     * its own thin wrapper (MeSupportCaseController) for the ขอราคา form.
     *
     * Images and PDFs only. Stored on our own disk as direction 'upload',
     * linked to the case via support_case_id (mail_message_id stays null).
     * Uploads are NOT auto-flagged สำคัญ — an internal user selects those.
     *
     * @return array<string,mixed>
     */
    public function uploadDocument(Request $request, SupportCase $supportCase): array
    {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);

        $request->validate([
            'file' => ['required', 'file', 'max:25600', 'mimes:jpg,jpeg,png,webp,pdf'],
        ]);

        $att = $this->storeCaseUpload($supportCase, $request->file('file'), (int) $request->user()->id);

        return ['data' => [
            'id' => (string) $att->id,
            'name' => $att->attachment_name,
            'sizeBytes' => $att->size_bytes,
            'mimeType' => $att->mime_type,
        ]];
    }

    /**
     * PATCH /support-cases/{case}/files/{attachment}/select — toggle the
     * internal "สำคัญ" flag on one file (the files that actually matter for
     * this case). Multi-select: any number of files may be flagged.
     *
     * @return array<string,mixed>
     */
    public function toggleSelected(
        Request $request,
        SupportCase $supportCase,
        MailAttachment $attachment,
    ): array {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);
        abort_unless((int) $attachment->tenant_id === $this->tenantId($request), 404);
        abort_unless($this->attachmentBelongsToCase($supportCase, $attachment), 404);

        $data = $request->validate(['selected' => ['required', 'boolean']]);
        $attachment->forceFill(['is_selected' => (bool) $data['selected']])->save();

        return ['data' => ['id' => (string) $attachment->id, 'isSelected' => (bool) $attachment->is_selected]];
    }

    /**
     * Persist an uploaded file as a case document. Shared by the internal and
     * agent-portal upload paths. The filename is kept for display but stored
     * under a generated name so a hostile name can't escape the directory —
     * mirrors the inbound poller.
     */
    public function storeCaseUpload(SupportCase $case, \Illuminate\Http\UploadedFile $file, ?int $byUserId): MailAttachment
    {
        $original = (string) $file->getClientOriginalName();
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $original) ?: 'file';
        $dir = "case-documents/{$case->tenant_id}/{$case->id}";
        $path = $dir.'/'.Str::random(24).'-'.$safe;
        Storage::disk('local')->put($path, file_get_contents((string) $file->getRealPath()));

        return MailAttachment::create([
            'tenant_id' => $case->tenant_id,
            'mail_message_id' => null,
            'support_case_id' => $case->id,
            'direction' => 'upload',
            'is_selected' => false,
            'attachment_name' => $original,
            'disk' => 'local',
            'stored_path' => $path,
            'size_bytes' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
            'uploaded_by_user_id' => $byUserId,
            'downloaded_at' => now(),
        ]);
    }

    /** True when the attachment is reachable from this case (upload or mail). */
    private function attachmentBelongsToCase(SupportCase $case, MailAttachment $attachment): bool
    {
        if ((int) $attachment->support_case_id === (int) $case->id) {
            return true;
        }

        return MailThread::query()
            ->where('support_case_id', $case->id)
            ->whereHas('messages', fn ($q) => $q->where('id', $attachment->mail_message_id))
            ->exists();
    }

    /**
     * POST /support-cases/{case}/files/{attachment}/reattach — push a stored
     * file back to Zoho and return fresh send handles (#5).
     *
     * Zoho's attachment handles are per-upload, so re-attaching an existing
     * file means re-uploading its bytes. Same pass-through rule as forwarding:
     * the file is sent unchanged.
     *
     * @return array<string,mixed>
     */
    public function reattachFile(
        Request $request,
        SupportCase $supportCase,
        MailAttachment $attachment,
    ): array {
        Gate::authorize('support_cases.update');
        $this->assertTenant($request, $supportCase);
        abort_unless((int) $attachment->tenant_id === (int) $supportCase->tenant_id, 404);

        // Must belong to a thread on THIS case — a valid case id must not grant
        // access to another case's documents.
        $belongs = MailThread::query()
            ->where('support_case_id', $supportCase->id)
            ->whereHas('messages', fn ($q) => $q->where('id', $attachment->mail_message_id))
            ->exists();
        abort_unless($belongs, 404);

        try {
            return ['data' => $this->mail->reuploadStoredFile($attachment)];
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['attachment' => $e->getMessage()]);
        }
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

    /** Reload with everything the case page renders. */
    private function fresh(SupportCase $case): SupportCaseResource
    {
        // refresh() BEFORE load() — refreshing afterwards would discard the
        // eager-loaded relations and the response would ship empty arrays.
        $case->refresh()->load(['tenant', 'owner', 'agent', 'insurers.carrier', 'events.user', 'chases.carrier', 'chases.createdBy']);

        return new SupportCaseResource($case);
    }

    private function assertTenant(Request $request, SupportCase $case): void
    {
        abort_unless((int) $case->tenant_id === $this->tenantId($request), 404);
    }
}
