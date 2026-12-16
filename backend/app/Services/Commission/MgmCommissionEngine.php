<?php

declare(strict_types=1);

namespace App\Services\Commission;

use App\Models\Agent;
use App\Models\CommissionLedger;
use App\Models\CommissionTierRankRate;
use App\Models\Policy;
use App\Models\PolicyPayment;
use Illuminate\Support\Facades\DB;

/**
 * Core commission accrual engine. Called by PolicyPaymentObserver AFTER
 * VolumeAccumulator + RankPromotionService have run.
 *
 * Three payout types produced per payment:
 *
 * 1. DIRECT_COMMISSION (PR-D)
 *    → one row for the seller.
 *    → amount = premium × (base_rate + seller_mgmt_fee)
 *
 * 2. REFERRAL_FEE (PR-E, this file)
 *    → one row for the seller's DIRECT upline (agents.parent_agent_id).
 *      Skips inactive / deleted parents by walking upward to the first
 *      live agent (matches your worked example where 1st Lv5 got both
 *      REFERRAL and MGMT_DIFFERENTIAL).
 *    → rate = product_type.tier.referral_fee_rate (TIER_FULL 1%,
 *      TIER_PARTIAL / TIER_DIRECT_ONLY 0%)
 *    → skipped entirely if the seller has no upline or the tier's
 *      referral rate is 0 (no zero-amount rows written for referral;
 *      zero-amount rows are only produced by the differential walk
 *      per user instruction).
 *
 * 3. MANAGEMENT_DIFFERENTIAL (PR-F, this file)
 *    → walk the upline chain from seller's direct upline upward.
 *      max_passed starts at seller_mgmt_fee.
 *      For each upline:
 *          diff = max(0, upline_mgmt_fee - max_passed)
 *          max_passed = max(max_passed, upline_mgmt_fee)
 *      One row per upline. ZERO-AMOUNT ROWS ARE WRITTEN for audit
 *      (user chose "write for audit" over "skip zeros").
 *    → skips inactive uplines but continues walking upward.
 *    → source_agent_id = seller (the sale that generated this payout).
 *
 * BREAKOFF_OVERRIDE deferred indefinitely per user (spec incomplete).
 *
 * Every row is snapshotted (rate_applied, standard_rate, mgmt_fee_rate,
 * tier_id, rank_id_at_accrual) so future tier/matrix edits don't rewrite
 * history. Idempotency key locks out double-accrual on replays.
 */
class MgmCommissionEngine
{
    private const MAX_CHAIN_DEPTH = 20;

    public function __construct(
        private readonly NonLifeRateResolver $nonLifeResolver,
        private readonly LifeRateResolver $lifeResolver,
    ) {}

