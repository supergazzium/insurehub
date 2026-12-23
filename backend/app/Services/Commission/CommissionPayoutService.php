<?php

declare(strict_types=1);

namespace App\Services\Commission;

use App\Models\Agent;
use App\Models\AuditEntry;
use App\Models\CommissionLedger;
use App\Models\CommissionPayoutAdjustment;
use App\Models\CommissionPayoutBatch;
use App\Models\CommissionPayoutBatchAgent;
use App\Models\CommissionPayoutBatchItem;
use App\Models\CommissionPayoutPayee;
use App\Models\Policy;
use App\Models\PolicyRebate;
use App\Support\PayoutTax;
use App\Support\SqlDialect;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Agent commission payout batches (DEV Spec ชุดที่ 2). Builds a payout run from
 * the eligible policies in a วันแจ้งงาน range, snapshots the agent-commission
 * amounts (source of truth), and marks the batch paid in one transaction —
 * reflecting the paid state into policy_rebates.agent_rebate_status /
 * agent_receive_date (the legacy Rebate_Status_AG / Rebate_Rec_Date_AG fields).
 */
class CommissionPayoutService
{
    /** Statuses that count a policy as "approved" for payout eligibility.
     *  'approved' = underwriting-approved (อนุมัติแล้ว), payable like issued/active. */
    private const APPROVED_STATUSES = ['active', 'issued', 'approved'];

    // Bug 8a — statuses VISIBLE on the payout page. Approved ones can be
    // payable; pre-approval ones (draft/quotation/submitted) are shown only as
    // "waiting — รออนุมัติกรมธรรม์" so their commission isn't invisible, but
    // they can never become payable until approved. 'draft' MUST be here: a
    // draft with a recorded payment accrues commission ledgers, and if it were
    // omitted the whole case vanished from the page (not even in "รอเงื่อนไข").
    private const PRE_APPROVAL_STATUSES = ['draft', 'quotation', 'submitted'];

    private const VISIBLE_STATUSES = ['active', 'issued', 'approved', 'draft', 'quotation', 'submitted'];

    /** Value written to policy_rebates.agent_rebate_status when a batch is paid. */
    public const PAID_STATUS = 'paid';

    /** Withholding-tax rate applied to agent commission (หัก ณ ที่จ่าย 3%). */
    public const WHT_RATE = 0.03;

    /**
     * Full payee money breakdown for one beneficiary. `$gross` is the sum of the
     * agent's commission lines (the FULL entitlement). `$deduction` is commission
     * the agent already kept at source (จ่ายหักคอม) or a clawback/correction.
     *
     * WHT (3%) is computed on the GROSS commission — NOT on (gross − deduction).
     * When the agent keeps their commission at source, the company must still
     * remit the 3% WHT on the whole commission, so the agent may only keep the
     * NET (gross × 97%). The deduction is therefore subtracted AFTER tax, from
     * the net transfer:
     *
     *   taxable = include: gross/1.07 · else: gross
     *   vat     = include: gross − taxable · exclude: taxable × 7% · none: 0
     *   total   = include: gross · exclude: taxable + vat · none: taxable
     *   wht     = taxable × wht_rate            (on the gross — bug fix)
     *   net     = total − wht − deduction       (deduction removed after tax)
     *
     * Net can legitimately be 0 (or negative on a clawback) when the agent kept
     * their whole net entitlement at source — that is the correct reconciliation,
     * not an error.
     *
     * @return array{taxable: float, vat: float, total: float, wht: float, net: float}
     */
    public static function payeeAmounts(float $gross, float $deduction, string $vatType, float $whtRate = self::WHT_RATE): array
    {
        $gross = round($gross, 2);
        if ($vatType === '3') {              // VAT Include — VAT carved out of gross
            $taxable = round($gross / 1.07, 2);
            $vat = round($gross - $taxable, 2);
            $total = $gross;
        } elseif ($vatType === '2') {        // VAT Exclude — VAT added on top
            $taxable = $gross;
            $vat = round($gross * 0.07, 2);
            $total = round($gross + $vat, 2);
        } else {                             // non-VAT
            $taxable = $gross;
            $vat = 0.0;
            $total = $gross;
        }
        $wht = round($taxable * $whtRate, 2);
        // Deduction (commission kept at source / clawback) comes off AFTER tax —
        // the WHT above is on the full gross, so the kept portion is still taxed.
        $net = round($total - $wht - round($deduction, 2), 2);

        return ['taxable' => $taxable, 'vat' => $vat, 'total' => $total, 'wht' => $wht, 'net' => $net];
    }

