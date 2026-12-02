<?php

declare(strict_types=1);

namespace App\Services\Policy;

use App\Models\Policy;
use App\Models\PolicyInstallment;
use App\Models\PolicyPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PremiumDue
{
    public const ENDORSEMENT_TOTAL_SQL = "(SELECT COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.additionalTotal')) AS DECIMAL(15,2))), 0) FROM policy_events e WHERE e.policy_id = p.id AND e.type = 'endorsement.premium_change' AND e.voided_at IS NULL)";

    public const PAID_TOTAL_SQL = '(SELECT COALESCE(SUM(pp.amount + pp.adjustment_amount),0) FROM policy_payments pp WHERE pp.policy_id = p.id AND pp.voided_at IS NULL)';

    public const PAID_COUNT_SQL = '(SELECT COUNT(*) FROM policy_payments pp WHERE pp.policy_id = p.id AND pp.voided_at IS NULL)';

    /**
     * SQL form of due() for the NON-installment branch only — mirrors the PHP
     * `$gross = (total>0 ? total : base) + endorsement; return max(base, gross)`.
     * `$e` is the endorsement-total expression to fold in (pass '0' when none).
     * Callers that reference this on an aliased `policies p` must keep that alias.
     * Do NOT use for installment policies — their due = Σ amount_due instead.
     */
    public static function dueNonInstallmentSql(string $endorsementExpr): string
    {
        $base = '(COALESCE(p.main_premium,0) + COALESCE(p.compulsory_premium,0))';
        $gross = "((CASE WHEN COALESCE(p.total_premium_paid,0) > 0 THEN p.total_premium_paid ELSE {$base} END) + ({$endorsementExpr}))";

        return "GREATEST({$base}, {$gross})";
    }

    public static function due(float $main, float $compulsory, float $totalPremiumPaid, Collection $installments, float $endorsementTotal): float
    {
        if ($installments->isNotEmpty()) {
            // Installment due = the งวด schedule sum, floored at the policy's own
            // premium (main + compulsory).
            //
            // F-ENDO-1 — a premium-change endorsement updates main_premium/
            // annual_premium, and the PolicyObserver REBUILDS the งวด schedule from
            // the new premium — but ONLY while the schedule is unbilled
            // (InstallmentSchedule::sync skips the rebuild once any งวด has a
            // payment). So on an already-billed ผ่อน policy the schedule FREEZES and
            // the endorsement delta is lost from Σ amount_due (verified live on
            // policy 21810: after billing งวด 1 then endorsing +3,000, main rose to
            // 17,000 but the schedule stayed 14,000 and due wrongly stayed 14,000).
            // Since main_premium always reflects applied endorsements, flooring the
            // schedule sum at (main + compulsory) collects the frozen delta while
            // NEVER double-counting the unbilled case (there schedule == main, so
            // the floor is a no-op).
            $scheduleSum = $installments->sum(fn (PolicyInstallment $i) => (float) $i->amount_due);

            return round(max($scheduleSum, $main + $compulsory), 2);
        }

        $base = $main + $compulsory;
        // Gross = the policy's own total premium plus any premium-change
        // endorsements. When total_premium_paid is missing (0) — e.g. a policy
        // saved without running a สูตร, or a legacy row — fall back to $base as
        // the pre-endorsement gross so the endorsement additional premium is
        // STILL counted. The old `> 0 ? ... : 0.0` dropped endorsements entirely
        // whenever total_premium_paid was 0, understating `due` and wrongly
        // flagging such policies as overpaid.
        $gross = ($totalPremiumPaid > 0 ? $totalPremiumPaid : $base) + $endorsementTotal;

        return round(max($base, $gross), 2);
    }

    public static function paid(float $paymentsSum, int $paymentCount, bool $legacy, float $due): float
    {
        if ($legacy && $paymentCount === 0) {
            return round($due, 2);
        }

        return round($paymentsSum, 2);
    }

    public static function legacySettled(bool $legacy, int $paymentCount): bool
    {
        return $legacy && $paymentCount === 0;
    }

    public static function forPolicy(Policy $policy): array
    {
        $installments = $policy->installments()->get();
        $endorse = (float) DB::table('policy_events')
            ->where('policy_id', $policy->id)
            ->where('type', 'endorsement.premium_change')
            ->whereNull('voided_at')
            ->get(['payload'])
            ->sum(function (object $e): float {
                $payload = is_string($e->payload) ? (json_decode($e->payload, true) ?: []) : (array) $e->payload;

                return (float) ($payload['additionalTotal'] ?? 0);
            });
        $live = DB::table('policy_payments')->where('policy_id', $policy->id)->whereNull('voided_at');
        $sum = (float) (clone $live)->sum(DB::raw(PolicyPayment::creditSql()));
        $count = (int) (clone $live)->count();
        $cash = (float) (clone $live)->sum('amount');
        $toCarrier = (float) (clone $live)->where('payee', PolicyPayment::PAYEE_CARRIER)->sum('amount');
        $due = self::due(
            (float) ($policy->main_premium ?? 0),
            (float) ($policy->compulsory_premium ?? 0),
            (float) ($policy->total_premium_paid ?? 0),
            $installments,
            $endorse,
        );
        $legacy = (bool) $policy->imported_from_legacy;
        $paid = self::paid($sum, $count, $legacy, $due);

        return [
            'due' => $due,
            'paid' => $paid,
            'outstanding' => round($due - $paid, 2),
            'cashReceived' => round($cash, 2),
            'toCarrier' => round($toCarrier, 2),
            'toInsureHub' => round($cash - $toCarrier, 2),
            'paymentCount' => $count,
            'legacySettled' => self::legacySettled($legacy, $count),
        ];
    }
}