    /**
     * Accrue commission rows for one payment. Idempotent — safe to call
     * multiple times.
     *
     * @return list<CommissionLedger> Rows created on THIS call (empty
     *                                if already accrued or if the policy can't yield a rate)
     */
    public function accrueForPayment(PolicyPayment $payment): array
    {
        $policy = $payment->policy()->with(['product', 'carrier'])->first();
        if ($policy === null || $policy->writing_agent_id === null) {
            return [];
        }

        // Commission base = NET premium (business standard) — duty stamp + VAT
        // are pass-through taxes and are never commissioned. The payment amount
        // is operator-entered and may include tax (full bill) or be a partial;
        // cap the commissionable base at the policy's net premium so a
        // tax-inclusive payment never over-accrues, while genuine partial
        // payments (< net premium) still pro-rate. Falls back to the raw
        // payment amount when net_premium is unset (legacy policies).
        $paid = (float) ($payment->net_amount !== null && (float) $payment->net_amount > 0 ? $payment->net_amount : $payment->volumeAmount());
        if ($paid <= 0) {
            return [];
        }
        $netPremium = $policy->net_premium !== null ? (float) $policy->net_premium : null;
        if ($netPremium !== null && $netPremium > 0) {
            $accrued = (float) CommissionLedger::query()
                ->where('policy_id', $policy->id)
                ->where('payout_type', CommissionLedger::TYPE_DIRECT_COMMISSION)
                ->where('status', '!=', CommissionLedger::STATUS_REVERSED)
                ->where('policy_payment_id', '!=', $payment->id)
                ->sum('base_premium');
            $basePremium = round(min($paid, max(0.0, $netPremium - $accrued)), 2);
        } else {
            $basePremium = $paid;
        }
        if ($basePremium <= 0) {
            return [];
        }

        $seller = Agent::query()->find($policy->writing_agent_id);
        if ($seller === null) {
            return [];
        }

        $baseRate = $this->resolveBaseRate($policy, $payment);
        if ($baseRate === null) {
            // No matrix cell / no life-rate row — surface via nullable
            // standard_rate flow. Nothing to accrue.
            return [];
        }

        // Rank that drives every mgmt-fee / differential lookup is the agent's
        // rank AS OF the application date (create_date), not their current
        // rank. A promotion/demotion that took effect after the policy was
        // applied for must NOT change this policy's commission — the level is
        // locked to วันที่สมัคร. Resolved per-agent below via rankIdAsOf().
        $asOf = $policy->create_date?->toDateString();

        // One tier lookup fuels all three flows.
        [$tierId, $referralRate] = $this->resolveTierAndReferralRate($policy);
        $sellerRankId = $this->rankIdAsOf($seller, $asOf);
        $sellerMgmtFee = $this->resolveMgmtFeeForAgent($tierId, $sellerRankId);

        $created = [];

        // 1. DIRECT_COMMISSION — seller keeps base + own mgmt fee.
        $created[] = $this->accrueDirectCommission(
            $policy, $payment, $seller, $basePremium, $baseRate, $tierId, $sellerMgmtFee, $sellerRankId,
        );

        // 2. REFERRAL_FEE — 1% (or 0% for reduced tiers) to seller's
        // direct live upline. Zero-rate tiers skip entirely.
        if ($referralRate > 0) {
            $referralUpline = $this->firstLiveUpline((int) $seller->id);
            if ($referralUpline !== null) {
                $created[] = $this->accrueReferralFee(
                    $policy, $payment, $seller, $referralUpline, $basePremium, $referralRate, $tierId,
                    $this->rankIdAsOf($referralUpline, $asOf),
                );
            }
        }

        // 3. MANAGEMENT_DIFFERENTIAL — walk chain from seller's direct
        // upline upward. max_passed accumulates.
        foreach ($this->accrueManagementDifferential(
            $policy, $payment, $seller, $basePremium, $tierId, $sellerMgmtFee, $asOf,
        ) as $row) {
            $created[] = $row;
        }

        return array_values(array_filter($created));
    }