    /**
     * Eligible-item query, shared by preview() and createBatch() so the
     * snapshot always matches what was previewed. Returns a query builder over
     * policies joined to the amount sources; caller selects/aggregates.
     *
     * Eligibility (mapped from the Access VBA filter):
     *  - has a writing agent
     *  - created_at (วันแจ้งงาน) within [from, to] Bangkok, half-open on the end
     *  - not cancelled
     *  - status approved (active/issued)
     *  - agent commission not already paid (no paid rebate row)
     *  - not already sitting in a non-cancelled batch
     *
     * DIVERGENCE FROM THE ACCESS SPEC (documented decision, M3 audit):
     * The legacy VBA also gated on `Freelook_Status = TRUE` and
     * `Payment_InsComp_Status NOT IN ('2','5')`. Both are intentionally OMITTED
     * here:
     *   - Freelook only applies to life products; gating on it would wrongly
     *     exclude every non-life payout. The web model tracks freelook per-life
     *     policy (freelook_end_date) for the follow-up list, not as a payout gate.
     *   - There is no clean web equivalent of Payment_InsComp_Status; the
     *     insurer-payment state now lives in the separate receivables module.
     * If finance requires either gate, add it here per product-type — do not
     * re-introduce a blanket freelook check.
     */
    private function eligibleQuery(int $tenantId, ?string $from = null, ?string $to = null, ?int $agentId = null)
    {
        $q = DB::table('policies as p')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('policy_rebates as r', 'r.policy_id', '=', 'p.id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.writing_agent_id')
            ->where('p.status', '!=', 'cancelled');

        if ($from !== null) {
            $q->where('p.created_at', '>=', CarbonImmutable::parse($from, 'Asia/Bangkok')->startOfDay());
        }
        if ($to !== null) {
            $q->where('p.created_at', '<', CarbonImmutable::parse($to, 'Asia/Bangkok')->addDay()->startOfDay());
        }
        if ($agentId !== null) {
            $q->where('p.writing_agent_id', $agentId);
        }

        return $q
            ->whereIn('p.status', self::VISIBLE_STATUSES)
            // Not already paid on the agent leg. TWO signals mean "paid":
            //   1. agent_rebate_status = 'paid' — set by THIS system's payout.
            //   2. agent_receive_date IS NOT NULL — the LEGACY system already
            //      paid the agent (migrated Rebate_Rec_Date_AG). The migrated
            //      book carries NUMERIC legacy statuses ('1','3','5','11',…),
            //      none of which equals 'paid', so without the receive-date
            //      guard the entire historical book (~4,865 policies, all
            //      policy-sourced with no ledger) resurfaced as payable and
            //      "สร้างรอบจ่ายทั้งหมด" would re-pay commission the old system
            //      already settled. A policy is payable only when the agent has
            //      NOT yet received it.
            ->whereNull('r.agent_receive_date')
            ->where(function ($w): void {
                $w->whereNull('r.agent_rebate_status')
                    ->orWhere('r.agent_rebate_status', '')
                    ->orWhere('r.agent_rebate_status', '!=', self::PAID_STATUS);
            })
            // Not already in a LIVE batch. CANCELLED and REVERSED batches are
            // not live — their items are pending again (a reversal voids the
            // payment and frees the policies), so they must NOT block
            // eligibility, otherwise re-issuing a corrected batch after a
            // reversal would find nothing.
            ->whereNotExists(function ($q) use ($tenantId): void {
                $q->select(DB::raw(1))
                    ->from('commission_payout_batch_items as bi')
                    ->join('commission_payout_batches as b', 'b.id', '=', 'bi.batch_id')
                    ->whereColumn('bi.policy_id', 'p.id')
                    ->where('bi.tenant_id', $tenantId)
                    // An EXCLUDED item no longer holds the policy — excluding it
                    // (per-item or whole-agent) returns the record to payable.
                    ->where('bi.item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)
                    ->whereNotIn('b.status', [
                        CommissionPayoutBatch::STATUS_CANCELLED,
                        CommissionPayoutBatch::STATUS_REVERSED,
                    ]);
            });
    }

    /**
     * Policies currently held by a LIVE, not-yet-paid batch (DRAFT / GENERATED /
     * APPROVED). eligibleQuery excludes them so they can't be double-paid, but
     * they must be SHOWN rather than silently vanish (BUG-3/4). Returns
     * per-beneficiary rows the outstanding/detail views fold into "waiting".
     *
     * @return Collection<int, object>
     */
    private function heldInBatch(int $tenantId, ?int $agentId = null)
    {
        return DB::table('commission_payout_batch_items as bi')
            ->join('commission_payout_batches as b', 'b.id', '=', 'bi.batch_id')
            ->join('policies as p', 'p.id', '=', 'bi.policy_id')
            ->where('bi.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereNotIn('b.status', [
                CommissionPayoutBatch::STATUS_CANCELLED,
                CommissionPayoutBatch::STATUS_REVERSED,
                CommissionPayoutBatch::STATUS_PAID,  // PAID = settled, not "waiting"
            ])
            ->where('bi.item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)
            ->when($agentId !== null, fn ($q) => $q->where('bi.agent_id', $agentId))
            ->leftJoin('agents as a', 'a.id', '=', 'bi.agent_id')
            ->select([
                'bi.agent_id', 'bi.policy_id', 'p.policy_no', 'p.application_no',
                'bi.snapshot_agent_commission as amount', 'b.reference_code',
                'p.created_at as policy_created_at',
                'a.agent_code', 'a.vat_type', 'a.has_vat', 'a.vat_mode',
                DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
            ])
            ->get();
    }

    /**
     * Canonical VAT type for payout math + PDF template: '1' none, '2' exclude
     * (add VAT on top), '3' include (VAT inside). Prefers the current agent
     * fields has_vat + vat_mode; falls back to the legacy numeric vat_type.
     *
     * @param  object  $agent  row/model exposing has_vat, vat_mode, vat_type
     */
    private function resolveVatType(object $agent): string
    {
        $hasVat = (bool) ($agent->has_vat ?? false);
        if ($hasVat) {
            $mode = (string) ($agent->vat_mode ?? '');

            return $mode === 'include' ? '3' : '2'; // default VAT agents to exclude
        }
        // Not flagged has_vat — honor a legacy numeric vat_type if present.
        $legacy = (string) ($agent->vat_type ?? '');
        if (in_array($legacy, ['1', '2', '3'], true)) {
            return $legacy;
        }

        return '1';
    }

    // ── 3-stage ledger-driven payout (calc_version 2) ───────────────────────
    // The v2 path consumes the CommissionLedger rows MgmCommissionEngine already
    // accrues (DIRECT_COMMISSION / MANAGEMENT_DIFFERENTIAL / REFERRAL_FEE) rather
    // than re-deriving from policies.comm_hub_to_agent_amount. Grouping is by
    // BENEFICIARY (so uplines get paid), one batch item per ledger line.
    //
    // DECISION (confirmed): the seller's DIRECT_COMMISSION stays on the existing
    // per-policy path — its ledger is NOT stamped payout_batch_id and is not
    // "consumed" here. The batch only ADDS the previously-unpaid upline override
    // + referral. A `base` item is still snapshotted for the statement, but it
    // carries no ledger linkage (ledger_id set, payout_batch_id left NULL).

    public const CALC_VERSION = 2;

    /** payout_type → batch-item line_type. */
    private const LINE_TYPE = [
        CommissionLedger::TYPE_DIRECT_COMMISSION => 'base',
        CommissionLedger::TYPE_MANAGEMENT_DIFFERENTIAL => 'override',
        CommissionLedger::TYPE_REFERRAL_FEE => 'referral',
        CommissionLedger::TYPE_ENDORSEMENT_COMMISSION => 'endorsement',
    ];

    /** Ledger line types that the batch actually consumes (stamps + settles).
     *  DIRECT is excluded — it pays via the per-policy path. */
    private const CONSUMED_TYPES = [
        CommissionLedger::TYPE_MANAGEMENT_DIFFERENTIAL,
        CommissionLedger::TYPE_REFERRAL_FEE,
    ];

    /**
     * Unpaid payable ledger lines for a tenant, partitioned ready/waiting by the
     * PayoutEligibility gate. Each line is one CommissionLedger row not yet in a
     * live batch.
     *
     * @return array{ready: list<array<string,mixed>>, waiting: list<array<string,mixed>>}
     */
    public function collectLines(int $tenantId, ?string $from = null, ?string $to = null, ?int $agentId = null): array
    {
        $q = CommissionLedger::query()
            ->join('policies as p', 'p.id', '=', 'commission_ledgers.policy_id')
            ->join('agents as a', 'a.id', '=', 'commission_ledgers.beneficiary_agent_id')
            // Link each endorsement commission to the สลักหลัง payment that
            // generated it, so a NOT-yet-collected/refunded endorsement is held
            // out of the payout (see the pp.settled_at gate below).
            ->leftJoin('policy_payments as pp', 'pp.id', '=', 'commission_ledgers.policy_payment_id')
            ->where('commission_ledgers.tenant_id', $tenantId)
            ->where('commission_ledgers.status', CommissionLedger::STATUS_UNSETTLED)
            ->whereNull('commission_ledgers.payout_batch_id')
            ->whereIn('commission_ledgers.payout_type', CommissionLedger::PAYABLE_TYPES)
            ->whereNull('p.deleted_at')
            ->where('p.status', '!=', 'cancelled')
            // Endorsement commission is payable ONLY after the สลักหลัง money
            // actually moved — the operator recorded the collection/refund
            // (pp.settled_at set, not voided). Until then it stays off the payout
            // list. Non-endorsement rows have no such payment gate.
            ->where(function ($w): void {
                $w->where('commission_ledgers.payout_type', '!=', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
                    ->orWhere(function ($e): void {
                        $e->whereNotNull('pp.settled_at')->whereNull('pp.voided_at');
                    });
            })
            // As-of cutoff on the policy's วันแจ้งงาน (created_at): a payout run
            // pays every eligible commission for policies booked up to <to>.
            // `from` is only the batch-label lower bound, NOT a selection gate —
            // an already-earned, still-unpaid slice must survive a narrow or
            // forward window (test "the rest survives a date filter").
            ->when($to !== null, fn ($qq) => $qq->where('p.created_at', '<', CarbonImmutable::parse($to, 'Asia/Bangkok')->addDay()->startOfDay()))
            ->when($agentId !== null, fn ($qq) => $qq->where('commission_ledgers.beneficiary_agent_id', $agentId))
            ->select([
                'commission_ledgers.id as ledger_id',
                'commission_ledgers.policy_id',
                'commission_ledgers.payout_type',
                'commission_ledgers.beneficiary_agent_id',
                'commission_ledgers.source_agent_id',
                'commission_ledgers.amount',
                // Bug 6 — the ACTUAL base the ledger amount was computed on
                // (endorsement delta / net premium), so base × rate == amount
                // on the payout line instead of always showing the full annual.
                'commission_ledgers.base_premium as ledger_base_premium',
                'commission_ledgers.rate_applied as ledger_rate_applied',
                // For an endorsement line, the สลักหลัง payment's gross (net +
                // อากร of the delta) so the PDF can show เบี้ยทั้งหมด > เบี้ยสุทธิ.
                'pp.amount as endorsement_gross',
                'p.policy_no', 'p.application_no', 'p.created_at as policy_created_at', 'p.status as policy_status',
                'p.net_premium', 'p.main_premium', 'p.annual_premium', 'p.total_premium_paid', 'p.discount_amount', 'p.credit_card_fee',
                'a.agent_code', 'a.has_vat', 'a.vat_mode', 'a.vat_type', 'a.kind as agent_kind',
                DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
            ])
            ->get();

        $policyIds = $q->pluck('policy_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $gates = $policyIds === [] ? [] : app(PayoutEligibility::class)->evaluate($tenantId, $policyIds);

        // Cumulative amount already snapshotted per ledger by live (not
        // cancelled/reversed) batches — the floor for the next increment so an
        // installment policy is only ever paid the newly-earned slice.
        $ledgerIds = $q->pluck('ledger_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $paidByLedger = $ledgerIds === [] ? collect() : CommissionPayoutBatchItem::query()
            ->join('commission_payout_batches as b', 'b.id', '=', 'commission_payout_batch_items.batch_id')
            ->whereIn('commission_payout_batch_items.ledger_id', $ledgerIds)
            ->whereNotIn('b.status', [CommissionPayoutBatch::STATUS_CANCELLED, CommissionPayoutBatch::STATUS_REVERSED])
            ->where('commission_payout_batch_items.item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)
            ->groupBy('commission_payout_batch_items.ledger_id')
            ->selectRaw('commission_payout_batch_items.ledger_id, SUM(commission_payout_batch_items.snapshot_agent_commission) as paid')
            ->pluck('paid', 'commission_payout_batch_items.ledger_id');

        $ready = [];
        $waiting = [];
        foreach ($q as $r) {
            $gate = $gates[(int) $r->policy_id] ?? null;
            $hasOverride = ($gate['override'] ?? null) !== null;
            $gateReasons = $hasOverride ? [] : ($gate['gates'] ?? []);
            // A pre-approval policy (draft / quotation / submitted) is never
            // payable even on the ledger (upline) path — mirror collectPolicyLines
            // so an upline's override/referral on an unapproved sale is shown as
            // "waiting — รออนุมัติกรมธรรม์", not paid out early. An explicit
            // payout override still bypasses (it clears gateReasons above).
            $pendingApproval = ! $hasOverride
                && in_array($r->policy_status ?? '', self::PRE_APPROVAL_STATUSES, true);
            // Hard gates (freelook / insurer) block the WHOLE line regardless of ratio.
            $hardBlocked = $gateReasons !== [] || $pendingApproval;

            [$num, $den] = $gate['ratio'] ?? [1, 1];
            $ratioLabel = $gate['ratioLabel'] ?? null;

            // The engine already pro-rated by accruing ONE ledger row per
            // payment, so the ledger amount IS the earned slice — never re-apply
            // the ratio to it. $alreadyPaid only matters if a prior batch for the
            // same ledger was cancelled/reversed (then this re-pays the gap).
            $full = round((float) $r->amount, 2);
            $alreadyPaid = round((float) ($paidByLedger[(int) $r->ledger_id] ?? 0), 2);
            $payableNow = round($full - $alreadyPaid, 2);

            $line = [
                'ledgerId' => (int) $r->ledger_id,
                'policyId' => (int) $r->policy_id,
                'policyNo' => $r->policy_no,
                'applicationNo' => $r->application_no,
                'payoutType' => $r->payout_type,
                'lineType' => self::LINE_TYPE[$r->payout_type] ?? 'base',
                'beneficiaryAgentId' => (int) $r->beneficiary_agent_id,
                'sourceAgentId' => $r->source_agent_id !== null ? (int) $r->source_agent_id : null,
                'agentCode' => $r->agent_code,
                'agentName' => $r->agent_name,
                'fullAmount' => $full,
                'alreadyPaid' => $alreadyPaid,
                'amount' => $payableNow,
                // Bug 6 — base the ledger amount was actually computed on.
                'baseUsed' => round((float) ($r->ledger_base_premium ?? 0), 2),
                'ratio' => [$num, $den],
                'ratioLabel' => $ratioLabel,
                'vatType' => $this->resolveVatType($r),
                'agentKind' => $r->agent_kind,
                'policyCreatedAt' => $r->policy_created_at,
                'override' => $gate['override'] ?? null,
                'reasons' => $gateReasons,
                'raw' => $r,
            ];

            // A negative สลักหลัง commission (ลดเบี้ย) is a clawback. For a TEAM
            // endorsement (upline, source != beneficiary) it is surfaced via
            // pendingDeductions on the referral tab — drop it from lines here.
            // For an OWN endorsement (source == beneficiary) it stays as a
            // NEGATIVE line in the direct bucket so the direct total nets the
            // clawback directly (the positive +delta is already a line; dropping
            // the negative to a separate deduction double-counted it — the +delta
            // inflated the total while the −delta was subtracted again).
            if ($r->payout_type === CommissionLedger::TYPE_ENDORSEMENT_COMMISSION && $full < 0) {
                $isOwn = $r->source_agent_id !== null && (int) $r->source_agent_id === (int) $r->beneficiary_agent_id;
                if (! $isOwn) {
                    continue;
                }
                // own negative endorsement: keep as a line (negative amount).
            }

            // Ready when NOT hard-blocked AND there is a payable increment this
            // round. A settled OWN negative endorsement (ลดเบี้ย clawback) is a
            // negative "ready" amount — it reduces the agent's direct payout
            // within the lines (not a positive to collect, but it must net in,
            // not sit in waiting). Everything else (freelook, customer-unpaid,
            // future installments) is waiting.
            $isOwnNegEndo = $r->payout_type === CommissionLedger::TYPE_ENDORSEMENT_COMMISSION
                && $full < 0
                && $r->source_agent_id !== null && (int) $r->source_agent_id === (int) $r->beneficiary_agent_id;
            if (! $hardBlocked && ($payableNow > 0 || $isOwnNegEndo)) {
                $ready[] = $line;
            } else {
                $pendingReason = $pendingApproval
                    ? [['code' => 'pending_approval', 'label' => 'รออนุมัติกรมธรรม์ (ยังไม่ออกเล่ม)']]
                    : [];
                $line['reasons'] = array_merge(
                    $pendingReason,
                    $gateReasons,
                    (! $hasOverride && ($gate['customerReason'] ?? null)) ? [$gate['customerReason']] : [],
                );
                $waiting[] = $line;
            }
        }

        return ['ready' => $ready, 'waiting' => $waiting];
    }

    /**
     * POLICY-source line producer — the Option B replacement for collectLines().
     *
     * collectLines() reads commission_ledgers, which were intentionally never
     * seeded for the migrated book, so the payout page saw ฿13k of the real
     * ~฿4.19M. This produces the SAME line contract (same keys as collectLines,
     * so byAgent/agentDetail/createBatch consume it unchanged) but sourced from
     * the policy/receivables data that preview() already uses: rows() +
     * PayoutEligibility gates + resolveAmount().
     *
     * Commission is paid ONCE per policy (confirmed business rule): the line
     * amount is the full main+rider hub→agent commission; there is no
     * ledger/installment slicing. A paid policy drops out because markPaid()
     * sets policy_rebates.agent_rebate_status='paid' and eligibleQuery()
     * excludes it. ledgerId is null on every policy-sourced line.
     *
     * @return array{ready: list<array<string,mixed>>, waiting: list<array<string,mixed>>}
     */
    public function collectPolicyLines(int $tenantId, ?string $from = null, ?string $to = null, ?int $agentId = null): array
    {
        $rows = $this->rows($tenantId, $from, $to, $agentId);
        $policyIds = $rows->pluck('policy_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $gates = $policyIds === [] ? [] : app(PayoutEligibility::class)->evaluate($tenantId, $policyIds);

        $ready = [];
        $waiting = [];
        foreach ($rows as $r) {
            $amt = $this->resolveAmount($r);
            $commission = round($amt['main'] + $amt['rider'], 2);

            $gate = $gates[(int) $r->policy_id] ?? null;
            $hasOverride = ($gate['override'] ?? null) !== null;
            $gateReasons = $hasOverride ? [] : ($gate['gates'] ?? []);
            $customerReason = $hasOverride ? null : ($gate['customerReason'] ?? null);
            // Bug 8a — a pre-approval policy (quotation/submitted) is VISIBLE but
            // never payable: force it to waiting with a รออนุมัติ reason instead
            // of letting the status filter drop it off the page entirely.
            $pendingApproval = in_array($r->policy_status ?? '', self::PRE_APPROVAL_STATUSES, true);
            // Blocked when pre-approval OR a hard gate (freelook/insurer) fires
            // OR the customer hasn't paid enough yet (customerReason). Mirrors
            // partitionPayable's gateBlocked — not payable until approved + paid.
            $blocked = $pendingApproval || $gateReasons !== [] || $customerReason !== null;
            [$num, $den] = $gate['ratio'] ?? [1, 1];

            $line = [
                'ledgerId' => null,                       // policy-sourced — no ledger row
                'policyId' => (int) $r->policy_id,
                'policyNo' => $r->policy_no,
                'applicationNo' => $r->application_no,
                'payoutType' => CommissionLedger::TYPE_DIRECT_COMMISSION,
                'lineType' => 'base',
                'beneficiaryAgentId' => (int) $r->agent_id,
                'sourceAgentId' => null,
                'agentCode' => $r->agent_code,
                'agentName' => $r->agent_name,
                'fullAmount' => $commission,
                'alreadyPaid' => 0.0,
                'amount' => $commission,
                // Bug 6 — the base the direct commission is on (the policy's
                // main premium). base × rate == amount on the payout line.
                'baseUsed' => round((float) ($amt['base'] ?? ($r->main_premium ?? 0)), 2),
                // Bug 1 — which engine the amount came from: 'ledger' (per-payment,
                // installment-correct) when a ledger row exists, else the policy
                // value. Carried so the detail item can label it honestly.
                'amountSource' => ($amt['source'] ?? '') === 'ledger' ? 'ledger' : 'policy',
                'riderCommission' => round($amt['rider'], 2),   // free win: detail view renders this
                'ratio' => [$num, $den],
                'ratioLabel' => $gate['ratioLabel'] ?? null,
                'vatType' => $this->resolveVatType($r),
                'agentKind' => null,
                'policyCreatedAt' => $r->policy_created_at,
                'override' => $gate['override'] ?? null,
                'reasons' => $gateReasons,
                'raw' => $r,
            ];

            // Ready = not gated AND commission > 0. Gated (hard or customer-not-
            // -paid-yet) or ฿0-rate rows go to waiting with their reason
            // (฿0-rate is a data error, flagged distinctly).
            if (! $blocked && $commission > 0) {
                $ready[] = $line;
            } else {
                // Bug 8b — assign ONE primary reason per waiting line (by
                // precedence) so the per-reason counts PARTITION the waiting
                // lines and sum exactly to the header total. (Previously a line
                // could carry 2+ reasons, double-counting it in the breakdown.)
                $primary = null;
                if ($pendingApproval) {
                    $primary = ['code' => 'pending_approval', 'label' => 'รออนุมัติกรมธรรม์ (ยังไม่ออกเล่ม)'];
                } elseif ($gateReasons !== []) {
                    $primary = $gateReasons[0];
                } elseif ($customerReason) {
                    $primary = $customerReason;
                } elseif ($commission <= 0) {
                    $primary = ['code' => 'no_rate', 'label' => 'ยังไม่ตั้งอัตราค่าคอม (ค่าคอม ฿0)'];
                }
                $line['reasons'] = $primary !== null ? [$primary] : [];
                $waiting[] = $line;
            }
        }

        return ['ready' => $ready, 'waiting' => $waiting];
    }

    /** Line kinds the payout page can pay separately. */
    public const KIND_DIRECT = 'direct';

    public const KIND_REFERRAL = 'referral';

    /** referral = upline override + referral fee; direct = own-sale base. */
    private const KIND_LINE_TYPES = [
        // สลักหลัง commission is ledger-sourced (like referral/override), so it
        // flows through the referral kind's ledger path, not the direct
        // policy-sourced path. Grouped with referral so it has a home in the UI.
        self::KIND_REFERRAL => ['override', 'referral', 'endorsement'],
    ];

    /**
     * Dispatch to the right line producer for a payout kind, so byAgent /
     * agentDetail / createBatch share one switch:
     *   - 'direct'   → collectPolicyLines() (policy-sourced own-sale base commission)
     *   - 'referral' → collectLines() (ledger-sourced upline override + referral),
     *                  filtered to the referral/override line types.
     * Both producers return the SAME {ready, waiting} line contract.
     *
     * @return array{ready: list<array<string,mixed>>, waiting: list<array<string,mixed>>}
     */
    private function collectForKind(int $tenantId, ?string $from, ?string $to, string $kind, ?int $agentId = null): array
    {
        if ($kind === self::KIND_REFERRAL) {
            $lines = $this->collectLines($tenantId, $from, $to, $agentId);
            $wanted = self::KIND_LINE_TYPES[self::KIND_REFERRAL];
            // 'endorsement' belongs to the referral kind ONLY for an upline
            // (beneficiary ≠ the sale's seller). A seller's own สลักหลัง
            // commission is their own-sale earning and shows under 'direct'
            // below — otherwise the selling agent can't find it on the page they
            // expect (ค่าคอมขายเอง).
            $keep = fn (array $l) => in_array($l['lineType'] ?? 'base', $wanted, true)
                && (($l['lineType'] ?? '') !== 'endorsement' || ! $this->isOwnEndorsement($l));

            return [
                'ready' => array_values(array_filter($lines['ready'], $keep)),
                'waiting' => array_values(array_filter($lines['waiting'], $keep)),
            ];
        }

        // Direct: own-sale base commission from the policy source, PLUS the
        // seller's own สลักหลัง commission (ledger-sourced) so it lands in
        // ค่าคอมขายเอง next to the base it adjusts.
        $policy = $this->collectPolicyLines($tenantId, $from, $to, $agentId);
        $ledger = $this->collectLines($tenantId, $from, $to, $agentId);
        $own = fn (array $l) => ($l['lineType'] ?? '') === 'endorsement' && $this->isOwnEndorsement($l);

        return [
            'ready' => array_merge($policy['ready'], array_values(array_filter($ledger['ready'], $own))),
            'waiting' => array_merge($policy['waiting'], array_values(array_filter($ledger['waiting'], $own))),
        ];
    }

    /** True when an endorsement line is the SELLER's own (beneficiary == source),
     *  i.e. the commission on a สลักหลัง of a policy this agent sold. */
    private function isOwnEndorsement(array $line): bool
    {
        $benef = $line['beneficiaryAgentId'] ?? null;
        $source = $line['sourceAgentId'] ?? null;

        return $benef !== null && $source !== null && (int) $benef === (int) $source;
    }

    /**
     * Resolve one policy's frozen agent-commission amount + its source.
     * Precedence: actual rebate → calculated rebate → policy comm column.
     *
     * @return array{main: float, rider: float, base: float, source: string}
     */
    private function resolveAmount(object $row): array
    {
        $rider = (float) ($row->rider_com_ag ?? 0);
        $base = (float) ($row->main_premium ?? 0);

        // Bug 1a/1b/1c (hybrid ledger-as-source-of-truth): when the policy has
        // per-payment ledger rows, THAT is the authoritative seller commission —
        // installment-pro-rated and at the flat base rate. The rider is still
        // added from policy_riders (ledger's DIRECT sum is the main leg only).
        // Only policies with no ledger row (migrated book) fall through to the
        // policy-stored value below, so nothing vanishes.
        if (($row->ledger_direct_amount ?? null) !== null) {
            // Bug 6 — base = the premium the ledger direct amount was computed on
            // (Σ paid installment premium), not the full policy main_premium.
            $ledgerBase = (float) ($row->ledger_direct_base ?? 0);

            return ['main' => (float) $row->ledger_direct_amount, 'rider' => $rider, 'base' => $ledgerBase > 0 ? $ledgerBase : $base, 'source' => 'ledger'];
        }

        if (($row->actual_agent_amount ?? null) !== null && (float) $row->actual_agent_amount > 0) {
            return ['main' => (float) $row->actual_agent_amount, 'rider' => 0.0, 'base' => $base, 'source' => 'rebate_actual'];
        }
        if (($row->calculated_agent_amount ?? null) !== null && (float) $row->calculated_agent_amount > 0) {
            return ['main' => (float) $row->calculated_agent_amount, 'rider' => 0.0, 'base' => $base, 'source' => 'rebate_calculated'];
        }
        if (($row->comm_hub_to_agent_amount ?? null) !== null && (float) $row->comm_hub_to_agent_amount > 0) {
            return ['main' => (float) $row->comm_hub_to_agent_amount, 'rider' => $rider, 'base' => $base, 'source' => 'policy_comm'];
        }

        return ['main' => 0.0, 'rider' => $rider, 'base' => $base, 'source' => 'none'];
    }

    /**
     * Build the full frozen snapshot for one policy row — the extra columns the
     * formal per-agent statement (reference PDF) needs beyond the base amounts.
     * WHT is 3% of the item's total commission (locked decision); the
     * payoff/discount column maps to policies.discount_amount and the card fee
     * to policies.credit_card_fee.
     *
     * @param  array{main: float, rider: float, base: float, source: string}  $amt
     * @return array<string, mixed>
     */
    private function snapshotColumns(object $row, array $amt, string $lineType = 'base'): array
    {
        $itemCommission = $amt['main'] + $amt['rider'];
        // The PDF shows the เบี้ย and % the commission was computed ON. For a
        // ledger-sourced line (endorsement / override / referral) that base is
        // the ledger's own base_premium (e.g. an endorsement DELTA of 12,000),
        // NOT the full policy main_premium (120,000) — and its rate is the
        // ledger's rate_applied, not commission ÷ policy premium. Using the
        // policy premium here printed the whole-policy เบี้ย on every สลักหลัง
        // row and back-solved a wrong % (so an A4 PDF summed 480,000 for a
        // 120,000 policy). Only the policy-sourced base (direct) line uses
        // main_premium.
        $isLedgerLine = $lineType !== 'base';
        $note = null;
        if ($isLedgerLine) {
            // เบี้ยสุทธิ = the ledger's own base (the net delta/premium the rate
            // applied to). เบี้ยทั้งหมด = the gross — for a สลักหลัง it's the
            // endorsement payment's gross (net + อากร of the delta), so เบี้ยสุทธิ
            // < เบี้ยทั้งหมด on the row; falls back to net when no gross is linked.
            $net = (float) ($row->ledger_base_premium ?? 0);
            $gross = $row->endorsement_gross !== null ? (float) $row->endorsement_gross : $net;
            // Keep the sign consistent with net (a ลดเบี้ย clawback has net < 0 and
            // a −gross); never let a fallback flip net > total for a negative row.
            $total = abs($gross) >= abs($net) ? $gross : $net;
            $mainRate = $row->ledger_rate_applied !== null ? (float) $row->ledger_rate_applied : null;
            // Tag สลักหลัง rows so they can be told apart from the base row of the
            // SAME policy_no (ops request — same number made the rows hard to split).
            if ($lineType === 'endorsement') {
                $note = 'ค่าเบี้ยสลักหลัง';
            }
        } else {
            // เบี้ยประกัน — net = the TRUE net premium (commission base), total =
            // the gross bill (net + VAT + อากร). Using main_premium as "net" was
            // wrong whenever main_premium already baked in VAT/อากร (e.g. net
            // 7446.64 + vat 523.36 + อากร 30 = main 8000): it printed 8000 as the
            // net and back-solved an 11.17% rate instead of the real 12%.
            $net = (float) ($row->net_premium ?? $row->main_premium ?? 0);
            $total = (float) ($row->total_premium_paid ?? $row->main_premium ?? $row->annual_premium ?? 0);
            // policies has no stored agent-commission rate column; derive the main
            // rate from commission ÷ NET premium (fraction) so it matches the
            // business rate (e.g. 893.60 / 7446.64 = 12%). Rider rate comes from
            // the policy_riders subquery.
            $mainRate = ($net > 0 && $amt['main'] > 0) ? round($amt['main'] / $net, 4) : null;
        }

        return [
            'snapshot_net_premium' => round($net, 2),
            'snapshot_total_premium' => round($total, 2),
            'snapshot_main_rate' => $mainRate,
            'snapshot_rider_rate' => $row->rider_rate_ag !== null ? (float) $row->rider_rate_ag : null,
            'snapshot_payoff_discount' => round((float) ($row->discount_amount ?? 0), 2),
            'snapshot_card_fee' => round((float) ($row->credit_card_fee ?? 0), 2),
            'snapshot_wht_rate' => self::WHT_RATE,
            'snapshot_wht_amount' => round($itemCommission * self::WHT_RATE, 2),
            'snapshot_customer_name' => $row->customer_name ? trim((string) $row->customer_name) : null,
            'snapshot_rider_name' => $row->rider_names ? trim((string) $row->rider_names) : null,
            'snapshot_note' => $note,
        ];
    }

    private function rows(int $tenantId, ?string $from = null, ?string $to = null, ?int $agentId = null, ?array $agentIds = null)
    {
        $rows = $this->eligibleQuery($tenantId, $from, $to, $agentId)
            ->when($agentIds !== null && $agentIds !== [], fn ($q) => $q->whereIn('p.writing_agent_id', $agentIds))
            ->select([
                'p.id as policy_id', 'p.policy_no', 'p.application_no', 'p.net_premium', 'p.main_premium', 'p.status as policy_status',
                'p.annual_premium', 'p.total_premium_paid',
                'p.discount_amount', 'p.credit_card_fee',
                'p.created_at as policy_created_at',
                'p.comm_hub_to_agent_amount', 'p.customer_id',
                'p.writing_agent_id as agent_id',
                'a.agent_code', 'a.vat_type', 'a.has_vat', 'a.vat_mode',
                DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
                DB::raw("CONCAT_WS(' ', c.first_name, c.last_name) as customer_name"),
                'r.calculated_agent_amount', 'r.actual_agent_amount', 'r.agent_rebate_status',
            ])
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            // Sort in PHP, not SQL: an ORDER BY on this 4-table join forces a
            // MySQL filesort that spools to /tmp. The result set is bounded
            // (hundreds of rows), so ordering in memory is both cheap and
            // resilient to disk/tmp pressure on the DB host.
            ->get()
            ->sortBy('agent_code')
            ->values();

        // Rider aggregates fetched in ONE grouped query and merged in PHP,
        // instead of three correlated subqueries per policy row. Correlated
        // subqueries force MySQL to materialise + filesort to /tmp per row —
        // slow, and fragile under disk/tmp pressure. This is O(1) queries.
        $policyIds = $rows->pluck('policy_id')->all();
        $riderAgg = [];
        if ($policyIds !== []) {
            $riderAgg = DB::table('policy_riders')
                ->whereIn('policy_id', $policyIds)
                ->whereNull('deleted_at')
                ->groupBy('policy_id')
                ->select([
                    'policy_id',
                    DB::raw('COALESCE(SUM(com_amt_ag), 0) as rider_com_ag'),
                    DB::raw(SqlDialect::groupConcat('name', ', ').' as rider_names'),
                    DB::raw('MAX(com_rate_ag) as rider_rate_ag'),
                ])
                ->get()
                ->keyBy('policy_id');
        }
        // Bug 1a/1b/1c (hybrid ledger-as-source-of-truth): the seller's DIRECT
        // commission comes from the per-payment ledger when it exists — this is
        // the authoritative, installment-pro-rated, flat-base-rate figure. One
        // grouped query; null for policies with no ledger row (the migrated book
        // was intentionally never seeded), where resolveAmount() falls back to
        // the stored policy commission so nothing vanishes.
        $ledgerDirect = [];
        if ($policyIds !== []) {
            $ledgerDirect = DB::table('commission_ledgers')
                ->whereIn('policy_id', $policyIds)
                // DIRECT_COMMISSION ONLY — NOT the own endorsement lines. The
                // seller's own สลักหลัง commission is surfaced as its OWN
                // separate line by collectForKind('direct') (the $own filter),
                // so folding it in here too would double-count it (the base line
                // would carry the endorsement delta AND the endorsement line
                // would appear again). base policy line = DIRECT only.
                ->where('payout_type', CommissionLedger::TYPE_DIRECT_COMMISSION)
                ->where('status', '!=', CommissionLedger::STATUS_REVERSED)
                // own-sale lines only: the seller's own direct (source==beneficiary).
                ->whereColumn('source_agent_id', 'beneficiary_agent_id')
                ->groupBy('policy_id')
                ->select([
                    'policy_id',
                    DB::raw('COUNT(*) as n'),
                    DB::raw('COALESCE(SUM(amount), 0) as direct_amount'),
                    // Bug 6 — the base the ledger direct amount was computed on
                    // (Σ paid installment premium), so base × rate == amount on
                    // the direct line instead of the full policy main_premium.
                    DB::raw('COALESCE(SUM(base_premium), 0) as direct_base'),
                ])
                ->get()
                ->keyBy('policy_id');
        }

        foreach ($rows as $row) {
            $agg = $riderAgg[$row->policy_id] ?? null;
            $row->rider_com_ag = $agg->rider_com_ag ?? 0;
            $row->rider_names = $agg->rider_names ?? null;
            $row->rider_rate_ag = $agg->rider_rate_ag ?? null;

            $led = $ledgerDirect[$row->policy_id] ?? null;
            // null = no ledger row for this policy → resolveAmount falls back to
            // the policy-stored commission. A present row (even summing to 0, e.g.
            // a +X then −X endorsement) IS authoritative.
            $row->ledger_direct_amount = ($led && (int) $led->n > 0) ? (float) $led->direct_amount : null;
            $row->ledger_direct_base = ($led && (int) $led->n > 0) ? (float) $led->direct_base : null;
        }

        return $rows;
    }

    /**
     * Split resolved rows into payable (commission > 0) vs needs-review
     * (commission ≤ 0 — unrated policies whose rate isn't set yet). The latter
     * are DATA ERRORS, not debt, so they must never enter a payout batch or a
     * ฿0 PDF; they're surfaced separately for the fix-up workflow (1C).
     *
     * @return array{payable: Collection, needsReview: Collection}
     */
    private function partitionPayable(Collection $rows, ?int $tenantId = null): array
    {
        // 1E: carrier-received / freelook / customer-paid gates. The tenant
        // toggles (payout_require_*) decide which gates apply; an active
        // PolicyPayoutOverride bypasses them. Gated policies are not paid — they
        // drop to needsReview with the gate reason.
        $gates = [];
        if ($tenantId !== null) {
            $ids = $rows->pluck('policy_id')->map(fn ($v) => (int) $v)->all();
            $gates = $ids === [] ? [] : app(PayoutEligibility::class)->evaluate($tenantId, $ids);
        }

        $payable = [];
        $needsReview = [];
        foreach ($rows as $row) {
            $amt = $this->resolveAmount($row);
            $gate = $gates[(int) $row->policy_id] ?? null;
            $gateBlocked = $gate !== null
                && ($gate['override'] ?? null) === null
                && (! empty($gate['gates']) || ($gate['customerReason'] ?? null) !== null);

            if ($gateBlocked) {
                $reason = $gate['gates'][0]['label'] ?? ($gate['customerReason']['label'] ?? 'ยังไม่พร้อมจ่าย');
                $row->review_reason = $reason;
                $needsReview[] = $row;
            } elseif (round($amt['main'] + $amt['rider'], 2) > 0) {
                $payable[] = $row;
            } else {
                $row->review_reason = 'ยังไม่ตั้งอัตราค่าคอม (ค่าคอม ฿0)';
                $needsReview[] = $row;
            }
        }

        return [
            'payable' => collect($payable),
            'needsReview' => collect($needsReview),
        ];
    }

    /**
     * Preview eligible items grouped by agent — no persistence.
     *
     * @return array{agents: array<int, array<string, mixed>>, totals: array<string, mixed>, warnings: array<int, string>, needsReview: array<int, array<string, mixed>>}
     */
    public function preview(int $tenantId, ?string $from = null, ?string $to = null, ?int $agentId = null): array
    {
        $all = $this->rows($tenantId, $from, $to, $agentId);
        ['payable' => $rows, 'needsReview' => $needsReviewRows] = $this->partitionPayable($all, $tenantId);
        $byAgent = [];
        $warnings = [];
        $grandTotal = 0.0;
        $itemCount = 0;

        foreach ($rows as $row) {
            $amt = $this->resolveAmount($row);
            $total = $amt['main'] + $amt['rider'];
            $key = $row->agent_id ?? 0;
            if (! isset($byAgent[$key])) {
                $byAgent[$key] = [
                    'agentId' => $row->agent_id ? (string) $row->agent_id : null,
                    'agentCode' => $row->agent_code,
                    'agentName' => $row->agent_name,
                    'vatType' => $this->resolveVatType($row),
                    'itemCount' => 0,
                    'amount' => 0.0,
                ];
            }
            $byAgent[$key]['itemCount']++;
            $byAgent[$key]['amount'] += $total;
            $grandTotal += $total;
            $itemCount++;

            if (! $row->agent_code) {
                $warnings[] = "กรมธรรม์ {$row->policy_no} ไม่มีรหัสตัวแทน";
            }
        }

        // ฿0 / unrated rows — data errors to fix, NOT payable debt.
        $needsReview = $needsReviewRows->map(fn ($r) => [
            'policyId' => (string) $r->policy_id,
            'policyNo' => $r->policy_no,
            'agentCode' => $r->agent_code,
            'agentName' => $r->agent_name,
            'reason' => $r->review_reason ?? 'ต้องตรวจสอบ',
        ])->values()->all();

        $agents = array_values($byAgent);

        // Bank presence per agent (decrypted via the model) → a missingBank flag
        // so the UI can group "รอข้อมูล" agents and keep them out of a payout.
        $agentIds = array_values(array_filter(array_map(fn ($a) => $a['agentId'] ? (int) $a['agentId'] : null, $agents)));
        $bank = Agent::query()->whereIn('id', $agentIds)->get(['id', 'bank_account_no'])->keyBy('id');
        foreach ($agents as &$a) {
            $a['amount'] = round($a['amount'], 2);
            $acct = $a['agentId'] ? ($bank[(int) $a['agentId']]?->bank_account_no ?? null) : null;
            $a['missingBank'] = $acct === null || trim((string) $acct) === '';
            if ($a['missingBank'] && $a['amount'] > 0) {
                $warnings[] = "ตัวแทน {$a['agentCode']} ไม่มีเลขบัญชีธนาคาร — ต้องแก้ข้อมูลก่อนจ่าย";
            }
        }
        unset($a);

        return [
            'agents' => $agents,
            'totals' => [
                'totalAgents' => count($agents),
                'totalItems' => $itemCount,
                'totalAmount' => round($grandTotal, 2),
                'needsReviewCount' => count($needsReview),
            ],
            'warnings' => array_values(array_unique($warnings)),
            'needsReview' => $needsReview,
        ];
    }

    /**
     * Agent-centric outstanding list: every agent that has unpaid, eligible
     * commission (optionally within a date range), with their item count and
     * total amount owed. Powers the agent-first payout landing page.
     *
     * @return array{agents: array<int, array<string, mixed>>, totals: array<string, mixed>}
     */
    public function byAgent(int $tenantId, ?string $from = null, ?string $to = null, string $kind = self::KIND_DIRECT): array
    {
        // 'direct' (default) → policy-sourced own-sale commission; 'referral' →
        // ledger-sourced upline override + referral. Same {ready,waiting} shape.
        $lines = $this->collectForKind($tenantId, $from, $to, $kind);
        $ready = $lines['ready'];
        $byAgent = [];
        foreach ($ready as $line) {
            $key = $line['beneficiaryAgentId'];
            if (! isset($byAgent[$key])) {
                $byAgent[$key] = [
                    'agentId' => (string) $key,
                    'agentCode' => $line['agentCode'],
                    'agentName' => $line['agentName'],
                    'vatType' => $line['vatType'],
                    'itemCount' => 0,
                    'amount' => 0.0,
                ];
            }
            $byAgent[$key]['itemCount']++;
            $byAgent[$key]['amount'] = round($byAgent[$key]['amount'] + $line['amount'], 2);
        }
        // Net transfer per beneficiary via payeeAmounts() — for a VAT-add agent
        // (vat_type '2') net = gross*1.07 − WHT, so netAmount must come from the
        // calculator, not `gross − wht` (the old line dropped the VAT).
        //
        // Bug 5 — the LIST must subtract the same pending clawbacks the per-agent
        // detail/payout page does (own-sale endorsement ลดเบี้ย + account
        // deductions for this kind), otherwise the list net (ignoring the
        // clawback) and the agent's own page (applying it) disagree.
        foreach ($byAgent as $key => $a) {
            $deductions = $this->pendingDeductions($tenantId, (int) $key, $kind);
            $deduction = (float) array_sum(array_column($deductions, 'amount'));
            // WHT is on the GROSS commission; the kept-at-source deduction comes
            // off the net transfer AFTER tax (payeeAmounts handles this). Pass
            // (gross, deduction) — NOT (gross − deduction, 0), which skipped WHT
            // on the deducted portion.
            $m = self::payeeAmounts(round($a['amount'], 2), $deduction, $a['vatType']);
            $byAgent[$key]['pendingDeduction'] = round($deduction, 2);
            $byAgent[$key]['netAmount'] = $m['net'];
            $byAgent[$key]['whtAmount'] = $m['wht'];
        }
        $agents = array_values($byAgent);
        usort($agents, fn ($a, $b) => ($b['amount'] <=> $a['amount']));

        // Waiting summary: commission that exists but is gated (freelook / รอรับ
        // ค่าคอมจากบริษัท / ลูกค้ายังไม่ชำระ). Surfaced so the list can explain an
        // otherwise-empty page instead of looking like there is no money at all.
        $waiting = $lines['waiting'];
        $reasonCounts = [];
        // Bug 8b — count ONE reason per waiting line (the first/primary), and
        // bucket a reason-less line under 'other', so Σ reason counts == the
        // waiting header exactly instead of double-counting multi-reason lines.
        foreach ($waiting as $w) {
            $r = ($w['reasons'] ?? [])[0] ?? ['code' => 'other', 'label' => 'รอเงื่อนไขอื่น'];
            $code = $r['code'] ?? 'other';
            if (! isset($reasonCounts[$code])) {
                $reasonCounts[$code] = ['code' => $code, 'label' => $r['label'] ?? $code, 'count' => 0];
            }
            $reasonCounts[$code]['count']++;
        }
        $waitingAmount = round(array_sum(array_map(
            fn ($w) => max(0, (float) ($w['fullAmount'] ?? 0) - (float) ($w['alreadyPaid'] ?? 0)),
            $waiting,
        )), 2);
        $waitingCount = count($waiting);

        // BUG-3/4: policies held by a live DRAFT/APPROVED batch are excluded from
        // eligibleQuery (no double-pay) — surface them as a waiting reason instead
        // of letting them vanish with no explanation. Policy-held is a direct
        // (policy-sourced) concept; referral lines come from ledgers, so skip it there.
        $held = $kind === self::KIND_DIRECT ? $this->heldInBatch($tenantId) : collect();
        if ($held->isNotEmpty()) {
            $reasonCounts['held_in_batch'] = [
                'code' => 'held_in_batch',
                'label' => 'อยู่ในรอบจ่ายที่ยังไม่จ่าย (ร่าง/รออนุมัติ)',
                'count' => $held->count(),
            ];
            $waitingCount += $held->count();
            $waitingAmount = round($waitingAmount + (float) $held->sum('amount'), 2);
        }

        return [
            'agents' => $agents,
            'totals' => [
                'totalAgents' => count($agents),
                'totalItems' => array_sum(array_column($agents, 'itemCount')),
                'totalAmount' => round(array_sum(array_column($agents, 'amount')), 2),
            ],
            'waiting' => [
                'itemCount' => $waitingCount,
                'amount' => $waitingAmount,
                'reasons' => array_values($reasonCounts),
            ],
        ];
    }

    /**
     * One agent's outstanding line items: the eligible policies + per-policy
     * amount that a payout would cover. Powers the agent payout detail view.
     *
     * @return array{agent: array<string,mixed>|null, items: array<int,array<string,mixed>>, totals: array<string,mixed>}
     */
    public function agentDetail(int $tenantId, int $agentId, ?string $from = null, ?string $to = null, string $kind = self::KIND_DIRECT): array
    {
        // 'direct' (default): policy-sourced own-sale commission (full per-policy
        // amount — paid once); 'referral': ledger-sourced upline override +
        // referral. waiting lines are gated (freelook / insurer /
        // customer-not-paid-enough) or a ฿0-rate data error.
        $lines = $this->collectForKind($tenantId, $from, $to, $kind, $agentId);
        $agent = null;
        $items = [];
        $total = 0.0;
        $waiting = [];
        $waitingAmount = 0.0;

        $setAgent = function (array $l) use (&$agent): void {
            if ($agent === null) {
                $agent = [
                    'agentId' => (string) $l['beneficiaryAgentId'],
                    'agentCode' => $l['agentCode'],
                    'agentName' => $l['agentName'],
                    'vatType' => $l['vatType'],
                ];
            }
        };

        foreach ($lines['ready'] as $l) {
            $setAgent($l);
            $total += $l['amount'];
            // Commission is paid once per policy — the ready amount IS the full
            // expected, so there is no not-yet-earned remainder to add to waiting.
            $items[] = [
                'policyId' => $l['policyId'],
                'policyNo' => $l['policyNo'],
                'applicationNo' => $l['applicationNo'],
                'lineType' => $l['lineType'],
                // Bug 6 — show the base the amount was actually computed on
                // (ledger base_premium for override/referral/endorsement lines,
                // policy main premium for direct) so base × rate == amount,
                // instead of always the full policy main_premium.
                'basePremium' => round((float) ($l['baseUsed'] ?? ($l['raw']->main_premium ?? 0)), 2),
                'agentCommission' => $l['amount'],
                'riderCommission' => round((float) ($l['riderCommission'] ?? 0), 2),
                'amount' => $l['amount'],
                'fullAmount' => $l['fullAmount'],
                'ratioLabel' => $l['ratioLabel'],
                // Ledger-sourced lines (own endorsement etc.) carry a ledgerId;
                // label them 'ledger' so the row isn't mislabelled 'policy'.
                'amountSource' => $l['amountSource'] ?? (($l['ledgerId'] ?? null) !== null ? 'ledger' : 'policy'),
                'policyDate' => $l['policyCreatedAt'] ? substr((string) $l['policyCreatedAt'], 0, 10) : null,
            ];
        }

        foreach ($lines['waiting'] as $l) {
            $setAgent($l);
            $remaining = round($l['fullAmount'] - $l['alreadyPaid'], 2);
            $waitingAmount += max(0, $remaining);
            $waiting[] = [
                'policyId' => $l['policyId'],
                'policyNo' => $l['policyNo'],
                'applicationNo' => $l['applicationNo'],
                'lineType' => $l['lineType'],
                'amount' => $remaining,
                'ratioLabel' => $l['ratioLabel'],
                'reasons' => $l['reasons'],
                'policyDate' => $l['policyCreatedAt'] ? substr((string) $l['policyCreatedAt'], 0, 10) : null,
            ];
        }

        // BUG-3/4: show policies held by a live (unpaid) batch for this agent as
        // waiting rows with a reason, instead of them vanishing from the list.
        // Policy-held is a direct concept only — referral comes from ledgers.
        $heldRows = $kind === self::KIND_DIRECT ? $this->heldInBatch($tenantId, $agentId) : collect();
        foreach ($heldRows as $h) {
            $setAgent([
                'beneficiaryAgentId' => (int) $h->agent_id,
                'agentCode' => $h->agent_code,
                'agentName' => $h->agent_name,
                'vatType' => $this->resolveVatType($h),
            ]);
            $amt = round((float) $h->amount, 2);
            $waitingAmount += max(0, $amt);
            $waiting[] = [
                'policyId' => (int) $h->policy_id,
                'policyNo' => $h->policy_no,
                'applicationNo' => $h->application_no,
                'lineType' => 'base',
                'amount' => $amt,
                'ratioLabel' => null,
                'reasons' => [['code' => 'held_in_batch', 'label' => 'อยู่ในรอบจ่าย '.($h->reference_code ?? '').' (ยังไม่จ่าย)']],
                'policyDate' => $h->policy_created_at ? substr((string) $h->policy_created_at, 0, 10) : null,
            ];
        }

        $deductions = $this->pendingDeductions($tenantId, $agentId, $kind);

        return [
            'agent' => $agent,
            'items' => $items,
            'waiting' => $waiting,
            'pendingDeductions' => $deductions,
            'totals' => $this->agentDetailTotals($total, $items, $waiting, $waitingAmount, $deductions, $agent),
        ];
    }

    /**
     * C2 — surface the ACTUAL transfer net (gross − 3% WHT) alongside gross, so
     * the pay button can show "โอน ฿net (ค่าคอม ฿gross − หัก 3% ฿wht)" instead of
     * only the gross the operator will NOT actually transfer. Reuses payeeAmounts
     * (the same vat/wht math the paid batch records) so the preview and the
     * persisted payout agree.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, mixed>  $waiting
     * @param  array<int, array<string, mixed>>  $deductions
     * @param  array<string, mixed>|null  $agent
     * @return array<string, mixed>
     */
    private function agentDetailTotals(float $total, array $items, array $waiting, float $waitingAmount, array $deductions, ?array $agent): array
    {
        $deduction = (float) array_sum(array_column($deductions, 'amount'));
        $vatType = (string) ($agent['vatType'] ?? '1');
        // WHT on the gross; deduction (kept-at-source / clawback) removed after
        // tax — pass (gross, deduction), not (gross − deduction, 0).
        $m = self::payeeAmounts(round($total, 2), $deduction, $vatType);

        return [
            'itemCount' => count($items),
            'totalAmount' => round($total, 2),       // gross commission
            'waitingAmount' => round($waitingAmount, 2),
            'waitingCount' => count($waiting),
            'pendingDeduction' => round($deduction, 2),
            'whtAmount' => $m['wht'],                 // 3% withheld
            'netAmount' => $m['net'],                 // what is actually transferred
        ];
    }

    /**
     * Snapshot the eligible items into a new DRAFT batch.
     *
     * The batch spans many agents (the monthly run pays 30–50 at once). Pass
     * `$agentId` for the single-agent quick-pay path, or `$agentIds` to build a
     * batch for a hand-picked selection; both null = every eligible agent in the
     * range. In addition to the frozen item snapshot, one
     * commission_payout_batch_agents row is created per agent with the per-agent
     * roll-up + bank (decrypted via the Agent model) so the bulk pay + per-agent
     * transfer references work.
     *
     * @param  array<int>|null  $agentIds
     */
    public function createBatch(
        int $tenantId,
        ?string $from,
        ?string $to,
        ?int $userId,
        ?string $note = null,
        ?int $agentId = null,
        ?array $agentIds = null,
        ?string $periodLabel = null,
        string $kind = self::KIND_DIRECT,
    ): CommissionPayoutBatch {
        // Snapshot the READY payable lines for this kind (one batch item per
        // policy/ledger, grouped by beneficiary). 'direct' = policy-sourced
        // own-sale base (ledger_id null, paid-state in policy_rebates); 'referral'
        // = ledger-sourced upline override + referral (ledger_id set + consumed).
        $ready = $this->collectForKind($tenantId, $from, $to, $kind, $agentId);
        $lines = collect($ready['ready']);
        if ($agentIds !== null && $agentIds !== []) {
            $lines = $lines->filter(fn ($l) => in_array($l['beneficiaryAgentId'], $agentIds, true))->values();
        }
        // Drop only EXACTLY ฿0 lines (e.g. zero-amount management differential —
        // data, not debt). Keep NEGATIVE lines: a สลักหลังลดเบี้ย own clawback is a
        // real −amount line that must net against the agent's positive commission
        // in the same batch. The old `amount > 0` filter silently dropped it.
        $lines = $lines->filter(fn ($l) => abs((float) $l['amount']) > 0.005)->values();
        if ($lines->isEmpty() || round((float) $lines->sum('amount'), 2) <= 0) {
            throw new RuntimeException('ไม่พบรายการค่าคอมที่เข้าเงื่อนไขในช่วงวันที่ที่ระบุ');
        }

        // When no explicit range is given, span the batch from the lines' policy
        // dates so the NOT NULL date columns hold.
        if ($from === null || $to === null) {
            $dates = $lines->pluck('policyCreatedAt')->filter()->map(fn ($d) => substr((string) $d, 0, 10))->sort()->values();
            $today = CarbonImmutable::now('Asia/Bangkok')->toDateString();
            $from ??= $dates->first() ?: $today;
            $to ??= $dates->last() ?: $today;
        }
        $periodLabel ??= self::defaultPeriodLabel($to);
        $referenceCode = $this->nextReferenceCode($tenantId, $to);

        return DB::transaction(function () use ($tenantId, $from, $to, $userId, $note, $lines, $periodLabel, $referenceCode, $kind): CommissionPayoutBatch {
            $batch = CommissionPayoutBatch::create([
                'tenant_id' => $tenantId,
                'reference_code' => $referenceCode,
                'from_date' => $from,
                'to_date' => $to,
                'period_label' => $periodLabel,
                'status' => CommissionPayoutBatch::STATUS_DRAFT,
                'calc_version' => self::CALC_VERSION,
                'created_by_user_id' => $userId,
                'note' => $note,
            ]);

            // Snapshot the payee identity (name / kind / tax id) onto each item at
            // CREATE time so a later agent edit (individual→corporate, name change)
            // never retroactively rewrites a batch already in flight. One lookup
            // for every beneficiary on the batch.
            $payeeAgents = Agent::query()
                ->whereIn('id', $lines->pluck('beneficiaryAgentId')->filter()->unique()->all())
                ->get(['id', 'kind', 'first_name', 'last_name', 'juristic_name', 'tax_id', 'id_card'])
                ->keyBy('id');

            $byAgent = [];
            $total = 0.0;
            $consumeLedgerIds = [];
            foreach ($lines as $line) {
                $amount = $line['amount'];
                $vatType = $line['vatType'];
                $itemVat = self::vatFor($amount, $vatType);
                $wht = round($amount * self::WHT_RATE, 2);
                $payeeAgent = $payeeAgents->get((int) $line['beneficiaryAgentId']);
                $payeeIsCorp = ($payeeAgent?->kind ?? 'individual') === 'corporate';

                // Premium / rate / product snapshot columns the PDF renders
                // (เบี้ย, ค่าคอม%, product/rider). snapshotColumns() builds them
                // off the raw policy row; it was previously defined but never
                // called, so these columns stayed 0/null and the PDF showed
                // blank premium/%/product. Merge it in FIRST so the explicit
                // keys below (base premium, commission, WHT) remain authoritative.
                CommissionPayoutBatchItem::create(array_merge(
                    $this->snapshotColumns($line['raw'], [
                        'main' => $amount,
                        'rider' => (float) ($line['riderCommission'] ?? 0),
                    ], $line['lineType'] ?? 'base'),
                    [
                        'batch_id' => $batch->id,
                        'tenant_id' => $tenantId,
                        'policy_id' => $line['policyId'],
                        'line_type' => $line['lineType'],
                        'ledger_id' => $line['ledgerId'],
                        'agent_id' => $line['beneficiaryAgentId'],
                        'source_agent_id' => $line['sourceAgentId'],
                        'agent_code' => $line['agentCode'],
                        'vat_type' => $vatType,
                        'payee_name' => $payeeIsCorp
                            ? $payeeAgent?->juristic_name
                            : trim(($payeeAgent?->first_name ?? '').' '.($payeeAgent?->last_name ?? '')),
                        'payee_kind' => $payeeAgent?->kind ?? 'individual',
                        'payee_tax_id' => $payeeIsCorp ? $payeeAgent?->tax_id : $payeeAgent?->id_card,
                        'vat_amount' => $itemVat,
                        // Bug: the base the commission was computed on — the
                        // ledger's own base for a สลักหลัง/override/referral line
                        // (the delta), the policy premium for a direct line.
                        // `baseUsed` already resolves this per line (ledger_base
                        // for ledger lines, main_premium for direct).
                        'snapshot_base_premium' => round((float) ($line['baseUsed'] ?? $line['raw']->main_premium ?? 0), 2),
                        'snapshot_agent_commission' => $amount,
                        'snapshot_rider_commission' => round((float) ($line['riderCommission'] ?? 0), 2),
                        'snapshot_wht_rate' => self::WHT_RATE,
                        'snapshot_wht_amount' => $wht,
                        'paid_ratio' => ($line['ratio'][1] ?? 0) > 0 ? round($line['ratio'][0] / $line['ratio'][1], 4) : null,
                        'entitlement_amount' => $line['fullAmount'] ?? $amount,
                        'ratio_label' => $line['ratioLabel'] ?? null,
                        'condition_override' => ($line['override'] ?? null) !== null,
                        'amount_source' => 'policy',
                        'item_status' => CommissionPayoutBatchItem::ITEM_PENDING,
                    ],
                ));

                // Only override + referral ledgers are consumed by the batch.
                if (in_array($line['payoutType'], self::CONSUMED_TYPES, true)) {
                    $consumeLedgerIds[] = $line['ledgerId'];
                }

                $key = $line['beneficiaryAgentId'];
                if (! isset($byAgent[$key])) {
                    $byAgent[$key] = [
                        'agent_id' => $key, 'agent_code' => $line['agentCode'], 'agent_name' => $line['agentName'],
                        'vat_type' => $vatType, 'item_count' => 0,
                        'gross_commission' => 0.0, 'wht_amount' => 0.0, 'vat_amount' => 0.0,
                    ];
                }
                $byAgent[$key]['item_count']++;
                $byAgent[$key]['gross_commission'] += $amount;
                $byAgent[$key]['wht_amount'] += $wht;
                $byAgent[$key]['vat_amount'] += $itemVat;
                $total += $amount;
            }

            // Stamp the consumed ledgers into this batch (DIRECT stays untouched).
            if ($consumeLedgerIds !== []) {
                CommissionLedger::whereIn('id', $consumeLedgerIds)->update(['payout_batch_id' => $batch->id]);
            }

            // Per-beneficiary roll-up + bank (encrypted → via model) + Phase-1 guards.
            $agentIdList = array_values(array_filter(array_map(fn ($a) => $a['agent_id'], $byAgent)));
            $bank = Agent::query()->whereIn('id', $agentIdList)
                ->get(['id', 'bank_account_no', 'bank_account_name'])->keyBy('id');

            foreach ($byAgent as $a) {
                $gross = round($a['gross_commission'], 2);
                $wht = round($a['wht_amount'], 2);
                $vat = round($a['vat_amount'], 2);
                // Commission the agent already kept at source (จ่ายหักคอม) / pending
                // clawbacks come off the net transfer AFTER the WHT (which is on the
                // gross). Without this the row showed gross − wht and ignored the
                // deduction, so a "kept their net at source" case showed a positive
                // transfer instead of 0.
                $deduction = round((float) array_sum(array_column(
                    $this->pendingDeductions($tenantId, (int) $a['agent_id'], $kind),
                    'amount',
                )), 2);
                $net = round($gross - $wht - $deduction, 2);        // net_transfer excludes VAT (money-safety 1A)
                $vatExpectedNet = round($gross + $vat - $wht - $deduction, 2);
                $ag = $bank[$a['agent_id']] ?? null;
                $bankNo = $ag?->bank_account_no;
                $needsInfo = $bankNo === null || trim((string) $bankNo) === '';
                CommissionPayoutBatchAgent::create([
                    'batch_id' => $batch->id, 'tenant_id' => $tenantId,
                    'agent_id' => $a['agent_id'], 'agent_code' => $a['agent_code'], 'agent_name' => $a['agent_name'],
                    'vat_type' => $a['vat_type'],
                    'bank_account_no' => $bankNo, 'bank_account_name' => $ag?->bank_account_name,
                    'needs_info' => $needsInfo, 'needs_info_reason' => $needsInfo ? 'ไม่มีเลขบัญชีธนาคาร' : null,
                    'item_count' => $a['item_count'],
                    'gross_commission' => $gross, 'deduct_amount' => $deduction, 'wht_amount' => $wht,
                    'vat_amount' => $vat, 'net_transfer' => $net, 'vat_expected_net' => $vatExpectedNet,
                ]);
            }

            $batch->update([
                'total_agents' => count($byAgent),
                'total_items' => $lines->count(),
                'total_amount' => round($total, 2),
            ]);

            // Materialize deduction ledgers (commission-deducted-at-source /
            // installment-cost the agent already absorbed) into pending batch
            // adjustments for this batch's agents, then settle those ledgers so
            // they are counted exactly once. The adjustments then flow through
            // the same split/attach + payee path as a clawback below.
            $this->materializeDeductionAdjustments($batch, array_keys($byAgent));

            // Attach pending deductions (clawback etc.) for this batch's agents so
            // they reduce the payee's taxable base (golden G19). A deduction can
            // only consume up to the agent's gross in this round — if it exceeds
            // that, attach the capped portion and SPLIT the remainder into a
            // fresh standalone pending row so it carries to a future batch.
            $grossByAgent = [];
            foreach ($byAgent as $k => $a) {
                $grossByAgent[(int) $k] = round((float) $a['gross_commission'], 2);
            }
            $pendingAdj = CommissionPayoutAdjustment::query()
                ->where('tenant_id', $tenantId)
                ->whereNull('batch_id')
                ->where('status', CommissionPayoutAdjustment::STATUS_PENDING)
                ->whereIn('agent_id', array_keys($byAgent))
                ->get();
            foreach ($pendingAdj as $adj) {
                $gross = $grossByAgent[(int) $adj->agent_id] ?? 0.0;
                $amount = round((float) $adj->amount, 2);
                if ($amount > $gross && $gross > 0) {
                    // Keep $gross on the attached row; spin the rest off as pending.
                    $remainder = round($amount - $gross, 2);
                    CommissionPayoutAdjustment::create([
                        'tenant_id' => $adj->tenant_id, 'agent_id' => $adj->agent_id, 'agent_code' => $adj->agent_code,
                        'type' => $adj->type, 'status' => CommissionPayoutAdjustment::STATUS_PENDING,
                        'amount' => $remainder, 'reason' => $adj->reason, 'created_by_user_id' => $adj->created_by_user_id,
                    ]);
                    $adj->update(['batch_id' => $batch->id, 'amount' => $gross, 'status' => CommissionPayoutAdjustment::STATUS_APPLIED]);
                } else {
                    $adj->update(['batch_id' => $batch->id, 'status' => CommissionPayoutAdjustment::STATUS_APPLIED]);
                }
            }

            // P2: materialize payee rows (base/override/referral split + VAT/WHT).
            $this->materializePayees($batch->fresh());

            $this->audit($tenantId, $userId, 'commission_payout.create', "batch:{$batch->id}", [
                'from' => $from, 'to' => $to, 'agents' => count($byAgent),
                'items' => $lines->count(), 'amount' => round($total, 2),
            ]);

            return $batch->fresh();
        });
    }

    /**
     * Materialize one CommissionPayoutPayee per beneficiary from the batch's
     * line-typed items + attached deductions, applying the golden VAT/WHT rule.
     * Idempotent (upsert by batch_id+agent_id) so it can run at create AND
     * re-run at approve to pick up adjustments. P2 of the 3-stage engine.
     */
    public function materializePayees(CommissionPayoutBatch $batch): void
    {
        $items = $batch->items()->where('item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)->get();
        if ($items->isEmpty()) {
            return;
        }
        $agentIds = $items->pluck('agent_id')->filter()->unique()->values()->all();
        $agents = Agent::query()->whereIn('id', $agentIds)
            ->get(['id', 'agent_code', 'first_name', 'last_name', 'kind', 'juristic_name', 'tax_id', 'id_card', 'address', 'has_vat', 'vat_mode', 'vat_type', 'bank_name_text', 'bank_account_no', 'bank_account_name'])
            ->keyBy('id');

        // Deductions per agent: clawback / special_deduct / correction attached to
        // this batch, applied before tax (golden G19).
        $deductByAgent = $batch->adjustments()
            ->whereIn('type', CommissionPayoutAdjustment::DEDUCTION_TYPES)
            ->get()->groupBy('agent_id')->map(fn ($g) => round((float) $g->sum('amount'), 2));

        foreach ($items->groupBy('agent_id') as $agentId => $agentItems) {
            if (! $agentId) {
                continue;
            }
            $agent = $agents->get((int) $agentId);
            $base = 0.0;
            $override = 0.0;
            $referral = 0.0;
            foreach ($agentItems as $it) {
                $amt = (float) $it->snapshot_agent_commission;
                match ($it->line_type) {
                    'referral' => $referral += $amt,
                    'override' => $override += $amt,
                    default => $base += $amt,
                };
            }
            $gross = round($base + $override + $referral, 2);
            $deduction = (float) ($deductByAgent[$agentId] ?? 0);
            $vatType = $agent ? $this->resolveVatType($agent) : '1';
            $m = self::payeeAmounts($gross, $deduction, $vatType);
            $isCorp = ($agent?->kind ?? 'individual') === 'corporate';

            CommissionPayoutPayee::updateOrCreate(
                ['batch_id' => $batch->id, 'agent_id' => (int) $agentId],
                [
                    'tenant_id' => $batch->tenant_id,
                    'agent_code' => $agent?->agent_code,
                    'payee_name' => $isCorp ? $agent?->juristic_name : trim(($agent?->first_name ?? '').' '.($agent?->last_name ?? '')),
                    'payee_kind' => $agent?->kind ?? 'individual',
                    'payee_tax_id' => $isCorp ? $agent?->tax_id : $agent?->id_card,
                    'payee_address' => $agent?->address,
                    'vat_type' => $vatType,
                    'wht_rate' => self::WHT_RATE * 100,   // stored as percent (3.00)
                    'wht_form' => $isCorp ? CommissionPayoutPayee::FORM_PND53 : CommissionPayoutPayee::FORM_PND3,
                    'base_amount' => round($base, 2),
                    'self_mgmt_amount' => 0,
                    'referral_amount' => round($referral, 2),
                    'override_amount' => round($override, 2),
                    'gross_amount' => $gross,
                    'deduction_amount' => $deduction,
                    'taxable_amount' => $m['taxable'],
                    'vat_amount' => $m['vat'],
                    'total_amount' => $m['total'],
                    'wht_amount' => $m['wht'],
                    'net_amount' => $m['net'],
                    'bank_name' => $agent?->bank_name_text,
                    'bank_account_no' => $agent?->bank_account_no,
                    'bank_account_name' => $agent?->bank_account_name,
                ],
            );
        }
    }

    public function addAdjustment(
        CommissionPayoutBatch $batch,
        ?int $agentId,
        ?string $agentCode,
        float $amount,
        string $reason,
        ?int $userId,
        string $type = CommissionPayoutAdjustment::TYPE_SPECIAL_DEDUCT,
    ): CommissionPayoutAdjustment {
        if (! $batch->isEditable()) {
            throw new RuntimeException('ไม่สามารถแก้ไข batch ที่จ่ายแล้วหรือยกเลิกแล้ว');
        }
        if ($amount < 0) {
            throw new RuntimeException('ยอดหักต้องไม่ติดลบ');
        }
        if (! in_array($type, CommissionPayoutAdjustment::TYPES, true)) {
            throw new RuntimeException('ประเภทรายการปรับปรุงไม่ถูกต้อง');
        }
        $adj = CommissionPayoutAdjustment::create([
            'batch_id' => $batch->id,
            'tenant_id' => $batch->tenant_id,
            'agent_id' => $agentId,
            'agent_code' => $agentCode,
            'type' => $type,
            'amount' => $amount,
            'reason' => $reason,
            'created_by_user_id' => $userId,
        ]);
        // Keep the agent's roll-up net in sync (deduct/bonus change the transfer).
        if ($agentId !== null) {
            $this->recomputeAgentRollup($batch, $agentId);
        }
        $this->audit($batch->tenant_id, $userId, 'commission_payout.adjust', "batch:{$batch->id}", [
            'agent' => $agentCode, 'type' => $type, 'amount' => $amount, 'reason' => $reason,
        ]);

        return $adj;
    }

    /**
     * Convert each agent's unsettled deduction ledgers (commission-paid-at-source
     * and installment-agent-cost — amounts stored negative) into pending batch
     * adjustments, then stamp those ledgers into this batch so they are consumed
     * once. The adjustment type is mapped from the ledger type (see
     * CommissionPayoutAdjustment::LEDGER_TYPES).
     *
     * @param  list<int|string>  $agentIds  beneficiary ids in this batch
     */
    private function materializeDeductionAdjustments(CommissionPayoutBatch $batch, array $agentIds): void
    {
        $agentIds = array_values(array_filter(array_map('intval', $agentIds)));
        if ($agentIds === []) {
            return;
        }
        $ledgers = CommissionLedger::query()
            ->where('tenant_id', $batch->tenant_id)
            ->whereIn('beneficiary_agent_id', $agentIds)
            ->whereIn('payout_type', CommissionLedger::DEDUCTION_TYPES)
            ->where('status', CommissionLedger::STATUS_UNSETTLED)
            ->whereNull('payout_batch_id')
            ->get();
        if ($ledgers->isEmpty()) {
            return;
        }

        $codes = Agent::query()->whereIn('id', $agentIds)->pluck('agent_code', 'id');
        foreach ($ledgers as $ledger) {
            $type = CommissionPayoutAdjustment::LEDGER_TYPES[$ledger->payout_type] ?? CommissionPayoutAdjustment::TYPE_SPECIAL_DEDUCT;
            CommissionPayoutAdjustment::create([
                'batch_id' => $batch->id,
                'tenant_id' => $batch->tenant_id,
                'agent_id' => $ledger->beneficiary_agent_id,
                'agent_code' => $codes[$ledger->beneficiary_agent_id] ?? null,
                'type' => $type,
                'status' => CommissionPayoutAdjustment::STATUS_APPLIED,
                'amount' => abs(round((float) $ledger->amount, 2)), // ledger stores it negative
                'reason' => CommissionPayoutAdjustment::TYPE_LABELS[$type] ?? $type,
                'ledger_id' => $ledger->id,
            ]);
        }
        CommissionLedger::whereIn('id', $ledgers->pluck('id'))
            ->update(['payout_batch_id' => $batch->id]);
    }

    /**
     * Pending (not-yet-paid) deductions for one agent — the ส่วนลด that will be
     * netted out of the agent's next payout. Sources:
     *   - unsettled, unbatched deduction LEDGERS (commission-deducted-at-source /
     *     installment-cost the agent already absorbed), amount surfaced positive;
     *   - standalone pending ADJUSTMENT rows (clawback / special_deduct / …).
     *
     * @return list<array{type:string,label:string,amount:float,source:string,reason:?string}>
     */
    public function pendingDeductions(int $tenantId, int $agentId, string $kind = self::KIND_DIRECT): array
    {
        $out = [];
        $isDirect = $kind === self::KIND_DIRECT;

        // Bug 5 — keep own-sales (direct) and team (referral) clawbacks separate.
        // Account-level deductions (DEDUCTION_TYPES ledgers + manual adjustments)
        // apply to the agent's OWN-SALES payout only, never to the team tab, so a
        // team clawback can't reduce own-sales net and vice-versa.
        if ($isDirect) {
            $ledgers = CommissionLedger::query()
                ->where('tenant_id', $tenantId)
                ->where('beneficiary_agent_id', $agentId)
                ->whereIn('payout_type', CommissionLedger::DEDUCTION_TYPES)
                ->where('status', CommissionLedger::STATUS_UNSETTLED)
                ->whereNull('payout_batch_id')
                ->get();
            foreach ($ledgers as $ledger) {
                $type = CommissionPayoutAdjustment::LEDGER_TYPES[$ledger->payout_type] ?? CommissionPayoutAdjustment::TYPE_SPECIAL_DEDUCT;
                $out[] = [
                    'type' => $type,
                    'label' => CommissionPayoutAdjustment::TYPE_LABELS[$type] ?? $type,
                    'amount' => abs(round((float) $ledger->amount, 2)),
                    'source' => 'ledger',
                    'reason' => null,
                ];
            }
        }

        // สลักหลังลดเบี้ย → NEGATIVE endorsement-commission ledger is a clawback:
        // deduct it from the agent's net this round (collectLines keeps only
        // the POSITIVE endorsement lines as payable, so no double-count here).
        $endoDeducts = CommissionLedger::query()
            ->leftJoin('policy_payments as pp', 'pp.id', '=', 'commission_ledgers.policy_payment_id')
            ->where('commission_ledgers.tenant_id', $tenantId)
            ->where('commission_ledgers.beneficiary_agent_id', $agentId)
            ->where('commission_ledgers.payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
            ->where('commission_ledgers.amount', '<', 0)
            ->where('commission_ledgers.status', CommissionLedger::STATUS_UNSETTLED)
            ->whereNull('commission_ledgers.payout_batch_id')
            // Endorsement clawbacks are deductions ONLY on the referral (team)
            // tab, for TEAM clawbacks (source != beneficiary). The DIRECT tab
            // gets NONE here:
            //  - its OWN clawback (source == beneficiary) is already a negative
            //    LINE on the direct tab (collectLines keeps it) — deducting it
            //    again double-subtracted it (the A4 fix), and
            //  - a TEAM clawback belongs to the referral tab, not direct —
            //    deducting it on direct too was the 5b regression (A3 −240 taken
            //    on both tabs).
            // So: referral → team clawbacks; direct → nothing.
            ->whereColumn('commission_ledgers.source_agent_id', '!=', 'commission_ledgers.beneficiary_agent_id')
            ->when($isDirect, fn ($q) => $q->whereRaw('1 = 0'))
            // Same gate as the payable side: a ลดเบี้ย clawback only applies once
            // the refund has actually been paid back (payment settled, not voided).
            ->whereNotNull('pp.settled_at')
            ->whereNull('pp.voided_at')
            ->select('commission_ledgers.*')
            ->get();
        foreach ($endoDeducts as $ledger) {
            $t = CommissionPayoutAdjustment::TYPE_ENDORSEMENT_DEDUCT;
            $out[] = [
                'type' => $t,
                'label' => CommissionPayoutAdjustment::TYPE_LABELS[$t],
                'amount' => abs(round((float) $ledger->amount, 2)),
                'source' => 'ledger',
                'reason' => null,
            ];
        }

        // Manual adjustments are account-level — applied to the OWN-SALES
        // (direct) payout only (bug 5: not double-applied on the team tab).
        if ($isDirect) {
            $adjustments = CommissionPayoutAdjustment::query()
                ->where('tenant_id', $tenantId)
                ->where('agent_id', $agentId)
                ->whereNull('batch_id')
                ->where('status', CommissionPayoutAdjustment::STATUS_PENDING)
                ->whereIn('type', CommissionPayoutAdjustment::DEDUCTION_TYPES)
                ->get();
            foreach ($adjustments as $adj) {
                $out[] = [
                    'type' => $adj->type,
                    'label' => CommissionPayoutAdjustment::TYPE_LABELS[$adj->type] ?? $adj->type,
                    'amount' => round((float) $adj->amount, 2),
                    'source' => 'adjustment',
                    'reason' => $adj->reason,
                ];
            }
        }

        return $out;
    }

    /**
     * Assign sequential 50-ทวิ certificate numbers to every payee in a just-paid
     * batch. Numbers run per tenant+Buddhist-year, row-locked so concurrent
     * batches never collide (mirrors the REC- receipt sequence). Already-numbered
     * payees are left untouched (idempotent on re-pay). Must run inside the
     * markPaid transaction.
     */
    private function assignCertNumbers(CommissionPayoutBatch $batch, string $paymentDate): void
    {
        $payees = $batch->payees()->whereNull('cert_no')->orderBy('id')->get();
        if ($payees->isEmpty()) {
            return;
        }
        $certDate = CarbonImmutable::parse($paymentDate, 'Asia/Bangkok');
        $year = (int) $certDate->year + 543; // Buddhist year (พ.ศ.) — e.g. 2026 → 2569.

        // Row-lock (or create) this tenant+year sequence so the increment is atomic.
        $seqRow = DB::table('tax_cert_sequences')
            ->where('tenant_id', $batch->tenant_id)->where('year', $year)
            ->lockForUpdate()->first();
        if ($seqRow === null) {
            DB::table('tax_cert_sequences')->insert([
                'tenant_id' => $batch->tenant_id, 'year' => $year, 'last_no' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $seqRow = DB::table('tax_cert_sequences')
                ->where('tenant_id', $batch->tenant_id)->where('year', $year)
                ->lockForUpdate()->first();
        }
        $next = (int) $seqRow->last_no;

        foreach ($payees as $payee) {
            $next++;
            $payee->update([
                'cert_book' => $year,
                'cert_no' => $next,
                'cert_date' => $certDate->toDateString(),
            ]);
        }

        DB::table('tax_cert_sequences')
            ->where('tenant_id', $batch->tenant_id)->where('year', $year)
            ->update(['last_no' => $next, 'updated_at' => now()]);
    }

    /**
     * View-model for the 50-ทวิ withholding-tax certificate (pdf.wht-certificate).
     * Pulls the frozen payee figures; the tax id is decrypted by the model cast.
     */
    public function certificateData(CommissionPayoutPayee $payee): array
    {
        $tenant = $payee->batch?->tenant;

        return [
            'batchId' => (int) $payee->batch_id,
            'book' => $payee->cert_book,
            'number' => $payee->cert_no,
            'label' => $payee->certificateLabel(),
            'date' => $payee->cert_date?->format('d/m/Y'),
            'form' => $payee->wht_form,
            'company' => [
                'name' => $tenant?->name ?? '',
                'taxId' => $tenant?->tax_id,
                'address' => $tenant?->address,
            ],
            'payee' => [
                'name' => $payee->payee_name,
                'code' => $payee->agent_code,
                'kind' => $payee->payee_kind,
                'taxId' => $payee->payee_tax_id,
                'address' => $payee->payee_address,
            ],
            'rate' => number_format((float) $payee->wht_rate, 2),
            'paidAmount' => number_format((float) $payee->taxable_amount, 2),
            'whtAmount' => number_format((float) $payee->wht_amount, 2),
            'whtText' => PayoutTax::bahtText((float) $payee->wht_amount),
        ];
    }

    /**
     * Mark the whole batch paid — atomic. Writes the paid marker + date into
     * policy_rebates for every item's policy (updateOrCreate, since the rebate
     * row may not exist yet), flips items + batch to paid, and audits.
     */
    public function markPaid(CommissionPayoutBatch $batch, string $paymentDate, ?string $reference, ?int $userId): CommissionPayoutBatch
    {
        if ($batch->status === CommissionPayoutBatch::STATUS_PAID) {
            throw new RuntimeException('Batch นี้ถูกจ่ายแล้ว');
        }
        if ($batch->status === CommissionPayoutBatch::STATUS_CANCELLED) {
            throw new RuntimeException('Batch นี้ถูกยกเลิกแล้ว');
        }
        if ($batch->status !== CommissionPayoutBatch::STATUS_APPROVED) {
            throw new RuntimeException('ต้องอนุมัติ batch ก่อนจึงจะยืนยันการจ่ายได้');
        }

        // Exclude-on-pay: any item whose policy was CANCELLED after the batch was
        // built must not be paid. Drop those items, release their consumed
        // ledgers, re-materialize payees, send the batch back to DRAFT for
        // re-approval, and abort so a human re-checks before money moves.
        $cancelledPolicyIds = Policy::query()
            ->whereIn('id', $batch->items()->where('item_status', CommissionPayoutBatchItem::ITEM_PENDING)->pluck('policy_id')->unique())
            ->where('status', 'cancelled')
            ->pluck('id')->all();
        if ($cancelledPolicyIds !== []) {
            $excludedCount = DB::transaction(function () use ($batch, $cancelledPolicyIds, $userId): int {
                $drop = $batch->items()
                    ->where('item_status', CommissionPayoutBatchItem::ITEM_PENDING)
                    ->whereIn('policy_id', $cancelledPolicyIds)->get();
                // Release the ledgers these items consumed (override + referral).
                $ledgerIds = $drop->pluck('ledger_id')->filter()->all();
                if ($ledgerIds !== []) {
                    CommissionLedger::whereIn('id', $ledgerIds)->where('payout_batch_id', $batch->id)
                        ->update(['payout_batch_id' => null]);
                }
                $batch->items()->whereIn('id', $drop->pluck('id'))
                    ->update(['item_status' => CommissionPayoutBatchItem::ITEM_EXCLUDED]);
                // Rebuild per-agent roll-ups + payees from the surviving items, and
                // send the batch back to DRAFT so it must be re-approved.
                $batch->update(['status' => CommissionPayoutBatch::STATUS_DRAFT, 'approved_at' => null, 'approved_by_user_id' => null]);
                $batch->agentRows()->pluck('agent_id')->filter()->unique()
                    ->each(fn ($aid) => $this->recomputeAgentRollup($batch, (int) $aid));
                $this->materializePayees($batch);
                $this->audit($batch->tenant_id, $userId, 'commission_payout.excluded_on_pay', "batch:{$batch->id}", [
                    'policies' => array_values($cancelledPolicyIds), 'items' => $drop->count(),
                ]);

                return $drop->count();
            });

            throw new RuntimeException("มี {$excludedCount} รายการจากกรมธรรม์ที่ถูกยกเลิก — นำออกจากรอบแล้ว กรุณาตรวจสอบและอนุมัติใหม่ก่อนจ่าย");
        }

        // 1B hard guard: never transfer to an agent with no bank account.
        $needsInfo = $batch->agentRows()->where('needs_info', true)->where('paid', false)->where('reversed', false)->pluck('agent_code');
        if ($needsInfo->isNotEmpty()) {
            throw new RuntimeException('จ่ายไม่ได้ — มีตัวแทนที่ยังไม่มีเลขบัญชีธนาคาร: '.$needsInfo->implode(', ').' (แก้ข้อมูลหรือนำออกจากรอบก่อน)');
        }

        return DB::transaction(function () use ($batch, $paymentDate, $reference, $userId): CommissionPayoutBatch {
            $items = $batch->items()->where('item_status', CommissionPayoutBatchItem::ITEM_PENDING)->get();

            foreach ($items as $item) {
                // Guard: the policy must not have been paid by another live batch.
                // Double-pay guard. The unit paid at most once is the LEDGER
                // SLICE (v2): one accrued row = one installment's commission. An
                // installment policy legitimately spans several batches via
                // different ledger_ids, so scope by ledger_id when present and
                // fall back to policy_id for legacy (v1) items that have none.
                $dupQuery = CommissionPayoutBatchItem::query()
                    ->where('batch_id', '!=', $batch->id)
                    ->where('item_status', CommissionPayoutBatchItem::ITEM_PAID)
                    ->when(
                        $item->ledger_id !== null,
                        fn ($q) => $q->where('ledger_id', $item->ledger_id),
                        fn ($q) => $q->whereNull('ledger_id')->where('policy_id', $item->policy_id),
                    );
                if ($dupQuery->exists()) {
                    $label = $item->ledger_id !== null ? "รายการค่าคอม (ledger #{$item->ledger_id})" : "กรมธรรม์ #{$item->policy_id}";
                    throw new RuntimeException("{$label} ถูกจ่ายค่าคอมไปแล้วโดย batch อื่น");
                }

                // Capture the pre-payment rebate status so a later reversal can
                // restore the EXACT prior value (legacy status code, '', or null)
                // instead of blindly nulling it. reverseBatch/reverseAgent read
                // item.original_agent_rebate_status; without this snapshot it was
                // always null, so reversing wiped a migrated status code to null.
                // Only set it the first time this item is paid — a re-pay after a
                // reversal must keep the ORIGINAL snapshot, not the interim 'paid'.
                if ($item->original_agent_rebate_status === null) {
                    $priorStatus = PolicyRebate::where('policy_id', $item->policy_id)->value('agent_rebate_status');
                    if ($priorStatus !== null && $priorStatus !== self::PAID_STATUS) {
                        $item->original_agent_rebate_status = $priorStatus;
                    }
                }

                PolicyRebate::updateOrCreate(
                    ['policy_id' => $item->policy_id],
                    [
                        'tenant_id' => $batch->tenant_id,
                        'agent_rebate_status' => self::PAID_STATUS,
                        'agent_receive_date' => $paymentDate,
                    ],
                );

                $item->update([
                    'item_status' => CommissionPayoutBatchItem::ITEM_PAID,
                    'original_agent_rebate_status' => $item->original_agent_rebate_status,
                ]);
            }

            // Mark every not-yet-paid agent row paid (bulk pay). Per-agent
            // references set earlier via markAgentPaid() are preserved; agents
            // with none inherit the batch reference.
            $batch->agentRows()->where('paid', false)->where('reversed', false)->get()
                ->each(function (CommissionPayoutBatchAgent $ar) use ($reference, $userId): void {
                    $ar->update([
                        'paid' => true,
                        'paid_at' => now(),
                        'paid_by_user_id' => $userId,
                        'payment_reference' => $ar->payment_reference ?: $reference,
                    ]);
                });

            // v2: settle the ledger rows this batch consumed (override + referral).
            CommissionLedger::where('payout_batch_id', $batch->id)
                ->where('status', CommissionLedger::STATUS_UNSETTLED)
                ->update(['status' => CommissionLedger::STATUS_SETTLED, 'paid_at' => now()]);

            // v2: stamp sequential 50-ทวิ certificate numbers on this batch's payees.
            $this->assignCertNumbers($batch, $paymentDate);

            $batch->update([
                'status' => CommissionPayoutBatch::STATUS_PAID,
                'paid_by_user_id' => $userId,
                'paid_at' => now(),
                'payment_date' => $paymentDate,
                'payment_reference' => $reference,
            ]);

            $this->audit($batch->tenant_id, $userId, 'commission_payout.mark_paid', "batch:{$batch->id}", [
                'items' => $items->count(), 'payment_date' => $paymentDate, 'reference' => $reference,
            ]);

            return $batch->fresh();
        });
    }

    /**
     * Mark ONE agent in the batch paid, with that agent's own transfer
     * reference — the per-agent bank-transfer flow. Flips only that agent's
     * items + rebate rows. When every non-excluded agent is paid, the batch
     * itself flips to PAID. The batch must be APPROVED first (same gate as the
     * bulk pay).
     */
    public function markAgentPaid(
        CommissionPayoutBatch $batch,
        int $agentId,
        string $paymentDate,
        ?string $reference,
        ?int $userId,
    ): CommissionPayoutBatch {
        if ($batch->status !== CommissionPayoutBatch::STATUS_APPROVED) {
            throw new RuntimeException('ต้องอนุมัติ batch ก่อนจึงจะบันทึกจ่ายรายตัวแทนได้');
        }
        $agentRow = $batch->agentRows()->where('agent_id', $agentId)->first();
        if ($agentRow === null) {
            throw new RuntimeException('ไม่พบตัวแทนนี้ใน batch');
        }
        if ($agentRow->paid) {
            throw new RuntimeException('ตัวแทนนี้ถูกบันทึกจ่ายแล้ว');
        }

        return DB::transaction(function () use ($batch, $agentId, $agentRow, $paymentDate, $reference, $userId): CommissionPayoutBatch {
            $items = $batch->items()
                ->where('agent_id', $agentId)
                ->where('item_status', CommissionPayoutBatchItem::ITEM_PENDING)
                ->get();

            foreach ($items as $item) {
                PolicyRebate::updateOrCreate(
                    ['policy_id' => $item->policy_id],
                    [
                        'tenant_id' => $batch->tenant_id,
                        'agent_rebate_status' => self::PAID_STATUS,
                        'agent_receive_date' => $paymentDate,
                    ],
                );
                $item->update(['item_status' => CommissionPayoutBatchItem::ITEM_PAID]);
            }

            $agentRow->update([
                'paid' => true,
                'paid_at' => now(),
                'paid_by_user_id' => $userId,
                'payment_reference' => $reference,
            ]);

            $this->audit($batch->tenant_id, $userId, 'commission_payout.mark_agent_paid', "batch:{$batch->id}", [
                'agent' => $agentRow->agent_code, 'items' => $items->count(),
                'payment_date' => $paymentDate, 'reference' => $reference,
            ]);

            // Flip the whole batch once every non-excluded agent is paid.
            $remaining = $batch->agentRows()->where('paid', false)->where('reversed', false)->count();
            if ($remaining === 0) {
                $batch->update([
                    'status' => CommissionPayoutBatch::STATUS_PAID,
                    'paid_by_user_id' => $userId,
                    'paid_at' => now(),
                    'payment_date' => $batch->payment_date ?: $paymentDate,
                ]);
                $this->audit($batch->tenant_id, $userId, 'commission_payout.mark_paid', "batch:{$batch->id}", [
                    'via' => 'per-agent-complete',
                ]);
            }

            return $batch->fresh();
        });
    }

    /** Approve a batch so it can be paid (spec §8.1: separate approve step). */
    public function approveBatch(CommissionPayoutBatch $batch, ?int $userId, bool $allowSelfApprove = false): CommissionPayoutBatch
    {
        if (! in_array($batch->status, [CommissionPayoutBatch::STATUS_DRAFT, CommissionPayoutBatch::STATUS_GENERATED], true)) {
            throw new RuntimeException('อนุมัติได้เฉพาะ batch สถานะร่าง/สร้างเอกสารแล้ว');
        }
        // 1D maker-checker: the approver must differ from the creator, unless the
        // tenant grants payouts.self_approve (small teams with no SoD).
        if (! $allowSelfApprove && $userId !== null && (int) $batch->created_by_user_id === (int) $userId) {
            throw new RuntimeException('ผู้อนุมัติต้องไม่ใช่คนเดียวกับผู้สร้างรอบจ่าย — ให้คนอื่นอนุมัติ หรือขอสิทธิ์อนุมัติเอง');
        }
        $batch->update([
            'status' => CommissionPayoutBatch::STATUS_APPROVED,
            'approved_by_user_id' => $userId,
            'approved_at' => now(),
        ]);
        // Re-freeze payees at approval so they reflect any exclude/adjust since create.
        if ((int) $batch->calc_version === self::CALC_VERSION) {
            $this->materializePayees($batch->fresh());
        }
        $this->audit($batch->tenant_id, $userId, 'commission_payout.approve', "batch:{$batch->id}", []);

        return $batch->fresh();
    }

    /** Revoke approval, returning the batch to DRAFT (before it is paid). */
    public function unapproveBatch(CommissionPayoutBatch $batch, ?int $userId): CommissionPayoutBatch
    {
        if ($batch->status !== CommissionPayoutBatch::STATUS_APPROVED) {
            throw new RuntimeException('ยกเลิกอนุมัติได้เฉพาะ batch ที่อนุมัติแล้วและยังไม่จ่าย');
        }
        $batch->update([
            'status' => CommissionPayoutBatch::STATUS_DRAFT,
            'approved_by_user_id' => null,
            'approved_at' => null,
        ]);
        $this->audit($batch->tenant_id, $userId, 'commission_payout.unapprove', "batch:{$batch->id}", []);

        return $batch->fresh();
    }

    /**
     * Default batch name: the Thai month of the range's END date + the 2-digit
     * (Gregorian) year — e.g. 2026-08-xx → "สิงหาคม 26". Anchored to the end
     * month so a range spanning two months still reads as one month's round.
     * translatedFormat localizes the month name only; the locale is pinned to
     * 'th' because the app locale is 'en'.
     */
    public static function defaultPeriodLabel(string $to): string
    {
        $toM = CarbonImmutable::parse($to, 'Asia/Bangkok')->locale('th');

        return $toM->translatedFormat('F').' '.$toM->format('y');
    }

    /** Rename a batch's period label (the operator-editable round name). */
    public function updatePeriodLabel(CommissionPayoutBatch $batch, string $label): CommissionPayoutBatch
    {
        $batch->update(['period_label' => $label]);

        return $batch->fresh();
    }

    /** Next PO-YYMM-NN reference for the batch's end month (per tenant). */
    private function nextReferenceCode(int $tenantId, string $to): string
    {
        $stamp = CarbonImmutable::parse($to, 'Asia/Bangkok')->format('ym');
        $prefix = "PO-{$stamp}-";
        $last = CommissionPayoutBatch::query()
            ->where('tenant_id', $tenantId)
            ->where('reference_code', 'like', $prefix.'%')
            ->orderByDesc('reference_code')
            ->value('reference_code');
        $seq = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return sprintf('%s%02d', $prefix, $seq);
    }

    public function cancelBatch(CommissionPayoutBatch $batch, ?int $userId): CommissionPayoutBatch
    {
        if ($batch->status === CommissionPayoutBatch::STATUS_PAID) {
            throw new RuntimeException('ไม่สามารถยกเลิก batch ที่จ่ายแล้ว (ต้องทำ reversal)');
        }

        // 1F: a cancelled batch must never carry paid-* fields (reachable via
        // reverseAgent leaving them set before a cancel).
        return DB::transaction(function () use ($batch, $userId): CommissionPayoutBatch {
            // Release every ledger this batch consumed back to the ready pool.
            CommissionLedger::where('payout_batch_id', $batch->id)
                ->update(['payout_batch_id' => null]);

            // Detach this batch's deductions back to pending, then merge any split
            // siblings (same agent + type) into a single pending row so a
            // clawback that was capped+split for the batch becomes whole again.
            $detached = $batch->adjustments()->get();
            foreach ($detached as $adj) {
                $adj->update(['batch_id' => null, 'status' => CommissionPayoutAdjustment::STATUS_PENDING]);
            }
            foreach ($detached->groupBy(fn ($a) => $a->agent_id.'|'.$a->type) as $group) {
                $siblings = CommissionPayoutAdjustment::query()
                    ->whereNull('batch_id')
                    ->where('status', CommissionPayoutAdjustment::STATUS_PENDING)
                    ->where('agent_id', $group->first()->agent_id)
                    ->where('type', $group->first()->type)
                    ->get();
                if ($siblings->count() > 1) {
                    $keep = $siblings->first();
                    $keep->update(['amount' => round((float) $siblings->sum('amount'), 2)]);
                    CommissionPayoutAdjustment::query()->whereIn('id', $siblings->slice(1)->pluck('id'))->delete();
                }
            }

            $batch->update([
                'status' => CommissionPayoutBatch::STATUS_CANCELLED,
                'payment_date' => null,
                'paid_at' => null,
                'paid_by_user_id' => null,
                'payment_reference' => null,
            ]);
            $this->audit($batch->tenant_id, $userId, 'commission_payout.cancel', "batch:{$batch->id}", []);

            return $batch->fresh();
        });
    }

    // ── Wrong-payment handling ───────────────────────────────────────────────

    /**
     * Reverse a PAID batch (void a wrong payment). Un-marks every paid item,
     * restores each policy's original agent_rebate_status so the commission
     * becomes eligible again, flips agent rows + batch to REVERSED, and records
     * the reason. Paid financial records are never deleted — only reversed, with
     * a full audit trail. After a reversal, use reissueBatch() to re-pay
     * correctly.
     */
    public function reverseBatch(CommissionPayoutBatch $batch, string $reason, ?int $userId): CommissionPayoutBatch
    {
        if ($batch->status !== CommissionPayoutBatch::STATUS_PAID) {
            throw new RuntimeException('ทำรายการย้อนกลับได้เฉพาะ batch ที่จ่ายแล้ว');
        }

        return DB::transaction(function () use ($batch, $reason, $userId): CommissionPayoutBatch {
            $items = $batch->items()->where('item_status', CommissionPayoutBatchItem::ITEM_PAID)->get();
            foreach ($items as $item) {
                // Restore the pre-batch rebate status (may have been null/empty).
                PolicyRebate::where('policy_id', $item->policy_id)->update([
                    'agent_rebate_status' => $item->original_agent_rebate_status,
                    'agent_receive_date' => null,
                ]);
                $item->update(['item_status' => CommissionPayoutBatchItem::ITEM_PENDING]);
            }

            $batch->agentRows()->update([
                'paid' => false,
                'reversed' => true,
                'reversed_at' => now(),
                'reversal_reason' => $reason,
            ]);

            $batch->update([
                'status' => CommissionPayoutBatch::STATUS_REVERSED,
                'reversed_by_user_id' => $userId,
                'reversed_at' => now(),
                'reversal_reason' => $reason,
            ]);

            $this->audit($batch->tenant_id, $userId, 'commission_payout.reverse', "batch:{$batch->id}", [
                'items' => $items->count(), 'reason' => $reason,
            ]);

            return $batch->fresh();
        });
    }

    /**
     * Reverse a single agent within a PAID (or partially-paid) batch — the
     * per-agent wrong-payment case. Restores that agent's items only; the batch
     * drops back from PAID to APPROVED so the remaining agents stay payable.
     */
    public function reverseAgent(CommissionPayoutBatch $batch, int $agentId, string $reason, ?int $userId): CommissionPayoutBatch
    {
        $agentRow = $batch->agentRows()->where('agent_id', $agentId)->first();
        if ($agentRow === null) {
            throw new RuntimeException('ไม่พบตัวแทนนี้ใน batch');
        }
        if (! $agentRow->paid) {
            throw new RuntimeException('ตัวแทนนี้ยังไม่ได้จ่าย จึงย้อนกลับไม่ได้');
        }

        return DB::transaction(function () use ($batch, $agentId, $agentRow, $reason, $userId): CommissionPayoutBatch {
            $items = $batch->items()
                ->where('agent_id', $agentId)
                ->where('item_status', CommissionPayoutBatchItem::ITEM_PAID)
                ->get();
            foreach ($items as $item) {
                PolicyRebate::where('policy_id', $item->policy_id)->update([
                    'agent_rebate_status' => $item->original_agent_rebate_status,
                    'agent_receive_date' => null,
                ]);
                $item->update(['item_status' => CommissionPayoutBatchItem::ITEM_PENDING]);
            }

            $agentRow->update([
                'paid' => false, 'paid_at' => null, 'payment_reference' => null,
                'reversed' => true, 'reversed_at' => now(), 'reversal_reason' => $reason,
            ]);

            // A paid batch with a reversed agent is no longer fully paid. Clear
            // payment_date too (1F) so it can't later become a cancelled batch
            // that still shows a paid date.
            if ($batch->status === CommissionPayoutBatch::STATUS_PAID) {
                $batch->update([
                    'status' => CommissionPayoutBatch::STATUS_APPROVED,
                    'paid_at' => null, 'paid_by_user_id' => null, 'payment_date' => null,
                ]);
            }

            $this->audit($batch->tenant_id, $userId, 'commission_payout.reverse_agent', "batch:{$batch->id}", [
                'agent' => $agentRow->agent_code, 'items' => $items->count(), 'reason' => $reason,
            ]);

            return $batch->fresh();
        });
    }

    /**
     * Re-issue: after a reversal, build a fresh DRAFT batch that re-covers the
     * now-eligible policies so the correct payment can be made. The new batch is
     * linked to the one it corrects via reissued_from_batch_id. Because the
     * reversed items are pending again and no longer sit in a live batch, the
     * normal eligibility query picks them up.
     */
    public function reissueBatch(CommissionPayoutBatch $reversed, ?int $userId): CommissionPayoutBatch
    {
        if ($reversed->status !== CommissionPayoutBatch::STATUS_REVERSED) {
            throw new RuntimeException('ออกใหม่ได้เฉพาะ batch ที่ทำรายการย้อนกลับแล้ว');
        }
        $agentIds = $reversed->agentRows()->whereNotNull('agent_id')->pluck('agent_id')->all();
        $batch = $this->createBatch(
            $reversed->tenant_id,
            $reversed->from_date?->toDateString(),
            $reversed->to_date?->toDateString(),
            $userId,
            'ออกใหม่จากรอบ #'.$reversed->id,
            null,
            $agentIds,
            $reversed->period_label,
        );
        $batch->update(['reissued_from_batch_id' => $reversed->id]);
        $this->audit($batch->tenant_id, $userId, 'commission_payout.reissue', "batch:{$batch->id}", [
            'from_batch' => $reversed->id,
        ]);

        return $batch->fresh();
    }

    // ── Per-item edit (before pay) ───────────────────────────────────────────

    /**
     * Exclude / re-include a single line item from a batch before it is paid
     * (item_status excluded ⇄ pending). Recomputes the affected agent's roll-up
     * and the batch totals. Only DRAFT/GENERATED/APPROVED batches are editable.
     */
    public function setItemExcluded(CommissionPayoutBatch $batch, int $itemId, bool $excluded, ?int $userId): CommissionPayoutBatch
    {
        if (! $batch->isEditable()) {
            throw new RuntimeException('แก้ไขรายการได้เฉพาะ batch ที่ยังไม่จ่าย');
        }
        $item = $batch->items()->where('id', $itemId)->first();
        if ($item === null) {
            throw new RuntimeException('ไม่พบรายการใน batch');
        }
        if ($item->item_status === CommissionPayoutBatchItem::ITEM_PAID) {
            throw new RuntimeException('รายการนี้จ่ายแล้ว แก้ไขไม่ได้');
        }

        return DB::transaction(function () use ($batch, $item, $excluded, $userId): CommissionPayoutBatch {
            $item->update([
                'item_status' => $excluded
                    ? CommissionPayoutBatchItem::ITEM_EXCLUDED
                    : CommissionPayoutBatchItem::ITEM_PENDING,
            ]);
            $this->recomputeAgentRollup($batch, (int) ($item->agent_id ?? 0));
            $this->recomputeBatchTotals($batch);
            $this->audit($batch->tenant_id, $userId, 'commission_payout.item_'.($excluded ? 'exclude' : 'include'), "batch:{$batch->id}", [
                'item' => $item->id, 'policy' => $item->policy_id,
            ]);

            return $batch->fresh();
        });
    }

    /**
     * Exclude (or re-include) EVERY not-yet-paid item of one agent in the batch
     * in a single action — so an operator can drop a whole agent from a draft
     * without clicking ตัดออก on each line. Excluded items leave the batch
     * roll-up and return to the payable list (eligibleQuery / heldInBatch treat
     * ITEM_EXCLUDED as not held). PAID items are never touched.
     */
    public function setAgentExcluded(CommissionPayoutBatch $batch, int $agentId, bool $excluded, ?int $userId): CommissionPayoutBatch
    {
        if (! $batch->isEditable()) {
            throw new RuntimeException('แก้ไขรายการได้เฉพาะ batch ที่ยังไม่จ่าย');
        }

        return DB::transaction(function () use ($batch, $agentId, $excluded, $userId): CommissionPayoutBatch {
            $target = $excluded
                ? CommissionPayoutBatchItem::ITEM_EXCLUDED
                : CommissionPayoutBatchItem::ITEM_PENDING;
            $from = $excluded
                ? CommissionPayoutBatchItem::ITEM_PENDING
                : CommissionPayoutBatchItem::ITEM_EXCLUDED;

            $affected = $batch->items()
                ->where('agent_id', $agentId)
                ->where('item_status', $from)   // never touch PAID; only flip the opposite state
                ->update(['item_status' => $target]);

            if ($affected === 0) {
                throw new RuntimeException('ไม่พบรายการที่ปรับได้ของตัวแทนรายนี้ใน batch');
            }

            $this->recomputeAgentRollup($batch, $agentId);
            $this->recomputeBatchTotals($batch);
            $this->audit($batch->tenant_id, $userId, 'commission_payout.agent_'.($excluded ? 'exclude' : 'include'), "batch:{$batch->id}", [
                'agent' => $agentId, 'items' => $affected,
            ]);

            return $batch->fresh();
        });
    }

    /** Recompute one agent's roll-up row from its non-excluded items + adjustments. */
    private function recomputeAgentRollup(CommissionPayoutBatch $batch, int $agentId): void
    {
        $agentRow = $batch->agentRows()->where('agent_id', $agentId)->first();
        if ($agentRow === null) {
            return;
        }
        $items = $batch->items()
            ->where('agent_id', $agentId)
            ->where('item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)
            ->get();

        $gross = 0.0;
        $wht = 0.0;
        $vat = 0.0;
        $payoffCard = 0.0;
        foreach ($items as $it) {
            $gross += $it->total();
            $wht += (float) $it->snapshot_wht_amount;
            $vat += (float) $it->vat_amount;
            $payoffCard += (float) $it->snapshot_payoff_discount + (float) $it->snapshot_card_fee;
        }
        // Bonuses add to the payout; special_deduct / correction subtract.
        $bonus = (float) $batch->adjustments()
            ->where('agent_id', $agentId)
            ->where('type', CommissionPayoutAdjustment::TYPE_BONUS)->sum('amount');
        $subtractAdj = (float) $batch->adjustments()
            ->where('agent_id', $agentId)
            ->whereIn('type', [CommissionPayoutAdjustment::TYPE_SPECIAL_DEDUCT, CommissionPayoutAdjustment::TYPE_CORRECTION])
            ->sum('amount');
        $deduct = round($payoffCard + $subtractAdj, 2);
        // net_transfer UNCHANGED (no VAT); vat_expected_net mirrors it + VAT.
        $net = round($gross + $bonus - $deduct - $wht, 2);
        $vat = round($vat, 2);

        $agentRow->update([
            'item_count' => $items->count(),
            'gross_commission' => round($gross, 2),
            'deduct_amount' => $deduct,
            'wht_amount' => round($wht, 2),
            'vat_amount' => $vat,
            'net_transfer' => $net,
            'vat_expected_net' => round($net + $vat, 2),
        ]);
    }

    /** Recompute the batch header roll-ups from its non-excluded items. */
    private function recomputeBatchTotals(CommissionPayoutBatch $batch): void
    {
        $items = $batch->items()->where('item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)->get();
        $total = 0.0;
        $agents = [];
        foreach ($items as $it) {
            $total += $it->total();
            $agents[$it->agent_id ?? 0] = true;
        }
        $batch->update([
            'total_agents' => count($agents),
            'total_items' => $items->count(),
            'total_amount' => round($total, 2),
        ]);
    }

    /** VAT rate applied to agent commission when the agent carries VAT. */
    private const VAT_RATE = 0.07;

    /**
     * VAT amount for a given commission base and agent VAT type. Single source
     * of truth shared by createBatch, recomputeAgentRollup, and the PDF builder
     * so the stored vat_amount and the printed statement never diverge.
     *   '2' VAT Exclude : VAT = commission × 7%
     *   '3' VAT Include : VAT = commission − commission/1.07 (carved out)
     *   '1' non-VAT     : 0
     */
    public static function vatFor(float $commission, string $vatType): float
    {
        if ($vatType === '2') {
            return round($commission * self::VAT_RATE, 2);
        }
        if ($vatType === '3') {
            return round($commission - round($commission / (1 + self::VAT_RATE), 2), 2);
        }

        return 0.0;
    }

    /**
     * Assemble the per-agent PDF payload for a batch: the agent's items plus
     * VAT-aware totals. `$agentId` of 0 matches the "no agent" bucket.
     * Returns null when the agent has no items in the batch.
     *
     * @return array<string, mixed>|null
     */
    /**
     * Rich v2 statement view-model (pdf.commission-statement) for one payee:
     * company header, payee identity, line-typed sections, deductions, and the
     * money totals block. Built from the materialized CommissionPayoutPayee +
     * the batch's line-typed items. Returns [] for a v1 batch (which uses the
     * legacy pdf.commission-payout blade and needs none of this).
     */
    private function v2StatementExtras(CommissionPayoutBatch $batch, ?int $agentId, ?string $agentCode, ?string $doc = null): array
    {
        if ((int) $batch->calc_version !== self::CALC_VERSION) {
            return [];
        }
        $payee = $batch->payees()
            ->when($agentId !== null, fn ($q) => $q->where('agent_id', $agentId))
            ->when($agentId === null && $agentCode !== null, fn ($q) => $q->where('agent_code', $agentCode))
            ->first();
        if ($payee === null) {
            return [];
        }
        $items = $batch->items()
            ->with(['policy:id,policy_no,application_no,customer_id', 'policy.customer:id,first_name,last_name', 'sourceAgent:id,agent_code,first_name,last_name'])
            ->where('agent_id', $payee->agent_id)
            ->where('item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)
            ->orderBy('id')->get();

        // Which line types this document covers. `direct` = own-sale commission
        // only; `referral` = team override + referral only; null = all (legacy).
        $allDefs = [
            'base' => 'ค่าคอมมิชชั่นหลัก (จากการขายของตนเอง)',
            'override' => 'ค่าบริหารทีม (Override)',
            'referral' => 'ค่าแนะนำ (Referral)',
            'endorsement' => 'ค่าคอมสลักหลัง (เพิ่ม/ลดเบี้ย)',
        ];
        $wanted = match ($doc) {
            'direct' => ['base'],
            'referral' => ['override', 'referral', 'endorsement'],
            default => ['base', 'override', 'referral', 'endorsement'],
        };
        $defs = array_intersect_key($allDefs, array_flip($wanted));
        $sections = [];
        foreach ($defs as $type => $label) {
            $rows = $items->where('line_type', $type)->map(fn ($it) => [
                'policyNo' => $it->policy?->policy_no,
                'applicationNo' => $it->policy?->application_no,
                'customerName' => $it->policy?->customer ? trim(($it->policy->customer->first_name ?? '').' '.($it->policy->customer->last_name ?? '')) : null,
                'base' => round((float) $it->snapshot_base_premium, 2),
                'commission' => round((float) $it->snapshot_agent_commission, 2),
                'ratioLabel' => $it->ratio_label,
                'override' => (bool) $it->condition_override,
                'source' => $it->sourceAgent ? trim(($it->sourceAgent->first_name ?? '').' '.($it->sourceAgent->last_name ?? '')).' ('.$it->sourceAgent->agent_code.')' : null,
            ])->values()->all();
            if ($rows !== []) {
                $sections[] = ['type' => $type, 'label' => $label, 'rows' => $rows,
                    'total' => round(array_sum(array_column($rows, 'commission')), 2)];
            }
        }

        $deductions = $doc === 'direct' ? collect() : $batch->adjustments()->where('agent_id', $payee->agent_id)
            ->whereIn('type', CommissionPayoutAdjustment::DEDUCTION_TYPES)
            ->get()->map(fn ($a) => [
                'label' => CommissionPayoutAdjustment::TYPE_LABELS[$a->type] ?? $a->type,
                'policyNo' => null, 'reason' => $a->reason, 'amount' => round((float) $a->amount, 2),
            ]);

        $tenant = $batch->tenant;

        // Per-document totals. For a split doc (direct|referral) the payee-row
        // totals (which cover the WHOLE payout) would double-count tax across the
        // two PDFs, so recompute VAT/WHT/net on JUST this document's lines.
        if ($doc === null) {
            $totals = [
                'commission' => round((float) $payee->gross_amount, 2),
                'deduct' => round((float) $payee->deduction_amount, 2),
                'baseExVat' => round((float) $payee->taxable_amount, 2),
                'vat' => round((float) $payee->vat_amount, 2),
                'totalWithVat' => round((float) $payee->total_amount, 2),
                'whtRate' => round((float) $payee->wht_rate, 2),
                'wht' => round((float) $payee->wht_amount, 2),
                'payable' => round((float) $payee->net_amount, 2),
                'payableText' => PayoutTax::bahtText((float) $payee->net_amount),
            ];
        } else {
            $gross = round(array_sum(array_column($sections, 'total')), 2);
            $deduction = round((float) $deductions->sum('amount'), 2);
            $m = self::payeeAmounts($gross, $deduction, $payee->vat_type);
            $totals = [
                'commission' => $gross,
                'deduct' => $deduction,
                'baseExVat' => $m['taxable'],
                'vat' => $m['vat'],
                'totalWithVat' => $m['total'],
                'whtRate' => round((float) $payee->wht_rate, 2),
                'wht' => $m['wht'],
                'payable' => $m['net'],
                'payableText' => PayoutTax::bahtText($m['net']),
            ];
        }

        return [
            'doc' => $doc,
            'company' => ['name' => $tenant?->name ?? '', 'taxId' => $tenant?->tax_id, 'address' => $tenant?->address],
            'agent' => [
                'code' => $payee->agent_code,
                'name' => $payee->payee_name,
                'kind' => $payee->payee_kind,
                'taxId' => $payee->payee_tax_id,
                'address' => $payee->payee_address,
                'bankName' => $payee->bank_name,
                'bankAccountNo' => $payee->bank_account_no,
                'bankAccountName' => $payee->bank_account_name,
            ],
            'payee' => [
                'whtFormLabel' => CommissionPayoutPayee::FORM_LABELS[$payee->wht_form] ?? null,
                'certificate' => $payee->certificateLabel(),
            ],
            'sections' => $sections,
            'deductions' => $deductions->values()->all(),
            'totals' => $totals,
        ];
    }

    public function buildAgentPdfData(CommissionPayoutBatch $batch, ?int $agentId, ?string $agentCode, ?string $doc = null): ?array
    {
        // The batch's kind ('direct'/'referral') is NOT persisted as a column —
        // it only decided which line types were snapshotted at creation. So a
        // null $doc (the bulk/main "ดาวน์โหลดทั้งหมด" path) must NOT dump every
        // line type (that mixed ค่าคอมหลัก + ค่าแนะนำ + ค่าบริหาร into one file).
        // Infer the kind from the items actually in the batch: a direct batch
        // has base lines, a referral batch has override/referral lines.
        //
        // The inference MUST be scoped to THIS agent's lines, not the whole
        // batch: a batch can legitimately hold both kinds at once (a seller's
        // base alongside their upline's override/referral — e.g. reversal/
        // reissue rounds). A batch-wide base check would infer 'direct' for the
        // whole batch and silently drop every upline agent's referral/override
        // PDF from the bulk ZIP (buildAgentPdfData → null → skipped). Per-agent
        // inference gives the seller a direct doc and the upline a referral doc.
        if ($doc === null) {
            // "direct" when the agent has an own-sale line in this batch: a base
            // line, OR no upline (override/referral/upline-endorsement) line at
            // all — which keeps an own-endorsement-only สลักหลัง on the direct doc
            // instead of falling through to an (empty) referral doc.
            $scoped = fn ($q) => $q
                ->when($agentId !== null, fn ($qq) => $qq->where('agent_id', $agentId))
                ->when($agentId === null && $agentCode !== null, fn ($qq) => $qq->where('agent_code', $agentCode));
            $hasBase = $scoped($batch->items())->clone()->where('line_type', 'base')->exists();
            $hasUpline = $scoped($batch->items())->clone()
                ->where(function ($q): void {
                    $q->whereIn('line_type', ['override', 'referral'])
                        ->orWhere(fn ($w) => $w->where('line_type', 'endorsement')
                            ->whereNotNull('source_agent_id')
                            ->whereColumn('source_agent_id', '!=', 'agent_id'));
                })
                ->exists();
            $doc = ($hasBase || ! $hasUpline) ? 'direct' : 'referral';
        }

        // Line types per document. endorsement (สลักหลัง ±) is NOT blanket-shared
        // across both docs — it rides with the agent's OWN sale: an own
        // endorsement (source == beneficiary) belongs on the direct (ขายเอง) doc,
        // an upline's endorsement (source != beneficiary) on the referral (แนะนำ)
        // doc. Sharing it into both put an own สลักหลัง onto the referral PDF of a
        // pure-direct batch. base/override/referral are unambiguous.
        $baseTypes = $doc === 'direct' ? ['base'] : ['override', 'referral'];

        $items = $batch->items()
            ->with(['policy:id,policy_no,application_no,created_at,customer_id,product_id', 'policy.customer:id,first_name,last_name', 'policy.product:id,name', 'agent:id,agent_code,first_name,last_name,vat_type,has_vat,vat_mode'])
            ->where('item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)
            ->when($agentId !== null, fn ($q) => $q->where('agent_id', $agentId))
            ->when($agentId === null && $agentCode !== null, fn ($q) => $q->where('agent_code', $agentCode))
            ->where(function ($q) use ($baseTypes, $doc): void {
                $q->whereIn('line_type', $baseTypes)
                    ->orWhere(function ($qq) use ($doc): void {
                        // endorsement → own on 'direct', upline on 'referral'.
                        $qq->where('line_type', 'endorsement');
                        if ($doc === 'direct') {
                            $qq->where(fn ($w) => $w->whereNull('source_agent_id')
                                ->orWhereColumn('source_agent_id', 'agent_id'));
                        } else {
                            $qq->whereNotNull('source_agent_id')
                                ->whereColumn('source_agent_id', '!=', 'agent_id');
                        }
                    });
            })
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return null;
        }

        $first = $items->first();
        $agentIdResolved = $first->agent_id;
        $vatType = $first->vat_type ?: ($first->agent ? $this->resolveVatType($first->agent) : '1');

        // Per-agent payment-tracking row carries the frozen bank + roll-ups.
        $agentRow = $batch->agentRows()
            ->when($agentIdResolved !== null, fn ($q) => $q->where('agent_id', $agentIdResolved))
            ->when($agentIdResolved === null, fn ($q) => $q->where('agent_code', $first->agent_code))
            ->first();

        // ยอดหัก (B) — every reason money is taken OFF this agent's payout, each
        // shown with its own Thai label so the statement reads as a clear list of
        // WHY the ยอดจ่ายสุทธิ is low/0. Two per-item kinds (ส่วนลด/จ่ายขาด +
        // ค่าธรรมเนียมบัตร) plus the TYPED agent-level deductions:
        //   • direct doc  — kept-at-source / clawback, materialized into the batch
        //     ADJUSTMENTS at creation (pendingDeductions is empty once consumed).
        //   • referral doc — the upline's สลักหลังลดเบี้ย clawbacks, which live as
        //     unconsumed pendingDeductions (never materialized into adjustments).
        // Reading both sources is safe: a given (agent, kind) only ever has one of
        // them, so they don't overlap. (Reading the ledgers AND the adjustments on
        // the direct doc WOULD double-count — createBatch materializes the ledger
        // into an adjustment — which is why we use adjustments there, not ledgers.)
        // Each type is allocated across the rows in proportion to commission; WHT
        // stays on the GROSS, so payable = gross − wht − deductions reconciles to
        // the agent-row net_transfer.
        // Gather the typed deductions keyed by (type, policy) — the policy comes
        // from the consumed deduction ledgers, so a จ่ายหักคอม on policy X lands on
        // X's row only, not spread across every policy. A deduction with no policy
        // (an agent-wide manual adjustment) uses policy key 0 → the whole track.
        $isEndoRow = fn ($it) => $it->line_type === 'endorsement';
        $rowComm = fn ($it) => max(0.0, (float) $it->snapshot_agent_commission + (float) $it->snapshot_rider_commission);
        $typeIsEndo = fn (string $t) => $t === CommissionPayoutAdjustment::TYPE_ENDORSEMENT_DEDUCT;
        $typedDeducts = [];  // "type|policyId" => amount
        if ($agentIdResolved !== null) {
            // Consumed deduction ledgers carry the policy — key by (type, policy).
            foreach (CommissionLedger::query()
                ->where('payout_batch_id', $batch->id)
                ->where('beneficiary_agent_id', $agentIdResolved)
                ->whereIn('payout_type', CommissionLedger::DEDUCTION_TYPES)
                ->get(['payout_type', 'policy_id', 'amount']) as $ld) {
                $t = CommissionPayoutAdjustment::LEDGER_TYPES[$ld->payout_type] ?? CommissionPayoutAdjustment::TYPE_SPECIAL_DEDUCT;
                $key = $t.'|'.((int) ($ld->policy_id ?? 0));
                $typedDeducts[$key] = ($typedDeducts[$key] ?? 0) + abs((float) $ld->amount);
            }
            // Manual adjustment deductions (no policy) + unconsumed pending (referral
            // สลักหลังลดเบี้ย clawbacks). Key by (type, 0) — allocate across the track.
            $kind = $doc === 'referral' ? self::KIND_REFERRAL : self::KIND_DIRECT;
            $fromLedger = $typedDeducts;  // what the ledger path already captured
            foreach ($this->pendingDeductions((int) $batch->tenant_id, (int) $agentIdResolved, $kind) as $pd) {
                $key = $pd['type'].'|0';
                // Only add pending rows that the consumed-ledger path didn't already
                // cover (avoids double-count when the same deduction is both).
                if (($fromLedger[$key] ?? null) === null) {
                    $typedDeducts[$key] = ($typedDeducts[$key] ?? 0) + abs((float) $pd['amount']);
                }
            }
        }
        $typedDeductTotal = round((float) array_sum($typedDeducts), 2);
        // Per (type,policy) allocation base = Σ commission of the eligible rows:
        // the right track (สลักหลัง vs base) AND, when the deduction names a policy,
        // that policy only.
        [$typeOf, $polOf] = [
            fn (string $k) => explode('|', $k, 2)[0],
            fn (string $k) => (int) explode('|', $k, 2)[1],
        ];
        $rowEligible = fn ($it, string $k) => $isEndoRow($it) === $typeIsEndo($typeOf($k))
            && ($polOf($k) === 0 || (int) $it->policy_id === $polOf($k));
        $baseForType = [];
        foreach (array_keys($typedDeducts) as $k) {
            $baseForType[$k] = (float) $items->filter(fn ($it) => $rowEligible($it, $k))->sum($rowComm);
        }
        // Remaining-to-allocate, per key, so the last ELIGIBLE row takes the tail.
        $typedRemaining = $typedDeducts;
        $lastRowForType = [];
        foreach (array_keys($typedDeducts) as $k) {
            foreach ($items->values() as $idx => $it) {
                if ($rowEligible($it, $k) && $rowComm($it) > 0) {
                    $lastRowForType[$k] = $idx;
                }
            }
        }

        // ── Line rows (mirror the printed columns) ──────────────────────────
        $rows = [];
        $sumNet = 0.0;
        $sumTotal = 0.0;
        $sumMain = 0.0;
        $sumRider = 0.0;
        $sumPayoff = 0.0;
        $sumCard = 0.0;
        $sumDeduct = 0.0;   // ยอดหัก (B) total across all reasons
        $sumCommA = 0.0;    // ค่านายหน้าสุทธิ (A) = main + rider − (B)
        $sumWht = 0.0;
        $sumPayable = 0.0;  // ยอดจ่ายสุทธิ
        $sumVat = 0.0;      // VAT column (corporate agents only)
        $i = 0;
        foreach ($items as $it) {
            $i++;
            $main = (float) $it->snapshot_agent_commission;
            $rider = (float) $it->snapshot_rider_commission;
            $gross = $main + $rider;                       // (A) — the WHT base
            $payoff = (float) $it->snapshot_payoff_discount;
            $card = (float) $it->snapshot_card_fee;

            // Itemised ยอดหัก (B) for THIS row — every reason with its own label.
            $rowDeductions = [];
            if ($payoff > 0) {
                $rowDeductions[] = ['label' => 'ส่วนลด/จ่ายขาด/ผ่อน', 'amount' => round($payoff, 2)];
            }
            if ($card > 0) {
                $rowDeductions[] = ['label' => 'ค่าธรรมเนียมบัตรเครดิต', 'amount' => round($card, 2)];
            }
            // Allocate each TYPED deduction ONLY onto the rows it relates to —
            // right track (endorsement clawback → สลักหลัง rows; everything else →
            // base rows) AND, when the deduction names a policy, that policy's rows
            // only — in proportion to that subset's commission. The last eligible
            // row of each key takes the rounding tail so the key total is exact.
            $allocated = 0.0;
            foreach ($typedDeducts as $key => $amount) {
                if ($amount <= 0 || $gross <= 0) {
                    continue;
                }
                if (! $rowEligible($it, $key) || ($baseForType[$key] ?? 0) <= 0) {
                    continue;
                }
                $here = ($i - 1) === ($lastRowForType[$key] ?? -1)
                    ? round((float) $typedRemaining[$key], 2)
                    : round($amount * ($gross / $baseForType[$key]), 2);
                $typedRemaining[$key] = round((float) $typedRemaining[$key] - $here, 2);
                if ($here <= 0) {
                    continue;
                }
                $allocated = round($allocated + $here, 2);
                $type = $typeOf($key);
                $rowDeductions[] = [
                    'label' => CommissionPayoutAdjustment::TYPE_LABELS[$type] ?? $type,
                    'amount' => $here,
                ];
            }
            $deductTotal = round($payoff + $card + $allocated, 2);  // (B)

            $commA = round($gross - $deductTotal, 2);      // (A) − (B)
            // VAT + หัก ณ ที่จ่าย + ยอดจ่ายสุทธิ — 3 แบบตามประเภทตัวแทน (vatType).
            // WHT is 3% of the GROSS commission (A) — NOT of (A)−(B): the deduction
            // (kept at source) was already taxed when it was taken, so the ยอดหัก
            // column lowers the payable, not the WHT base. payable = commA − wht
            // then reconciles to the agent-row net_transfer (0 when fully kept).
            $vat = self::vatFor($gross, $vatType);
            if ($vatType === '3') {
                // VAT Include: WHT is 3% of the VAT-exclusive gross; VAT carved out.
                $wht = round(round($gross / (1 + self::VAT_RATE), 2) * self::WHT_RATE, 2);
                $payable = round($commA - $vat - $wht, 2);
            } elseif ($vatType === '2') {
                // VAT Exclude: VAT added on top of the gross.
                $wht = round($gross * self::WHT_RATE, 2);
                $payable = round($commA + $vat - $wht, 2);
            } else {
                $wht = round($gross * self::WHT_RATE, 2);
                $payable = round($commA - $wht, 2);
            }

            $cust = $it->policy?->customer;
            $custName = $it->snapshot_customer_name
                ?: ($cust ? trim("{$cust->first_name} {$cust->last_name}") : null);

            $rows[] = [
                'no' => $i,
                'applicationNo' => $it->policy?->application_no,
                'policyNo' => $it->policy?->policy_no,
                'policyDate' => $it->policy?->created_at?->format('d/m/Y'),
                'customerName' => $custName,
                'productName' => $it->policy?->product?->name,
                'riderName' => $it->snapshot_rider_name,
                'netPremium' => (float) $it->snapshot_net_premium,
                'totalPremium' => (float) $it->snapshot_total_premium,
                'mainRatePct' => $it->snapshot_main_rate !== null ? round((float) $it->snapshot_main_rate * 100, 2) : null,
                'riderRatePct' => $it->snapshot_rider_rate !== null ? round((float) $it->snapshot_rider_rate * 100, 2) : null,
                // The commission AMOUNTS (A) behind the %s — so the PDF can show
                // "(A)" concretely instead of leaving it undefined (a rate only).
                'mainCommission' => round($main, 2),
                'riderCommission' => round($rider, 2),
                // ยอดหัก (B): a single total + an itemised list of each reason.
                'deductTotal' => $deductTotal,
                'deductions' => $rowDeductions,
                // Kept for the WHT recap split (genuine discount vs the rest).
                'payoffDiscount' => $payoff,
                'cardFee' => $card,
                'commissionA' => $commA,
                'vat' => $vat,
                'wht' => $wht,
                'payable' => $payable,
                'note' => $it->snapshot_note,
            ];
            $sumNet += (float) $it->snapshot_net_premium;
            $sumTotal += (float) $it->snapshot_total_premium;
            $sumMain += $main;
            $sumRider += $rider;
            $sumPayoff += $payoff;
            $sumCard += $card;
            $sumDeduct += $deductTotal;
            $sumCommA += $commA;
            $sumWht += $wht;
            $sumPayable += $payable;
            $sumVat += $vat;
        }

        // ── Per-agent adjustments (bonus / special_deduct / correction) ─────
        $adjQuery = $batch->adjustments()
            ->when($agentIdResolved !== null, fn ($q) => $q->where('agent_id', $agentIdResolved))
            ->when($agentIdResolved === null, fn ($q) => $q->where('agent_code', $first->agent_code));
        $bonus = (float) (clone $adjQuery)->where('type', CommissionPayoutAdjustment::TYPE_BONUS)->sum('amount');
        $otherDeduct = (float) (clone $adjQuery)
            ->whereIn('type', [CommissionPayoutAdjustment::TYPE_SPECIAL_DEDUCT, CommissionPayoutAdjustment::TYPE_CORRECTION])
            ->sum('amount');

        // ── Summary block (mirrors the printed WHT recap) ───────────────────
        // WHT is 3% of the GROSS commission (the WHT base), NOT of (A)−(B): the
        // kept-at-source deduction folded into the (B) column lowers the payable,
        // never the WHT base. $sumWht is the per-row WHT on the gross (source of
        // truth); show its gross base back. The kept-at-source amount is excluded
        // from the "จ่ายขาด/ส่วนลด" WHT line (it is not a discount, and its
        // commission was already taxed under "จากค่าคอม").
        $grossComm = round($sumMain + $sumRider, 2);
        // $sumPayoff is only the genuine discount/จ่ายขาด (snapshot_payoff_discount);
        // the typed agent-level deductions (หักคอม / สลักหลังลดเบี้ย / …) live in
        // $sumDeduct, NOT here, so they never add a phantom "จ่ายขาด/ส่วนลด" WHT line.
        $realPayoff = round($sumPayoff, 2);
        $whtFromCommissionTax = round($sumWht, 2);
        $whtFromCommission = $vatType === '3' ? round($grossComm / 1.07, 2) : $grossComm;
        $whtFromBonus = round($bonus, 2);
        $whtFromBonusTax = round($whtFromBonus * self::WHT_RATE, 2);
        $whtFromPayoff = $realPayoff;
        $whtFromPayoffTax = round($whtFromPayoff * self::WHT_RATE, 2);

        $whtBaseTotal = round($whtFromCommission + $whtFromBonus + $whtFromPayoff, 2);
        $whtTaxTotal = round($whtFromCommissionTax + $whtFromBonusTax + $whtFromPayoffTax, 2);

        // ยอดเงินโอน (net transfer): prefer the frozen agent-row value; else derive.
        $netTransfer = $agentRow !== null
            ? round((float) $agentRow->net_transfer, 2)
            : round($sumCommA + $bonus - $otherDeduct - $whtTaxTotal, 2);

        // Frozen name, in order of authority: the agent-row snapshot, then the
        // item's payee_name snapshot (captured at create time), then — only for
        // legacy items with neither — the live agent. This keeps a batch's printed
        // name stable after a later agent edit (individual→corporate / rename).
        $agentName = $agentRow?->agent_name
            ?: ($first->payee_name
                ?: ($first->agent ? trim("{$first->agent->first_name} {$first->agent->last_name}") : ''));

        $v2 = $this->v2StatementExtras($batch, $agentId, $agentCode, $doc);

        return array_merge([
            'doc' => $doc,
            'version' => (int) $batch->calc_version,
            'vatType' => $vatType,
            'agent' => [
                'code' => $first->agent_code ?? $agentCode,
                'name' => $agentName,
                'bankAccountNo' => $agentRow?->bank_account_no,
                'bankAccountName' => $agentRow?->bank_account_name,
            ],
            'rows' => $rows,
            'columnTotals' => [
                'netPremium' => round($sumNet, 2),
                'totalPremium' => round($sumTotal, 2),
                'mainCommission' => round($sumMain, 2),
                'riderCommission' => round($sumRider, 2),
                'deductTotal' => round($sumDeduct, 2),
                'payoffDiscount' => round($sumPayoff, 2),
                'cardFee' => round($sumCard, 2),
                'commissionA' => round($sumCommA, 2),
                'vat' => round($sumVat, 2),
                'wht' => round($sumWht, 2),
                'payable' => round($sumPayable, 2),
            ],
            'summary' => [
                'whtFromCommission' => $whtFromCommission,
                'whtFromCommissionTax' => $whtFromCommissionTax,
                'whtFromBonus' => $whtFromBonus,
                'whtFromBonusTax' => $whtFromBonusTax,
                'whtFromPayoff' => $whtFromPayoff,
                'whtFromPayoffTax' => $whtFromPayoffTax,
                'salesPromoTax' => 0.0,      // บวกเงินค่าส่งเสริมการขาย (Tax Related) — reserved
                'whtBaseTotal' => $whtBaseTotal,
                'whtTaxTotal' => $whtTaxTotal,
                'nonTaxAdjust' => round($bonus - $otherDeduct, 2), // หักอื่นๆ (+) / บวก (-) Non-tax
                'netTransfer' => $netTransfer,
            ],
            'batch' => [
                'id' => $batch->id,
                'docNo' => $batch->reference_code,
                'periodLabel' => $batch->period_label,
                'status' => $batch->status,
                'paymentDate' => $batch->payment_date?->toDateString(),
                'from' => $batch->from_date?->toDateString(),
                'to' => $batch->to_date?->toDateString(),
            ],
            'totals' => [
                // `payable` here = gross commission owed (pre-WHT), matching the
                // legacy v1 summary where WHT is a separate line. net-of-WHT lives
                // in columnTotals.payable / netTransfer.
                'payable' => round($sumCommA, 2),
                'wht' => round($sumWht, 2),
                'vat' => round($sumVat, 2),
                'net' => round($sumPayable, 2),
                'netTransfer' => $netTransfer,
            ],
        ], $v2);
    }

    /**
     * Data for the ค่าแนะนำ / ค่าตำแหน่ง (referral + management) payout PDF.
     *
     * This mirrors the operator's Excel form "แบบฟอร์มทำจ่ายค่าแนะนำ+ค่าตำแหน่ง"
     * (sheets บุคคล / VAT-EX / VAT-IN), which is structurally different from the
     * direct (ขายเอง) statement:
     *   - one row per upline-earning LINE (a MANAGEMENT_DIFFERENTIAL = ค่าตำแหน่ง,
     *     a REFERRAL_FEE = ค่าแนะนำ, or an upline ENDORSEMENT delta ±),
     *   - keyed by the SOURCE agent (ลูกทีมผู้แจ้งงาน) who generated the sale, with
     *     their Level and สายงานติดตัว shown,
     *   - ผลตอบแทน split into ค่าแนะนำ (บาท) + ค่าตำแหน่ง (บาท) → รวม,
     *   - commission accrues on NET premium (the engine's base); เบี้ยทั้งหมด is
     *     the stored snapshot_total_premium (informational, right of เบี้ยสุทธิ),
     *   - WHT 3% on the row รวม, then three VAT variants for the ยอดจ่ายสุทธิ /
     *     summary block, selected by the payee's vat_type (1 / 2 / 3).
     *
     * Returns null when the agent has no referral/override/upline-endorsement
     * line in the batch (nothing to print on this doc).
     *
     * @return array<string, mixed>|null
     */
    public function buildReferralPdfData(CommissionPayoutBatch $batch, ?int $agentId, ?string $agentCode): ?array
    {
        $items = $batch->items()
            ->with([
                'policy:id,policy_no,application_no,created_at,customer_id,product_id',
                'policy.customer:id,first_name,last_name',
                'policy.product:id,name',
                'sourceAgent:id,agent_code,level,parent_agent_id',
                'agent:id,agent_code,first_name,last_name,vat_type,has_vat,vat_mode',
            ])
            ->where('item_status', '!=', CommissionPayoutBatchItem::ITEM_EXCLUDED)
            ->when($agentId !== null, fn ($q) => $q->where('agent_id', $agentId))
            ->when($agentId === null && $agentCode !== null, fn ($q) => $q->where('agent_code', $agentCode))
            ->where(function ($q): void {
                // override + referral always; endorsement only when it's an UPLINE
                // delta (source != beneficiary) — an own endorsement belongs on the
                // direct (ขายเอง) statement, never here.
                $q->whereIn('line_type', ['override', 'referral'])
                    ->orWhere(fn ($w) => $w->where('line_type', 'endorsement')
                        ->whereNotNull('source_agent_id')
                        ->whereColumn('source_agent_id', '!=', 'agent_id'));
            })
            ->orderBy('policy_id')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return null;
        }

        $first = $items->first();
        $agentIdResolved = $first->agent_id;
        $vatType = $first->vat_type ?: ($first->agent ? $this->resolveVatType($first->agent) : '1');

        $agentRow = $batch->agentRows()
            ->when($agentIdResolved !== null, fn ($q) => $q->where('agent_id', $agentIdResolved))
            ->when($agentIdResolved === null, fn ($q) => $q->where('agent_code', $first->agent_code))
            ->first();

        // Level label: strip the "l"/"lv" prefix off the stored level ("l1" → "1")
        // and render it the way the Excel does ("LV1").
        $levelLabel = static function (?string $lv): string {
            if ($lv === null || $lv === '') {
                return '';
            }
            $n = preg_replace('/^l(?:v)?/i', '', trim($lv));

            return 'LV'.$n;
        };

        $rows = [];
        $sumNet = 0.0;
        $sumTotal = 0.0;
        $sumReferral = 0.0;     // ค่าแนะนำ (บาท)
        $sumOverride = 0.0;     // ค่าตำแหน่ง (บาท)
        $sumGross = 0.0;        // รวม (ผลตอบแทน)
        $sumVat = 0.0;
        $sumWht = 0.0;
        $sumPayable = 0.0;
        $i = 0;

        foreach ($items as $it) {
            $i++;
            $net = (float) $it->snapshot_net_premium;      // commission base
            $total = (float) $it->snapshot_total_premium;  // informational
            $amount = round((float) $it->snapshot_agent_commission, 2);

            // Split the line amount into its two buckets. A referral line is ค่าแนะนำ;
            // an override line (and an upline endorsement delta, which rides the mgm
            // chain) is ค่าตำแหน่ง.
            $isReferral = $it->line_type === 'referral';
            $referralAmt = $isReferral ? $amount : 0.0;
            $overrideAmt = $isReferral ? 0.0 : $amount;
            $gross = round($referralAmt + $overrideAmt, 2);  // รวม (A)

            // VAT + WHT per vatType (same three variants as the Excel sheets):
            //   '1' (บุคคล/Non-VAT): no VAT. wht = รวม × 3%. payable = รวม − wht.
            //   '2' (VAT-EX):        vat = รวม × 7% on top. wht = รวม × 3%.
            //                        payable = รวม + vat − wht.
            //   '3' (VAT-IN):        รวม is VAT-inclusive. vat/wht carved out of /1.07.
            //                        payable = รวม − wht.
            if ($vatType === '3') {
                $vat = round($gross / (1 + self::VAT_RATE) * self::VAT_RATE, 2);
                $wht = round($gross / (1 + self::VAT_RATE) * self::WHT_RATE, 2);
                $payable = round($gross - $wht, 2);
            } elseif ($vatType === '2') {
                $vat = round($gross * self::VAT_RATE, 2);
                $wht = round($gross * self::WHT_RATE, 2);
                $payable = round($gross + $vat - $wht, 2);
            } else {
                $vat = 0.0;
                $wht = round($gross * self::WHT_RATE, 2);
                $payable = round($gross - $wht, 2);
            }

            $cust = $it->policy?->customer;
            $custName = $it->snapshot_customer_name
                ?: ($cust ? trim("{$cust->first_name} {$cust->last_name}") : null);

            // %ผลประโยชน์: show the referral rate under ค่าแนะนำ, the mgm diff rate
            // under ค่าตำแหน่ง (snapshot_main_rate holds the line's own rate).
            $rate = $it->snapshot_main_rate !== null ? round((float) $it->snapshot_main_rate * 100, 4) : null;

            $endoNote = $it->line_type === 'endorsement'
                ? ($net >= 0 ? 'ค่าตำแหน่งสลักหลัง (เพิ่มเบี้ย)' : 'ค่าตำแหน่งสลักหลัง (ลดเบี้ย)')
                : ($it->snapshot_note ?: '');

            $rows[] = [
                'no' => $i,
                'applicationNo' => $it->policy?->application_no,
                'policyNo' => $it->policy?->policy_no,
                'policyDate' => $it->policy?->created_at?->format('d/m/Y'),
                'sourceCode' => $it->sourceAgent?->agent_code,       // รหัสนายหน้าผู้แจ้งงาน (ลูกทีม)
                'sourceLevel' => $levelLabel($it->sourceAgent?->level), // Level สายงาน
                // สายงานติดตัว = the selling ลูกทีม is this upline's DIRECT downline
                // (their parent_agent_id is this beneficiary). A sale that flowed up
                // from deeper in the tree is NOT สายงานติดตัว.
                'ownLine' => $it->sourceAgent !== null
                    && (int) $it->sourceAgent->parent_agent_id === (int) $agentIdResolved,
                'customerName' => $custName,
                'productName' => $it->policy?->product?->name,
                'netPremium' => $net,
                'totalPremium' => $total,
                'referralRatePct' => $isReferral ? $rate : null,
                'overrideRatePct' => $isReferral ? null : $rate,
                'referralAmt' => round($referralAmt, 2),
                'overrideAmt' => round($overrideAmt, 2),
                'gross' => $gross,
                'vat' => $vat,
                'wht' => $wht,
                'payable' => $payable,
                'note' => $endoNote,
            ];

            $sumNet += $net;
            $sumTotal += $total;
            $sumReferral += $referralAmt;
            $sumOverride += $overrideAmt;
            $sumGross += $gross;
            $sumVat += $vat;
            $sumWht += $wht;
            $sumPayable += $payable;
        }

        // ── Upline สลักหลังลดเบี้ย clawbacks (negative endorsement) ──────────────
        // The POSITIVE endorsement delta (เพิ่มเบี้ย) is materialized as a batch
        // ITEM and already appears as a row above. The NEGATIVE delta (ลดเบี้ย) is
        // NOT a batch item — it lives as an unconsumed negative endorsement ledger.
        // Render it here as an explicit negative "ค่าตำแหน่งสลักหลัง (ลดเบี้ย)" row so
        // the clawback is visible on the statement and ยอดจ่ายสุทธิ reconciles on the
        // face of the PDF (instead of only via the frozen agent-row net_transfer).
        if ($agentIdResolved !== null) {
            $clawbacks = CommissionLedger::query()
                ->leftJoin('policy_payments as pp', 'pp.id', '=', 'commission_ledgers.policy_payment_id')
                ->with(['policy:id,policy_no,application_no,created_at,customer_id,product_id', 'policy.customer:id,first_name,last_name', 'policy.product:id,name', 'sourceAgent:id,agent_code,level,parent_agent_id'])
                ->where('commission_ledgers.tenant_id', (int) $batch->tenant_id)
                ->where('commission_ledgers.beneficiary_agent_id', (int) $agentIdResolved)
                ->where('commission_ledgers.payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
                ->where('commission_ledgers.amount', '<', 0)
                ->where('commission_ledgers.status', CommissionLedger::STATUS_UNSETTLED)
                ->whereNull('commission_ledgers.payout_batch_id')
                ->whereColumn('commission_ledgers.source_agent_id', '!=', 'commission_ledgers.beneficiary_agent_id')
                ->whereNotNull('pp.settled_at')
                ->whereNull('pp.voided_at')
                ->select('commission_ledgers.*')
                ->get();
            foreach ($clawbacks as $ld) {
                $i++;
                $net = (float) ($ld->base_premium ?? 0);   // signed (negative = ลดเบี้ย)
                $amount = round((float) $ld->amount, 2);    // negative ค่าตำแหน่ง
                if ($vatType === '3') {
                    $vat = round($amount / (1 + self::VAT_RATE) * self::VAT_RATE, 2);
                    $wht = round($amount / (1 + self::VAT_RATE) * self::WHT_RATE, 2);
                    $payable = round($amount - $wht, 2);
                } elseif ($vatType === '2') {
                    $vat = round($amount * self::VAT_RATE, 2);
                    $wht = round($amount * self::WHT_RATE, 2);
                    $payable = round($amount + $vat - $wht, 2);
                } else {
                    $vat = 0.0;
                    $wht = round($amount * self::WHT_RATE, 2);
                    $payable = round($amount - $wht, 2);
                }
                $cust = $ld->policy?->customer;
                $rate = $ld->rate_applied !== null ? round((float) $ld->rate_applied * 100, 4) : null;
                $rows[] = [
                    'no' => $i,
                    'applicationNo' => $ld->policy?->application_no,
                    'policyNo' => $ld->policy?->policy_no,
                    'policyDate' => $ld->policy?->created_at?->format('d/m/Y'),
                    'sourceCode' => $ld->sourceAgent?->agent_code,
                    'sourceLevel' => $levelLabel($ld->sourceAgent?->level),
                    'ownLine' => $ld->sourceAgent !== null
                        && (int) $ld->sourceAgent->parent_agent_id === (int) $agentIdResolved,
                    'customerName' => $cust ? trim("{$cust->first_name} {$cust->last_name}") : null,
                    'productName' => $ld->policy?->product?->name,
                    'netPremium' => $net,
                    'totalPremium' => 0.0,
                    'referralRatePct' => null,
                    'overrideRatePct' => $rate,
                    'referralAmt' => 0.0,
                    'overrideAmt' => $amount,
                    'gross' => $amount,
                    'vat' => $vat,
                    'wht' => $wht,
                    'payable' => $payable,
                    'note' => 'ค่าตำแหน่งสลักหลัง (ลดเบี้ย)',
                ];
                $sumNet += $net;
                $sumOverride += $amount;
                $sumGross += $amount;
                $sumVat += $vat;
                $sumWht += $wht;
                $sumPayable += $payable;
            }
        }

        // Manual agent-level deductions (special_deduct / correction) that are not
        // per-line — they reduce ยอดเงินโอน under หักอื่นๆ (Non-tax Related).
        $nonTaxDeduct = 0.0;
        if ($agentIdResolved !== null) {
            foreach ($this->pendingDeductions((int) $batch->tenant_id, (int) $agentIdResolved, self::KIND_REFERRAL) as $pd) {
                // endorsement_deduct clawbacks are now rendered as negative rows
                // above — skip here to avoid double-counting.
                if (($pd['type'] ?? null) === CommissionPayoutAdjustment::TYPE_ENDORSEMENT_DEDUCT) {
                    continue;
                }
                $nonTaxDeduct = round($nonTaxDeduct + abs((float) $pd['amount']), 2);
            }
        }

        $grossTotal = round($sumGross, 2);
        $whtBase = $vatType === '3' ? round($grossTotal / (1 + self::VAT_RATE), 2) : $grossTotal;
        $whtTotal = round($sumWht, 2);
        $vatTotal = round($sumVat, 2);

        // ยอดเงินโอน (net transfer): DERIVE from the printed rows so the statement
        // reconciles on its own face (Excel-style: Σ ยอดจ่ายสุทธิ − หักอื่นๆ). We do
        // NOT use the frozen agent-row net_transfer here: that value was rolled up
        // by the direct-style deduction path, which folds a สลักหลังลดเบี้ย clawback
        // in as a flat deduction WITHOUT reversing its 3% WHT — so it differs from
        // the per-row total by the WHT on the clawback. The per-row figures (each
        // ยอดจ่ายสุทธิ = รวม ± VAT − WHT) are the internally-consistent source of
        // truth and match the operator's Excel form.
        $netTransfer = round($sumPayable - $nonTaxDeduct, 2);

        $agentName = $agentRow?->agent_name
            ?: ($first->payee_name
                ?: ($first->agent ? trim("{$first->agent->first_name} {$first->agent->last_name}") : ''));

        return [
            'doc' => 'referral',
            'vatType' => $vatType,
            'agent' => [
                'code' => $first->agent_code ?? $agentCode,
                'name' => $agentName,
                'level' => $levelLabel($first->agent?->level),
                'bankAccountNo' => $agentRow?->bank_account_no,
                'bankAccountName' => $agentRow?->bank_account_name,
            ],
            'rows' => $rows,
            'columnTotals' => [
                'netPremium' => round($sumNet, 2),
                'totalPremium' => round($sumTotal, 2),
                'referralAmt' => round($sumReferral, 2),
                'overrideAmt' => round($sumOverride, 2),
                'gross' => $grossTotal,
                'vat' => $vatTotal,
                'wht' => $whtTotal,
                'payable' => round($sumPayable, 2),
            ],
            'summary' => [
                'whtBase' => $whtBase,            // ยอดหัก ณ ที่จ่าย (3%) base
                'whtTotal' => $whtTotal,          // ยอดหัก ณ ที่จ่าย (3%)
                'salesPromo' => 0.0,              // เงินค่าส่งเสริมการขายอื่นๆ (reserved)
                'vatTotal' => $vatTotal,          // ภาษีมูลค่าเพิ่มทั้งหมด (VAT variants)
                'nonTaxDeduct' => $nonTaxDeduct,  // หักอื่นๆ (Non-tax)
                'netTransfer' => $netTransfer,    // ยอดเงินโอน
            ],
            'batch' => [
                'id' => $batch->id,
                'docNo' => $batch->reference_code,
                'periodLabel' => $batch->period_label,
                'status' => $batch->status,
                'from' => $batch->from_date?->toDateString(),
                'to' => $batch->to_date?->toDateString(),
            ],
        ];
    }

    /**
     * Flat reconciliation rows for the Excel/CSV export (spec §6.1). One row
     * per batch item with the snapshot amounts + agent + policy identifiers.
     * Read-only evidence — reflects the frozen batch snapshot, not a re-query.
     *
     * @return array<int, array<string, string|float|null>>
     */
    public function exportRows(CommissionPayoutBatch $batch): array
    {
        $items = $batch->items()
            ->with(['policy:id,policy_no,application_no,created_at,customer_id', 'policy.customer:id,first_name,last_name', 'agent:id,agent_code,first_name,last_name,vat_type'])
            ->orderBy('agent_code')
            ->get();

        // Per-agent adjustment totals for the deduct column.
        $adjByAgent = [];
        foreach ($batch->adjustments as $adj) {
            $key = $adj->agent_id ?? 0;
            $adjByAgent[$key] = ($adjByAgent[$key] ?? 0) + (float) $adj->amount;
        }

        $rows = [];
        foreach ($items as $it) {
            $cust = $it->policy?->customer;
            // Prefer the item's payee_name snapshot (frozen at create time) so a
            // later agent edit never rewrites an existing batch's export; fall back
            // to the live agent only for legacy items that predate the snapshot.
            $agentName = $it->payee_name
                ?: ($it->agent ? trim("{$it->agent->first_name} {$it->agent->last_name}") : '');
            $rows[] = [
                'application_no' => $it->policy?->application_no,
                'policy_no' => $it->policy?->policy_no,
                'create_date' => $it->policy?->created_at?->format('Y-m-d'),
                'agent_code' => $it->agent_code,
                'agent_name' => $agentName,
                'vat_type' => $it->vat_type,
                'customer_name' => $cust ? trim("{$cust->first_name} {$cust->last_name}") : null,
                'base_premium' => round((float) $it->snapshot_base_premium, 2),
                'main_commission' => round((float) $it->snapshot_agent_commission, 2),
                'rider_commission' => round((float) $it->snapshot_rider_commission, 2),
                'total_commission' => round($it->total(), 2),
                'amount_source' => $it->amount_source,
                'item_status' => $it->item_status,
                'payment_date' => $batch->payment_date?->format('Y-m-d'),
                'payment_reference' => $batch->payment_reference,
            ];
        }

        return $rows;
    }

    /** VAT filename tag per spec §5.1. */
    public function vatTag(string $vatType): string
    {
        return match ($vatType) {
            '2' => '(VAT_E)',
            '3' => '(VAT_I)',
            default => '',
        };
    }

    private function audit(int $tenantId, ?int $userId, string $action, string $target, array $metadata): void
    {
        AuditEntry::create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'occurred_at' => now(),
            'actor' => $userId ? (string) $userId : 'system',
            'action' => $action,
            'target' => $target,
            'result' => 'success',
            'metadata' => $metadata,
        ]);
    }

    // ── History / management reads ───────────────────────────────────────────

    /**
     * Paginated, filterable batch history. Filters: date range (on payment_date,
     * falling back to created_at), period_label, status, and a free-text query
     * matched against period label, note, and payment reference.
     *
     * @return array{rows: Collection, total: int, page: int, perPage: int}
     */
    public function history(int $tenantId, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['perPage'] ?? 25)));

        $q = CommissionPayoutBatch::query()->where('tenant_id', $tenantId);

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $q->where('status', $filters['status']);
        }
        if (! empty($filters['period'])) {
            $q->where('period_label', $filters['period']);
        }
        if (! empty($filters['fromDate'])) {
            $from = CarbonImmutable::parse($filters['fromDate'], 'Asia/Bangkok')->toDateString();
            $q->where(fn ($w) => $w->whereDate('payment_date', '>=', $from)
                ->orWhere(fn ($ww) => $ww->whereNull('payment_date')->whereDate('created_at', '>=', $from)));
        }
        if (! empty($filters['toDate'])) {
            $to = CarbonImmutable::parse($filters['toDate'], 'Asia/Bangkok')->toDateString();
            $q->where(fn ($w) => $w->whereDate('payment_date', '<=', $to)
                ->orWhere(fn ($ww) => $ww->whereNull('payment_date')->whereDate('created_at', '<=', $to)));
        }
        if (! empty($filters['q'])) {
            $needle = '%'.$filters['q'].'%';
            $q->where(fn ($w) => $w->where('period_label', 'like', $needle)
                ->orWhere('note', 'like', $needle)
                ->orWhere('payment_reference', 'like', $needle));
        }
        // C1 — "what did we pay agent Y" needs a per-agent filter (history is
        // batch-level; the q-search above only hits batch fields). Scope to
        // batches that paid this agent code (via the per-agent rows).
        if (! empty($filters['agentCode'])) {
            $code = (string) $filters['agentCode'];
            $q->whereExists(fn ($e) => $e->selectRaw('1')
                ->from('commission_payout_batch_agents as pba')
                ->whereColumn('pba.batch_id', 'commission_payout_batches.id')
                ->where('pba.agent_code', $code));
        }

        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /**
     * Reconciliation KPIs across the (optionally date-filtered) batch history.
     * Paid = sum of PAID batches; pending = APPROVED/DRAFT/GENERATED not yet
     * paid; reversed count; plus batch/agent tallies.
     *
     * @return array<string, mixed>
     */
    public function historySummary(int $tenantId, ?string $from = null, ?string $to = null): array
    {
        $q = CommissionPayoutBatch::query()->where('tenant_id', $tenantId);
        if ($from !== null) {
            $f = CarbonImmutable::parse($from, 'Asia/Bangkok')->toDateString();
            $q->where(fn ($w) => $w->whereDate('payment_date', '>=', $f)
                ->orWhere(fn ($ww) => $ww->whereNull('payment_date')->whereDate('created_at', '>=', $f)));
        }
        if ($to !== null) {
            $t = CarbonImmutable::parse($to, 'Asia/Bangkok')->toDateString();
            $q->where(fn ($w) => $w->whereDate('payment_date', '<=', $t)
                ->orWhere(fn ($ww) => $ww->whereNull('payment_date')->whereDate('created_at', '<=', $t)));
        }
        $batches = $q->get();

        $paid = $batches->where('status', CommissionPayoutBatch::STATUS_PAID);
        $pending = $batches->whereIn('status', [
            CommissionPayoutBatch::STATUS_DRAFT,
            CommissionPayoutBatch::STATUS_GENERATED,
            CommissionPayoutBatch::STATUS_APPROVED,
        ]);
        $reversed = $batches->where('status', CommissionPayoutBatch::STATUS_REVERSED);

        return [
            'batchCount' => $batches->count(),
            'paidBatchCount' => $paid->count(),
            'pendingBatchCount' => $pending->count(),
            'reversedBatchCount' => $reversed->count(),
            'paidAmount' => round((float) $paid->sum('total_amount'), 2),
            'pendingAmount' => round((float) $pending->sum('total_amount'), 2),
            'reversedAmount' => round((float) $reversed->sum('total_amount'), 2),
            'totalAgentsPaid' => (int) $paid->sum('total_agents'),
        ];
    }

    /**
     * The audit timeline for one batch — reads back the AuditEntry rows this
     * service writes (target = "batch:{id}"), joined to users for readable
     * actor names, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function auditTimeline(int $tenantId, int $batchId): array
    {
        return AuditEntry::query()
            ->leftJoin('users as u', 'u.id', '=', 'audit_entries.user_id')
            ->where('audit_entries.tenant_id', $tenantId)
            ->where('audit_entries.target', "batch:{$batchId}")
            ->where('audit_entries.action', 'like', 'commission_payout.%')
            ->orderBy('audit_entries.occurred_at')
            ->orderBy('audit_entries.id')
            ->get([
                'audit_entries.action', 'audit_entries.occurred_at', 'audit_entries.actor',
                'audit_entries.metadata', 'u.name as user_name',
            ])
            ->map(fn ($e) => [
                'action' => str_replace('commission_payout.', '', (string) $e->action),
                'at' => $e->occurred_at?->toIso8601String(),
                'actor' => $e->user_name ?: ($e->actor === 'system' ? 'system' : "user #{$e->actor}"),
                'metadata' => is_string($e->metadata) ? json_decode($e->metadata, true) : $e->metadata,
            ])
            ->all();
    }

    /**
     * Resolve a bank-transfer reference to the batch(es)/agent(s) that carry it
     * — for reconciling payouts against a bank statement. Matches both the
     * batch-level reference and per-agent references.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findByReference(int $tenantId, string $reference): array
    {
        $needle = '%'.$reference.'%';
        $hits = [];

        // Per-agent references.
        CommissionPayoutBatchAgent::query()
            ->where('tenant_id', $tenantId)
            ->where('payment_reference', 'like', $needle)
            ->with('batch:id,period_label,status,payment_date')
            ->get()
            ->each(function ($ar) use (&$hits): void {
                $hits[] = [
                    'batchId' => (string) $ar->batch_id,
                    'periodLabel' => $ar->batch?->period_label,
                    'status' => $ar->batch?->status,
                    'paymentDate' => $ar->batch?->payment_date?->toDateString(),
                    'agentCode' => $ar->agent_code,
                    'agentName' => $ar->agent_name,
                    'reference' => $ar->payment_reference,
                    'amount' => round((float) $ar->net_transfer, 2),
                    'level' => 'agent',
                ];
            });

        // Batch-level references (bulk pay).
        CommissionPayoutBatch::query()
            ->where('tenant_id', $tenantId)
            ->where('payment_reference', 'like', $needle)
            ->get()
            ->each(function ($b) use (&$hits): void {
                $hits[] = [
                    'batchId' => (string) $b->id,
                    'periodLabel' => $b->period_label,
                    'status' => $b->status,
                    'paymentDate' => $b->payment_date?->toDateString(),
                    'agentCode' => null,
                    'agentName' => null,
                    'reference' => $b->payment_reference,
                    'amount' => round((float) $b->total_amount, 2),
                    'level' => 'batch',
                ];
            });

        return $hits;
    }
}
