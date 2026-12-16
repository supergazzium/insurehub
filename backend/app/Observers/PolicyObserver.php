<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\AuditEntry;
use App\Models\Policy;
use App\Models\PolicyEvent;
use App\Models\ProductCommissionRate;
use App\Services\Commission\CommissionSnapshot;
use App\Services\Policy\InstallmentSchedule;
use App\Support\PolicyYears;
use Illuminate\Support\Facades\Log;

/**
 * C-20: Freeze the product's commission basis onto the policy at creation.
 *
 * Fires on `created` for EVERY policy-creation path (store, storeDraft, and
 * any future path) exactly once. Capturing here — rather than in each
 * controller method — guarantees a single, consistent freeze point and can't
 * be forgotten by a new endpoint.
 *
 * The snapshot is what "commission for this new policy" means: the rate in
 * force the moment the operator creates the policy. Later edits to the
 * product's commission never touch already-created policies because the
 * resolvers prefer this frozen copy over the live product tables.
 *
 * Draft policies are snapshotted too: the operator's creation moment is when
 * they start the policy. A re-snapshot action (e.g. "refresh commission from
 * product") can be added later if the business wants drafts to track live
 * rates until promotion.
 *
 * Idempotent + defensive: skips when no product is attached or the product
 * carries no commission rows (nothing to freeze → resolvers fall back to
 * live, which is correct). Never throws into the create transaction — a
 * snapshot failure must not block policy creation; it degrades to live
 * resolution and logs.
 */
class PolicyObserver
{
    /**
     * Bug 7 — keep comm_hub_to_agent_rate and _amount in sync on every save.
     * The quote editor (and some API callers) persist the commission AMOUNT but
     * not the RATE, so the policy ended up with amount=X, rate=null → the payout
     * page then showed ฿0 "waiting for rate". Derive the missing rate from
     * amount ÷ net_premium (and, symmetrically, a missing amount from rate ×
     * net_premium) whenever one side is set and the other is not. Runs on both
     * create and update, so it covers the wizard, the quote editor and the API.
     */
    public function saving(Policy $policy): void
    {
        $net = (float) ($policy->net_premium ?? 0);
        if ($net <= 0) {
            return;
        }
        $rate = $policy->comm_hub_to_agent_rate;
        $amount = $policy->comm_hub_to_agent_amount;

        if (($rate === null || (float) $rate <= 0) && $amount !== null && (float) $amount > 0) {
            $policy->comm_hub_to_agent_rate = round((float) $amount / $net, 6);
        } elseif (($amount === null || (float) $amount <= 0) && $rate !== null && (float) $rate > 0) {
            $policy->comm_hub_to_agent_amount = round($net * (float) $rate, 2);
        }
    }

    public function created(Policy $policy): void
    {
        $this->captureCommissionSnapshot($policy);
        $this->seedYears($policy);
        $this->auditYearOverride($policy);

        // Rows imported / seeded straight into issued|active get their
        // schedule now; normal policies get it when they're issued (below).
        // A policy created with an installment plan (จำนวนงวด ≥ 2) also gets its
        // งวด materialised immediately — even as a draft — so the operator can
        // see "รอชำระ" งวด and record payments against them without the payment
        // modal re-creating the plan each time (ops request).
        if ($this->scheduleEligible($policy)) {
            $this->syncInstallments($policy);
        }
    }

    /**
     * A policy carries a live schedule when it's issued/active, OR (new) when it
     * has a real installment plan (installment_term ≥ 2) regardless of status —
     * so a draft with 12 งวด shows its 12 "รอชำระ" rows from creation.
     */
    private function scheduleEligible(Policy $policy): bool
    {
        if (in_array($policy->status, InstallmentSchedule::SCHEDULED_STATUSES, true)) {
            return true;
        }
        return (int) ($policy->installment_term ?? 0) >= 2;
    }