    /**
     * Accrue commission for a สลักหลัง (endorsement) premium delta — the SAME
     * three flows as a normal payment (seller direct + referral upline +
     * management-differential chain), but on the endorsement's SIGNED net
     * instead of a collected payment, and every row tagged ENDORSEMENT_COMMISSION
     * so it reads as an endorsement adjustment in the payout.
     *
     * $signedNet is the additional net premium: positive = เพิ่มเบี้ย (commission
     * flows OUT to seller + upline), negative = ลดเบี้ย/refund (commission is
     * clawed back from seller + upline). All amounts carry the sign of $signedNet.
     *
     * Bypasses accrueForPayment's positive-amount guard + net-premium cap (those
     * are for collecting the base premium, not for a delta). Idempotent per
     * payment via upsertLedger's key.
     *
     * @return list<CommissionLedger>
     */
    public function accrueEndorsementDelta(Policy $policy, PolicyPayment $payment, float $signedNet): array
    {
        if ($policy->writing_agent_id === null || abs($signedNet) < 0.005) {
            return [];
        }
        $seller = Agent::query()->find($policy->writing_agent_id);
        if ($seller === null) {
            return [];
        }

        $asOf = $policy->create_date?->toDateString();
        [$tierId, $referralRate] = $this->resolveTierAndReferralRate($policy);
        $sellerRankId = $this->rankIdAsOf($seller, $asOf);
        $sellerMgmtFee = $this->resolveMgmtFeeForAgent($tierId, $sellerRankId);

        $created = [];

        // 1. Seller's own commission on the delta — the policy's hub→agent BASE
        //    rate only (bug 1b: the seller's own mgmt fee is NOT added to their
        //    own commission; it flows up the chain). Matches DIRECT_COMMISSION.
        $sellerRate = (float) ($policy->comm_hub_to_agent_rate ?? 0);
        $created[] = $this->endorsementRow(
            $policy, $payment, 'seller', (int) $seller->id, (int) $seller->id,
            $signedNet, $sellerRate, $tierId, $sellerRankId,
        );

        // 2. Referral fee to the seller's first live upline, on the delta.
        //    Always create the row even at a 0% referral rate (฿0) so the upline's
        //    referral stream reflects that the endorsement happened — a 0 is
        //    meaningful ("computed, nothing owed"), not an absent row.
        $upline = $this->firstLiveUpline((int) $seller->id);
        if ($upline !== null) {
            $created[] = $this->endorsementRow(
                $policy, $payment, 'referral', (int) $upline->id, (int) $seller->id,
                $signedNet, $referralRate, $tierId, $this->rankIdAsOf($upline, $asOf),
            );
        }

        // 3. Management differential up the chain, on the delta. Same clamped
        //    diff-rate ladder as a normal payment (max_passed accumulates from
        //    the seller's own mgmt fee); each upline's amount carries the sign.
        $maxPassed = $sellerMgmtFee;
        $depth = 0;
        $seen = [(int) $seller->id => true];
        $currentParentId = $seller->parent_agent_id !== null ? (int) $seller->parent_agent_id : null;
        while ($currentParentId !== null && $depth < self::MAX_CHAIN_DEPTH) {
            if (isset($seen[$currentParentId])) {
                break;
            }
            $seen[$currentParentId] = true;
            $upline = Agent::query()->find($currentParentId);
            if ($upline === null) {
                break;
            }
            if ($upline->deleted_at !== null || ! (bool) $upline->active) {
                $currentParentId = $upline->parent_agent_id !== null ? (int) $upline->parent_agent_id : null;
                $depth++;

                continue;
            }
            $uplineRankId = $this->rankIdAsOf($upline, $asOf);
            $uplineMgmtFee = $this->resolveMgmtFeeForAgent($tierId, $uplineRankId);
            $diffRate = max(0, $uplineMgmtFee - $maxPassed);
            // Always create the mgm differential row for every upline in the chain,
            // even at a 0 diff-rate (฿0) — an endorsement affects the whole mgm
            // chain, and a 0 row tells each upline it was computed (nothing owed)
            // rather than silently omitting them.
            $created[] = $this->endorsementRow(
                $policy, $payment, "diff:{$upline->id}", (int) $upline->id, (int) $seller->id,
                $signedNet, $diffRate, $tierId, $uplineRankId,
            );
            if ($uplineMgmtFee > $maxPassed) {
                $maxPassed = $uplineMgmtFee;
            }
            $currentParentId = $upline->parent_agent_id !== null ? (int) $upline->parent_agent_id : null;
            $depth++;
        }

        return array_values(array_filter($created));
    }

    /**
     * One ENDORSEMENT_COMMISSION row (signed) for a beneficiary. The $role tag
     * (seller / referral / diff:<id>) is baked into the idempotency key so the
     * same upline can receive BOTH a referral and a differential row on one
     * endorsement payment without the keys colliding.
     */
    private function endorsementRow(
        Policy $policy, PolicyPayment $payment, string $role,
        int $beneficiaryId, int $sourceId, float $signedNet, float $rate, ?int $tierId, ?int $rankId,
    ): CommissionLedger {
        $key = "endorsement:{$role}:payment:{$payment->id}:agent:{$beneficiaryId}";
        $existing = CommissionLedger::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        return CommissionLedger::create([
            'tenant_id' => $policy->tenant_id,
            'payout_type' => CommissionLedger::TYPE_ENDORSEMENT_COMMISSION,
            'beneficiary_agent_id' => $beneficiaryId,
            'policy_id' => $policy->id,
            'policy_payment_id' => $payment->id,
            'source_agent_id' => $sourceId,
            'base_premium' => round($signedNet, 2),
            'rate_applied' => $rate,
            'amount' => round($signedNet * $rate, 2),  // signed: + increase, − refund
            'standard_rate' => $rate,
            'tier_id' => $tierId,
            'rank_id_at_accrual' => $rankId,
            'payer_source' => CommissionLedger::PAYER_INSURER,
            'idempotency_key' => $key,
            'status' => CommissionLedger::STATUS_UNSETTLED,
        ]);
    }

    // ── Rate resolvers ────────────────────────────────────────────────────

    /**
     * Dispatch based on insure_type: Life uses PR #5 tables (stubbed until
     * PR-H), non-life uses the carrier×product_type matrix.
     */
    private function resolveBaseRate(Policy $policy, PolicyPayment $payment): ?BaseRate
    {
        $insureType = strtolower((string) ($policy->carrier?->insure_type ?? ''));
        if ($insureType === 'life') {
            return $this->lifeResolver->resolve($policy, $payment);
        }

        return $this->nonLifeResolver->resolve($policy, $payment);
    }

