<?php

declare(strict_types=1);

namespace App\Services\Policy;

use App\Models\CommissionLedger;
use App\Models\Policy;
use App\Models\PolicyEvent;
use App\Models\PolicyPayment;
use Illuminate\Support\Facades\DB;

final class EndorsementRecorder
{
    public const TYPES = [
        'endorsement.premium_change',   // ปรับเบี้ย (เพิ่ม/ลด)
        'endorsement.coverage_change',  // เปลี่ยนความคุ้มครอง
        'endorsement.date_change',      // เปลี่ยนวันที่คุ้มครอง
    ];

    public static function record(Policy $policy, string $type, array $payload, ?int $userId, ?callable $apply = null): PolicyEvent
    {
        return DB::transaction(function () use ($policy, $type, $payload, $userId, $apply): PolicyEvent {
            $locked = Policy::query()->whereKey($policy->id)->lockForUpdate()->firstOrFail(['id', 'endorsement_count']);
            $seq = (int) $locked->endorsement_count + 1;
            Policy::query()->whereKey($policy->id)->update(['endorsement_count' => $seq]);
            $policy->setRawAttributes(array_merge($policy->getAttributes(), ['endorsement_count' => $seq]), true);

            if ($apply !== null) {
                $apply($policy);
            }

            return PolicyEvent::create([
                'policy_id' => $policy->id,
                'type' => $type,
                'endorsement_seq' => $seq,
                'occurred_at' => now(),
                'by_user_id' => $userId,
                'payload' => $payload,
            ]);
        });
    }

    /**
     * Generate the separate money track for a ปรับเบี้ย endorsement:
     *   1. a policy_payments row (adjustment_kind='endorsement') carrying the
     *      signed total + net/duty/vat — kept OUT of the policy's main ยอดค้างชำระ
     *      by PremiumDue;
     *   2. an agent commission ledger (ENDORSEMENT_COMMISSION) on the additional
     *      NET premium at the policy's hub→agent rate, signed by direction;
         * Idempotent on (policy_payment), keyed to the event. Call inside the same
     * transaction as record()/update().
     */
    public static function syncEndorsementPayment(Policy $policy, PolicyEvent $event): void
    {
        $p = $event->payload ?? [];
        $net = round((float) ($p['additionalPremium'] ?? 0), 2);   // already signed (− on decrease)
        $duty = round((float) ($p['additionalDutyStamp'] ?? 0), 2);
        $vat = round((float) ($p['additionalVat'] ?? 0), 2);
        $total = round((float) ($p['additionalTotal'] ?? ($net + $duty + $vat)), 2);
        $effectiveDate = $p['effectiveDate'] ?? now('Asia/Bangkok')->toDateString();

        // Replace any prior payment for this event (edit path) so amounts stay in
        // sync with the latest payload — reverse its ledgers first, then rebuild.
        self::reverseEndorsementPayment($policy, $event);
        if (abs($total) < 0.005 && abs($net) < 0.005) {
            return; // nothing to collect/refund
        }

        $payment = PolicyPayment::create([
            'policy_id' => $policy->id,
            'payment_date' => substr((string) $effectiveDate, 0, 10),
            'amount' => $total,                 // signed: + collect, − refund
            'net_amount' => $net,
            'duty_amount' => $duty,
            'vat_amount' => $vat,
            'adjustment_amount' => 0,
            'adjustment_kind' => PolicyPayment::ADJ_ENDORSEMENT,
            'method' => 'transfer',
            'payee' => PolicyPayment::PAYEE_INSUREHUB ?? 'insurehub',
            'reference' => 'ENDO-'.($event->endorsement_seq ?? $event->id),
            'note' => 'สลักหลัง #'.($event->endorsement_seq ?? $event->id).' '.($p['reason'] ?? ''),
            'endorsement_event_id' => $event->id,
        ]);

        // Agent commission on the additional net premium (signed), at the
        // policy's hub→agent rate. Only the AGENT-payable row goes to
        // commission_ledgers — the insurer→hub margin on an endorsement is the
        // carrier's receivable side, tracked by commission_receivables, not a
        // payable ledger, so it is intentionally not written here (avoids the
        // payout list picking up a non-payable margin row).
        $agentId = $policy->writing_agent_id;
        if ($agentId !== null && abs($net) >= 0.005) {
            $agentRate = (float) ($policy->comm_hub_to_agent_rate ?? 0);
            self::endorsementLedger($policy, $payment, $agentId, $agentId, $net, $agentRate);
        }
    }

    /** The agent ENDORSEMENT_COMMISSION ledger row (idempotent per payment). */
    private static function endorsementLedger(Policy $policy, PolicyPayment $payment, int $beneficiary, int $source, float $net, float $rate): void
    {
        $amount = round($net * $rate, 2);
        if (abs($amount) < 0.005) {
            return;
        }
        $key = "endorsement-commission:agent:payment:{$payment->id}";
        if (CommissionLedger::query()->where('idempotency_key', $key)->exists()) {
            return;
        }
        CommissionLedger::create([
            'tenant_id' => $policy->tenant_id,
            'payout_type' => CommissionLedger::TYPE_ENDORSEMENT_COMMISSION,
            'beneficiary_agent_id' => $beneficiary,
            'policy_id' => $policy->id,
            'policy_payment_id' => $payment->id,
            'source_agent_id' => $source,
            'base_premium' => round($net, 2),
            'rate_applied' => $rate,
            'amount' => $amount,                 // signed: + increase, − decrease
            'standard_rate' => $rate,
            'tier_id' => null,
            'rank_id_at_accrual' => $policy->rank_id !== null ? (int) $policy->rank_id : null,
            // Insurer funds the commission (same as DIRECT_COMMISSION), so this
            // is agent-payable and shows in the ทำจ่ายค่าคอม list.
            'payer_source' => CommissionLedger::PAYER_INSURER,
            'idempotency_key' => $key,
            'status' => CommissionLedger::STATUS_UNSETTLED,
        ]);
    }

