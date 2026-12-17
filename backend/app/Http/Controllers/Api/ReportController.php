<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Support\PolicyPeriodLabel;
use App\Support\SqlDialect;
use App\Support\RenewalFollowUpOptions;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Analytics endpoints — direct-query implementations of the `v_*` reporting
 * views from `insurehub_legacy`, ported to the Laravel schema. All queries
 * scope by `tenant_id` and paginate/limit their output. No writes.
 *
 * Design note: these are read-heavy screens (renewal pipeline, agent
 * scorecard) and use raw joins + aggregations rather than Eloquent
 * relations so we can control indexes and returned columns precisely.
 */
class ReportController extends ApiController
{
    /**
     * Renewal pipeline queue — policies expiring in a date window.
     *
     * Filters (all optional, all server-applied):
     *   from, to       — expiry_date range (YYYY-MM-DD). Missing bounds
     *                    default to today / today+days.
     *   days           — legacy shorthand for a rolling window; used only
     *                    when `from` AND `to` are both absent.
     *   carrierId, productId, productType, insureType — exact match filters
     *   q              — free-text across name/policyNo/applicationNo/
     *                    plate/customerCode + phone (digits-only)
     *   page, perPage  — server pagination (default 50, cap 500)
     *
     * The `summary` block reflects the filtered set (not the page), so
     * "total in window" and "urgent (≤7 days)" are correct KPIs.
     */
    public function expiringSoon(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        [$from, $to, $days] = $this->resolveExpiryWindow($request);

        // Base query — same joins as before, plus the renewal-event
        // sub-selects used by the UI's "contacted / notice sent / started"
        // status chips.
        $followupDue = $request->boolean('followupDue');
        $base = $this->expiringSoonBaseQuery($tenantId, $from, $to, ! $followupDue);
        $this->applyExpiringSoonFilters($base, $request);
        if ($followupDue) {
            $this->onlyFollowupDue($base);
        }

        // Summary is computed against the FILTERED query (before pagination).
        // We clone and REPLACE the SELECT list — otherwise the base's row-
        // columns get mixed with the aggregate and MySQL's only_full_group_by
        // rejects the query.
        $summaryQ = clone $base;
        $summaryQ->columns = null;
        $summary = $summaryQ
            // A1 — "ด่วน ≤7 วัน" = expiring within a week (call today). The old
            // `DATEDIFF <= 7` had no lower bound, so every already-lapsed policy
            // (negative days) counted as urgent — in the grace window the urgent
            // count ballooned to 303 (229 of them long-expired). Bound to 0..7.
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN '.SqlDialect::dateDiff('p.expiry_date', SqlDialect::currentDate()).' BETWEEN 0 AND 7 THEN 1 ELSE 0 END) as urgent')
            ->first();

        $dueQ = $this->expiringSoonBaseQuery($tenantId, $from, $to, false);
        $this->applyExpiringSoonFilters($dueQ, $request);
        $this->onlyFollowupDue($dueQ);
        $dueQ->columns = null;
        $followupDueCount = (int) $dueQ->count();

