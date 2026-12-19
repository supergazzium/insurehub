<?php

declare(strict_types=1);

namespace App\Services\Policy;

use App\Models\Policy;
use App\Support\SqlDialect;
use App\Models\PolicyInstallment;
use App\Models\PolicyPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PremiumDue
{
    // สลักหลัง is tracked separately (own payment, excluded from main due/paid),
    // so its endorsement total no longer feeds the policy's ยอดค้างชำระ.
    public const ENDORSEMENT_TOTAL_SQL = '0';

    // Exclude endorsement-adjustment payments from the main paid total/count —
    // those belong to the สลักหลัง track, not the policy's premium collection.
    public const PAID_TOTAL_SQL = "(SELECT COALESCE(SUM(pp.amount + pp.adjustment_amount),0) FROM policy_payments pp WHERE pp.policy_id = p.id AND pp.voided_at IS NULL AND (pp.adjustment_kind <> 'endorsement' OR pp.adjustment_kind IS NULL))";

    public const PAID_COUNT_SQL = "(SELECT COUNT(*) FROM policy_payments pp WHERE pp.policy_id = p.id AND pp.voided_at IS NULL AND (pp.adjustment_kind <> 'endorsement' OR pp.adjustment_kind IS NULL))";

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

        return SqlDialect::greatest($base, $gross);
    }

    public static function due(float $main, float $compulsory, float $totalPremiumPaid, Collection $installments, float $endorsementTotal, float $dutyStamp = 0.0): float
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

            // Fold the signed endorsement total in on top of the schedule floor so
            // a สลักหลัง moves an installment policy's due too. Duty stamp is part
            // of the floor (bug 3) — the schedule sum, when larger, already
            // includes it, so the max() keeps the correct figure either way.
            return round(max($scheduleSum, $main + $compulsory + $dutyStamp) + $endorsementTotal, 2);
        }

        // total_premium_paid, when present, is the AUTHORITATIVE gross of the
        // bill — it is net + VAT + อากรแสตมป์ as saved by the wizard (and by the
        // legacy import). It must be used as-is; the อากร is already baked in.
        //
        // Bug (policy 21903): the old code built `$base = main + compulsory +
        // dutyStamp` and returned `max($base, $gross)`. But main_premium's
        // stamp-inclusion is NOT consistent across policies — some store
        // main_premium = net (stamp excluded, e.g. 21886: main 120000, stamp
        // 480, total 120480) and some store main_premium = gross (stamp already
        // included, e.g. 21903: main 8000 = net 7446.64 + vat 523.36 + stamp 30,
        // total 8000). Adding dutyStamp to main on the latter double-counted the
        // stamp, so due came out 8030 instead of 8000. Since total_premium_paid
        // is already the correct gross in BOTH cases, prefer it directly and do
        // NOT re-add the stamp on top of it. This mirrors the SQL form
        // dueNonInstallmentSql (GREATEST(main+compulsory, total_premium_paid) +
        // endorsement) — note the SQL floor is main+compulsory WITHOUT stamp, so
        // keep the PHP floor stamp-free too for parity.
        if ($totalPremiumPaid > 0) {
            return round(max($main + $compulsory, $totalPremiumPaid) + $endorsementTotal, 2);
        }

        // Fallback — total_premium_paid is 0/unset (a policy saved without a
        // สูตร, or a bare legacy row). Build the gross from the premium parts and
        // include the อากร (Bug 3: paying premium + stamp was wrongly rejected as
        // overpayment). Endorsements still fold in (the old `> 0 ? ... : 0.0`
        // dropped them whenever total_premium_paid was 0, understating `due`).
        $base = $main + $compulsory + $dutyStamp;

        return round($base + $endorsementTotal, 2);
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

        // สลักหลัง (เพิ่ม/ลดเบี้ย) DOES move the policy's balance:
        //   • due  folds in the endorsement net (signed) — เพิ่มเบี้ย raises the
        //     total owed, ลดเบี้ย lowers it (an amount owed back to the customer).
        //   • paid counts an endorsement payment ONLY once it is SETTLED (the
        //     money actually collected/refunded); a pending สลักหลัง sits in
        //     outstanding (= due − paid) until the operator records it.
        // Base (non-endorsement) premium collection is unchanged.
        $base = DB::table('policy_payments')
            ->where('policy_id', $policy->id)
            ->whereNull('voided_at')
            ->where(fn ($q) => $q->where('adjustment_kind', '!=', PolicyPayment::ADJ_ENDORSEMENT)
                ->orWhereNull('adjustment_kind'));

        // Endorsement total folded into due = signed sum of the สลักหลัง payment
        // amounts (+ collect, − refund), live rows only.
        $endorse = (float) DB::table('policy_payments')
            ->where('policy_id', $policy->id)
            ->whereNull('voided_at')
            ->where('adjustment_kind', PolicyPayment::ADJ_ENDORSEMENT)
            ->sum('amount');

        // Settled endorsement payments count toward paid.
        $endorsePaid = (float) DB::table('policy_payments')
            ->where('policy_id', $policy->id)
            ->whereNull('voided_at')
            ->whereNotNull('settled_at')
            ->where('adjustment_kind', PolicyPayment::ADJ_ENDORSEMENT)
            ->sum('amount');

        $sum = (float) (clone $base)->sum(DB::raw(PolicyPayment::creditSql())) + $endorsePaid;
        $count = (int) (clone $base)->count();
        $cash = (float) (clone $base)->sum('amount') + $endorsePaid;
        $toCarrier = (float) (clone $base)->where('payee', PolicyPayment::PAYEE_CARRIER)->sum('amount');
        $due = self::due(
            (float) ($policy->main_premium ?? 0),
            (float) ($policy->compulsory_premium ?? 0),
            (float) ($policy->total_premium_paid ?? 0),
            $installments,
            $endorse,
            (float) ($policy->duty_stamp ?? 0),
        );
        $legacy = (bool) $policy->imported_from_legacy;
        // Legacy-settled only applies when there is NO collection at all; a
        // settled endorsement is real money, so don't treat the policy as the
        // "legacy, assume fully paid" case once endorsement cash exists.
        $paid = self::paid($sum, $count, $legacy && abs($endorsePaid) < 0.005, $due);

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