    /** Void the endorsement's payment + its commission ledgers (edit/void path).
     *  Only touches UNSETTLED ledgers — a paid-out endorsement commission is left
     *  for the payout reversal flow, not silently removed. */
    public static function reverseEndorsementPayment(Policy $policy, PolicyEvent $event): void
    {
        $payments = PolicyPayment::query()
            ->where('policy_id', $policy->id)
            ->where('adjustment_kind', PolicyPayment::ADJ_ENDORSEMENT)
            ->where('endorsement_event_id', $event->id)
            ->whereNull('voided_at')
            ->get();
        foreach ($payments as $pay) {
            CommissionLedger::query()
                ->where('policy_payment_id', $pay->id)
                ->where('payout_type', CommissionLedger::TYPE_ENDORSEMENT_COMMISSION)
                ->where('status', CommissionLedger::STATUS_UNSETTLED)
                ->whereNull('payout_batch_id')
                ->delete();
            $pay->forceFill(['voided_at' => now(), 'void_reason' => 'endorsement reversed/edited'])->save();
        }
    }

    public static function void(Policy $policy, PolicyEvent $event, ?int $userId, string $reason): PolicyEvent
    {
        DB::transaction(function () use ($policy, $event, $userId, $reason): void {
            $event->forceFill([
                'voided_at' => now(),
                'voided_by_user_id' => $userId,
                'void_reason' => $reason,
            ])->save();

            if ($event->type === 'endorsement.premium_change'
                || $event->type === 'endorsement.premium_coverage_change') {
                // The merged type carries both the premium capture and the
                // coverage move in after.coverage; resyncPremium restores both.
                self::resyncPremium($policy);
                // Void the สลักหลัง payment + its (unsettled) commission ledgers.
                self::reverseEndorsementPayment($policy, $event);
            } elseif ($event->type === 'endorsement.coverage_change') {
                self::resyncCoverage($policy);
            } elseif ($event->type === 'endorsement.date_change') {
                self::resyncExpiry($policy);
            }
        });

        return $event->fresh(['user', 'voidedBy']);
    }

    public static function resyncPremium(Policy $policy): void
    {
        $premiumEvents = PolicyEvent::query()
            ->where('policy_id', $policy->id)
            ->whereIn('type', ['endorsement.premium_change', 'endorsement.premium_coverage_change'])
            ->orderBy('endorsement_seq')
            ->orderBy('id')
            ->get(['id', 'payload', 'voided_at', 'endorsement_seq']);

        if ($premiumEvents->isEmpty()) {
            return;
        }

        $active = $premiumEvents->whereNull('voided_at');
        $target = $active->isNotEmpty()
            ? ($active->last()->payload['after'] ?? null)
            : ($premiumEvents->first()->payload['before'] ?? null);

        if (! is_array($target)) {
            return;
        }

        if (isset($target['annualPremium'])) {
            $policy->annual_premium = (float) $target['annualPremium'];
            $policy->main_premium = isset($target['mainPremium']) && $target['mainPremium'] !== null
                ? (float) $target['mainPremium']
                : (float) $target['annualPremium'];
        }
        if (isset($target['coverage'])) {
            $policy->coverage = (float) $target['coverage'];
        }
        $policy->save();
    }

    /** Re-point policy.coverage at the latest active coverage_change (or the
     *  original before-value if all are voided). Mirrors resyncPremium. */
    public static function resyncCoverage(Policy $policy): void
    {
        $events = PolicyEvent::query()
            ->where('policy_id', $policy->id)
            ->where('type', 'endorsement.coverage_change')
            ->orderBy('endorsement_seq')->orderBy('id')
            ->get(['id', 'payload', 'voided_at']);
        if ($events->isEmpty()) {
            return;
        }
        $active = $events->whereNull('voided_at');
        $target = $active->isNotEmpty()
            ? ($active->last()->payload['after'] ?? null)
            : ($events->first()->payload['before'] ?? null);
        if (is_array($target) && isset($target['coverage'])) {
            $policy->coverage = (float) $target['coverage'];
            $policy->save();
        }
    }

    /** Re-point policy.expiry_date at the latest active date_change (or the
     *  original before-value if all are voided). */
    public static function resyncExpiry(Policy $policy): void
    {
        $events = PolicyEvent::query()
            ->where('policy_id', $policy->id)
            ->where('type', 'endorsement.date_change')
            ->orderBy('endorsement_seq')->orderBy('id')
            ->get(['id', 'payload', 'voided_at']);
        if ($events->isEmpty()) {
            return;
        }
        $active = $events->whereNull('voided_at');
        $target = $active->isNotEmpty()
            ? ($active->last()->payload['after'] ?? null)
            : ($events->first()->payload['before'] ?? null);
        if (is_array($target) && array_key_exists('expiryDate', $target)) {
            $policy->expiry_date = $target['expiryDate'] ?: null;
            $policy->save();
        }
    }
}