    /**
     * Look up the tier for a policy and its referral rate.
     *
     * Tier resolution order:
     *   1. products.commission_tier_id — the operator-set "ระดับค่าคอม"
     *      on the product form.
     *   2. Fallback: product_types.tier_id via the product's product_type_id.
     *      Retained for rollout safety; legacy products that had a
     *      product_type_id but were never re-saved through the new form
     *      keep working.
     *
     * @return array{0: int|null, 1: float} [tier_id, referral_fee_rate].
     *                                      referral_fee_rate defaults to 0 when tier missing.
     */
    private function resolveTierAndReferralRate(Policy $policy): array
    {
        $tierId = $policy->product?->commission_tier_id !== null
            ? (int) $policy->product->commission_tier_id
            : null;

        if ($tierId === null) {
            $productTypeId = $policy->product?->product_type_id;
            if ($productTypeId === null) {
                return [null, 0.0];
            }

            $tierId = DB::table('product_types')
                ->where('id', $productTypeId)
                ->value('tier_id');
            if ($tierId === null) {
                return [null, 0.0];
            }
            $tierId = (int) $tierId;
        }

        // Referral rate lives on the tier×rank grid. It's tier-scoped
        // (typically constant across all rank rows within a tier), so
        // we look up against any rank row — take level 1 which always
        // exists per RankSeeder.
        $rate = (float) (DB::table('commission_tier_rank_rates as ctrr')
            ->join('ranks as r', 'r.id', '=', 'ctrr.rank_id')
            ->where('ctrr.tier_id', $tierId)
            ->where('r.level', 1)
            ->value('ctrr.referral_fee_rate') ?? 0);

        return [(int) $tierId, $rate];
    }

    /**
     * Mgmt fee for a specific agent in a specific tier. Returns 0 when
     * any part of the lookup chain is missing (no tier, no rank, or no
     * row in commission_tier_rank_rates).
     */
    private function resolveMgmtFeeForAgent(?int $tierId, ?int $rankId): float
    {
        if ($tierId === null || $rankId === null) {
            return 0.0;
        }

        return (float) (CommissionTierRankRate::query()
            ->where('tier_id', $tierId)
            ->where('rank_id', $rankId)
            ->value('mgmt_fee_rate') ?? 0);
    }

    /**
     * The agent's rank_id AS OF a given date (วันที่สมัคร / create_date).
     *
     * A policy's commission must reflect the agent's level at the time the
     * application was made — a later promotion/demotion must not change this
     * policy's payout. Resolution:
     *   1. The latest APPROVED rank_promotions row with promoted_at <= asOf
     *      (its to_rank_id is the rank in force on that date).
     *   2. If no promotion took effect on/before asOf — or asOf is unknown —
     *      fall back to the agent's current rank_id (the only snapshot we have
     *      for agents with no promotion history, e.g. all migrated agents).
     *
     * `promoted_at` is a timestamp; compare against the end of the as-of day
     * so a promotion dated the same day as the application counts as in force.
     */
    private function rankIdAsOf(Agent $agent, ?string $asOf): ?int
    {
        $current = $agent->rank_id !== null ? (int) $agent->rank_id : null;
        if ($asOf === null) {
            return $current;
        }

        $rankId = DB::table('rank_promotions')
            ->where('agent_id', $agent->id)
            ->where('status', 'approved')
            ->whereNotNull('promoted_at')
            ->where('promoted_at', '<=', $asOf.' 23:59:59')
            ->orderByDesc('promoted_at')
            ->orderByDesc('id')
            ->value('to_rank_id');

        return $rankId !== null ? (int) $rankId : $current;
    }

    // ── Accrual writers ───────────────────────────────────────────────────