        // Sortable columns — whitelisted so callers can't order by arbitrary
        // SQL. Default is expiry-date ascending (soonest first).
        $sortMap = [
            'expiryDate' => 'p.expiry_date',
            'annualPremium' => 'p.annual_premium',
            'customerName' => 'c.first_name',
        ];
        $sortBy = $sortMap[$request->input('sortBy', 'expiryDate')] ?? 'p.expiry_date';
        $sortDir = strtolower((string) $request->input('sortDir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $explicitSort = $request->filled('sortBy');

        $perPage = $this->perPage($request, 50, 500);
        $paginator = $base
            // Tier-2 #3 — now that recently-lapsed (expired) policies are in the
            // queue, a plain expiry_date asc would float the MOST-expired to the top
            // and bury the upcoming renewals (the primary task). On the default
            // sort, rank upcoming-or-today (days_remaining >= 0) ahead of lapsed
            // ones, then by nearest expiry within each band. An explicit sortBy
            // from the UI is still honoured as-is.
            ->when(! $explicitSort, fn ($q) => $q
                ->orderByRaw('CASE WHEN '.SqlDialect::dateDiff('p.expiry_date', SqlDialect::currentDate()).' >= 0 THEN 0 ELSE 1 END')
                ->orderBy('p.expiry_date', 'asc'))
            ->when($explicitSort, fn ($q) => $q->orderBy($sortBy, $sortDir))
            ->orderBy('p.id') // deterministic tiebreak within equal sort values
            ->paginate($perPage);

        $labels = PolicyPeriodLabel::forListRows($paginator->items());
        $items = collect($paginator->items())->map(fn ($r) => [
            'policyId' => (string) $r->id,
            'policyYear' => (int) ($r->policy_year ?? 1),
            'periodLabel' => $labels[(string) $r->id] ?? null,
            'renewedPolicyId' => $r->renewed_policy_id !== null ? (string) $r->renewed_policy_id : null,
            'renewedApplicationNo' => $r->renewed_application_no,
            'renewedStatus' => $r->renewed_status,
            'applicationNo' => $r->application_no,
            'policyNo' => $r->policy_no,
            'expiryDate' => $r->expiry_date,
            'daysRemaining' => (int) $r->days_remaining,
            'annualPremium' => (float) $r->annual_premium,
            'customerCode' => $r->customer_code,
            'customerName' => $r->customer_name,
            'customerEmail' => $r->customer_email,
            'customerPhone' => $r->customer_phone,
            'customerType' => $r->customer_type,
            'agentCode' => $r->agent_code,
            'agentName' => $r->agent_name,
            'agentEmail' => $r->agent_email,
            'carrierId' => $r->carrier_id_out !== null ? (string) $r->carrier_id_out : null,
            'carrierCode' => $r->carrier_code,
            'carrierName' => $r->carrier_name,
            'carrierEmail' => $r->carrier_email,
            'carrierInsureType' => $r->carrier_insure_type,
            'productId' => $r->product_id_out !== null ? (string) $r->product_id_out : null,
            'productCode' => $r->product_code,
            'productName' => $r->product_name,
            'productType' => $r->product_type,
            'productMainRider' => $r->product_main_rider,
            'productCategory' => $r->product_category,
            'productSubCategory' => $r->product_sub_category,
            'motorLicenseNo' => $r->motor_license_no,
            'motorVehicle' => trim(($r->motor_vehicle_brand ?? '').' '.($r->motor_vehicle_model ?? '')) ?: null,
            'lastFollowup' => $r->lf_id !== null ? [
                'id' => (string) $r->lf_id,
                'at' => $r->lf_created_at,
                'channel' => $r->lf_channel,
                'result' => $r->lf_result,
                'reasonCode' => $r->lf_reason_code,
                'reasonLabel' => RenewalFollowUpOptions::reasonLabel($r->lf_reason_code),
                'note' => $r->lf_note,
                'nextAt' => $r->lf_next_at,
                'byName' => $r->lf_by_name,
            ] : null,
            'lastContactedAt' => $r->last_contacted_at,
            'lastNoticeSentAt' => $r->last_notice_sent_at,
            'renewalStartedAt' => $r->renewal_started_at,
            'quoteRequestedAt' => $r->quote_requested_at,
            'quoteReceivedAt' => $r->quote_received_at,
            'quotePreparedAt' => $r->quote_prepared_at,
            'quoteSentAt' => $r->quote_sent_at,
            'renewalDeclinedAt' => $r->renewal_declined_at,
            'renewalStage' => $this->renewalStage($r),
        ]);

        return response()->json([
            'data' => $items,
            'meta' => [
                'days' => $days,
                'from' => $from,
                'to' => $to,
                'currentPage' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => $paginator->lastPage(),
            ],
            'summary' => [
                'totalInWindow' => (int) ($summary->total ?? 0),
                'urgentCount' => (int) ($summary->urgent ?? 0),
                'followupDueCount' => $followupDueCount,
            ],
        ]);
    }

    /**
     * Build the base joined query for the renewal-pipeline endpoints. Keeps
     * the FROM/JOIN chain identical between the JSON and PDF exports.
     */
    private function expiringSoonBaseQuery(int $tenantId, string $from, string $to, bool $withWindow = true): Builder
    {
        $latestContacted = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'))
            ->where('type', 'renewalContacted')
            ->groupBy('policy_id');
        $latestNoticeSent = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'))
            ->where('type', 'renewalNoticeSent')
            ->groupBy('policy_id');
        $latestRenewStarted = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'))
            ->where('type', 'renewalStarted')
            ->groupBy('policy_id');
        // Quotation-workflow events (Phase A of the renewal quotation pipeline).
        // Each is a MAX(occurred_at) so the renewalStage is derived from the
        // latest touchpoint of each kind without a mutable status column.
        $latestQuoteRequested = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'))
            ->where('type', 'renewalQuoteRequested')
            ->groupBy('policy_id');
        $latestQuoteReceived = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'))
            ->where('type', 'renewalQuoteReceived')
            ->groupBy('policy_id');
        $latestQuotePrepared = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'))
            ->where('type', 'renewalQuotePrepared')
            ->groupBy('policy_id');
        $latestQuoteSent = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'))
            ->where('type', 'renewalQuoteSent')
            ->groupBy('policy_id');
        $latestDeclined = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(occurred_at) as latest'), DB::raw('MAX(id) as latest_id'))
            ->where('type', 'renewalDeclined')
            ->groupBy('policy_id');
        $latestReopened = DB::table('policy_events')
            ->select('policy_id', DB::raw('MAX(id) as latest_id'))
            ->where('type', 'renewalReopened')
            ->groupBy('policy_id');
        $latestFollowup = DB::table('renewal_followups')
            ->select('policy_id', DB::raw('MAX(id) as last_id'))
            ->groupBy('policy_id');
        $renewalChildren = DB::table('policies')
            ->whereNotNull('ref_app_to_id')
            ->select(
                'ref_app_to_id',
                // Count only LIVE children — a cancelled/rejected/deleted renewal
                // must NOT keep the source stuck at "renewed" (its stage reverts
                // to not_started when the renewal is cancelled).
                DB::raw("SUM(CASE WHEN deleted_at IS NULL AND status NOT IN ('cancelled','rejected') THEN 1 ELSE 0 END) as any_children"),
                DB::raw("MAX(CASE WHEN deleted_at IS NULL AND status NOT IN ('cancelled','rejected') THEN id END) as live_child_id"),
            )
            ->groupBy('ref_app_to_id');

        $query = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'p.carrier_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            ->leftJoinSub($latestContacted, 'ev_c', fn ($j) => $j->on('ev_c.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestNoticeSent, 'ev_n', fn ($j) => $j->on('ev_n.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestRenewStarted, 'ev_r', fn ($j) => $j->on('ev_r.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestQuoteRequested, 'ev_qr', fn ($j) => $j->on('ev_qr.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestQuoteReceived, 'ev_qrc', fn ($j) => $j->on('ev_qrc.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestQuotePrepared, 'ev_qp', fn ($j) => $j->on('ev_qp.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestQuoteSent, 'ev_qs', fn ($j) => $j->on('ev_qs.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestDeclined, 'ev_dc', fn ($j) => $j->on('ev_dc.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestReopened, 'ev_ro', fn ($j) => $j->on('ev_ro.policy_id', '=', 'p.id'))
            ->leftJoinSub($latestFollowup, 'lfm', fn ($j) => $j->on('lfm.policy_id', '=', 'p.id'))
            ->leftJoin('renewal_followups as lf', 'lf.id', '=', 'lfm.last_id')
            ->leftJoin('users as lfu', 'lfu.id', '=', 'lf.created_by_user_id')
            ->leftJoinSub($renewalChildren, 'rn', fn ($j) => $j->on('rn.ref_app_to_id', '=', 'p.id'))
            ->leftJoin('policies as rnp', 'rnp.id', '=', 'rn.live_child_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            // Tier-2 #3 — the renewal queue hard-filtered status='active', so a
            // policy that lapsed (status='expired') dropped out and could never be
            // renewed from the queue, even though Policy::RENEWABLE_STATUSES and
            // RenewalService both treat 'expired' as renewable. Include expired
            // policies (the from-window is widened by a grace period in
            // resolveExpiryWindow so recently-lapsed ones surface).
            ->whereIn('p.status', \App\Models\Policy::RENEWABLE_STATUSES)
            ->select([
                'p.id', 'p.application_no', 'p.policy_no',
                'p.expiry_date', 'p.annual_premium',
                'p.motor_license_no', 'p.motor_vehicle_brand', 'p.motor_vehicle_model',
                DB::raw(SqlDialect::dateDiff('p.expiry_date', SqlDialect::currentDate()).' as days_remaining'),
                'c.customer_code', 'c.email as customer_email',
                DB::raw("COALESCE(NULLIF(c.phone, ''), c.tel_phone) as customer_phone"), 'c.customer_type',
                DB::raw("CONCAT_WS(' ', c.first_name, c.last_name) as customer_name"),
                'a.agent_code', 'a.email as agent_email',
                DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
                'ca.id as carrier_id_out', 'ca.code as carrier_code',
                'ca.name as carrier_name', 'ca.insure_type as carrier_insure_type',
                'ca.email as carrier_email',
                'pr.id as product_id_out', 'pr.code as product_code',
                'pr.name as product_name', 'pr.type as product_type',
                'pr.main_rider as product_main_rider',
                'pr.category as product_category', 'pr.sub_category as product_sub_category',
                'lf.id as lf_id', 'lf.created_at as lf_created_at', 'lf.channel as lf_channel',
                'lf.result as lf_result', 'lf.reason_code as lf_reason_code', 'lf.note as lf_note',
                'lf.next_followup_at as lf_next_at', 'lfu.name as lf_by_name',
                'ev_dc.latest_id as renewal_declined_id', 'ev_ro.latest_id as renewal_reopened_id',
                'ev_c.latest as last_contacted_at',
                'ev_n.latest as last_notice_sent_at',
                'ev_r.latest as renewal_started_at',
                'ev_qr.latest as quote_requested_at',
                'ev_qrc.latest as quote_received_at',
                'ev_qp.latest as quote_prepared_at',
                'ev_qs.latest as quote_sent_at',
                'ev_dc.latest as renewal_declined_at',
                'p.policy_year', 'p.installment_term', 'p.premium_mode',
                DB::raw('COALESCE(rn.any_children, 0) as renewal_children'),
                'rn.live_child_id as renewed_policy_id',
                'rnp.application_no as renewed_application_no',
                'rnp.status as renewed_status',
            ]);

        if ($withWindow) {
            $query->whereDate('p.expiry_date', '>=', $from)->whereDate('p.expiry_date', '<=', $to);
        }

        return $query;
    }

    private function onlyFollowupDue(Builder $q): void
    {
        // Compare the DATE portion so a next-followup dated TODAY is "due" — a raw
        // datetime (…00:00:00) string-compared against a bare CURDATE() would sort
        // past it and drop same-day rows on drivers that store the time.
        $q->whereNotNull('lf.next_followup_at')
            ->whereRaw(SqlDialect::dateOf('lf.next_followup_at').' <= '.SqlDialect::currentDate())
            ->whereNull('rn.live_child_id');
    }

    /**
     * Derive the single renewal-pipeline stage for a policy row from its
     * event timestamps. Stages are ordered; the furthest-reached event wins,
     * so a policy that has a carrier quote uploaded reads `quote_received`
     * even if it was also "contacted" earlier. `declined` is terminal and
     * overrides everything except an actual renewal ("renewed"). A policy
     * past its expiry date with no resolution reads `expired`.
     *
     * Stages (in order):
     *   not_started → contacted → quote_requested → quote_received
     *   → quote_prepared → quote_sent → renewed
     * Off-track terminals: declined, expired.
     *
     * @param  object  $r  a row from expiringSoonBaseQuery()
     */
    /**
     * A3 — SQL form of renewalStage(), expressed over the RAW joined columns
     * (not the SELECT aliases, which a WHERE can't reference) so the queue can
     * filter + count by stage server-side. Must stay in lock-step with
     * renewalStage() below. days_remaining is DATEDIFF(p.expiry_date, CURDATE()).
     */
    private function renewalStageSql(): string
    {
        return "(CASE
            WHEN rn.live_child_id IS NOT NULL OR COALESCE(rn.any_children,0) > 0 THEN 'renewed'
            WHEN ev_dc.latest IS NOT NULL AND (ev_ro.latest_id IS NULL OR ev_dc.latest_id > ev_ro.latest_id) THEN 'declined'
            WHEN ev_qs.latest IS NOT NULL THEN 'quote_sent'
            WHEN ev_qp.latest IS NOT NULL THEN 'quote_prepared'
            WHEN ev_qrc.latest IS NOT NULL THEN 'quote_received'
            WHEN ev_qr.latest IS NOT NULL THEN 'quote_requested'
            WHEN ev_n.latest IS NOT NULL OR ev_c.latest IS NOT NULL OR ev_r.latest IS NOT NULL THEN 'contacted'
            WHEN ".SqlDialect::dateDiff('p.expiry_date', SqlDialect::currentDate())." < 0 THEN 'expired'
            ELSE 'not_started'
        END)";
    }

    private function renewalStage(object $r): string
    {
        // Renewed is the happy terminal — a new-term child policy EXISTS. Tier-2
        // #1: the old second branch ("renewal_started_at set AND children === 0")
        // marked a policy renewed off the append-only renewalStarted event, so a
        // renewal draft that was started and then DELETED left the source stuck
        // "renewed" forever — vanished from the queue with no live child. Require a
        // live child (renewal_children > 0) or an explicit renewed_policy_id; a
        // started-then-deleted draft falls through to "contacted" below (a renewal
        // was attempted) so the policy stays actionable in the queue.
        if ($r->renewed_policy_id !== null || (int) $r->renewal_children > 0) {
            return 'renewed';
        }
        // Declined is terminal unless renewed (handled above).
        if ($r->renewal_declined_at !== null
            && ($r->renewal_reopened_id === null || (int) $r->renewal_declined_id > (int) $r->renewal_reopened_id)) {
            return 'declined';
        }
        // Walk the quotation ladder from furthest-reached back to earliest.
        if ($r->quote_sent_at !== null) {
            return 'quote_sent';
        }
        if ($r->quote_prepared_at !== null) {
            return 'quote_prepared';
        }
        if ($r->quote_received_at !== null) {
            return 'quote_received';
        }
        if ($r->quote_requested_at !== null) {
            return 'quote_requested';
        }
        // A sent notice, a logged contact, or a started-but-no-longer-live renewal
        // draft (Tier-2 #1) all count as "contacted" — the renewal is in progress /
        // was attempted, so it stays actionable rather than resetting to not_started.
        if ($r->last_notice_sent_at !== null || $r->last_contacted_at !== null
            || $r->renewal_started_at !== null) {
            return 'contacted';
        }
        // Nothing done yet — flag as expired once the window has passed.
        if ((int) $r->days_remaining < 0) {
            return 'expired';
        }

        return 'not_started';
    }

    /**
     * Apply the shared filter set (carrier/product/type/insureType/q) to a
     * base query. Mutates the builder in place; also used by the PDF export.
     */
    private function applyExpiringSoonFilters(Builder $q, Request $request): void
    {
        if ($carrierId = $request->input('carrierId')) {
            $q->where('p.carrier_id', $carrierId);
        }
        if ($productId = $request->input('productId')) {
            $q->where('p.product_id', $productId);
        }
        if ($writingAgentId = $request->input('writingAgentId')) {
            $q->where('p.writing_agent_id', $writingAgentId);
        }
        if ($productType = $request->input('productType')) {
            $q->where('pr.type', $productType);
        }
        if ($insureType = $request->input('insureType')) {
            $q->where('ca.insure_type', $insureType);
        }
        if ($category = $request->input('productCategory')) {
            $q->where('pr.category', $category);
        }
        $subCategory = (string) $request->input('productSubCategory', '');
        if ($subCategory === '__none') {
            $q->where(function ($w): void {
                $w->whereNull('pr.sub_category')
                    ->orWhere('pr.sub_category', '')
                    ->orWhereNotExists(function ($e): void {
                        $e->select(DB::raw(1))
                            ->from('product_taxonomy as tx')
                            ->whereColumn('tx.category', 'pr.category')
                            ->whereColumn('tx.subcategory', 'pr.sub_category');
                    });
            });
        } elseif ($subCategory !== '') {
            $q->where('pr.sub_category', $subCategory);
        }
        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $like = "%{$search}%";
            $digits = preg_replace('/\D/', '', $search) ?? '';
            $q->where(function ($w) use ($like, $digits): void {
                $w->where('c.first_name', 'like', $like)
                    ->orWhere('c.last_name', 'like', $like)
                    ->orWhereRaw("CONCAT_WS(' ', c.first_name, c.last_name) LIKE ?", [$like])
                    ->orWhere('c.customer_code', 'like', $like)
                    ->orWhere('p.policy_no', 'like', $like)
                    ->orWhere('p.application_no', 'like', $like)
                    ->orWhere('p.motor_license_no', 'like', $like);
                // Phone match — 4+ digit substring on the digit-only phone.
                if (strlen($digits) >= 4) {
                    $w->orWhereRaw("REGEXP_REPLACE(COALESCE(c.phone, ''), '[^0-9]', '') LIKE ?", ["%{$digits}%"]);
                }
                // Also let the raw string hit the phone as-typed (covers
                // stored formats that already include separators).
                $w->orWhere('c.phone', 'like', $like);
            });
        }

        // A3 — renewal-stage + hide-renewed now filter SERVER-SIDE (was client-
        // side on the loaded page only, so the summary count + pagination didn't
        // match the filtered view). Uses renewalStageSql() over the joined event
        // columns so the predicate, the summary count, and the page all agree.
        $stage = (string) $request->input('renewalStage', '');
        if ($stage !== '') {
            $q->whereRaw($this->renewalStageSql().' = ?', [$stage]);
        }
        // 4-step checklist filter (unifies queue with the detail page). Each step
        // maps to its bucket of fine-grained stages; the single-stage filter above
        // still works for anyone passing an exact stage.
        $step = (string) $request->input('checklistStep', '');
        $stepStages = [
            'notice' => ['not_started', 'expired'],
            'contact' => ['contacted'],
            'quote' => ['quote_requested', 'quote_received', 'quote_prepared', 'quote_sent'],
            'renew' => ['renewed'],
            'declined' => ['declined'],
        ];
        if ($step !== '' && isset($stepStages[$step])) {
            $placeholders = implode(',', array_fill(0, count($stepStages[$step]), '?'));
            $q->whereRaw($this->renewalStageSql()." IN ({$placeholders})", $stepStages[$step]);
        }
        if ($request->boolean('hideRenewed')) {
            $q->whereRaw($this->renewalStageSql()." <> 'renewed'");
        }
    }

    /**
     * Resolve the expiry-date window from request inputs. Returns
     * [$from, $to, $days] where $days is the effective width (for the meta
     * block only). from/to override; days is fallback.
     */
    private function resolveExpiryWindow(Request $request): array
    {
        $from = (string) $request->input('from', '');
        $to = (string) $request->input('to', '');
        // Tier-2 #3 — start the default window a grace period in the PAST so
        // recently-lapsed (expired) policies still surface in the renewal queue
        // (they're renewable per Policy::RENEWABLE_STATUSES). Only the implicit
        // default is widened; an explicit from/to is honoured as given.
        $graceDays = 30;
        if ($from === '' && $to === '') {
            $days = max(1, min(3650, (int) ($request->input('days') ?? 60)));
            $from = Carbon::today()->subDays($graceDays)->toDateString();
            $to = Carbon::today()->addDays($days)->toDateString();
        } else {
            if ($from === '') {
                $from = Carbon::today()->subDays($graceDays)->toDateString();
            }
            if ($to === '') {
                $to = Carbon::parse($from)->addDays(60)->toDateString();
            }
            $days = (int) Carbon::parse($from)->diffInDays(Carbon::parse($to));
        }

        return [$from, $to, $days];
    }

    /**
     * PDF export of the renewal pipeline — same query as expiringSoon() plus
     * client-side filters echoed via query params (so the PDF matches what
     * the operator sees on screen after filtering).
     *
     * Filename per spec: "Renewals-{Ndays}d-{fromDate}-to-{toDate}.pdf"
     */
    public function expiringSoonPdf(Request $request): Response
    {
        // dompdf's Cellmap can be memory-heavy on wide tables; bump the
        // per-request limit so large PDFs render reliably.
        ini_set('memory_limit', '512M');
        $tenantId = $this->tenantId($request);
        [$from, $to, $days] = $this->resolveExpiryWindow($request);

        // Same base query + filter chain as the JSON endpoint — the PDF is
        // guaranteed to match what the user just saw on screen.
        $followupDue = $request->boolean('followupDue');
        $q = $this->expiringSoonBaseQuery($tenantId, $from, $to, ! $followupDue);
        $this->applyExpiringSoonFilters($q, $request);
        if ($followupDue) {
            $this->onlyFollowupDue($q);
        }
        $rows = $q->orderBy('p.expiry_date')->limit(2000)->get();
        $rows->each(fn ($r) => $r->lf_summary = $r->lf_id !== null ? self::followupSummary($r) : null);
        $labels = PolicyPeriodLabel::forListRows($rows);
        $rows->each(fn ($r) => $r->period_label = $labels[(string) $r->id] ?? null);

        // Filename per spec — always includes the effective window.
        $filename = "Renewals-{$days}d-{$from}-to-{$to}.pdf";

        $pdf = Pdf::loadView('pdf.renewals', [
            'rows' => $rows,
            'meta' => [
                'days' => $days,
                'windowFrom' => $from,
                'windowTo' => $to,
                'rangeFrom' => $from,
                'rangeTo' => $to,
                'totalWindow' => $rows->count(),
                'filteredCount' => $rows->count(),
                'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
                'urgent' => $rows->filter(fn ($r) => (int) $r->days_remaining <= 7)->count(),
                'filters' => array_filter([
                    'ค้นหา' => $request->input('q') ?: null,
                    'ช่วงวันหมดอายุ' => "{$from} → {$to}",
                    'บริษัท' => $this->lookupName('carriers', $request->input('carrierId'), "CONCAT(code, ' · ', name)"),
                    'แผน' => $this->lookupName('products', $request->input('productId'), "CONCAT(code, ' · ', name)"),
                    'ตัวแทน' => $this->lookupName('agents', $request->input('writingAgentId'), "CONCAT(agent_code, ' · ', first_name, ' ', last_name)"),
                    'หมวดผลิตภัณฑ์' => $request->input('productCategory') ?: null,
                    'หมวดย่อย' => $request->input('productSubCategory') === '__none' ? 'ยังไม่ระบุหมวดย่อย' : ($request->input('productSubCategory') ?: null),
                    'ประเภทผลิตภัณฑ์' => $request->input('productType') ?: null,
                    'ประเภทประกัน' => $request->input('insureType') ?: null,
                    'ติดตาม' => $followupDue ? 'ถึงกำหนดติดตาม' : null,
                ]),
            ],
        ])->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    private function lookupName(string $table, mixed $id, string $expr): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $name = DB::table($table)->where('id', $id)->value(DB::raw($expr));

        return $name !== null ? trim((string) $name) : (string) $id;
    }

    private static function followupSummary(object $r): string
    {
        $result = [
            'unreachable' => 'ติดต่อไม่ได้',
            'interested' => 'สนใจต่ออายุ',
            'thinking' => 'ขอคิดก่อน',
            'not_renewing' => 'ไม่ต่ออายุ',
        ][$r->lf_result] ?? (string) $r->lf_result;
        $parts = [substr((string) $r->lf_created_at, 0, 10).' '.$result];
        if ($r->lf_reason_code) {
            $parts[] = RenewalFollowUpOptions::reasonLabel($r->lf_reason_code);
        }
        if ($r->lf_next_at) {
            $parts[] = 'นัด '.substr((string) $r->lf_next_at, 0, 10);
        }

        return implode(' · ', $parts);
    }

    /**
     * Book of business — one row per in-force policy. Analogue of
     * `v_active_policies`.
     */
    public function activePolicies(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $rows = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'p.carrier_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->where('p.status', 'active')
            ->orderBy('p.effective_date', 'desc')
            ->paginate($this->perPage($request, 50, 200));

        return response()->json([
            'data' => collect($rows->items())->map(fn ($r) => [
                'policyId' => (string) $r->id,
                'applicationNo' => $r->application_no,
                'policyNo' => $r->policy_no,
                'customerCode' => $r->customer_code,
                'customerName' => trim(($r->first_name ?? '').' '.($r->last_name ?? '')),
                'agentCode' => $r->agent_code,
                'productCode' => $r->code,
                'productName' => $r->name,
                'effectiveDate' => $r->effective_date,
                'expiryDate' => $r->expiry_date,
                'annualPremium' => (float) $r->annual_premium,
                'coverage' => (float) $r->coverage,
            ]),
            'meta' => [
                'currentPage' => $rows->currentPage(),
                'perPage' => $rows->perPage(),
                'total' => $rows->total(),
                'lastPage' => $rows->lastPage(),
            ],
        ]);
    }

    /**
     * Monthly agent scorecard — apps written + total premium + total
     * commission. Analogue of `v_agent_performance`.
     */
    public function agentPerformance(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $fromMonth = $request->string('fromMonth')->toString() ?: Carbon::now()->subMonths(11)->format('Y-m');
        $toMonth = $request->string('toMonth')->toString() ?: Carbon::now()->format('Y-m');

        $rows = DB::table('policies as p')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.app_date')
            ->whereBetween(DB::raw(SqlDialect::yearMonth('p.app_date')), [$fromMonth, $toMonth])
            ->select([
                DB::raw(SqlDialect::yearMonth('p.app_date').' as month'),
                'a.agent_code',
                DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
                DB::raw('COUNT(*) as apps_written'),
                DB::raw("SUM(CASE WHEN p.status = 'active' THEN 1 ELSE 0 END) as apps_approved"),
                DB::raw('SUM(COALESCE(p.annual_premium, 0)) as premium_total'),
                // commission_ag_total intentionally zero — the old
                // main_com_amt_ag column is dropped in the MGM rewrite. Once
                // the new commission_ledgers table exists, this SUM will
                // read from there. See PR-D.
                DB::raw('0 as commission_ag_total'),
            ])
            ->groupBy(DB::raw(SqlDialect::yearMonth('p.app_date').', a.agent_code, a.first_name, a.last_name'))
            ->orderBy('month', 'desc')
            ->orderBy('premium_total', 'desc')
            ->limit($this->perPage($request, 200, 1000))
            ->get();

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'month' => $r->month,
                'agentCode' => $r->agent_code,
                'agentName' => $r->agent_name,
                'appsWritten' => (int) $r->apps_written,
                'appsApproved' => (int) $r->apps_approved,
                'premiumTotal' => (float) $r->premium_total,
                'commissionAgTotal' => (float) $r->commission_ag_total,
            ]),
            'meta' => [
                'fromMonth' => $fromMonth,
                'toMonth' => $toMonth,
                'total' => $rows->count(),
            ],
        ]);
    }

