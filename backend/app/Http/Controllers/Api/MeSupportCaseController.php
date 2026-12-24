<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Resources\SupportCaseResource;
use App\Models\Agent;
use App\Models\MailAttachment;
use App\Models\MailThread;
use App\Models\SupportCase;
use App\Services\Support\SupportCaseService;
use App\Support\SupportCaseNumbering;
use App\Support\SupportCaseStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "My support cases" — the agent-portal half of the quotation desk.
 * Phase 6 of docs/support-case-spec.md.
 *
 * Agents may open a case and report the customer's decision back; everything
 * else (assignment, emailing insurers, forwarding) stays with internal staff.
 * Every route is scoped to the authenticated agent's OWN cases — the staff
 * `support_cases.*` permissions are deliberately NOT consulted here, since an
 * agent has none of them.
 */
class MeSupportCaseController extends ApiController
{
    public function __construct(private readonly SupportCaseService $service) {}

    /** GET /me/support-cases — the agent's own cases. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $agent = $this->currentAgent($request);

        $cases = SupportCase::query()
            ->where('tenant_id', $agent->tenant_id)
            ->where('agent_id', $agent->id)
            ->with(['tenant', 'insurers.carrier', 'owner'])
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return SupportCaseResource::collection($cases);
    }

    /** GET /me/support-cases/{case} — read-only detail. */
    public function show(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        $this->assertOwned($request, $supportCase);
        $supportCase->load(['tenant', 'insurers.carrier', 'owner', 'events.user']);

        return new SupportCaseResource($supportCase);
    }

    /** POST /me/support-cases — an agent opens a case for their customer. */
    public function store(Request $request): JsonResponse
    {
        $agent = $this->currentAgent($request);

        $data = $request->validate([
            'customerName' => ['required', 'string', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:32'],
            'customerEmail' => ['nullable', 'email', 'max:255'],
            'productNote' => ['required', 'string', 'max:255'],
            'targetPremium' => ['nullable', 'numeric', 'min:0'],
            'requirements' => ['nullable', 'string'],
        ]);

        $case = SupportCase::create([
            'tenant_id' => $agent->tenant_id,
            'case_no' => SupportCaseNumbering::next((int) $agent->tenant_id),
            'customer_name' => $data['customerName'],
            'customer_phone' => $data['customerPhone'] ?? null,
            'customer_email' => $data['customerEmail'] ?? null,
            // The agent is the requester; an internal owner is assigned later.
            'agent_id' => $agent->id,
            'product_note' => $data['productNote'],
            'target_premium' => $data['targetPremium'] ?? null,
            'requirements' => $data['requirements'] ?? null,
            'status' => SupportCaseStatus::NEW,
            'status_changed_at' => now(),
            'created_by_agent_id' => $agent->id,
        ]);

        // Same follow-up seed as the staff path — an agent-opened case must
        // show up in the internal ติดตามงาน queue straight away.
        $case->loadMissing('tenant');
        $this->service->applyDefaultNextAction($case);
        $case->save();
        $this->service->recordEvent($case, 'created', null, 'ตัวแทนเปิดเคสจาก Portal');
        $case->load(['tenant', 'insurers.carrier', 'owner', 'events.user']);

        return (new SupportCaseResource($case))->response()->setStatusCode(201);
    }

    /**
     * POST /me/support-cases/{case}/outcome — the agent reports back.
     *
     * This is the one state change an agent may drive: step 7 of the flow.
     * It still runs through the shared state machine, so an agent cannot
     * jump a case that isn't waiting on them.
     */
    public function reportOutcome(Request $request, SupportCase $supportCase): SupportCaseResource
    {
        $this->assertOwned($request, $supportCase);

        $data = $request->validate([
            'outcome' => ['required', Rule::in([SupportCaseStatus::WON, SupportCaseStatus::LOST])],
            'lostReason' => ['nullable', Rule::in(SupportCaseStatus::LOST_REASONS)],
            'note' => ['nullable', 'string', 'max:1000'],
            'wonCarrierId' => ['nullable', 'integer', 'exists:carriers,id'],
        ]);

        if ((string) $supportCase->status !== SupportCaseStatus::SENT_TO_AGENT) {
            throw ValidationException::withMessages([
                'outcome' => 'แจ้งผลได้เมื่อเจ้าหน้าที่ส่งใบเสนอราคาให้แล้วเท่านั้น',
            ]);
        }

        $extra = [];
        if ($data['outcome'] === SupportCaseStatus::LOST) {
            $extra['lost_reason'] = $data['lostReason'] ?? null;
            $extra['lost_note'] = $data['note'] ?? null;
        } else {
            $extra['won_carrier_id'] = $data['wonCarrierId'] ?? $supportCase->won_carrier_id;
        }

        $note = $data['note'] ?? null;
        $this->service->transition(
            $supportCase,
            $data['outcome'],
            null,
            'ตัวแทนแจ้งผล'.($note !== null ? ': '.$note : ''),
            $extra,
        );

        $supportCase->load(['tenant', 'insurers.carrier', 'owner', 'events.user']);

        return new SupportCaseResource($supportCase);
    }

    /**
     * GET /me/support-cases/{case}/attachments — quotation PDFs sent to this
     * agent, so they can download and forward via LINE/WhatsApp themselves.
     *
     * @return array<string,mixed>
     */
    public function attachments(Request $request, SupportCase $supportCase): array
    {
        $this->assertOwned($request, $supportCase);

        $rows = MailAttachment::query()
            ->where('tenant_id', $supportCase->tenant_id)
            ->where('direction', 'inbound')
            ->whereNotNull('downloaded_at')
            ->whereIn('mail_message_id', $this->caseMessageIds($supportCase))
            ->get();

        return [
            'data' => $rows->map(fn (MailAttachment $a): array => [
                'id' => (string) $a->id,
                'name' => $a->attachment_name,
                'sizeBytes' => $a->size_bytes,
                'mimeType' => $a->mime_type,
            ])->all(),
        ];
    }

    /** GET /me/support-cases/{case}/attachments/{attachment} — stream a PDF. */
    public function downloadAttachment(
        Request $request,
        SupportCase $supportCase,
        MailAttachment $attachment,
    ): StreamedResponse {
        $this->assertOwned($request, $supportCase);
        abort_unless((int) $attachment->tenant_id === (int) $supportCase->tenant_id, 404);
        abort_unless(
            in_array((int) $attachment->mail_message_id, $this->caseMessageIds($supportCase), true),
            404,
        );

        $path = (string) $attachment->stored_path;
        $disk = Storage::disk($attachment->disk ?? 'local');
        abort_unless($path !== '' && $disk->exists($path), 404);

        return $disk->response($path, (string) $attachment->attachment_name, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes((string) $attachment->attachment_name).'"',
            'Cache-Control' => 'private, max-age=60',
        ]);
    }

    // ── Internals ────────────────────────────────────────────────────────

    /** @return list<int> message ids belonging to this case's threads */
    private function caseMessageIds(SupportCase $case): array
    {
        return MailThread::query()
            ->where('support_case_id', $case->id)
            ->with('messages:id,mail_thread_id')
            ->get()
            ->flatMap(fn (MailThread $t) => $t->messages->pluck('id'))
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    private function assertOwned(Request $request, SupportCase $case): void
    {
        $agent = $this->currentAgent($request);
        abort_unless(
            (int) $case->tenant_id === (int) $agent->tenant_id
                && (int) $case->agent_id === (int) $agent->id,
            404,
            'Case not found.',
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
