<?php

declare(strict_types=1);

namespace App\Services\Campaign;

use App\Models\Campaign;
use App\Models\CampaignProgress;
use App\Models\CampaignRedemption;
use App\Models\CampaignRedemptionEvent;
use App\Support\CampaignStatus;
use App\Support\RedemptionStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reward redemption — the slot reservation and the request lifecycle.
 *
 * Spec §05 + §5 of 02_Technical_Spec.md. This is the one genuinely
 * concurrency-critical part of the module, so the ordering rules are worth
 * restating:
 *
 *  • Order is the sequence the SERVER accepts requests UNDER LOCK. Not the
 *    client clock, not the time the target was reached, not performance rank.
 *    TC-42: A reaches target first, B presses first → B gets the slot.
 *  • One request per agent per campaign (TC-22, TC-44). Pressing again never
 *    takes a second slot and never changes the queue position.
 *  • If one slot remains and 20 agents press together, exactly one succeeds and
 *    the counter never goes negative (TC-43).
 *  • Pieces-per-slot do not multiply quota consumption (TC-45).
 *  • Unlimited campaigns admit everyone who qualifies in time (TC-21).
 *
 * The lock is taken on the `campaigns` row, which also holds `reserved_count`.
 * Serialising on a single cheap row (rather than COUNT(*)-ing the redemption
 * table) is what makes the check-then-increment atomic. The
 * unique(campaign_id, agent_id) index is the second line of defence: if two
 * requests somehow pass the read, only one can insert.
 */
class CampaignRedemptionService
{
    public function __construct(private readonly CampaignQualification $qualification) {}

    /**
     * Agent presses Redeem.
     *
     * @throws ValidationException on any gate failure, with a `code` the UI can
     *                             switch on (QUOTA_FULL, ALREADY_REDEEMED, …)
     */
    public function redeem(Campaign $campaign, int $agentId): CampaignRedemption
    {
        return DB::transaction(function () use ($campaign, $agentId): CampaignRedemption {
            // Lock FIRST, then re-read everything. Any check performed before
            // this line is advisory only — state can change under it.
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            $this->assertRedeemable($locked);

            // Idempotence: an existing request is returned unchanged, with its
            // original queue position. Pressing twice is not an error — the
            // spec's requirement is "ไม่สร้างรายการส่งมอบเพิ่ม", not a failure.
            $existing = CampaignRedemption::query()
                ->where('campaign_id', $locked->id)
                ->where('agent_id', $agentId)
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            $progress = CampaignProgress::query()
                ->where('campaign_id', $locked->id)
                ->where('agent_id', $agentId)
                ->first();
            $target = $this->qualification->target($locked);
            $actual = (int) ($progress->actual ?? 0);

            if ($target <= 0 || $actual < $target) {
                throw ValidationException::withMessages([
                    'redeem' => 'ยอดสะสมยังไม่ถึงเป้าหมาย แลกรางวัลไม่ได้',
                    'code' => 'NOT_ACHIEVED',
                ]);
            }

            // Quota. `unlimited` means quota IS NULL and no cap applies.
            if (! $locked->unlimited) {
                $quota = (int) ($locked->quota ?? 0);
                if ((int) $locked->reserved_count >= $quota) {
                    throw ValidationException::withMessages([
                        'redeem' => 'สิทธิ์เต็มแล้ว',
                        'code' => 'QUOTA_FULL',
                    ]);
                }
            }

            // Queue position = next under the lock. MAX+1 is safe here precisely
            // because the campaign row is locked for the duration.
            $queueNo = 1 + (int) CampaignRedemption::query()
                ->where('campaign_id', $locked->id)
                ->max('queue_no');

            try {
                $redemption = CampaignRedemption::create([
                    'tenant_id' => $locked->tenant_id,
                    'campaign_id' => $locked->id,
                    'agent_id' => $agentId,
                    'request_no' => RedemptionNumbering::next($locked->tenant_id),
                    'queue_no' => $queueNo,
                    'status' => RedemptionStatus::RESERVED,
                    'pieces' => max(1, (int) $locked->pieces_per_slot),
                    'actual_at_request' => $actual,
                    'target_at_request' => $target,
                    'requested_at' => now(),
                ]);
            } catch (QueryException $e) {
                // unique(campaign_id, agent_id) — a concurrent duplicate that
                // got past the read above. Return the winner rather than
                // surfacing a constraint error to the agent.
                $winner = CampaignRedemption::query()
                    ->where('campaign_id', $locked->id)
                    ->where('agent_id', $agentId)
                    ->first();
                if ($winner !== null) {
                    return $winner;
                }
                throw $e;
            }

            // Increment the counter in the SAME transaction. If anything above
            // threw, the rollback takes the counter with it — the spec's
            // "หากล้มเหลว rollback ทั้งคู่".
            $locked->increment('reserved_count');

            $this->recordEvent($redemption, 'reserved', null, null, [
                'queueNo' => $queueNo,
                'actual' => $actual,
                'target' => $target,
            ], null, RedemptionStatus::RESERVED);

            return $redemption;
        });
    }

