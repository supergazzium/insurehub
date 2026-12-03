<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PolicyPayment;
use App\Services\Policy\InstallmentSchedule;
use Illuminate\Support\Facades\Log;

/**
 * Keeps ตารางงวดชำระ in step with the money: any payment created, edited or
 * deleted re-derives amount_paid / status for the policy's งวด. Separate from
 * PolicyPaymentObserver (the MGM commission pipeline) so neither can break
 * the other, and a failure here never blocks recording the payment.
 */
class PolicyPaymentInstallmentObserver
{
    public function created(PolicyPayment $payment): void
    {
        $this->reallocate($payment);
    }

    public function updated(PolicyPayment $payment): void
    {
        if ($payment->wasChanged(['amount', 'payment_date', 'policy_installment_id', 'voided_at', 'adjustment_amount'])) {
            $this->reallocate($payment);
        }
    }

    public function deleted(PolicyPayment $payment): void
    {
        $this->reallocate($payment);
    }

    private function reallocate(PolicyPayment $payment): void
    {
        try {
            $policy = $payment->policy()->first();
            if ($policy !== null) {
                $schedule = app(InstallmentSchedule::class);
                // Materialise the schedule if the policy has an installment plan
                // (จำนวนงวด ≥ 2) but no งวด rows yet — e.g. the first payment on a
                // draft 12-งวด policy. sync() is a no-op once rows exist / money
                // is applied, so this is safe to call on every payment.
                if ((int) ($policy->installment_term ?? 0) >= 2 && $policy->installments()->doesntExist()) {
                    $schedule->sync($policy);
                }
                $schedule->reallocate($policy);
            }
        } catch (\Throwable $e) {
            Log::warning('Installment reallocation failed', [
                'payment_id' => $payment->id,
                'policy_id' => $payment->policy_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