    /**
     * ตารางงวดชำระ (task 1.2): build it when the policy enters issued/active,
     * and re-plan it when a plan input changes — InstallmentSchedule::sync
     * leaves a schedule alone once money has been applied to it.
     */
    public function updated(Policy $policy): void
    {
        $this->auditYearChange($policy);
        $this->auditYearOverride($policy);
        $this->logTrackedChange($policy, 'fulfilmentUpdated', Policy::FULFILMENT_COLUMNS);
        if (! $policy->wasChanged('status')) {
            $this->logTrackedChange($policy, 'approvalUpdated', Policy::APPROVAL_COLUMNS);
        }

        $entered = $policy->wasChanged('status') && $this->scheduleEligible($policy);
        $replan = $policy->wasChanged(InstallmentSchedule::PLAN_COLUMNS)
            && $this->scheduleEligible($policy);
        if ($entered || $replan) {
            $this->syncInstallments($policy);
        }
    }

    /**
     * Fill ปีของลูกค้า (and a renewal's ปีของกรมธรรม์) when the creating
     * request didn't — e.g. imports or API callers other than the wizard.
     */
    private function seedYears(Policy $policy): void
    {
        if ($policy->yearsResolved) {
            return;
        }
        try {
            $suggested = PolicyYears::suggest($policy);
            if ($policy->customer_year === null) {
                $policy->customer_year = $suggested['customerYear'];
            }
            if ($policy->ref_app_to_id !== null && (int) $policy->policy_year <= 1) {
                $policy->policy_year = $suggested['policyYear'];
            }
            if ($policy->isDirty()) {
                $policy->saveQuietly();
            }
        } catch (\Throwable $e) {
            Log::warning('Policy year seeding failed', ['policy_id' => $policy->id, 'error' => $e->getMessage()]);
        }
    }

