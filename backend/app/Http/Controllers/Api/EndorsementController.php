<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Policy;
use App\Models\PolicyEvent;
use App\Services\Policy\EndorsementRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Phase 9 — endorsement history + create endorsement.
 *
 * Endorsements are `policy_events` rows with a well-known `type` prefix
 * (`endorsement.*`) and a JSON `payload` describing the delta.
 *
 * Two shapes coexist:
 *  - Legacy `store()` — pure audit record; DOES NOT mutate the policy row.
 *    Applying the change is a separate manual step (date/coverage/reissue).
 *  - `storePremiumChange()` (สลักหลังเบี้ยเพิ่ม, v1) — DOES mutate the policy
 *    premium (so renewal pulls the new figure) AND writes an event carrying a
 *    full `before`/`after` snapshot for delta-log trace-back. The additional
 *    (pro-rata) premium the operator enters is recorded on the event and
 *    surfaced as an outstanding item; we intentionally DO NOT insert a
 *    policy_payments row here (that would fire the MGM commission pipeline on
 *    an uncollected amount) — collection flows through the normal payment UI.
 */
class EndorsementController extends ApiController
{
    public function index(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $rows = PolicyEvent::query()
            ->with(['user:id,name', 'voidedBy:id,name'])
            ->where('policy_id', $policy->id)
            ->where('type', 'like', 'endorsement.%')
            ->orderByRaw('endorsement_seq IS NULL')
            ->orderBy('endorsement_seq')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $rows->map(fn (PolicyEvent $r) => $this->row($r))->values(),
            'meta' => ['nextSeq' => (int) $policy->endorsement_count + 1],
        ]);
    }

    public function store(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', EndorsementRecorder::TYPES)],
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['sometimes', 'nullable', 'date'],
            'detail' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // Free-form JSON payload for the change delta — validated by shape not by field.
            'changes' => ['sometimes', 'array'],
        ]);
        if ($blocked = $this->rejectDraft($policy)) {
            return $blocked;
        }

        $event = EndorsementRecorder::record($policy, $data['type'], [
            'reason' => $data['reason'],
            'effectiveDate' => $data['effectiveDate'] ?? null,
            'detail' => $data['detail'] ?? null,
            'changes' => $data['changes'] ?? new \stdClass(),
            'policyStatusAtEndorsement' => $policy->status,
        ], $request->user()?->id);

        return response()->json([
            'message' => 'Endorsement recorded.',
            'data' => $this->row($event->load(['user:id,name'])),
        ], 201);
    }

    /**
     * สลักหลังเบี้ยเพิ่ม (v1) — premium-increase endorsement.
     *
     * Captures the policy's current premium/coverage as `before`, applies the
     * operator-entered new figures to the policy, records the additional
     * (pro-rata) premium for this remaining period, and writes an append-only
     * event with the full delta for trace-back. All in one transaction.
     */
    public function storePremiumChange(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        // Unlike the plain metadata `store()` (which deliberately stays open so
        // operations staff can record endorsements), this mutates the policy's
        // annual_premium / main_premium / coverage — a real policy write. It
        // therefore requires the same permission as editing/voiding the
        // endorsement (updatePremiumChange / void already gate on this).
        Gate::authorize('policies.update');

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            // ปรับเบี้ย: เพิ่ม (เก็บเพิ่ม) หรือ ลด (คืนเบี้ย). The annual/main premium
            // is NOT touched — outside this specific adjustment it can't be known.
            'direction' => ['required', 'in:increase,decrease'],
            // Positive magnitudes; the sign is applied from `direction` below.
            'additionalPremium' => ['required', 'numeric', 'min:0'],
            'additionalDutyStamp' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'additionalVat' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        if ($blocked = $this->rejectDraft($policy)) {
            return $blocked;
        }

        // Premium/coverage are NOT changed by a ปรับเบี้ย — snapshot them equal
        // both sides so resyncPremium is a no-op and voids restore cleanly.
        $snapshot = [
            'annualPremium' => (float) ($policy->annual_premium ?? 0),
            'mainPremium' => $policy->main_premium !== null ? (float) $policy->main_premium : null,
            'coverage' => (float) ($policy->coverage ?? 0),
        ];

        $sign = $data['direction'] === 'decrease' ? -1 : 1;
        $addlPremium = $sign * (float) $data['additionalPremium'];
        $addlDuty = $sign * (isset($data['additionalDutyStamp']) ? (float) $data['additionalDutyStamp'] : 0.0);
        $addlVat = $sign * (isset($data['additionalVat']) ? (float) $data['additionalVat'] : 0.0);
        $addlTotal = round($addlPremium + $addlDuty + $addlVat, 2); // signed: negative on decrease

        $event = EndorsementRecorder::record($policy, 'endorsement.premium_change', [
            'reason' => $data['reason'],
            'effectiveDate' => $data['effectiveDate'],
            'direction' => $data['direction'],
            'before' => $snapshot,
            'after' => $snapshot,
            'additionalPremium' => round($addlPremium, 2),
            'additionalDutyStamp' => round($addlDuty, 2),
            'additionalVat' => round($addlVat, 2),
            'additionalTotal' => $addlTotal,
            'policyStatusAtEndorsement' => $policy->status,
        ], $request->user()?->id);

        // Generate the สลักหลัง money track (a signed payment row + the agent
        // commission) — the same side-effect the merged premium-coverage path
        // runs. Without this a ปรับเบี้ย recorded no payment, so the additional
        // (collect) / refund amount never surfaced in the policy's balance.
        EndorsementRecorder::syncEndorsementPayment($policy, $event);

        return response()->json([
            'message' => 'Premium endorsement recorded.',
            'data' => $this->row($event->load(['user:id,name'])),
        ], 201);
    }

    /**
     * Edit an existing premium-change endorsement. Rewrites the event's
     * payload (keeping its original `before` snapshot immutable), recomputes
     * the additional total, then re-syncs the policy premium/coverage to the
     * most-recent endorsement so the current figures stay consistent.
     */
    public function updatePremiumChange(Request $request, Policy $policy, PolicyEvent $event): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $this->authorizeEvent($policy, $event, 'endorsement.premium_change');
        Gate::authorize('policies.update');
        if ($blocked = $this->rejectVoided($event)) {
            return $blocked;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            'direction' => ['required', 'in:increase,decrease'],
            'additionalPremium' => ['required', 'numeric', 'min:0'],
            'additionalDutyStamp' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'additionalVat' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        // Preserve the original before/after snapshot — premium isn't changed by
        // a ปรับเบี้ย, so keep whatever the event first captured.
        $payload = $event->payload ?? [];
        $snapshot = $payload['before'] ?? [
            'annualPremium' => (float) ($policy->annual_premium ?? 0),
            'mainPremium' => $policy->main_premium !== null ? (float) $policy->main_premium : null,
            'coverage' => (float) ($policy->coverage ?? 0),
        ];

        $sign = $data['direction'] === 'decrease' ? -1 : 1;
        $addlPremium = $sign * (float) $data['additionalPremium'];
        $addlDuty = $sign * (isset($data['additionalDutyStamp']) ? (float) $data['additionalDutyStamp'] : 0.0);
        $addlVat = $sign * (isset($data['additionalVat']) ? (float) $data['additionalVat'] : 0.0);

        DB::transaction(function () use (
            $policy, $event, $data, $snapshot, $addlPremium, $addlDuty, $addlVat, $payload
        ) {
            $event->payload = [
                'reason' => $data['reason'],
                'effectiveDate' => $data['effectiveDate'],
                'direction' => $data['direction'],
                'before' => $snapshot,
                'after' => $snapshot,
                'additionalPremium' => round($addlPremium, 2),
                'additionalDutyStamp' => round($addlDuty, 2),
                'additionalVat' => round($addlVat, 2),
                'additionalTotal' => round($addlPremium + $addlDuty + $addlVat, 2),
                'policyStatusAtEndorsement' => $payload['policyStatusAtEndorsement'] ?? $policy->status,
                'editedAt' => now()->toIso8601String(),
            ];
            $event->save();

            EndorsementRecorder::resyncPremium($policy);
            // Rebuild the สลักหลัง payment + commission from the edited amounts
            // (syncEndorsementPayment reverses any prior rows for this event
            // first, so it stays in sync on edit).
            EndorsementRecorder::syncEndorsementPayment($policy, $event->fresh());
        });

        return response()->json([
            'message' => 'Endorsement updated.',
            'data' => $this->row($event->fresh(['user:id,name', 'voidedBy:id,name'])),
        ]);
    }

    /**
     * เปลี่ยนความคุ้มครอง — writes the policy's `coverage` and records the
     * before/after in the event so history can show เดิม → ใหม่.
     */
    public function storeCoverageChange(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        Gate::authorize('policies.update');

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            'newCoverage' => ['required', 'numeric', 'min:0'],
        ]);
        if ($blocked = $this->rejectDraft($policy)) {
            return $blocked;
        }

        $beforeCoverage = (float) ($policy->coverage ?? 0);
        $afterCoverage = (float) $data['newCoverage'];

        $event = EndorsementRecorder::record($policy, 'endorsement.coverage_change', [
            'reason' => $data['reason'],
            'effectiveDate' => $data['effectiveDate'],
            'before' => ['coverage' => $beforeCoverage],
            'after' => ['coverage' => $afterCoverage],
            'policyStatusAtEndorsement' => $policy->status,
        ], $request->user()?->id, function (Policy $p) use ($afterCoverage): void {
            $p->coverage = $afterCoverage;
            $p->save();
        });

        return response()->json([
            'message' => 'Coverage endorsement recorded.',
            'data' => $this->row($event->load(['user:id,name'])),
        ], 201);
    }

    public function updateCoverageChange(Request $request, Policy $policy, PolicyEvent $event): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $this->authorizeEvent($policy, $event, 'endorsement.coverage_change');
        Gate::authorize('policies.update');
        if ($blocked = $this->rejectVoided($event)) {
            return $blocked;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            'newCoverage' => ['required', 'numeric', 'min:0'],
        ]);

        $payload = $event->payload ?? [];
        $beforeCoverage = (float) ($payload['before']['coverage'] ?? ($policy->coverage ?? 0));
        $afterCoverage = (float) $data['newCoverage'];

        DB::transaction(function () use ($policy, $event, $data, $beforeCoverage, $afterCoverage, $payload) {
            $event->payload = [
                'reason' => $data['reason'],
                'effectiveDate' => $data['effectiveDate'],
                'before' => ['coverage' => $beforeCoverage],
                'after' => ['coverage' => $afterCoverage],
                'policyStatusAtEndorsement' => $payload['policyStatusAtEndorsement'] ?? $policy->status,
                'editedAt' => now()->toIso8601String(),
            ];
            $event->save();
            EndorsementRecorder::resyncCoverage($policy);
        });

        return response()->json([
            'message' => 'Endorsement updated.',
            'data' => $this->row($event->fresh(['user:id,name', 'voidedBy:id,name'])),
        ]);
    }

    /**
     * ปรับเบี้ย + ความคุ้มครอง (merged) — one endorsement that both captures the
     * additional premium (เพิ่ม/ลด, signed by direction) AND updates the policy's
     * coverage, because every premium change is tied to a coverage change.
     * Coverage is optional: when `newCoverage` is omitted (or equals the current
     * value) it's a pure premium adjustment and coverage is left untouched.
     */
    public function storePremiumCoverageChange(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        Gate::authorize('policies.update');

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            'direction' => ['required', 'in:increase,decrease'],
            'additionalPremium' => ['required', 'numeric', 'min:0'],
            'additionalDutyStamp' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'additionalVat' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'newCoverage' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);
        if ($blocked = $this->rejectDraft($policy)) {
            return $blocked;
        }

        $beforeCoverage = (float) ($policy->coverage ?? 0);
        $afterCoverage = isset($data['newCoverage']) && $data['newCoverage'] !== null
            ? (float) $data['newCoverage']
            : $beforeCoverage;
        $coverageChanged = abs($afterCoverage - $beforeCoverage) > 0.0001;

        // before/after snapshot — premium/main are unchanged (the ปรับเบี้ย only
        // captures the additional pro-rata amount); coverage moves เดิม → ใหม่.
        $before = [
            'annualPremium' => (float) ($policy->annual_premium ?? 0),
            'mainPremium' => $policy->main_premium !== null ? (float) $policy->main_premium : null,
            'coverage' => $beforeCoverage,
        ];
        $after = array_merge($before, ['coverage' => $afterCoverage]);

        $sign = $data['direction'] === 'decrease' ? -1 : 1;
        $addlPremium = $sign * (float) $data['additionalPremium'];
        $addlDuty = $sign * (isset($data['additionalDutyStamp']) ? (float) $data['additionalDutyStamp'] : 0.0);
        $addlVat = $sign * (isset($data['additionalVat']) ? (float) $data['additionalVat'] : 0.0);
        $addlTotal = round($addlPremium + $addlDuty + $addlVat, 2);

        $event = EndorsementRecorder::record($policy, 'endorsement.premium_coverage_change', [
            'reason' => $data['reason'],
            'effectiveDate' => $data['effectiveDate'],
            'direction' => $data['direction'],
            'before' => $before,
            'after' => $after,
            'coverageChanged' => $coverageChanged,
            'additionalPremium' => round($addlPremium, 2),
            'additionalDutyStamp' => round($addlDuty, 2),
            'additionalVat' => round($addlVat, 2),
            'additionalTotal' => $addlTotal,
            'policyStatusAtEndorsement' => $policy->status,
        ], $request->user()?->id, function (Policy $p) use ($afterCoverage, $coverageChanged): void {
            if ($coverageChanged) {
                $p->coverage = $afterCoverage;
                $p->save();
            }
        });

        // Generate the separate สลักหลัง money track (payment + commission).
        EndorsementRecorder::syncEndorsementPayment($policy, $event);

        return response()->json([
            'message' => 'Premium/coverage endorsement recorded.',
            'data' => $this->row($event->load(['user:id,name'])),
        ], 201);
    }

    public function updatePremiumCoverageChange(Request $request, Policy $policy, PolicyEvent $event): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $this->authorizeEvent($policy, $event, 'endorsement.premium_coverage_change');
        Gate::authorize('policies.update');
        if ($blocked = $this->rejectVoided($event)) {
            return $blocked;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            'direction' => ['required', 'in:increase,decrease'],
            'additionalPremium' => ['required', 'numeric', 'min:0'],
            'additionalDutyStamp' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'additionalVat' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'newCoverage' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        $payload = $event->payload ?? [];
        // Keep the ORIGINAL before-snapshot so resync/void restore the true
        // pre-endorsement state even after edits.
        $before = $payload['before'] ?? [
            'annualPremium' => (float) ($policy->annual_premium ?? 0),
            'mainPremium' => $policy->main_premium !== null ? (float) $policy->main_premium : null,
            'coverage' => (float) ($policy->coverage ?? 0),
        ];
        $beforeCoverage = (float) ($before['coverage'] ?? ($policy->coverage ?? 0));
        $afterCoverage = isset($data['newCoverage']) && $data['newCoverage'] !== null
            ? (float) $data['newCoverage']
            : $beforeCoverage;
        $coverageChanged = abs($afterCoverage - $beforeCoverage) > 0.0001;
        $after = array_merge($before, ['coverage' => $afterCoverage]);

        $sign = $data['direction'] === 'decrease' ? -1 : 1;
        $addlPremium = $sign * (float) $data['additionalPremium'];
        $addlDuty = $sign * (isset($data['additionalDutyStamp']) ? (float) $data['additionalDutyStamp'] : 0.0);
        $addlVat = $sign * (isset($data['additionalVat']) ? (float) $data['additionalVat'] : 0.0);

        DB::transaction(function () use (
            $policy, $event, $data, $before, $after, $coverageChanged, $addlPremium, $addlDuty, $addlVat, $payload
        ) {
            $event->payload = [
                'reason' => $data['reason'],
                'effectiveDate' => $data['effectiveDate'],
                'direction' => $data['direction'],
                'before' => $before,
                'after' => $after,
                'coverageChanged' => $coverageChanged,
                'additionalPremium' => round($addlPremium, 2),
                'additionalDutyStamp' => round($addlDuty, 2),
                'additionalVat' => round($addlVat, 2),
                'additionalTotal' => round($addlPremium + $addlDuty + $addlVat, 2),
                'policyStatusAtEndorsement' => $payload['policyStatusAtEndorsement'] ?? $policy->status,
                'editedAt' => now()->toIso8601String(),
            ];
            $event->save();
            // resyncPremium already re-points coverage from after.coverage, and
            // now also handles the merged type, so one call restores both.
            EndorsementRecorder::resyncPremium($policy);
            // Rebuild the สลักหลัง payment + commission from the edited payload.
            EndorsementRecorder::syncEndorsementPayment($policy, $event->fresh());
        });

        return response()->json([
            'message' => 'Endorsement updated.',
            'data' => $this->row($event->fresh(['user:id,name', 'voidedBy:id,name'])),
        ]);
    }

    /**
     * เปลี่ยนวันที่คุ้มครอง — writes the policy's `expiry_date` only, and records
     * the before/after so history can show วันหมดอายุเดิม → ใหม่.
     */
    public function storeDateChange(Request $request, Policy $policy): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        Gate::authorize('policies.update');

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            'newExpiryDate' => ['required', 'date'],
        ]);
        if ($blocked = $this->rejectDraft($policy)) {
            return $blocked;
        }

        $beforeExpiry = optional($policy->expiry_date)->toDateString();

        $event = EndorsementRecorder::record($policy, 'endorsement.date_change', [
            'reason' => $data['reason'],
            'effectiveDate' => $data['effectiveDate'],
            'before' => ['expiryDate' => $beforeExpiry],
            'after' => ['expiryDate' => $data['newExpiryDate']],
            'policyStatusAtEndorsement' => $policy->status,
        ], $request->user()?->id, function (Policy $p) use ($data): void {
            $p->expiry_date = $data['newExpiryDate'];
            $p->save();
        });

        return response()->json([
            'message' => 'Date endorsement recorded.',
            'data' => $this->row($event->load(['user:id,name'])),
        ], 201);
    }

    public function updateDateChange(Request $request, Policy $policy, PolicyEvent $event): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $this->authorizeEvent($policy, $event, 'endorsement.date_change');
        Gate::authorize('policies.update');
        if ($blocked = $this->rejectVoided($event)) {
            return $blocked;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['required', 'date'],
            'newExpiryDate' => ['required', 'date'],
        ]);

        $payload = $event->payload ?? [];
        $beforeExpiry = $payload['before']['expiryDate'] ?? optional($policy->expiry_date)->toDateString();

        DB::transaction(function () use ($policy, $event, $data, $beforeExpiry, $payload) {
            $event->payload = [
                'reason' => $data['reason'],
                'effectiveDate' => $data['effectiveDate'],
                'before' => ['expiryDate' => $beforeExpiry],
                'after' => ['expiryDate' => $data['newExpiryDate']],
                'policyStatusAtEndorsement' => $payload['policyStatusAtEndorsement'] ?? $policy->status,
                'editedAt' => now()->toIso8601String(),
            ];
            $event->save();
            EndorsementRecorder::resyncExpiry($policy);
        });

        return response()->json([
            'message' => 'Endorsement updated.',
            'data' => $this->row($event->fresh(['user:id,name', 'voidedBy:id,name'])),
        ]);
    }

    public function update(Request $request, Policy $policy, PolicyEvent $event): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $this->authorizeEvent($policy, $event);
        Gate::authorize('policies.update');
        if ($event->type === 'endorsement.premium_change') {
            return response()->json(['message' => 'Use the premium endorsement endpoint to edit this endorsement.'], 422);
        }
        if ($blocked = $this->rejectVoided($event)) {
            return $blocked;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'effectiveDate' => ['sometimes', 'nullable', 'date'],
            'detail' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $event->payload = array_merge($event->payload ?? [], [
            'reason' => $data['reason'],
            'effectiveDate' => $data['effectiveDate'] ?? ($event->payload['effectiveDate'] ?? null),
            'detail' => array_key_exists('detail', $data) ? $data['detail'] : ($event->payload['detail'] ?? null),
            'editedAt' => now()->toIso8601String(),
        ]);
        $event->save();

        return response()->json([
            'message' => 'Endorsement updated.',
            'data' => $this->row($event->fresh(['user:id,name', 'voidedBy:id,name'])),
        ]);
    }

    public function void(Request $request, Policy $policy, PolicyEvent $event): JsonResponse
    {
        $this->authorizeTenant($request, $policy);
        $this->authorizeEvent($policy, $event);
        Gate::authorize('policies.update');
        if ($blocked = $this->rejectVoided($event)) {
            return $blocked;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $voided = EndorsementRecorder::void($policy, $event, $request->user()?->id, $data['reason']);

        return response()->json([
            'message' => 'Endorsement voided.',
            'data' => $this->row($voided),
        ]);
    }

    private function row(PolicyEvent $r): array
    {
        return [
            'id' => (string) $r->id,
            'seq' => $r->endorsement_seq !== null ? (int) $r->endorsement_seq : null,
            'type' => $r->type,
            'occurredAt' => $r->occurred_at?->toIso8601String(),
            'byUserId' => $r->by_user_id !== null ? (string) $r->by_user_id : null,
            'byUserName' => $r->relationLoaded('user') ? $r->user?->name : null,
            'payload' => $r->payload,
            'voidedAt' => $r->voided_at?->toIso8601String(),
            'voidedByName' => $r->relationLoaded('voidedBy') ? $r->voidedBy?->name : null,
            'voidReason' => $r->void_reason,
        ];
    }

    private function rejectDraft(Policy $policy): ?JsonResponse
    {
        if ($policy->status === 'draft') {
            return response()->json([
                'message' => 'Endorsements are not allowed on a draft policy.',
            ], 422);
        }

        return null;
    }

    private function rejectVoided(PolicyEvent $event): ?JsonResponse
    {
        if ($event->voided_at !== null) {
            return response()->json([
                'code' => 'endorsement_voided',
                'message' => 'This endorsement has been voided and can no longer be changed.',
            ], 422);
        }

        return null;
    }

    private function authorizeEvent(Policy $policy, PolicyEvent $event, ?string $type = null): void
    {
        if ((int) $event->policy_id !== (int) $policy->id
            || ! str_starts_with((string) $event->type, 'endorsement.')
            || ($type !== null && $event->type !== $type)) {
            abort(404);
        }
    }

    private function authorizeTenant(Request $request, Policy $policy): void
    {
        if ((int) $policy->tenant_id !== $this->tenantId($request)) {
            abort(404);
        }
    }
}