    /**
     * Gates that do not depend on the agent. Split out so the agent-facing card
     * can call it to decide whether to enable the button, without duplicating
     * the rules.
     */
    public function assertRedeemable(Campaign $campaign): void
    {
        $status = (string) $campaign->status;

        // Redemption is open during ACTIVE and through the settlement wait.
        if (! in_array($status, [CampaignStatus::ACTIVE, CampaignStatus::SETTLING], true)) {
            throw ValidationException::withMessages([
                'redeem' => sprintf('แคมเปญอยู่ในสถานะ "%s" แลกรางวัลไม่ได้', CampaignStatus::label($status)),
                'code' => 'CAMPAIGN_CLOSED',
            ]);
        }

        // The deadline is cutoff_at — the SAME instant as the approve/pay
        // deadline. The spec states twice that the two 30-day periods are not
        // added together, so there is no separate redeem window to compute.
        // Before SETTLING, cutoff_at is not yet set and the end date governs.
        $deadline = $campaign->cutoff_at
            ?? $campaign->endExclusive()?->copy()->addDays(CampaignService::SETTLEMENT_DAYS);

        if ($deadline !== null && Carbon::now()->gte($deadline)) {
            throw ValidationException::withMessages([
                'redeem' => 'หมดเขตแลกรางวัลแล้ว',
                'code' => 'REDEEM_CLOSED',
            ]);
        }

        // quota = 0 closes redemption outright (TC-37).
        if (! $campaign->unlimited && (int) ($campaign->quota ?? 0) === 0) {
            throw ValidationException::withMessages([
                'redeem' => 'แคมเปญนี้ไม่มีสิทธิ์ให้แลก',
                'code' => 'QUOTA_FULL',
            ]);
        }
    }

    /**
     * Move a request through its lifecycle. Staff-driven (verify / hold /
     * deliver / reject); the status machine is validated here.
     *
     * @param  array<string,mixed>  $extra
     */
    public function transition(
        CampaignRedemption $redemption,
        string $to,
        ?int $userId,
        ?string $reason = null,
        array $extra = [],
    ): CampaignRedemption {
        $from = (string) $redemption->status;

        if (! RedemptionStatus::canTransition($from, $to)) {
            throw ValidationException::withMessages([
                'status' => RedemptionStatus::isTerminal($from)
                    ? sprintf('คำขออยู่ในสถานะ "%s" ซึ่งเป็นสถานะสุดท้าย', RedemptionStatus::label($from))
                    : sprintf(
                        'เปลี่ยนสถานะจาก "%s" เป็น "%s" ไม่ได้',
                        RedemptionStatus::label($from),
                        RedemptionStatus::label($to),
                    ),
            ]);
        }

        if ($to === RedemptionStatus::HELD) {
            if (! is_string($reason) || trim($reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => 'ต้องระบุเหตุผลที่พักการจัดส่ง',
                ]);
            }
            $extra['hold_reason'] = trim($reason);
            $extra['held_at'] = now();
        }