    private function logTrackedChange(Policy $policy, string $type, array $columns): void
    {
        $changed = array_values(array_filter($columns, fn ($c) => $policy->wasChanged($c)));
        if ($changed === []) {
            return;
        }
        try {
            $fmt = fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : ($v === '' ? null : $v);
            $changes = [];
            foreach ($changed as $col) {
                $changes[$col] = ['from' => $fmt($policy->getOriginal($col)), 'to' => $fmt($policy->{$col})];
            }
            $userId = auth()->id();

            $recent = PolicyEvent::query()
                ->where('policy_id', $policy->id)
                ->where('type', $type)
                ->where('by_user_id', $userId)
                ->where('occurred_at', '>=', now()->subMinutes(5))
                ->latest('occurred_at')
                ->first();
            if ($recent !== null) {
                $merged = (array) ($recent->payload['changes'] ?? []);
                foreach ($changes as $col => $c) {
                    $from = array_key_exists($col, $merged) ? $merged[$col]['from'] : $c['from'];
                    $merged[$col] = ['from' => $from, 'to' => $c['to']];
                }
                $merged = array_filter($merged, fn ($c) => $c['from'] !== $c['to']);
                if ($merged === []) {
                    $recent->delete();
                } else {
                    $recent->update(['payload' => ['changes' => $merged], 'occurred_at' => now()]);
                }

                return;
            }

            PolicyEvent::create([
                'policy_id' => $policy->id,
                'type' => $type,
                'occurred_at' => now(),
                'by_user_id' => $userId,
                'payload' => ['changes' => $changes],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Policy change event logging failed', ['policy_id' => $policy->id, 'type' => $type, 'error' => $e->getMessage()]);
        }
    }

    /** Admin corrections to the stored years past quotation are audited (1.4). */
    private function auditYearChange(Policy $policy): void
    {
        if (! $policy->wasChanged(['policy_year', 'customer_year'])
            || in_array($policy->getOriginal('status'), PolicyYears::FREE_EDIT_STATUSES, true)) {
            return;
        }
        $changes = [];
        foreach (['policy_year', 'customer_year'] as $col) {
            if ($policy->wasChanged($col)) {
                $changes[$col] = ['from' => $policy->getOriginal($col), 'to' => $policy->{$col}];
            }
        }
        $user = auth()->user();
        AuditEntry::create([
            'tenant_id' => $policy->tenant_id,
            'user_id' => $user?->id,
            'occurred_at' => now(),
            'actor' => $user?->name ?? 'system',
            'action' => 'policy.years_updated',
            'target' => 'policy:'.$policy->id,
            'ip' => request()?->ip(),
            'result' => 'success',
            'metadata' => $changes,
        ]);
    }

    private function auditYearOverride(Policy $policy): void
    {
        $pending = $policy->pendingYearsAudit;
        if ($pending === null) {
            return;
        }
        $policy->pendingYearsAudit = null;
        if ($pending['suggested'] === $pending['chosen']) {
            return;
        }
        $user = auth()->user();
        AuditEntry::create([
            'tenant_id' => $policy->tenant_id,
            'user_id' => $user?->id,
            'occurred_at' => now(),
            'actor' => $user?->name ?? 'system',
            'action' => 'policy.years_overridden',
            'target' => 'policy:'.$policy->id,
            'ip' => request()?->ip(),
            'result' => 'success',
            'metadata' => $pending,
        ]);
    }

    private function syncInstallments(Policy $policy): void
    {
        try {
            app(InstallmentSchedule::class)->sync($policy);
        } catch (\Throwable $e) {
            // Never block the policy write — `policies:backfill-installments`
            // can rebuild a missed schedule.
            Log::warning('Installment schedule sync failed', [
                'policy_id' => $policy->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function captureCommissionSnapshot(Policy $policy): void
    {
        if ($policy->product_id === null || $policy->commission_snapshot !== null) {
            return;
        }

        try {
            $product = $policy->product()->first();
            if ($product === null) {
                return;
            }

            $snapshot = CommissionSnapshot::capture($product);
            if ($snapshot === null) {
                return; // product has no commission basis to freeze
            }

            $policy->commission_snapshot = $snapshot;

            // Seed the editable per-policy commission (both directions) from the
            // resolved headline rate — but only where the operator hasn't
            // already supplied an override on the create request. Amount is
            // rate x net premium (year 1). The operator can edit these later;
            // when set, the accrual engine prefers them over the product rate.
            $reader = CommissionSnapshot::fromPolicy($policy);
            if ($reader !== null) {
                $sumAssured = (float) $policy->coverage;
                $entryAge = $this->entryAge($policy);
                $year = max(1, (int) $policy->policy_year);
                $premium = (float) ($policy->net_premium ?? 0);

                $h2a = $reader->headlineRate(ProductCommissionRate::DIRECTION_HUB_TO_AGENT, $sumAssured, $entryAge, $year);
                $c2h = $reader->headlineRate(ProductCommissionRate::DIRECTION_CARRIER_TO_HUB, $sumAssured, $entryAge, $year);

                if ($policy->comm_hub_to_agent_rate === null && $h2a !== null) {
                    $policy->comm_hub_to_agent_rate = $h2a;
                    $policy->comm_hub_to_agent_amount = round($premium * $h2a, 2);
                }
                if ($policy->comm_carrier_to_hub_rate === null && $c2h !== null) {
                    $policy->comm_carrier_to_hub_rate = $c2h;
                    $policy->comm_carrier_to_hub_amount = round($premium * $c2h, 2);
                }

                // C-22: seed the full per-year override vector (both directions)
                // from the matching band, unless one was supplied on create.
                if ($policy->comm_override === null) {
                    $h2aVec = $reader->bandVector(ProductCommissionRate::DIRECTION_HUB_TO_AGENT, $sumAssured, $entryAge);
                    $c2hVec = $reader->bandVector(ProductCommissionRate::DIRECTION_CARRIER_TO_HUB, $sumAssured, $entryAge);
                    if ($h2aVec !== null || $c2hVec !== null) {
                        $policy->comm_override = array_filter([
                            'hubToAgent' => $h2aVec,
                            'carrierToHub' => $c2hVec,
                        ], fn ($v) => $v !== null);
                    }
                }
            }

            // updateQuietly: persist without re-firing observers (no infinite
            // loop, and no spurious `updated` event on a brand-new row).
            $policy->saveQuietly();
        } catch (\Throwable $e) {
            Log::warning('Commission snapshot capture failed on policy.created', [
                'policy_id' => $policy->id,
                'product_id' => $policy->product_id,
                'error' => $e->getMessage(),
            ]);
            // Fall through — policy stays created, resolves commission live.
        }
    }

    /**
     * Insured entry age = effective_year - birth_year. Null when either date
     * is missing (unbounded-age bands still match). Mirrors LifeRateResolver.
     */
    private function entryAge(Policy $policy): ?int
    {
        $birth = $policy->insured_person_birth_date;
        $effective = $policy->effective_date;
        if ($birth === null || $effective === null) {
            return null;
        }

        return max(0, (int) $birth->diffInYears($effective));
    }
}