    /**
     * Write the seller's DIRECT_COMMISSION row. Combines standard rate +
     * seller's own mgmt fee — matches Excel Sheet2's "ค่าคอมถ้าขายเอง
     * ของแต่ละชั้น" column.
     */
    private function accrueDirectCommission(
        Policy $policy,
        PolicyPayment $payment,
        Agent $seller,
        float $basePremium,
        BaseRate $baseRate,
        ?int $tierId,
        float $sellerMgmtFee,
        ?int $sellerRankId,
    ): CommissionLedger {
        // Bug 1b — the seller earns the hub→agent BASE rate only. Their own
        // management fee does NOT add to their direct commission; management
        // fees flow only UP the chain (MANAGEMENT_DIFFERENTIAL rows to uplines).
        // (Was: $baseRate->rate + $sellerMgmtFee, which over-paid the seller.)
        //
        // Bug 1b (confirmed) — the seller's direct rate IS the policy's own
        // hub→agent rate (comm_hub_to_agent_rate), per policy, which is what the
        // policy + payout screens display and what an operator can edit. The
        // product rate matrix ($baseRate->rate) is only the FALLBACK for a
        // migrated policy with no stored hub→agent rate. This makes the ledger
        // and the policy-stored commission use the same rate (so the two engines
        // reconcile).
        $policyRate = $policy->comm_hub_to_agent_rate !== null ? (float) $policy->comm_hub_to_agent_rate : null;
        $directRate = $policyRate !== null && $policyRate > 0 ? $policyRate : $baseRate->rate;
        $amount = round($basePremium * $directRate, 2);

        return $this->upsertLedger(
            payoutType: CommissionLedger::TYPE_DIRECT_COMMISSION,
            beneficiaryAgentId: (int) $seller->id,
            policy: $policy,
            payment: $payment,
            sourceAgentId: (int) $seller->id,
            basePremium: $basePremium,
            rateApplied: $directRate,
            amount: $amount,
            standardRate: $directRate,
            // Seller's own mgmt fee is recorded for audit/visibility but is NOT
            // part of the seller's direct amount (it's paid up the chain).
            mgmtFeeRate: $sellerMgmtFee,
            tierId: $tierId,
            // Snapshot the rank that was actually applied — the seller's rank
            // AS OF the application date (create_date), not their current rank.
            rankIdAtAccrual: $sellerRankId,
            mgmtFeeAmount: 0.0,
        );
    }

    /**
     * REFERRAL_FEE: `premium × referral_rate` paid to the seller's first
     * live upline. Standard rate is the base commission (informational
     * only — the rate_applied that drives amount is the referral_rate).
     */
    private function accrueReferralFee(
        Policy $policy,
        PolicyPayment $payment,
        Agent $seller,
        Agent $upline,
        float $basePremium,
        float $referralRate,
        ?int $tierId,
        ?int $uplineRankId,
    ): CommissionLedger {
        $amount = round($basePremium * $referralRate, 2);

        return $this->upsertLedger(
            payoutType: CommissionLedger::TYPE_REFERRAL_FEE,
            beneficiaryAgentId: (int) $upline->id,
            policy: $policy,
            payment: $payment,
            sourceAgentId: (int) $seller->id,
            basePremium: $basePremium,
            rateApplied: $referralRate,
            amount: $amount,
            standardRate: null,   // referral is not derived from standard
            mgmtFeeRate: null,    // referral is not a mgmt fee
            tierId: $tierId,
            // Upline rank AS OF the application date (create_date).
            rankIdAtAccrual: $uplineRankId,
        );
    }

