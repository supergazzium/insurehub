<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CommissionPayoutAdjustment;
use App\Models\CommissionPayoutBatch;
use App\Models\CommissionPayoutPayee;
use App\Services\Commission\CommissionPayoutService;
use App\Services\Commission\PayoutDocuments;
use App\Support\PolicyTypeLabel;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Agent commission payout batches — ระบบทำจ่ายค่าคอมประจำเดือน (ตัวแทน).
 * See DEV Spec ชุดที่ 2. Phase 1: preview → create batch (snapshot) →
 * adjustments → mark paid. PDF/Excel are a later phase.
 */
class CommissionPayoutController extends Controller
{
    public function __construct(
        private readonly CommissionPayoutService $service,
        private readonly PayoutDocuments $docs,
    ) {}

    private function tenantId(Request $request): int
    {
        return (int) $request->attributes->get('tenant_id', $request->user()->tenant_id);
    }

    /** POST /commission-payout-batches/preview */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fromDate' => ['required', 'date'],
            'toDate' => ['required', 'date', 'after_or_equal:fromDate'],
        ]);

        $result = $this->service->preview($this->tenantId($request), $data['fromDate'], $data['toDate']);

        return response()->json($result);
    }

    /**
     * GET /commission-payout-batches/by-agent
     * Agent-first outstanding list — every agent with unpaid commission,
     * optionally filtered by a date range. Powers the payout landing page.
     */
    public function byAgent(Request $request): JsonResponse
    {
        Gate::authorize('payouts.view');
        $data = $request->validate([
            'fromDate' => ['nullable', 'date'],
            'toDate' => ['nullable', 'date', 'after_or_equal:fromDate'],
            'kind' => ['nullable', 'in:direct,referral'],
        ]);

        $result = $this->service->byAgent(
            $this->tenantId($request),
            $data['fromDate'] ?? null,
            $data['toDate'] ?? null,
            $data['kind'] ?? 'direct',
        );

        return response()->json($result);
    }

    /**
     * GET /commission-payout-batches/by-agent/{agent}
     * One agent's outstanding line items (the policies a payout would cover).
     */
    public function agentDetail(Request $request, int $agent): JsonResponse
    {
        Gate::authorize('payouts.view');
        $data = $request->validate([
            'fromDate' => ['nullable', 'date'],
            'toDate' => ['nullable', 'date', 'after_or_equal:fromDate'],
            'kind' => ['nullable', 'in:direct,referral'],
        ]);

        $result = $this->service->agentDetail(
            $this->tenantId($request),
            $agent,
            $data['fromDate'] ?? null,
            $data['toDate'] ?? null,
            $data['kind'] ?? 'direct',
        );
        $result['meta'] = [
            'canPay' => (bool) $request->user()?->can('payouts.mark_paid'),
            'canOverride' => (bool) $request->user()?->can('payouts.override'),
        ];

        return response()->json($result);
    }

    /** GET /commission-payout-batches */
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $status = (string) $request->input('status', 'all');

        $q = CommissionPayoutBatch::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');
        if ($status !== 'all') {
            $q->where('status', $status);
        }

        $rows = $q->limit(200)->get()->map(fn (CommissionPayoutBatch $b): array => $this->batchRow($b));

        return response()->json(['data' => $rows]);
    }

    /**
     * GET /commission-payout-batches/history
     * Paginated, filterable batch history for the payout history page.
     */
    public function history(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'fromDate' => ['nullable', 'date'],
            'toDate' => ['nullable', 'date', 'after_or_equal:fromDate'],
            'status' => ['nullable', 'string', 'max:16'],
            'period' => ['nullable', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:128'],
            'agentCode' => ['nullable', 'string', 'max:32'], // C1 — per-agent payout history
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $res = $this->service->history($this->tenantId($request), $filters);

        return response()->json([
            'data' => $res['rows']->map(fn (CommissionPayoutBatch $b): array => $this->batchRow($b)),
            'meta' => ['total' => $res['total'], 'page' => $res['page'], 'perPage' => $res['perPage']],
        ]);
    }

    /** GET /commission-payout-batches/summary — reconciliation KPIs. */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fromDate' => ['nullable', 'date'],
            'toDate' => ['nullable', 'date', 'after_or_equal:fromDate'],
        ]);

        return response()->json([
            'data' => $this->service->historySummary(
                $this->tenantId($request), $data['fromDate'] ?? null, $data['toDate'] ?? null,
            ),
        ]);
    }

    /** GET /commission-payout-batches/find-by-reference?ref=… — bank recon lookup. */
    public function findByReference(Request $request): JsonResponse
    {
        $data = $request->validate(['ref' => ['required', 'string', 'min:1', 'max:128']]);

        return response()->json([
            'data' => $this->service->findByReference($this->tenantId($request), $data['ref']),
        ]);
    }

    /** GET /commission-payout-batches/{batch}/audit-log — the audit timeline. */
    public function auditLog(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);

        return response()->json([
            'data' => $this->service->auditTimeline($this->tenantId($request), (int) $batch->id),
        ]);
    }

    /** GET /commission-payout-batches/{batch} */
    public function show(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        $batch->load(['items.policy:id,policy_no,application_no,product_id,main_premium,compulsory_premium', 'items.policy.product:id,product_type_id,type,category,sub_category,sub_category_2', 'items.policy.product.productType:id,code,kind', 'items.agent:id,agent_code,first_name,last_name', 'adjustments', 'agentRows']);
        // Per-agent payment state keyed by agent id (0 = no-agent bucket).
        $payByAgent = $batch->agentRows->keyBy(fn ($ar) => $ar->agent_id ?? 0);

        // Group items by agent for the detail grid.
        $byAgent = [];
        foreach ($batch->items as $item) {
            $key = $item->agent_id ?? 0;
            if (! isset($byAgent[$key])) {
                $byAgent[$key] = [
                    'agentId' => $item->agent_id ? (string) $item->agent_id : null,
                    'agentCode' => $item->agent_code,
                    // Frozen payee_name snapshot (captured at create) so a later
                    // agent rename/kind-change never rewrites this batch's shown
                    // name; live agent only for legacy items without the snapshot.
                    'agentName' => $item->payee_name
                        ?: trim(($item->agent->first_name ?? '').' '.($item->agent->last_name ?? '')),
                    'vatType' => $item->vat_type,
                    'itemCount' => 0,
                    'commission' => 0.0,
                    // Which PDF documents this agent actually has lines for, so
                    // the UI shows only the relevant button (a direct batch has
                    // no referral lines → the "PDF แนะนำ" button would 404).
                    'hasDirect' => false,
                    'hasReferral' => false,
                    'items' => [],
                ];
            }
            // An endorsement (สลักหลัง) rides with the agent's OWN sale, so it
            // belongs on the direct (ขายเอง) doc when it's the seller's own
            // endorsement (source == beneficiary) and on the referral (แนะนำ) doc
            // only when it's an upline's endorsement (source != beneficiary).
            // Classifying it into BOTH showed a bogus "PDF แนะนำ" button on a
            // pure-direct batch (own base + own endorsement, no referral lines).
            $ownEndorsement = $item->source_agent_id === null
                || (int) $item->source_agent_id === (int) $item->agent_id;
            if ($item->line_type === 'base'
                || ($item->line_type === 'endorsement' && $ownEndorsement)) {
                $byAgent[$key]['hasDirect'] = true;
            }
            if (in_array($item->line_type, ['override', 'referral'], true)
                || ($item->line_type === 'endorsement' && ! $ownEndorsement)) {
                $byAgent[$key]['hasReferral'] = true;
            }
            $byAgent[$key]['itemCount']++;
            $byAgent[$key]['commission'] += $item->total();
            $byAgent[$key]['items'][] = [
                'id' => (string) $item->id,
                'policyId' => (string) $item->policy_id,
                'policyNo' => $item->policy->policy_no ?? null,
                'applicationNo' => $item->policy->application_no ?? null,
                'policyType' => $item->policy ? PolicyTypeLabel::classify($item->policy) : null,
                'policyTypeLabel' => $item->policy ? PolicyTypeLabel::label($item->policy) : null,
                'amount' => round($item->total(), 2),
                'source' => $item->amount_source,
                'status' => $item->item_status,
            ];
        }

        // Apply adjustments (deducts) per agent for the display net.
        $adjByAgent = [];
        foreach ($batch->adjustments as $adj) {
            // Bonus adds to the payout; every other adjustment type is a deduction.
            $signed = $adj->type === CommissionPayoutAdjustment::TYPE_BONUS
                ? -1 * (float) $adj->amount
                : (float) $adj->amount;
            $adjByAgent[$adj->agent_id ?? 0] = ($adjByAgent[$adj->agent_id ?? 0] ?? 0) + $signed;
        }
        $agents = [];
        foreach ($byAgent as $key => $a) {
            // Merge in the per-agent payment-tracking row (bank, paid state, ref).
            $pr = $payByAgent->get($key);
            // Deduction shown in the "หักคอมที่เก็บ" column = the FROZEN agent-row
            // deduct_amount (kept-at-source + สลักหลังลดเบี้ย clawbacks + manual
            // deductions), the same total the net_transfer and the statement PDF
            // use. The manual-adjustment-only sum ($adjByAgent) missed the
            // referral endorsement clawbacks, so the column read 0 while the PDF
            // showed the deduction. Fall back to $adjByAgent for a legacy row that
            // predates the frozen column.
            $deduct = $pr !== null ? round((float) $pr->deduct_amount, 2) : round((float) ($adjByAgent[$key] ?? 0), 2);
            $a['commission'] = round($a['commission'], 2);
            $a['deduct'] = $deduct;
            $a['net'] = round($a['commission'] - $deduct, 2);
            $a['bankAccountNo'] = $pr?->bank_account_no;
            $a['bankAccountName'] = $pr?->bank_account_name;
            $a['whtAmount'] = $pr ? round((float) $pr->wht_amount, 2) : 0.0;
            $a['vatAmount'] = $pr ? round((float) $pr->vat_amount, 2) : 0.0;
            $a['netTransfer'] = $pr ? round((float) $pr->net_transfer, 2) : $a['net'];
            $a['vatExpectedNet'] = $pr?->vat_expected_net !== null ? round((float) $pr->vat_expected_net, 2) : null;
            // VAT is computed but NOT yet included in netTransfer (pending
            // accounting sign-off) — the UI flags this so no one trusts the
            // transfer figure for VAT agents.
            $a['vatDiscrepancy'] = $a['vatAmount'] > 0;
            $a['needsInfo'] = (bool) ($pr?->needs_info ?? false);
            $a['needsInfoReason'] = $pr?->needs_info_reason;
            $a['paid'] = (bool) ($pr?->paid ?? false);
            $a['paidAt'] = $pr?->paid_at?->toIso8601String();
            $a['paymentReference'] = $pr?->payment_reference;
            $a['reversed'] = (bool) ($pr?->reversed ?? false);
            $a['pdfGeneratedAt'] = $pr?->pdf_generated_at?->toIso8601String();
            $agents[] = $a;
        }

        return response()->json([
            'data' => array_merge($this->batchRow($batch), [
                'agents' => $agents,
                'adjustments' => $batch->adjustments->map(fn ($a): array => [
                    'id' => (string) $a->id,
                    'agentId' => $a->agent_id ? (string) $a->agent_id : null,
                    'agentCode' => $a->agent_code,
                    'type' => $a->type,
                    'typeLabel' => CommissionPayoutAdjustment::TYPE_LABELS[$a->type] ?? $a->type,
                    'kind' => $a->type === CommissionPayoutAdjustment::TYPE_BONUS ? 'bonus' : 'deduction',
                    'amount' => round((float) $a->amount, 2),
                    'reason' => $a->reason,
                    'createdAt' => $a->created_at?->toIso8601String(),
                ]),
            ]),
        ]);
    }

    /**
     * POST /commission-payout-batches
     * Create a DRAFT batch spanning many agents — the monthly bulk run. Pass
     * `agentIds` to build for a hand-picked selection (30–50 agents), or omit it
     * to include every eligible agent in the range (select-all). Dates are
     * optional; when omitted the batch covers all unpaid eligible commission.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fromDate' => ['nullable', 'date'],
            'toDate' => ['nullable', 'date', 'after_or_equal:fromDate'],
            'agentIds' => ['nullable', 'array'],
            'agentIds.*' => ['integer'],
            'periodLabel' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:1000'],
            'kind' => ['nullable', 'in:direct,referral'],
        ]);

        try {
            $batch = $this->service->createBatch(
                $this->tenantId($request),
                $data['fromDate'] ?? null,
                $data['toDate'] ?? null,
                $request->user()?->id,
                $data['note'] ?? null,
                null,
                $data['agentIds'] ?? null,
                $data['periodLabel'] ?? null,
                $data['kind'] ?? 'direct',
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)], 201);
    }

    /** PATCH /commission-payout-batches/{batch} — rename the round (period label). */
    public function rename(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        $data = $request->validate([
            'periodLabel' => ['required', 'string', 'max:64'],
        ]);
        $batch = $this->service->updatePeriodLabel($batch, trim($data['periodLabel']));

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/adjustments */
    public function addAdjustment(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        $data = $request->validate([
            'agentId' => ['nullable', 'integer'],
            'agentCode' => ['nullable', 'string', 'max:32'],
            'amount' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'],
            'type' => ['nullable', 'in:special_deduct,bonus,correction'],
        ]);

        try {
            $adj = $this->service->addAdjustment(
                $batch, $data['agentId'] ?? null, $data['agentCode'] ?? null,
                (float) $data['amount'], $data['reason'], $request->user()?->id,
                $data['type'] ?? 'special_deduct',
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['id' => (string) $adj->id]], 201);
    }

    /** POST /commission-payout-batches/{batch}/mark-paid */
    public function markPaid(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        $data = $request->validate([
            'paymentDate' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $batch = $this->service->markPaid($batch, $data['paymentDate'], $data['reference'] ?? null, $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/approve */
    public function approve(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        try {
            $batch = $this->service->approveBatch($batch, $request->user()?->id, (bool) $request->user()?->can('payouts.self_approve'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/unapprove */
    public function unapprove(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        try {
            $batch = $this->service->unapproveBatch($batch, $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/cancel */
    public function cancel(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        try {
            $batch = $this->service->cancelBatch($batch, $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/agents/{agent}/mark-paid — pay one agent. */
    public function markAgentPaid(Request $request, CommissionPayoutBatch $batch, int $agent): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        $data = $request->validate([
            'paymentDate' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:128'],
        ]);
        try {
            $batch = $this->service->markAgentPaid(
                $batch, $agent, $data['paymentDate'], $data['reference'] ?? null, $request->user()?->id,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/reverse — void a wrong payment. */
    public function reverse(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        try {
            $batch = $this->service->reverseBatch($batch, $data['reason'], $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/agents/{agent}/reverse — void one agent. */
    public function reverseAgent(Request $request, CommissionPayoutBatch $batch, int $agent): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        try {
            $batch = $this->service->reverseAgent($batch, $agent, $data['reason'], $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/reissue — re-pay after reversal. */
    public function reissue(Request $request, CommissionPayoutBatch $batch): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        try {
            $new = $this->service->reissueBatch($batch, $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($new)], 201);
    }

    /** POST /commission-payout-batches/{batch}/items/{item}/exclude|include */
    public function setItemExcluded(Request $request, CommissionPayoutBatch $batch, int $item, bool $excluded): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        try {
            $batch = $this->service->setItemExcluded($batch, $item, $excluded, $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** POST /commission-payout-batches/{batch}/agents/{agentId}/exclude|include —
     *  drop (or restore) a whole agent's items from the batch in one action. */
    public function setAgentExcluded(Request $request, CommissionPayoutBatch $batch, int $agentId, bool $excluded): JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        try {
            $batch = $this->service->setAgentExcluded($batch, $agentId, $excluded, $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchRow($batch)]);
    }

    /** GET /commission-payout-batches/{batch}/agents/{code}/pdf — one agent. */
    public function agentPdf(Request $request, CommissionPayoutBatch $batch, string $code, ?string $doc = null): Response
    {
        $this->authorizeTenant($request, $batch);
        // ค่าแนะนำ / ค่าตำแหน่ง (referral) ใช้แบบฟอร์มเฉพาะ (Excel-matching) —
        // คนละ data shape + blade กับใบ direct (ขายเอง). ถ้า $doc ไม่ใช่ referral
        // ก็ให้ buildAgentPdfData อนุมานเหมือนเดิม (direct=ขายเอง).
        $data = $doc === 'referral'
            ? $this->service->buildReferralPdfData($batch, null, $code)
            : $this->service->buildAgentPdfData($batch, null, $code, $doc);
        if ($data === null) {
            $label = $doc === 'referral' ? 'ค่าคอมแนะนำ/บริหาร' : ($doc === 'direct' ? 'ค่าคอมขายเอง' : 'รายการ');
            abort(422, "ตัวแทนรายนี้ไม่มี{$label}ใน batch นี้");
        }

        // direct/null → ใบจ่ายสวย (pdf.commission-payout). referral → แบบฟอร์ม
        // ค่าแนะนำ/ค่าตำแหน่ง (pdf.commission-payout-referral), 3 แบบตาม vatType.
        $pdf = $this->renderAgentPdf($data, $data['doc'] ?? $doc);
        $filename = $this->docs->statementFilename($batch, $data);

        return $this->docs->respond($request, $pdf, $filename);
    }

    /** Own-sale (direct) commission PDF only. */
    public function agentPdfDirect(Request $request, CommissionPayoutBatch $batch, string $code): Response
    {
        return $this->agentPdf($request, $batch, $code, 'direct');
    }

    /** Referral + position commission PDF only. */
    public function agentPdfReferral(Request $request, CommissionPayoutBatch $batch, string $code): Response
    {
        return $this->agentPdf($request, $batch, $code, 'referral');
    }

    /** GET /commission-payout-batches/{batch}/payees/{payee}/certificate — 50-ทวิ WHT certificate. */
    public function certificate(Request $request, CommissionPayoutBatch $batch, CommissionPayoutPayee $payee): Response|JsonResponse
    {
        $this->authorizeTenant($request, $batch);
        abort_unless((int) $payee->batch_id === (int) $batch->id, 404);
        abort_if($payee->cert_no === null, 404, 'ยังไม่ได้ออกเลขหนังสือรับรอง (ต้องจ่าย batch ก่อน)');

        return $this->docs->respond($request, $this->docs->certificate($payee), $this->docs->certificateFilename($payee));
    }

    /** GET /commission-payout-batches/{batch}/bank.csv — net-transfer import file (one row per payee). */
    public function bankCsv(Request $request, CommissionPayoutBatch $batch): StreamedResponse
    {
        $this->authorizeTenant($request, $batch);
        $payees = $batch->payees()->orderBy('agent_code')->get();

        $headers = ['รหัสตัวแทน', 'ชื่อบัญชี', 'ธนาคาร', 'เลขบัญชี', 'ยอดโอนสุทธิ'];
        $filename = "BankTransfer-{$batch->id}.csv";

        return response()->streamDownload(function () use ($headers, $payees): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel/Thai
            fputcsv($out, $headers);
            foreach ($payees as $p) {
                fputcsv($out, [
                    $p->agent_code,
                    $p->bank_account_name,
                    $p->bank_name,
                    $p->bank_account_no,
                    number_format((float) $p->net_amount, 2, '.', ''),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * GET /commission-payout-batches/wht-report?month=YYYY-MM&form=pnd3|pnd53[&format=csv]
     * Monthly withholding-tax filing report sourced from paid payees — one row
     * per payee of the requested form, plus totals (count + Σ wht). A standalone
     * route (not {batch}-scoped) so finance can pull the whole month at once.
     */
    public function whtReport(Request $request): JsonResponse|StreamedResponse
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'form' => ['required', 'in:pnd3,pnd53'],
            'format' => ['nullable', 'in:csv'],
        ]);
        $start = CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01', 'Asia/Bangkok')->startOfMonth();
        $end = $start->endOfMonth();

        $payees = CommissionPayoutPayee::query()
            ->join('commission_payout_batches as b', 'b.id', '=', 'commission_payout_payees.batch_id')
            ->where('commission_payout_payees.tenant_id', $this->tenantId($request))
            ->where('commission_payout_payees.wht_form', $data['form'])
            ->where('b.status', CommissionPayoutBatch::STATUS_PAID)
            ->whereDate('b.payment_date', '>=', $start->toDateString())
            ->whereDate('b.payment_date', '<=', $end->toDateString())
            ->orderBy('commission_payout_payees.cert_no')
            ->select('commission_payout_payees.*')
            ->get();

        $rows = $payees->map(fn (CommissionPayoutPayee $p): array => [
            'certNo' => $p->certificateLabel(),
            'agentCode' => $p->agent_code,
            'payeeName' => $p->payee_name,
            'taxId' => $p->payee_tax_id,
            'amount' => (float) $p->taxable_amount,
            'wht' => (float) $p->wht_amount,
            'certDate' => $p->cert_date?->toDateString(),
        ])->values();

        $totals = [
            'count' => $rows->count(),
            'amount' => round((float) $payees->sum('taxable_amount'), 2),
            'wht' => round((float) $payees->sum('wht_amount'), 2),
        ];

        if (($data['format'] ?? null) === 'csv') {
            $label = CommissionPayoutPayee::FORM_LABELS[$data['form']] ?? $data['form'];
            $filename = "WHT-{$label}-{$data['month']}.csv";

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['เลขที่หนังสือ', 'รหัสตัวแทน', 'ชื่อผู้ถูกหักภาษี', 'เลขผู้เสียภาษี', 'ยอดก่อนหัก', 'ภาษีหัก ณ ที่จ่าย', 'วันที่']);
                foreach ($rows as $r) {
                    fputcsv($out, [$r['certNo'], $r['agentCode'], $r['payeeName'], $r['taxId'], number_format($r['amount'], 2, '.', ''), number_format($r['wht'], 2, '.', ''), $r['certDate']]);
                }
                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json(['data' => ['form' => $data['form'], 'month' => $data['month'], 'rows' => $rows, 'totals' => $totals]]);
    }

    /** POST /commission-payout-batches/{batch}/generate-pdfs — ZIP of all (or selected) agents. */
    public function generatePdfs(Request $request, CommissionPayoutBatch $batch): Response
    {
        $this->authorizeTenant($request, $batch);
        $payload = $request->validate([
            'agentCodes' => ['nullable', 'array'],
            'agentCodes.*' => ['string'],
        ]);
        ini_set('memory_limit', '512M');

        // Distinct agent codes in the batch (optionally filtered to a selection).
        $codes = $batch->items()
            ->when(! empty($payload['agentCodes']), fn ($q) => $q->whereIn('agent_code', $payload['agentCodes']))
            ->whereNotNull('agent_code')
            ->distinct()
            ->pluck('agent_code');

        if ($codes->isEmpty()) {
            return response()->json(['message' => 'ไม่พบตัวแทนใน batch'], 422);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'cpay_').'.zip';
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $used = [];
        foreach ($codes as $code) {
            // Emit BOTH documents per agent code with an EXPLICIT $doc (never
            // relying on kind inference): a single-kind agent yields exactly one
            // file (the other $doc returns null → skipped), while a dual-role
            // agent — seller base AND upline override/referral in the same batch
            // — gets both its direct and referral documents instead of only the
            // inferred one. The per-doc filename tag keeps the two distinct.
            $seenRowSig = [];
            foreach (['direct', 'referral'] as $doc) {
                $data = $doc === 'referral'
                    ? $this->service->buildReferralPdfData($batch, null, $code)
                    : $this->service->buildAgentPdfData($batch, null, $code, $doc);
                if ($data === null) {
                    continue;
                }
                // endorsement (สลักหลัง) rides in BOTH doc kinds' line-type sets,
                // so an endorsement-ONLY agent (no base, no override/referral)
                // returns the SAME rows for both $doc passes. Emit that document
                // once — otherwise the ZIP would hold two identical PDFs and the
                // agent could read one payment as two.
                $sig = md5((string) json_encode($data['rows'] ?? []));
                if (isset($seenRowSig[$sig])) {
                    continue;
                }
                $seenRowSig[$sig] = true;

                $name = $this->pdfFilename($batch, $data);
                // Guard against duplicate names within the archive.
                if (isset($used[$name])) {
                    $name = preg_replace('/\.pdf$/', '', $name).'_'.(++$used[$name]).'.pdf';
                } else {
                    $used[$name] = 1;
                }
                $zip->addFromString($name, $this->renderAgentPdf($data, $doc)->output());
            }
        }
        $zip->close();

        $zipName = "CommissionPayout-{$batch->from_date?->format('Ymd')}-{$batch->to_date?->format('Ymd')}.zip";

        return response()->download($tmp, $zipName)->deleteFileAfterSend(true);
    }

    /** GET /commission-payout-batches/{batch}/export.csv — reconciliation export (§6.1). */
    public function exportCsv(Request $request, CommissionPayoutBatch $batch): StreamedResponse
    {
        $this->authorizeTenant($request, $batch);
        $rows = $this->service->exportRows($batch);

        $headers = [
            'ใบคำขอ', 'เลขกรมธรรม์', 'วันแจ้งงาน', 'รหัสตัวแทน', 'ชื่อตัวแทน', 'VAT_TYPE',
            'ลูกค้า', 'เบี้ยฐาน', 'ค่าคอมหลัก', 'ค่าคอมไรเดอร์', 'รวมค่าคอม',
            'ที่มายอด', 'สถานะรายการ', 'วันที่จ่าย', 'อ้างอิงการจ่าย',
        ];
        $filename = "CommissionPayout-{$batch->from_date?->format('Ymd')}-{$batch->to_date?->format('Ymd')}.csv";

        return response()->streamDownload(function () use ($headers, $rows): void {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM so Excel renders Thai correctly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            foreach ($rows as $r) {
                fputcsv($out, array_values($r));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function renderAgentPdf(array $data, ?string $doc = null)
    {
        // Brand logo + LINE QR embedded as data URIs (dompdf has enable_remote=false).
        $logoData = null;
        $logoPath = public_path('brand/logo.png');
        if (is_file($logoPath)) {
            $logoData = 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath));
        }
        $qrData = null;
        $qrPath = public_path('brand/line-qr.png');
        if (is_file($qrPath)) {
            $qrData = 'data:image/png;base64,'.base64_encode((string) file_get_contents($qrPath));
        }

        $view = ($data['doc'] ?? $doc) === 'referral'
            ? 'pdf.commission-payout-referral'
            : 'pdf.commission-payout';

        return Pdf::loadView($view, [
            'vatType' => $data['vatType'],
            'agent' => $data['agent'],
            'rows' => $data['rows'],
            'columnTotals' => $data['columnTotals'],
            'summary' => $data['summary'],
            'batch' => $data['batch'],
            'doc' => $doc ?? ($data['doc'] ?? null),
            'logoData' => $logoData,
            'qrData' => $qrData,
            'generatedAt' => now()->format('Y-m-d H:i'),
        ])->setPaper('a4', 'landscape');
    }

    /** Filename per spec §5.1: <code>_<name>_<mmyyyy><vattag>.pdf, sanitised. */
    private function pdfFilename(CommissionPayoutBatch $batch, array $data): string
    {
        $mmyyyy = $batch->to_date?->format('mY') ?? now()->format('mY');
        $tag = $this->service->vatTag($data['vatType']);
        $name = trim(($data['agent']['name'] ?? '') ?: ($data['agent']['code'] ?? 'agent'));
        $code = $data['agent']['code'] ?? 'agent';
        // Document-kind tag so a dual-role agent's two files (direct + referral)
        // in the same ZIP are distinguishable rather than colliding to a bare
        // numeric suffix. Empty when unknown (keeps single-kind names unchanged
        // only if $data['doc'] is absent; buildAgentPdfData always sets it).
        $docTag = match ($data['doc'] ?? null) {
            'direct' => '_ขายเอง',
            'referral' => '_แนะนำ',
            default => '',
        };
        // The agent code leads the filename and is unique per tenant, so two
        // different agents can never collide even if the display name is
        // truncated (codes are <=16 chars, well within the 120-char cap). The
        // ZIP path additionally dedups identical strings within one archive.
        $raw = "{$code}_{$name}_{$mmyyyy}{$tag}{$docTag}";
        // Strip filesystem-unsafe chars (spec §5.1 File Name Safety):
        // \ / : * ? " < > | plus control chars → underscore.
        $unsafe = ['\\', '/', ':', '*', '?', '"', '<', '>', '|', "\n", "\r", "\t"];
        $safe = str_replace($unsafe, '_', $raw);
        $safe = Str::limit($safe, 120, '');

        return $safe.'.pdf';
    }

    private function batchRow(CommissionPayoutBatch $b): array
    {
        return [
            'id' => (string) $b->id,
            'referenceCode' => $b->reference_code,
            'fromDate' => $b->from_date?->toDateString(),
            'toDate' => $b->to_date?->toDateString(),
            'periodLabel' => $b->period_label,
            'status' => $b->status,
            'totalAgents' => (int) $b->total_agents,
            'totalItems' => (int) $b->total_items,
            'totalAmount' => round((float) $b->total_amount, 2),
            'paymentDate' => $b->payment_date?->toDateString(),
            'paymentReference' => $b->payment_reference,
            'note' => $b->note,
            'approvedAt' => $b->approved_at?->toIso8601String(),
            'paidAt' => $b->paid_at?->toIso8601String(),
            'reversedAt' => $b->reversed_at?->toIso8601String(),
            'reversalReason' => $b->reversal_reason,
            'reissuedFromBatchId' => $b->reissued_from_batch_id ? (string) $b->reissued_from_batch_id : null,
            'createdAt' => $b->created_at?->toIso8601String(),
        ];
    }

    private function authorizeTenant(Request $request, CommissionPayoutBatch $batch): void
    {
        abort_unless((int) $batch->tenant_id === $this->tenantId($request), 404);
    }
}
