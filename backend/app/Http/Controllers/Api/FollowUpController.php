<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SqlDialect;
use App\Models\PendingChange;
use App\Models\Tenant;
use App\Services\Policy\PolicyVerification;
use App\Services\Policy\PremiumDue;
use App\Support\Freelook;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FollowUpController extends Controller
{
    private const CATEGORIES = ['approval', 'no_policy_no', 'not_delivered', 'freelook', 'unpaid', 'premium_due', 'no_commission', 'cancelled', 'verify'];

    /**
     * When set (by the agent-scoped subclass), every policy query is additionally
     * restricted to this agent's own policies (policies.writing_agent_id). Null =
     * admin behaviour: all tenant data, unchanged.
     */
    protected ?int $agentScopeId = null;

    /**
     * The `verify` category reads the pending-changes approval queue, which is an
     * admin workflow with no per-agent ownership column. The agent-scoped subclass
     * sets this false to drop the category entirely.
     */
    protected bool $allowVerify = true;

    /** Categories visible in this context (drops `verify` when not allowed). */
    protected function categories(): array
    {
        return $this->allowVerify
            ? self::CATEGORIES
            : array_values(array_filter(self::CATEGORIES, fn ($c) => $c !== 'verify'));
    }

    /** ทวงเบี้ยรายปี — days before the anniversary to start surfacing the policy. */
    private const PREMIUM_DUE_LEAD_DAYS = 30;

    private const SUBMIT_EVENTS = "'submittedFromDraft','convertedToApplication','submittedToCarrier'";

    private const AGING_BUCKETS = ['0-7' => [0, 7], '8-30' => [8, 30], '30+' => [31, null]];

    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id', $request->user()->tenant_id);
        $tenant = Tenant::query()->find($tenantId);
        $category = (string) $request->input('category', 'approval');
        if (! in_array($category, $this->categories(), true)) {
            $category = 'approval';
        }
        $stage = (string) $request->input('stage', '');
        $aging = (string) $request->input('aging', '');
        $reviewed = $request->boolean('reviewed');
        $search = trim((string) $request->input('q', ''));
        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min(500, (int) $request->input('perPage', 100)));

        $counts = [];
        foreach ($this->categories() as $c) {
            $counts[$c] = $c === 'verify'
                ? $this->verifyQuery($tenantId)->count()
                : (int) $this->baseQuery($tenantId, $c, $tenant, '', false)->count();
        }

        if ($category === 'verify') {
            return $this->verifyIndex($tenantId, $counts, $aging);
        }

        $base = fn () => $this->search($this->baseQuery($tenantId, $category, $tenant, $stage, $reviewed), $search);
        $agingExpr = $this->agingExpr($category, $stage);

        $agingCounts = [];
        foreach (self::AGING_BUCKETS as $key => [$from, $to]) {
            $agingCounts[$key] = (int) $this->bucket($base(), $agingExpr, $from, $to)->count();
        }

        $q = $base();
        if (isset(self::AGING_BUCKETS[$aging])) {
            [$from, $to] = self::AGING_BUCKETS[$aging];
            $this->bucket($q, $agingExpr, $from, $to);
        }

        $rows = $q->select([
            'p.id', 'p.policy_no', 'p.application_no', 'p.status',
            'p.effective_date', 'p.expiry_date', 'p.issue_date', 'p.received_date', 'p.mailing_date',
            'p.shipped_date', 'p.delivered_date', 'p.sales_channel',
            'p.freelook_end_date', 'p.freelook_doc_sent_at', 'p.freelook_doc_signed_at', 'p.freelook_doc_returned_at',
            'p.cancel_date', 'p.cancel_status', 'p.cancellation_reviewed_at',
            'p.cancel_check_refund', 'p.cancel_check_clawback', 'p.cancel_check_carrier_deduct',
            'p.comm_carrier_to_hub_amount', 'p.comm_hub_to_agent_amount',
            // ค้างชำระ display: prefer the installment overdue figures (ov); fall
            // back to the non-installment outstanding (os) so a fully-unpaid annual
            // policy shows its owed amount with a count of 1 and its effective date.
            DB::raw('COALESCE(ov.oldest_due, os.oldest_due) as oldest_due'),
            DB::raw('COALESCE(ov.overdue_count, CASE WHEN os.policy_id IS NOT NULL THEN 1 ELSE NULL END) as overdue_count'),
            // The installment overdue sum (ov.overdue_amount) is Σ amount_due of
            // overdue งวด. A premium-change endorsement rebuilds the schedule while
            // unbilled, so the งวด already reflect it; adding endorsementTotal here
            // would double-count (see PremiumDue::due() note). Leave as the งวด sum
            // so this stays in step with PremiumDue::due().
            DB::raw('COALESCE(ov.overdue_amount, os.outstanding) as overdue_amount'),
            'pr.type as product_type', 'pr.sub_category_2 as product_sc2',
            'c.customer_code', DB::raw("COALESCE(NULLIF(c.phone, ''), c.tel_phone) as customer_phone"),
            DB::raw("CONCAT_WS(' ', c.first_name, c.last_name) as customer_name"),
            'a.agent_code', DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
            'ca.name as carrier_name', 'pr.name as product_name',
            'p.premium_paying_term', 'pr.pay_years',
            DB::raw($this->nextAnniversarySql().' as next_premium_due'),
            DB::raw(self::TERM_SQL.' as effective_term'),
            DB::raw(SqlDialect::yearsBetween('p.effective_date', $this->nextAnniversarySql()).' as next_premium_year'),
            DB::raw("{$agingExpr} as aging_days"),
        ])
            ->orderByRaw("{$agingExpr} IS NULL")
            ->orderByDesc(DB::raw($agingExpr))
            ->orderByDesc('p.id');

        // Paginate instead of the old ->limit(500) cap, which made items past the
        // first 500 reachable only via search. Order stays aging-DESC (oldest /
        // most-overdue first), so paging walks the queue in priority order.
        $paginator = $rows->paginate($perPage, ['*'], 'page', $page);
        $items = collect($paginator->items())->map(fn ($r): array => $this->row($r, $category, $tenant));

        return response()->json([
            'data' => $items,
            'meta' => [
                'category' => $category,
                'counts' => $counts,
                'aging' => $agingCounts,
                'stages' => $this->stageCounts($tenantId, $category, $tenant, $reviewed),
                'verifyEnabled' => $this->allowVerify && PolicyVerification::enabled($tenantId),
                'noCommissionWindowDays' => (int) ($tenant?->no_commission_window_days ?? 180),
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => $paginator->lastPage(),
            ],
        ]);
    }

    private function row(object $r, string $category, ?Tenant $tenant): array
    {
        return [
            'policyId' => (string) $r->id,
            'policyNo' => $r->policy_no,
            'applicationNo' => $r->application_no,
            'status' => $r->status,
            'customerCode' => $r->customer_code,
            'customerName' => $r->customer_name,
            'customerPhone' => $r->customer_phone,
            'agentCode' => $r->agent_code,
            'agentName' => $r->agent_name,
            'carrierName' => $r->carrier_name,
            'productName' => $r->product_name,
            'effectiveDate' => $r->effective_date,
            'issueDate' => $r->issue_date,
            'receivedDate' => $r->received_date,
            'mailingDate' => $r->mailing_date,
            'shippedDate' => $r->shipped_date ?? $r->mailing_date,
            'deliveredDate' => $r->delivered_date,
            'salesChannel' => $r->sales_channel,
            'freelookEndDate' => $r->freelook_end_date,
            'freelookDocSentAt' => $r->freelook_doc_sent_at,
            'freelookDocSignedAt' => $r->freelook_doc_signed_at,
            'freelookDocReturnedAt' => $r->freelook_doc_returned_at,
            'cancelDate' => $r->cancel_date,
            'cancelStatus' => $r->cancel_status,
            'cancellationReviewedAt' => $r->cancellation_reviewed_at,
            'cancelChecks' => [
                'refund' => $r->cancel_check_refund,
                'clawback' => $r->cancel_check_clawback,
                'carrierDeduct' => $r->cancel_check_carrier_deduct,
            ],
            // Date only (strip any time component the driver's date-cast adds).
            'oldestDueDate' => $r->oldest_due !== null ? substr((string) $r->oldest_due, 0, 10) : null,
            'overdueCount' => $r->overdue_count !== null ? (int) $r->overdue_count : 0,
            'overdueAmount' => $r->overdue_amount !== null ? round((float) $r->overdue_amount, 2) : 0.0,
            // ทวงเบี้ยรายปี — surfaced for the premium_due category.
            'nextPremiumDue' => $r->next_premium_due ?? null,
            'nextPremiumYear' => isset($r->next_premium_year) && $r->next_premium_year !== null ? (int) $r->next_premium_year : null,
            'premiumTerm' => isset($r->effective_term) && $r->effective_term !== null ? (int) $r->effective_term : null,
            'agingDays' => $r->aging_days !== null ? max(0, (int) $r->aging_days) : null,
            'alsoIn' => $this->otherCategories($r, $category, $tenant),
        ];
    }

    private function verifyIndex(int $tenantId, array $counts, string $aging): JsonResponse
    {
        $all = $this->verifyQuery($tenantId)->with(['maker:id,name', 'policy'])->orderBy('id')->get();
        $rows = $all->map(function (PendingChange $c): array {
            $row = PolicyVerification::row($c);
            $row['agingDays'] = (int) $c->created_at?->startOfDay()->diffInDays(now()->startOfDay());

            return $row;
        });
        $agingCounts = [];
        foreach (self::AGING_BUCKETS as $key => [$from, $to]) {
            $agingCounts[$key] = $rows->filter(fn ($r) => $r['agingDays'] >= $from && ($to === null || $r['agingDays'] <= $to))->count();
        }
        if (isset(self::AGING_BUCKETS[$aging])) {
            [$from, $to] = self::AGING_BUCKETS[$aging];
            $rows = $rows->filter(fn ($r) => $r['agingDays'] >= $from && ($to === null || $r['agingDays'] <= $to));
        }

        return response()->json([
            'data' => $rows->sortByDesc('agingDays')->values(),
            'meta' => [
                'category' => 'verify',
                'counts' => $counts,
                'aging' => $agingCounts,
                'stages' => [],
                'verifyEnabled' => PolicyVerification::enabled($tenantId),
            ],
        ]);
    }

    private function verifyQuery(int $tenantId)
    {
        return PendingChange::query()
            ->where('tenant_id', $tenantId)
            ->where('entity_type', PolicyVerification::ENTITY)
            ->where('status', PendingChange::STATUS_PENDING);
    }

    private function stageCounts(int $tenantId, string $category, ?Tenant $tenant, bool $reviewed): array
    {
        $stages = match ($category) {
            'not_delivered' => ['', 'in_transit'],
            'freelook' => ['', 'not_sent', 'awaiting_return', 'near_end', 'no_delivery_date'],
            'cancelled' => [],
            default => [],
        };
        $out = [];
        foreach ($stages as $s) {
            $out[$s === '' ? 'all' : $s] = (int) $this->baseQuery($tenantId, $category, $tenant, $s, $reviewed)->count();
        }
        if ($category === 'cancelled') {
            $out['unreviewed'] = (int) $this->baseQuery($tenantId, 'cancelled', $tenant, '', false)->count();
            $out['reviewed'] = (int) $this->baseQuery($tenantId, 'cancelled', $tenant, '', true)->count();
        }

        return $out;
    }

    private function search(Builder $q, string $search): Builder
    {
        if ($search === '') {
            return $q;
        }
        $like = "%{$search}%";

        return $q->where(function ($w) use ($like): void {
            $w->where('p.policy_no', 'like', $like)
                ->orWhere('p.application_no', 'like', $like)
                ->orWhereRaw("CONCAT_WS(' ', c.first_name, c.last_name) LIKE ?", [$like])
                ->orWhere('c.customer_code', 'like', $like)
                ->orWhere('a.agent_code', 'like', $like);
        });
    }

    private function bucket(Builder $q, string $expr, int $from, ?int $to): Builder
    {
        $q->whereRaw("{$expr} >= ?", [$from]);
        if ($to !== null) {
            $q->whereRaw("{$expr} <= ?", [$to]);
        }

        return $q;
    }

    /**
     * SQL for the effective premium-paying term (policy override → product
     * pay_years) and the next annual anniversary date. Mirrors
     * App\Services\Policy\PremiumAnniversary so the list query and the cron
     * agree. "elapsed whole years since effective" → the next anniversary is
     * effective_date + (elapsed) years if that is still in the future,
     * otherwise + (elapsed + 1).
     */
    private const TERM_SQL = 'COALESCE(NULLIF(p.premium_paying_term, 0), NULLIF(pr.pay_years, 0))';

    private function nextAnniversarySql(): string
    {
        $today = now()->toDateString();
        // completed years from effective_date to today
        $yrs = SqlDialect::yearsBetween('p.effective_date', "'{$today}'");
        // that anniversary this year; +1 year if it has already passed
        $annThisYear = SqlDialect::dateAddYears('p.effective_date', $yrs);
        $bump = SqlDialect::ifThen("{$annThisYear} < '{$today}'", '1', '0');

        return SqlDialect::dateAddYears('p.effective_date', "({$yrs}) + {$bump}");
    }

    /**
     * ทวงเบี้ยรายปี — active/issued policies on a premium-paying term whose next
     * anniversary falls within the lead window AND whose term is not yet
     * complete (the anniversary year index must be ≤ the term).
     */
    private function premiumDueBranch(Builder $q): Builder
    {
        $today = now()->toDateString();
        $windowEnd = now()->addDays(self::PREMIUM_DUE_LEAD_DAYS)->toDateString();
        $next = $this->nextAnniversarySql();

        return $q
            ->whereNotNull('p.effective_date')
            ->whereRaw(self::TERM_SQL.' IS NOT NULL')
            ->whereRaw("{$next} BETWEEN ? AND ?", [$today, $windowEnd])
            // anniversary year index (= years from effective to that date) must
            // be within the paying term; past the term is จ่ายครบ.
            ->whereRaw(SqlDialect::yearsBetween('p.effective_date', $next).' BETWEEN 1 AND '.self::TERM_SQL);
    }

    private function agingExpr(string $category, string $stage): string
    {
        // Each arm returns a complete reference-date EXPRESSION. Multi-candidate
        // arms wrap their fallbacks in COALESCE here; single-expression arms
        // (no_commission, premium_due) stay bare — COALESCE needs ≥2 args, and a
        // 1-arg COALESCE, which MySQL tolerates, is a hard error on sqlite.
        $ref = match ($category) {
            'approval' => 'COALESCE((SELECT MAX(pe.occurred_at) FROM policy_events pe WHERE pe.policy_id = p.id AND pe.type IN ('.self::SUBMIT_EVENTS.')), p.app_date, p.updated_at)',
            'no_policy_no' => 'COALESCE(p.approved_date, p.issue_date, p.effective_date)',
            'not_delivered' => $stage === 'in_transit' ? 'COALESCE(p.shipped_date, p.mailing_date)' : 'COALESCE(p.received_date, p.issue_date, p.effective_date)',
            'freelook' => $stage === 'awaiting_return' ? 'p.freelook_doc_sent_at' : 'COALESCE(p.freelook_doc_sent_at, p.delivered_date, p.issue_date, p.effective_date)',
            'unpaid' => 'COALESCE(ov.oldest_due, os.oldest_due)',
            'premium_due' => $this->nextAnniversarySql(),
            'no_commission' => 'p.effective_date',
            'cancelled' => 'COALESCE(p.cancel_date, p.updated_at)',
            default => 'p.updated_at',
        };

        $today = now()->toDateString();

        return SqlDialect::dateDiff("'{$today}'", $ref);
    }

    private function overdueSub(int $tenantId)
    {
        return DB::table('policy_installments')
            ->where('tenant_id', $tenantId)
            ->where('status', '!=', 'paid')
            ->where('due_date', '<=', now()->toDateString())
            ->groupBy('policy_id')
            ->select([
                'policy_id',
                DB::raw('MIN(due_date) as oldest_due'),
                DB::raw('COUNT(*) as overdue_count'),
                DB::raw('SUM(amount_due - COALESCE(amount_paid, 0)) as overdue_amount'),
            ]);
    }

    /**
     * Outstanding for NON-installment policies (the กรมธรรม์ with no schedule
     * rows at all) — the gap `ov` can't see. due − paid >= ฿1, using the same
     * PremiumDue ingredients as the ติดตามเงิน list so the two stay in step:
     *   - due   = PremiumDue::dueNonInstallmentSql (base/gross/endorsement)
     *   - paid  = PremiumDue::PAID_TOTAL_SQL
     *   - legacy-settled rows (imported, zero payments) are treated as paid and
     *     excluded, exactly like PremiumDue::paid().
     * Oldest-due anchor is the effective date (when the premium fell due).
     */
    private function unpaidOutstandingSub(int $tenantId)
    {
        $endorse = PremiumDue::ENDORSEMENT_TOTAL_SQL;
        $due = PremiumDue::dueNonInstallmentSql($endorse);
        $paid = PremiumDue::PAID_TOTAL_SQL;
        $paidCount = PremiumDue::PAID_COUNT_SQL;

        return DB::table('policies as p')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereIn('p.status', ['active', 'issued'])
            // No installment schedule → ov can never catch it; those policies are
            // handled entirely by the installment overdue subquery.
            ->whereNotExists(fn ($e) => $e->select(DB::raw(1))
                ->from('policy_installments as pi')->whereColumn('pi.policy_id', 'p.id'))
            // Legacy + zero payments = settled (PremiumDue::paid), not outstanding.
            ->where(fn ($w) => $w->where('p.imported_from_legacy', false)
                ->orWhereRaw("{$paidCount} > 0"))
            ->whereRaw("ROUND({$due} - {$paid}, 2) >= 1")
            ->select([
                'p.id as policy_id',
                DB::raw('p.effective_date as oldest_due'),
                DB::raw("ROUND({$due} - {$paid}, 2) as outstanding"),
            ]);
    }

    private function baseQuery(int $tenantId, string $category, ?Tenant $tenant, string $stage, bool $reviewed): Builder
    {
        $today = now()->toDateString();
        $q = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'p.carrier_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            ->leftJoinSub($this->overdueSub($tenantId), 'ov', 'ov.policy_id', '=', 'p.id')
            ->leftJoinSub($this->unpaidOutstandingSub($tenantId), 'os', 'os.policy_id', '=', 'p.id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at');

        // Agent-scoped view: restrict to the agent's own policies. Admin path
        // leaves $agentScopeId null and sees all tenant data (unchanged).
        if ($this->agentScopeId !== null) {
            $q->where('p.writing_agent_id', $this->agentScopeId);
        }

        return match ($category) {
            'approval' => $q->where('p.status', 'submitted'),
            'no_policy_no' => $q->whereIn('p.status', ['approved', 'active', 'issued'])
                ->where(fn ($w) => $w->whereNull('p.policy_no')->orWhere('p.policy_no', '')),
            'not_delivered' => $stage === 'in_transit'
                ? $q->whereIn('p.status', ['issued', 'active'])->whereRaw('COALESCE(p.shipped_date, p.mailing_date) IS NOT NULL')->whereNull('p.delivered_date')
                : $q->whereIn('p.status', ['issued', 'active'])->whereNull('p.shipped_date')->whereNull('p.mailing_date'),
            'freelook' => $this->freelookStage(Freelook::whereLife($q->whereIn('p.status', ['issued', 'active'])->whereNull('p.freelook_doc_returned_at'))
                ->where(fn ($w) => $w->whereNull('p.freelook_end_date')->orWhere('p.freelook_end_date', '>=', now()->subDays(30)->toDateString())), $stage, $today),
            // ค้างชำระ: any in-force policy with a real outstanding balance —
            // overdue งวด (ov, installment policies) OR a non-installment policy
            // whose premium is still owed (os). Mirrors the ติดตามเงิน list so a
            // fully-unpaid annual policy isn't silently missing from งานค้าง.
            // A LEGACY (migrated) policy with zero payment rows was paid before
            // migration (it just has no PolicyPayment row) — treat it as settled,
            // not outstanding, so it is never chased here. (The subquery's own
            // legacy filter doesn't survive the correlated-join context on every
            // driver, so guard it explicitly at the category level too.)
            'unpaid' => $q->whereIn('p.status', ['active', 'issued'])
                ->where(fn ($w) => $w->whereNotNull('ov.policy_id')->orWhereNotNull('os.policy_id'))
                ->where(fn ($w) => $w->where('p.imported_from_legacy', false)
                    ->orWhereRaw(PremiumDue::PAID_COUNT_SQL.' > 0')),
            'premium_due' => $this->premiumDueBranch($q->whereIn('p.status', ['active', 'issued'])),
            'no_commission' => $q->where('p.status', 'active')
                ->whereNotNull('p.policy_no')->where('p.policy_no', '!=', '')
                ->whereRaw('COALESCE(p.shipped_date, p.mailing_date) IS NOT NULL')
                ->where('p.effective_date', '>=', now()->subDays((int) ($tenant?->no_commission_window_days ?? 180))->toDateString())
                // Flag any policy whose commission is MISSING OR ZERO on either
                // leg. We can't rely on a NULL rate alone: the legacy import
                // zero-fills blank source commission, so a genuinely-unset
                // commission arrives as 0, not NULL. Flagging 0 too surfaces
                // those (incl. Life/general policies that should carry a rate but
                // show ฿0). Legitimately-zero lines (พรบ / ต่อภาษี) also appear —
                // staff dismiss them — which is the accepted trade-off for not
                // silently hiding a real missing-commission policy.
                ->where(fn ($w) => $w
                    ->where(fn ($c) => $c->whereNull('p.comm_carrier_to_hub_rate')->orWhere('p.comm_carrier_to_hub_rate', '<=', 0))
                    ->orWhere(fn ($c) => $c->whereNull('p.comm_hub_to_agent_rate')->orWhere('p.comm_hub_to_agent_rate', '<=', 0))),
            'cancelled' => $reviewed
                ? $q->where('p.status', 'cancelled')->whereNotNull('p.cancellation_reviewed_at')
                : $q->where('p.status', 'cancelled')->whereNull('p.cancellation_reviewed_at'),
            default => $q->whereRaw('1=0'),
        };
    }

    private function freelookStage(Builder $q, string $stage, string $today): Builder
    {
        return match ($stage) {
            'not_sent' => $q->whereNull('p.freelook_doc_sent_at'),
            'awaiting_return' => $q->whereNotNull('p.freelook_doc_sent_at'),
            'near_end' => $q->whereDate('p.freelook_end_date', '>=', $today)->whereDate('p.freelook_end_date', '<=', now()->addDays(7)->toDateString()),
            'no_delivery_date' => $q->whereNull('p.delivered_date'),
            default => $q,
        };
    }

    private function otherCategories(object $r, string $current, ?Tenant $tenant): array
    {
        $hits = [];
        $status = (string) $r->status;
        $inForce = in_array($status, ['active', 'issued'], true);
        $awaitingNumber = in_array($status, ['approved', 'active', 'issued'], true);
        $noPolicyNo = ($r->policy_no === null || $r->policy_no === '');
        $noComm = ($r->comm_carrier_to_hub_amount === null || (float) $r->comm_carrier_to_hub_amount == 0.0
            || $r->comm_hub_to_agent_amount === null || (float) $r->comm_hub_to_agent_amount == 0.0);
        $isLife = in_array((string) $r->product_type, Freelook::LIFE_TYPES, true) && strtolower((string) $r->product_sc2) !== 'motor';
        $window = now()->subDays((int) ($tenant?->no_commission_window_days ?? 180))->toDateString();

        if ($status === 'submitted') {
            $hits['approval'] = true;
        }
        if ($awaitingNumber && $noPolicyNo) {
            $hits['no_policy_no'] = true;
        }
        if ($inForce && $r->shipped_date === null && $r->mailing_date === null) {
            $hits['not_delivered'] = true;
        }
        if ($inForce && $isLife && $r->freelook_doc_returned_at === null) {
            $hits['freelook'] = true;
        }
        if ($inForce && $r->oldest_due !== null) {
            $hits['unpaid'] = true;
        }
        if ($status === 'active' && ! $noPolicyNo && ($r->shipped_date !== null || $r->mailing_date !== null) && $noComm
            && $r->effective_date !== null && (string) $r->effective_date >= $window) {
            $hits['no_commission'] = true;
        }
        if ($status === 'cancelled' && $r->cancellation_reviewed_at === null) {
            $hits['cancelled'] = true;
        }

        unset($hits[$current]);

        return array_keys($hits);
    }
}