    /**
     * MANAGEMENT_DIFFERENTIAL: walk the upline chain from seller's direct
     * upline upward. For each upline, write a row with
     *   diff_rate = max(0, upline_mgmt_fee - max_passed)
     * where max_passed accumulates the highest mgmt_fee seen so far
     * (starting at seller_mgmt_fee).
     *
     * Zero-amount rows ARE written per user's explicit choice ("write
     * for audit"). Deleted/inactive uplines are skipped but the walk
     * continues upward — commissions still flow past a departed link.
     *
     * @return list<CommissionLedger>
     */
    private function accrueManagementDifferential(
        Policy $policy,
        PolicyPayment $payment,
        Agent $seller,
        float $basePremium,
        ?int $tierId,
        float $sellerMgmtFee,
        ?string $asOf,
    ): array {
        $created = [];
        $maxPassed = $sellerMgmtFee;
        $depth = 0;
        $seen = [(int) $seller->id => true];

        $currentParentId = $seller->parent_agent_id !== null ? (int) $seller->parent_agent_id : null;

        while ($currentParentId !== null && $depth < self::MAX_CHAIN_DEPTH) {
            if (isset($seen[$currentParentId])) {
                break; // cycle guard
            }
            $seen[$currentParentId] = true;

            $upline = Agent::query()->find($currentParentId);
            if ($upline === null) {
                break;
            }

            // Skip inactive/deleted uplines but continue walking upward.
            $isLive = $upline->deleted_at === null && (bool) $upline->active;
            if (! $isLive) {
                $currentParentId = $upline->parent_agent_id !== null ? (int) $upline->parent_agent_id : null;
                $depth++;

                continue;
            }

            $uplineRankId = $this->rankIdAsOf($upline, $asOf);
            $uplineMgmtFee = $this->resolveMgmtFeeForAgent($tierId, $uplineRankId);
            $diffRate = max(0, $uplineMgmtFee - $maxPassed);
            $amount = round($basePremium * $diffRate, 2);

            $created[] = $this->upsertLedger(
                payoutType: CommissionLedger::TYPE_MANAGEMENT_DIFFERENTIAL,
                beneficiaryAgentId: (int) $upline->id,
                policy: $policy,
                payment: $payment,
                sourceAgentId: (int) $seller->id,
                basePremium: $basePremium,
                rateApplied: $diffRate,
                amount: $amount,
                standardRate: null,
                mgmtFeeRate: $uplineMgmtFee,
                tierId: $tierId,
                // Upline rank AS OF the application date (create_date).
                rankIdAtAccrual: $uplineRankId,
            );

            // Update max_passed AFTER we've written this upline's row.
            if ($uplineMgmtFee > $maxPassed) {
                $maxPassed = $uplineMgmtFee;
            }

            $currentParentId = $upline->parent_agent_id !== null ? (int) $upline->parent_agent_id : null;
            $depth++;
        }

        return $created;
    }

    // ── Upline helpers ────────────────────────────────────────────────────

    /**
     * Walk up from an agent skipping inactive/deleted links; return the
     * first live upline (or null if none). Used for REFERRAL_FEE, whose
     * beneficiary rule per Excel Sheet2 rule 5 is "the seller's team
     * leader" — i.e. the nearest live person above.
     */
    private function firstLiveUpline(int $agentId): ?Agent
    {
        $seen = [$agentId => true];
        $depth = 0;
        $currentParentId = Agent::query()->where('id', $agentId)->value('parent_agent_id');

        while ($currentParentId !== null && $depth < self::MAX_CHAIN_DEPTH) {
            $currentParentId = (int) $currentParentId;
            if (isset($seen[$currentParentId])) {
                return null; // cycle
            }
            $seen[$currentParentId] = true;

            $agent = Agent::query()->find($currentParentId);
            if ($agent === null) {
                return null;
            }
            if ($agent->deleted_at === null && (bool) $agent->active) {
                return $agent;
            }

            $currentParentId = $agent->parent_agent_id;
            $depth++;
        }

        return null;
    }

    // ── Ledger writer ─────────────────────────────────────────────────────

    /**
     * Insert-or-return via idempotency_key. Central write path for all
     * three payout types.
     */
    private function upsertLedger(
        string $payoutType,
        int $beneficiaryAgentId,
        Policy $policy,
        PolicyPayment $payment,
        ?int $sourceAgentId,
        float $basePremium,
        float $rateApplied,
        float $amount,
        ?float $standardRate,
        ?float $mgmtFeeRate,
        ?int $tierId,
        ?int $rankIdAtAccrual,
        ?float $mgmtFeeAmount = null,
    ): CommissionLedger {
        $key = "payment:{$payment->id}:{$payoutType}:{$beneficiaryAgentId}";

        // Fast path: already accrued (replay / retry).
        $existing = CommissionLedger::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        return CommissionLedger::create([
            'tenant_id' => $policy->tenant_id,
            'payout_type' => $payoutType,
            'beneficiary_agent_id' => $beneficiaryAgentId,
            'policy_id' => $policy->id,
            'policy_payment_id' => $payment->id,
            'source_agent_id' => $sourceAgentId,
            'base_premium' => $basePremium,
            'rate_applied' => $rateApplied,
            'amount' => $amount,
            'mgmt_fee_amount' => $mgmtFeeAmount,
            'standard_rate' => $standardRate,
            'mgmt_fee_rate' => $mgmtFeeRate,
            'tier_id' => $tierId,
            'rank_id_at_accrual' => $rankIdAtAccrual,
            'payer_source' => CommissionLedger::PAYER_INSURER,
            'idempotency_key' => $key,
            'status' => CommissionLedger::STATUS_UNSETTLED,
        ]);
    }
}
