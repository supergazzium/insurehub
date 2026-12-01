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

    /**
     * Paid = payment credits + the WHT-1 withheld tax (ภาษีหัก ณ ที่จ่าย), which
     * is money the customer paid toward the premium via withholding at source.
     * Mirrors PremiumDue::paid() so the collections/follow-up lists agree with
     * the policy payment panel (UAT A-wht).
     */
    public const PAID_TOTAL_SQL = "((SELECT COALESCE(SUM(pp.amount + pp.adjustment_amount),0) FROM policy_payments pp WHERE pp.policy_id = p.id AND pp.voided_at IS NULL) + (CASE WHEN p.wht_status = 'WHT 1' THEN COALESCE(p.wht_amt,0) ELSE 0 END))";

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
            return round($installments->sum(fn (PolicyInstallment $i) => (float) $i->amount_due), 2);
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

    public static function paid(float $paymentsSum, int $paymentCount, bool $legacy, float $due, float $whtCredit = 0.0): float
    {
        if ($legacy && $paymentCount === 0) {
            return round($due, 2);
        }

        // ภาษีหัก ณ ที่จ่าย (WHT 1): the 1% withheld at source is money the
        // customer paid toward the premium — it went to the revenue department,
        // not into the transfer — so it counts as paid. Without this a fully-
        // settled WHT policy reads as short by the withheld amount (UAT A-wht).
        return round($paymentsSum + max(0.0, $whtCredit), 2);
    }

    public static function legacySettled(bool $legacy, int $paymentCount): bool
    {
        return $legacy && $paymentCount === 0;
    }

    /**
     * The withheld-tax amount that counts as paid. Only "WHT 1" policies have
     * tax actually withheld at source (≈1% of net); "WHT 2" (and no-WHT) carry
     * no withholding, so nothing is credited. A legacy-settled policy (0
     * payments) already reads as fully paid, so no WHT credit is needed there.
     */
    public static function whtCredit(Policy $policy): float
    {
        if ((string) ($policy->wht_status ?? '') !== 'WHT 1') {
            return 0.0;
        }

        return max(0.0, (float) ($policy->wht_amt ?? 0));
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
        $wht = self::whtCredit($policy);
        $paid = self::paid($sum, $count, $legacy, $due, $wht);

        return [
            'due' => $due,
            'paid' => $paid,
            'whtCredit' => round($wht, 2),
            'outstanding' => round($due - $paid, 2),
            'cashReceived' => round($cash, 2),
            'toCarrier' => round($toCarrier, 2),
            'toInsureHub' => round($cash - $toCarrier, 2),
            'paymentCount' => $count,
            'legacySettled' => self::legacySettled($legacy, $count),
        ];
    }
}