        if ($to === RedemptionStatus::REJECTED) {
            if (! is_string($reason) || trim($reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => 'ต้องระบุเหตุผลที่ไม่ผ่านการตรวจสอบ',
                ]);
            }
            $extra['reject_reason'] = trim($reason);
        }

        if ($to === RedemptionStatus::VERIFIED) {
            $extra['verified_at'] = now();
            $extra['verified_by_user_id'] = $userId;
        }

        if ($to === RedemptionStatus::DELIVERED) {
            $extra['delivered_at'] = now();
            $extra['delivered_by_user_id'] = $userId;
        }

        return DB::transaction(function () use ($redemption, $to, $from, $userId, $reason, $extra): CampaignRedemption {
            // Rejecting frees the slot — but only while redemption is still
            // open. After the cutoff the spec is explicit that the queue is NOT
            // advanced automatically ("หลังปิดไม่เลื่อนคิวอัตโนมัติ"), so the
            // slot stays consumed and nobody is promoted in.
            $freesSlot = RedemptionStatus::occupiesSlot($from) && ! RedemptionStatus::occupiesSlot($to);

            $redemption->fill($extra);
            $redemption->status = $to;
            $redemption->save();

            if ($freesSlot) {
                $campaign = Campaign::query()->whereKey($redemption->campaign_id)->lockForUpdate()->first();
                if ($campaign !== null && $this->redemptionStillOpen($campaign)) {
                    // Never below zero, whatever the history.
                    if ((int) $campaign->reserved_count > 0) {
                        $campaign->decrement('reserved_count');
                    }
                }
            }

            $this->recordEvent($redemption, 'status_changed', $userId, $reason, [
                'from' => $from,
                'to' => $to,
                'slotReleased' => $freesSlot,
            ], $from, $to);

            return $redemption->refresh();
        });
    }

    private function redemptionStillOpen(Campaign $campaign): bool
    {
        $deadline = $campaign->cutoff_at
            ?? $campaign->endExclusive()?->copy()->addDays(CampaignService::SETTLEMENT_DAYS);

        return $deadline === null || Carbon::now()->lt($deadline);
    }

    /**
     * Settlement sweep for one campaign: recalculate, then confirm or hold
     * every outstanding request.
     *
     * Spec §06 — nothing is paid during the wait; at the cutoff the totals are
     * recomputed, and only requests that still meet target are confirmed. A
     * request whose total has fallen below target is HELD for review rather
     * than rejected outright (TC-25).
     *
     * Re-runnable: already-verified requests are left alone, so a second run
     * cannot pay twice (TC-36).
     *
     * @return array{verified:int,held:int,skipped:int}
     */
    public function settle(Campaign $campaign, ?int $userId = null): array
    {
        $this->qualification->recalculateCampaign($campaign);

        $target = $this->qualification->target($campaign);
        $counts = ['verified' => 0, 'held' => 0, 'skipped' => 0];

        $requests = CampaignRedemption::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', [RedemptionStatus::RESERVED])
            ->orderBy('queue_no')
            ->get();

        foreach ($requests as $request) {
            $actual = (int) (CampaignProgress::query()
                ->where('campaign_id', $campaign->id)
                ->where('agent_id', $request->agent_id)
                ->value('actual') ?? 0);

            if ($target > 0 && $actual >= $target) {
                $this->transition($request, RedemptionStatus::VERIFIED, $userId);
                $counts['verified']++;
            } else {
                $this->transition(
                    $request,
                    RedemptionStatus::HELD,
                    $userId,
                    sprintf('ยอดสะสมต่ำกว่าเป้าหมายเมื่อสรุปยอด (%d จาก %d)', $actual, $target),
                );
                $counts['held']++;
            }
        }

        return $counts;
    }

    public function recordEvent(
        CampaignRedemption $redemption,
        string $type,
        ?int $userId = null,
        ?string $body = null,
        ?array $meta = null,
        ?string $fromStatus = null,
        ?string $toStatus = null,
    ): CampaignRedemptionEvent {
        return CampaignRedemptionEvent::create([
            'tenant_id' => $redemption->tenant_id,
            'campaign_redemption_id' => $redemption->id,
            'type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'body' => $body,
            'meta' => $meta,
            'user_id' => $userId,
        ]);
    }
}
