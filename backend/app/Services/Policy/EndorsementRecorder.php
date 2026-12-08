<?php

declare(strict_types=1);

namespace App\Services\Policy;

use App\Models\Policy;
use App\Models\PolicyEvent;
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