    /**
     * Product performance — sold count, avg premium, cancellation rate.
     * Analogue of `v_product_performance`.
     */
    public function productPerformance(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $rows = DB::table('products as pr')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'pr.carrier_id')
            ->leftJoin('policies as p', function ($join) use ($tenantId): void {
                $join->on('p.product_id', '=', 'pr.id')
                    ->whereNull('p.deleted_at')
                    ->where('p.tenant_id', $tenantId);
            })
            ->where('pr.tenant_id', $tenantId)
            ->whereNull('pr.deleted_at')
            ->select([
                'pr.code as product_code',
                'pr.name as product_name',
                'ca.code as carrier_code',
                'pr.type as product_type',
                DB::raw('COUNT(p.id) as policies_sold'),
                DB::raw('AVG(COALESCE(p.annual_premium, 0)) as avg_premium'),
                DB::raw("SUM(CASE WHEN p.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count"),
                DB::raw('SUM(COALESCE(p.annual_premium, 0)) as total_premium'),
            ])
            ->groupBy('pr.id', 'pr.code', 'pr.name', 'ca.code', 'pr.type')
            ->orderBy('total_premium', 'desc')
            ->limit($this->perPage($request, 200, 1000))
            ->get();

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'productCode' => $r->product_code,
                'productName' => $r->product_name,
                'carrierCode' => $r->carrier_code,
                'productType' => $r->product_type,
                'policiesSold' => (int) $r->policies_sold,
                'avgPremium' => (float) $r->avg_premium,
                'cancelledCount' => (int) $r->cancelled_count,
                'cancellationRate' => $r->policies_sold > 0
                    ? round((float) $r->cancelled_count / (float) $r->policies_sold, 4)
                    : 0.0,
                'totalPremium' => (float) $r->total_premium,
            ]),
        ]);
    }

    /**
     * Sales pipeline mix by month — new vs renew count + premium split.
     * Analogue of `v_new_vs_renew_by_month`.
     */
    public function newVsRenewByMonth(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $rows = DB::table('policies as p')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.app_date')
            ->select([
                DB::raw(SqlDialect::yearMonth('p.app_date').' as month'),
                'p.new_or_renew as kind',
                DB::raw('COUNT(*) as policies'),
                DB::raw('SUM(COALESCE(p.annual_premium, 0)) as premium_total'),
            ])
            ->groupBy(DB::raw(SqlDialect::yearMonth('p.app_date').', p.new_or_renew'))
            ->orderBy('month', 'desc')
            ->limit(1000)
            ->get();

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'month' => $r->month,
                'kind' => $r->kind,
                'policies' => (int) $r->policies,
                'premiumTotal' => (float) $r->premium_total,
            ]),
        ]);
    }

    /**
     * Cancellation ledger — one row per cancelled or rejected policy.
     * Analogue of `v_cancellation_ledger`.
     */
    public function cancellationLedger(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $rows = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.cancel_status')
            ->select([
                'p.id',
                'p.application_no',
                'p.policy_no',
                'p.cancel_status',
                'p.cancel_date',
                'p.annual_premium',
                'p.refund_premium',
                'p.refund_total_premium',
                'p.net_refund_amount',
                DB::raw("CONCAT_WS(' ', c.first_name, c.last_name) as customer_name"),
                'a.agent_code',
            ])
            ->orderBy('p.cancel_date', 'desc')
            ->paginate($this->perPage($request, 50, 200));

        return response()->json([
            'data' => collect($rows->items())->map(fn ($r) => [
                'policyId' => (string) $r->id,
                'applicationNo' => $r->application_no,
                'policyNo' => $r->policy_no,
                'cancelStatus' => $r->cancel_status,
                'cancelDate' => $r->cancel_date,
                'annualPremium' => (float) $r->annual_premium,
                'refundPremium' => $r->refund_premium !== null ? (float) $r->refund_premium : null,
                'refundTotalPremium' => $r->refund_total_premium !== null ? (float) $r->refund_total_premium : null,
                'netRefundAmount' => $r->net_refund_amount !== null ? (float) $r->net_refund_amount : null,
                'customerName' => $r->customer_name,
                'agentCode' => $r->agent_code,
            ]),
            'meta' => [
                'currentPage' => $rows->currentPage(),
                'perPage' => $rows->perPage(),
                'total' => $rows->total(),
                'lastPage' => $rows->lastPage(),
            ],
        ]);
    }

    /**
     * Rebate reconciliation — calc vs actual on InH, OV, and AG legs.
     * Analogue of `v_rebate_reconciliation`.
     */
    public function rebateReconciliation(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $rows = DB::table('policy_rebates as r')
            ->join('policies as p', 'p.id', '=', 'r.policy_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->where('r.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->select([
                'r.id as rebate_id',
                'p.id as policy_id',
                'p.application_no',
                'r.rebate_status',
                'r.earn_date',
                'r.calculated_amount',
                'r.actual_amount',
                DB::raw('r.actual_amount - r.calculated_amount as inh_delta'),
                'r.calculated_ov',
                'r.actual_ov',
                DB::raw('r.actual_ov - r.calculated_ov as ov_delta'),
                'r.calculated_agent_amount',
                'r.actual_agent_amount',
                DB::raw('r.actual_agent_amount - r.calculated_agent_amount as ag_delta'),
                'a.agent_code',
            ])
            ->orderBy('r.earn_date', 'desc')
            ->paginate($this->perPage($request, 50, 200));

        return response()->json([
            'data' => collect($rows->items())->map(fn ($r) => [
                'rebateId' => (string) $r->rebate_id,
                'policyId' => (string) $r->policy_id,
                'applicationNo' => $r->application_no,
                'rebateStatus' => $r->rebate_status,
                'earnDate' => $r->earn_date,
                'agentCode' => $r->agent_code,
                'inh' => [
                    'calculated' => $r->calculated_amount !== null ? (float) $r->calculated_amount : null,
                    'actual' => $r->actual_amount !== null ? (float) $r->actual_amount : null,
                    'delta' => $r->inh_delta !== null ? (float) $r->inh_delta : null,
                ],
                'ov' => [
                    'calculated' => $r->calculated_ov !== null ? (float) $r->calculated_ov : null,
                    'actual' => $r->actual_ov !== null ? (float) $r->actual_ov : null,
                    'delta' => $r->ov_delta !== null ? (float) $r->ov_delta : null,
                ],
                'ag' => [
                    'calculated' => $r->calculated_agent_amount !== null ? (float) $r->calculated_agent_amount : null,
                    'actual' => $r->actual_agent_amount !== null ? (float) $r->actual_agent_amount : null,
                    'delta' => $r->ag_delta !== null ? (float) $r->ag_delta : null,
                ],
            ]),
            'meta' => [
                'currentPage' => $rows->currentPage(),
                'perPage' => $rows->perPage(),
                'total' => $rows->total(),
                'lastPage' => $rows->lastPage(),
            ],
        ]);
    }

    /**
     * Dashboard KPIs — headline counts + totals.
     */
    public function dashboardKpis(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        $counts = DB::table('policies')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->selectRaw("
                COUNT(*) as total_policies,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_policies,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_policies,
                SUM(CASE WHEN expiry_date BETWEEN ".SqlDialect::currentDate()." AND ".SqlDialect::dateAddDays(SqlDialect::currentDate(), 60)."
                    AND status = 'active' THEN 1 ELSE 0 END) as expiring_60d,
                SUM(CASE WHEN status = 'active' THEN COALESCE(annual_premium, 0) ELSE 0 END) as in_force_premium
            ")
            ->first();

        $customerCount = DB::table('customers')->where('tenant_id', $tenantId)->whereNull('deleted_at')->count();
        $agentCount = DB::table('agents')->where('tenant_id', $tenantId)->whereNull('deleted_at')->count();

        return response()->json([
            'data' => [
                'totalPolicies' => (int) $counts->total_policies,
                'activePolicies' => (int) $counts->active_policies,
                'cancelledPolicies' => (int) $counts->cancelled_policies,
                'expiring60d' => (int) $counts->expiring_60d,
                'inForcePremium' => (float) $counts->in_force_premium,
                'totalCustomers' => $customerCount,
                'totalAgents' => $agentCount,
            ],
        ]);
    }

    // ── Phase 8a — operational reports ───────────────────────────────────

    /**
     * Freelook report — policies whose freelook_active flag is true. Access
     * uses Freelook_Status=True as one of the gating conditions for commission
     * pay-out; this view lets ops see who's still in the freelook window.
     *
     * `?days=15` optionally filters to policies whose effective_date is within
     * the last N days (the actual freelook window in Thailand is 15 days).
     */
    public function freelook(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $days = (int) ($request->input('days') ?? 30);
        $days = max(1, min(365, $days));

        $q = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'p.carrier_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->where('p.freelook_active', true)
            ->where('p.effective_date', '>=', Carbon::today()->subDays($days)->toDateString())
            ->orderByDesc('p.effective_date');

        $rows = $q->limit($this->perPage($request, 200, 500))->get([
            'p.id', 'p.application_no', 'p.policy_no',
            'p.effective_date', 'p.expiry_date', 'p.annual_premium',
            'c.customer_code',
            DB::raw("CONCAT_WS(' ', c.first_name, c.last_name) as customer_name"),
            'a.agent_code',
            DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
            'ca.code as carrier_code', 'ca.name as carrier_name',
            'pr.code as product_code', 'pr.name as product_name',
            DB::raw(SqlDialect::dateDiff(SqlDialect::currentDate(), 'p.effective_date').' as days_since_effective'),
        ]);

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'policyId' => (string) $r->id,
                'applicationNo' => $r->application_no,
                'policyNo' => $r->policy_no,
                'effectiveDate' => $r->effective_date,
                'expiryDate' => $r->expiry_date,
                'daysSinceEffective' => (int) $r->days_since_effective,
                'annualPremium' => (float) ($r->annual_premium ?? 0),
                'customerCode' => $r->customer_code,
                'customerName' => $r->customer_name,
                'agentCode' => $r->agent_code,
                'agentName' => $r->agent_name,
                'carrierCode' => $r->carrier_code,
                'carrierName' => $r->carrier_name,
                'productCode' => $r->product_code,
                'productName' => $r->product_name,
            ]),
            'meta' => [
                'days' => $days,
                'total' => $rows->count(),
            ],
        ]);
    }

    /**
     * Mailing dispatch tracker — policies whose mailing_date falls within the
     * requested window. Analogue of `v_mailing_pipeline`. Access exports this
     * to a spreadsheet for the courier team.
     */
    public function mailingPipeline(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $from = $request->input('from') ?: Carbon::today()->subDays(30)->toDateString();
        $to = $request->input('to') ?: Carbon::today()->addDays(30)->toDateString();

        $rows = DB::table('policies as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'p.carrier_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereDate('p.mailing_date', '>=', $from)->whereDate('p.mailing_date', '<=', $to)
            ->orderBy('p.mailing_date')
            ->limit($this->perPage($request, 500, 2000))
            ->get([
                'p.id', 'p.application_no', 'p.policy_no',
                'p.mailing_date', 'p.mailing_add_by_policy', 'p.mailing_note',
                'c.customer_code',
                DB::raw("CONCAT_WS(' ', c.first_name, c.last_name) as customer_name"),
                'a.agent_code',
                DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
                'ca.code as carrier_code', 'ca.name as carrier_name',
            ]);

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'policyId' => (string) $r->id,
                'applicationNo' => $r->application_no,
                'policyNo' => $r->policy_no,
                'mailingDate' => $r->mailing_date,
                'mailingAddress' => $r->mailing_add_by_policy,
                'mailingNote' => $r->mailing_note,
                'customerCode' => $r->customer_code,
                'customerName' => $r->customer_name,
                'agentCode' => $r->agent_code,
                'agentName' => $r->agent_name,
                'carrierCode' => $r->carrier_code,
                'carrierName' => $r->carrier_name,
            ]),
            'meta' => ['from' => $from, 'to' => $to, 'total' => $rows->count()],
        ]);
    }

    /**
     * Payment history — one row per policy_payment in the window. Access
     * exports this as the monthly premium-received report.
     */
    public function paymentHistory(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $from = $request->input('from') ?: Carbon::today()->subDays(30)->toDateString();
        $to = $request->input('to') ?: Carbon::today()->toDateString();

        $rows = DB::table('policy_payments as pp')
            ->join('policies as p', 'p.id', '=', 'pp.policy_id')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('agents as a', 'a.id', '=', 'p.writing_agent_id')
            ->leftJoin('carriers as ca', 'ca.id', '=', 'p.carrier_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.deleted_at')
            ->whereNull('pp.voided_at')
            // Compare on the DATE portion so the `to` day is inclusive regardless
            // of how the driver stores the `date`-cast column (MySQL keeps a pure
            // DATE; sqlite writes 'Y-m-d 00:00:00', which a raw string whereBetween
            // would sort PAST a bare 'Y-m-d' upper bound and drop same-day rows).
            ->whereDate('pp.payment_date', '>=', $from)
            ->whereDate('pp.payment_date', '<=', $to)
            ->orderByDesc('pp.payment_date')
            ->limit($this->perPage($request, 500, 5000))
            ->get([
                'pp.id as payment_id', 'pp.payment_date', 'pp.amount', 'pp.method', 'pp.reference',
                'pp.payee', 'pp.pay_mode', 'pp.adjustment_amount', 'pp.adjustment_kind',
                'p.id as policy_id', 'p.application_no', 'p.policy_no',
                'c.customer_code',
                DB::raw("CONCAT_WS(' ', c.first_name, c.last_name) as customer_name"),
                'a.agent_code',
                DB::raw("CONCAT_WS(' ', a.first_name, a.last_name) as agent_name"),
                'ca.code as carrier_code',
            ]);

        $totalAmount = $rows->sum(fn ($r) => (float) $r->amount);
        $toCarrier = $rows->where('payee', 'carrier')->sum(fn ($r) => (float) $r->amount);

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'paymentId' => (string) $r->payment_id,
                'paymentDate' => $r->payment_date,
                'amount' => (float) $r->amount,
                'method' => $r->method,
                'payee' => $r->payee,
                'payMode' => $r->pay_mode,
                'adjustmentAmount' => (float) $r->adjustment_amount,
                'adjustmentKind' => $r->adjustment_kind,
                'reference' => $r->reference,
                'policyId' => (string) $r->policy_id,
                'applicationNo' => $r->application_no,
                'policyNo' => $r->policy_no,
                'customerCode' => $r->customer_code,
                'customerName' => $r->customer_name,
                'agentCode' => $r->agent_code,
                'agentName' => $r->agent_name,
                'carrierCode' => $r->carrier_code,
            ]),
            'meta' => [
                'from' => $from, 'to' => $to,
                'total' => $rows->count(),
                'totalAmount' => round($totalAmount, 2),
                'toInsureHub' => round($totalAmount - $toCarrier, 2),
                'toCarrier' => round($toCarrier, 2),
            ],
        ]);
    }
}
