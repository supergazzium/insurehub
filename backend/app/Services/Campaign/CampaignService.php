<?php

declare(strict_types=1);

namespace App\Services\Campaign;

use App\Models\Campaign;
use App\Models\CampaignAudience;
use App\Models\CampaignEvent;
use App\Models\CampaignParticipant;
use App\Support\CampaignDateBasis;
use App\Support\CampaignMetric;
use App\Support\CampaignNumbering;
use App\Support\CampaignStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owns every state change on a campaign, so the rules live in one place
 * instead of being re-implemented per endpoint.
 *
 * Each mutation writes a `campaign_events` row — that table is both the audit
 * trail (`campaigns.audit.view`) and the history the UI renders, so there is
 * no way to change a campaign without it showing up.
 *
 * Invariants enforced here rather than in a controller:
 *   1. Transitions follow CampaignStatus::TRANSITIONS.
 *   2. ผู้สร้างห้ามอนุมัติแคมเปญของตนเอง (TC-26) — even with campaigns.approve.
 *   3. Submitting for approval requires a complete campaign (spec §01).
 *   4. unlimited ⇔ quota IS NULL (TC-37..TC-41).
 *   5. joined_at is write-once (TC-03).
 *   6. Audience is append-only once published, and closed after end_date.
 *   7. Terminating always records a reason.
 */
class CampaignService
{
    public const SETTLEMENT_DAYS = 30;

    /** Create a draft. Partial data is allowed — validation bites at submit. */
    public function createDraft(int $tenantId, ?int $userId, array $data): Campaign
    {
        return DB::transaction(function () use ($tenantId, $userId, $data) {
            $campaign = new Campaign();
            $campaign->fill($this->sanitise($data));
            $campaign->tenant_id = $tenantId;
            $campaign->campaign_code = CampaignNumbering::next($tenantId);
            $campaign->status = CampaignStatus::DRAFT;
            $campaign->status_changed_at = now();
            $campaign->created_by_user_id = $userId;
            $campaign->save();

            $this->recordEvent($campaign, 'created', $userId, null, [
                'campaignCode' => $campaign->campaign_code,
            ]);

            return $campaign->refresh();
        });
    }

    /** Update a draft. Rejects edits once the campaign has left DRAFT. */
    public function updateDraft(Campaign $campaign, ?int $userId, array $data): Campaign
    {
        if (! CampaignStatus::isEditable((string) $campaign->status)) {
            throw ValidationException::withMessages([
                'status' => sprintf(
                    'แคมเปญอยู่ในสถานะ "%s" แก้ไขข้อมูลได้เฉพาะแบบร่างเท่านั้น',
                    CampaignStatus::label((string) $campaign->status),
                ),
            ]);
        }

        $campaign->fill($this->sanitise($data));
        $campaign->save();

        $this->recordEvent($campaign, 'updated', $userId, null, [
            'fields' => array_keys($data),
        ]);

        return $campaign->refresh();
    }

    /**
     * Normalise the quota pair and clear the unused target column.
     *
     * The quota rule is the one the test matrix hammers hardest: ticking
     * ไม่จำกัด must STORE NULL rather than keep whatever number was typed
     * (TC-40), and 0 is a legal value that closes redemption (TC-37) — so a
     * plain falsy check would be wrong here.
     */
    private function sanitise(array $data): array
    {
        if (array_key_exists('unlimited', $data)) {
            if ((bool) $data['unlimited'] === true) {
                $data['quota'] = null;
            }
        }

        // Switching metric clears the other target ("ล้างค่าเมื่อเปลี่ยนแบบ").
        if (array_key_exists('metric', $data)) {
            if ($data['metric'] === CampaignMetric::CASES) {
                $data['target_premium_satang'] = null;
            } elseif ($data['metric'] === CampaignMetric::PREMIUM) {
                $data['target_cases'] = null;
            }
        }

        if (array_key_exists('name', $data) && is_string($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if (array_key_exists('reward_name', $data) && is_string($data['reward_name'])) {
            $data['reward_name'] = trim($data['reward_name']);
        }

        return $data;
    }

    /**
     * Fields that must be present before a campaign can be submitted.
     * Draft-save deliberately skips all of this (spec: "บันทึกร่างได้แม้กรอกไม่ครบ").
     *
     * @return array<string,string> field => Thai message
     */
    public function completenessErrors(Campaign $campaign): array
    {
        $errors = [];

        if (trim((string) $campaign->name) === '') {
            $errors['name'] = 'กรุณากรอกชื่อแคมเปญ';
        }
        if (trim((string) $campaign->reward_name) === '') {
            $errors['rewardName'] = 'กรุณากรอกชื่อรางวัล';
        }
        if ($campaign->start_date === null || $campaign->end_date === null) {
            $errors['startDate'] = 'กรุณาเลือกช่วงเวลาแคมเปญ';
        } elseif ($campaign->end_date->lt($campaign->start_date)) {
            $errors['endDate'] = 'วันสิ้นสุดต้องไม่ก่อนวันเริ่ม';
        }
        if (! in_array((string) $campaign->date_basis, CampaignDateBasis::all(), true)) {
            $errors['dateBasis'] = 'กรุณาเลือกเกณฑ์วันที่';
        }

        $metric = (string) $campaign->metric;
        if (! in_array($metric, CampaignMetric::all(), true)) {
            $errors['metric'] = 'กรุณาเลือกรูปแบบเป้าหมาย';
        } elseif ($metric === CampaignMetric::CASES) {
            if ((int) $campaign->target_cases < 1) {
                $errors['targetCases'] = 'เป้าหมายจำนวนเคสต้องเป็นจำนวนเต็มตั้งแต่ 1';
            }
        } elseif ((int) $campaign->target_premium_satang < 1) {
            // 0.01 บาท = 1 สตางค์ — the spec's floor.
            $errors['targetPremium'] = 'เป้าหมายเบี้ยต้องมากกว่า 0';
        }

        // unlimited ⇔ quota IS NULL. Unticking and leaving it blank is the
        // TC-41 case: "ต้องระบุจำนวนก่อนส่งอนุมัติ".
        if (! $campaign->unlimited && $campaign->quota === null) {
            $errors['quota'] = 'กรุณาระบุจำนวนสิทธิ์ หรือเลือก "ไม่จำกัด"';
        }

        if ((int) $campaign->pieces_per_slot < 1) {
            $errors['piecesPerSlot'] = 'จำนวนชิ้นต่อสิทธิ์ต้องเป็นจำนวนเต็มตั้งแต่ 1';
        }

        if ($campaign->campaignProducts()->count() === 0) {
            $errors['products'] = 'กรุณาเลือกผลิตภัณฑ์อย่างน้อย 1 รายการ';
        }
        if ($campaign->audiences()->count() === 0) {
            $errors['audience'] = 'กรุณาเลือกตัวแทนอย่างน้อย 1 ราย';
        }

        return $errors;
    }

    /**
     * Move a campaign to a new status, validating the transition.
     *
     * @param  array<string,mixed>  $extra  columns to set alongside the status
     *
     * @throws ValidationException when the transition is not legal
     */
    public function transition(
        Campaign $campaign,
        string $to,
        ?int $userId,
        ?string $reason = null,
        array $extra = [],
    ): Campaign {
        $from = (string) $campaign->status;

        if (! CampaignStatus::canTransition($from, $to)) {
            throw ValidationException::withMessages([
                'status' => CampaignStatus::isTerminal($from)
                    ? sprintf(
                        'แคมเปญอยู่ในสถานะ "%s" ซึ่งเป็นสถานะสุดท้าย เปลี่ยนสถานะไม่ได้',
                        CampaignStatus::label($from),
                    )
                    : sprintf(
                        'เปลี่ยนสถานะจาก "%s" เป็น "%s" ไม่ได้',
                        CampaignStatus::label($from),
                        CampaignStatus::label($to),
                    ),
            ]);
        }

        // Submitting for approval is the completeness gate.
        if ($to === CampaignStatus::PENDING_APPROVAL) {
            $errors = $this->completenessErrors($campaign);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        // Terminating always records why (spec: "ยุติก่อนกำหนดต้องบันทึกเหตุผล").
        if ($to === CampaignStatus::TERMINATED) {
            if (! is_string($reason) || trim($reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => 'ต้องระบุเหตุผลที่ยุติแคมเปญก่อนกำหนด',
                ]);
            }
            $extra['terminated_at'] = now();
            $extra['terminate_reason'] = trim($reason);
        }

        // Entering SETTLING starts the 30-day clock. cutoff_at is BOTH the
        // approve/pay deadline and the redeem deadline — the spec states twice
        // that the two periods are not added together.
        if ($to === CampaignStatus::SETTLING && $campaign->cutoff_at === null) {
            $endExclusive = $campaign->endExclusive();
            if ($endExclusive !== null) {
                // Convert to UTC before storing. `cutoff_at` is a timestamp cast
                // as 'datetime', which Laravel reads back in the app timezone
                // (UTC) — handing it an ICT-zoned Carbon would persist the ICT
                // wall-clock under a UTC label and silently shift every later
                // comparison by 7 hours. Store the absolute instant; render in
                // ICT at the edge. (docs/campaign-field-mapping.md §4.)
                $extra['cutoff_at'] = $endExclusive->copy()
                    ->addDays(self::SETTLEMENT_DAYS)
                    ->utc();
            }
        }

        if ($to === CampaignStatus::FINALIZED) {
            $extra['finalized_at'] = now();
        }

        $campaign->fill($extra);
        $campaign->status = $to;
        $campaign->status_changed_at = now();
        $campaign->save();

        $this->recordEvent($campaign, 'status_changed', $userId, $reason, [
            'from' => $from,
            'to' => $to,
        ], $from, $to);

        return $campaign->refresh();
    }

    /**
     * Approve a campaign. Separate from transition() because the
     * self-approval ban is a rule about WHO, not about the edge.
     *
     * Spec §03: "ผู้สร้างห้ามอนุมัติแคมเปญของตนเอง แม้ได้รับสิทธิ์อนุมัติ" (TC-26).
     */
    public function approve(Campaign $campaign, int $userId): Campaign
    {
        if ((int) $campaign->created_by_user_id === $userId) {
            throw ValidationException::withMessages([
                'approve' => 'ผู้สร้างแคมเปญไม่สามารถอนุมัติแคมเปญของตนเองได้',
            ]);
        }

        return $this->transition($campaign, CampaignStatus::APPROVED, $userId, null, [
            'approved_by_user_id' => $userId,
            'approved_at' => now(),
        ]);
    }

    /**
     * Publish an approved campaign. Lands in ACTIVE when the start date has
     * arrived, SCHEDULED when it is still in the future.
     */
    public function publish(Campaign $campaign, ?int $userId): Campaign
    {
        $startDate = $campaign->start_date?->toDateString();
        if ($startDate === null) {
            throw ValidationException::withMessages([
                'startDate' => 'แคมเปญยังไม่มีวันเริ่ม เผยแพร่ไม่ได้',
            ]);
        }

        $target = CampaignStatus::publishTarget($startDate);

        return $this->transition($campaign, $target, $userId, null, [
            'published_by_user_id' => $userId,
            'published_at' => now(),
        ]);
    }

    /**
     * Add agents to ผู้เห็นการ์ด. Append-only: existing rows are never touched
     * and duplicates are skipped, so re-saving the same list is a no-op and
     * previously-joined agents keep their joined_at.
     *
     * @param  list<int>  $agentIds
     * @return array{added:int,skipped:int,total:int}
     */
    public function addAudience(Campaign $campaign, array $agentIds, ?int $userId): array
    {
        $status = (string) $campaign->status;

        // Closed once the campaign has ended — "เพิ่มได้จนถึงวันสิ้นสุด".
        if (! in_array($status, [
            CampaignStatus::DRAFT,
            CampaignStatus::PENDING_APPROVAL,
            CampaignStatus::APPROVED,
            CampaignStatus::SCHEDULED,
            CampaignStatus::ACTIVE,
        ], true)) {
            throw ValidationException::withMessages([
                'audience' => sprintf(
                    'แคมเปญอยู่ในสถานะ "%s" เพิ่มผู้เห็นการ์ดไม่ได้',
                    CampaignStatus::label($status),
                ),
            ]);
        }

        $ids = array_values(array_unique(array_map('intval', $agentIds)));

        return DB::transaction(function () use ($campaign, $ids, $userId) {
            $existing = $campaign->audiences()->pluck('agent_id')->map('intval')->all();
            $new = array_values(array_diff($ids, $existing));

            foreach ($new as $agentId) {
                CampaignAudience::create([
                    'tenant_id' => $campaign->tenant_id,
                    'campaign_id' => $campaign->id,
                    'agent_id' => $agentId,
                    'added_at' => now(),
                    'added_by_user_id' => $userId,
                ]);
            }

            $total = $campaign->audiences()->count();

            if ($new !== []) {
                $this->recordEvent($campaign, 'audience_added', $userId, null, [
                    'added' => count($new),
                    'skipped' => count($ids) - count($new),
                    'total' => $total,
                ]);
            }

            return [
                'added' => count($new),
                'skipped' => count($ids) - count($new),
                'total' => $total,
            ];
        });
    }

    /**
     * Remove an agent from ผู้เห็นการ์ด. Draft-only — after publish the list
     * is append-only, because removing someone who already joined would
     * silently discard their performance.
     */
    public function removeAudience(Campaign $campaign, int $agentId, ?int $userId): void
    {
        if (! CampaignStatus::isEditable((string) $campaign->status)) {
            throw ValidationException::withMessages([
                'audience' => 'หลังเผยแพร่แล้วเพิ่มผู้เห็นการ์ดได้เท่านั้น ลบไม่ได้',
            ]);
        }

        $campaign->audiences()->where('agent_id', $agentId)->delete();
        $this->recordEvent($campaign, 'audience_removed', $userId, null, [
            'agentId' => $agentId,
        ]);
    }

    /**
     * Agent presses เข้าร่วม.
     *
     * Idempotent by design: a second press returns the SAME row with its
     * original joined_at (TC-03). Guarded by unique(campaign_id, agent_id),
     * so two concurrent presses cannot create two rows.
     */
    public function join(Campaign $campaign, int $agentId): CampaignParticipant
    {
        if (! CampaignStatus::acceptsJoins((string) $campaign->status)) {
            throw ValidationException::withMessages([
                'join' => sprintf(
                    'แคมเปญอยู่ในสถานะ "%s" เข้าร่วมไม่ได้',
                    CampaignStatus::label((string) $campaign->status),
                ),
            ]);
        }

        // Server-side window check — never trust the client's clock.
        $endExclusive = $campaign->endExclusive();
        if ($endExclusive !== null && Carbon::now()->gte($endExclusive)) {
            throw ValidationException::withMessages([
                'join' => 'แคมเปญสิ้นสุดแล้ว เข้าร่วมไม่ได้',
            ]);
        }

        // Must be in ผู้เห็นการ์ด. Visibility is the authorisation boundary for
        // agents — they hold none of the staff campaigns.* permissions.
        $visible = $campaign->audiences()->where('agent_id', $agentId)->exists();
        if (! $visible) {
            throw ValidationException::withMessages([
                'join' => 'คุณไม่ได้รับสิทธิ์เข้าร่วมแคมเปญนี้',
            ]);
        }

        $existing = $campaign->participants()->where('agent_id', $agentId)->first();
        if ($existing !== null) {
            // Write-once: do NOT refresh joined_at.
            return $existing;
        }

        $participant = CampaignParticipant::create([
            'tenant_id' => $campaign->tenant_id,
            'campaign_id' => $campaign->id,
            'agent_id' => $agentId,
            'joined_at' => now(),
        ]);

        $this->recordEvent($campaign, 'joined', null, null, [
            'agentId' => $agentId,
        ]);

        return $participant;
    }

    public function recordEvent(
        Campaign $campaign,
        string $type,
        ?int $userId = null,
        ?string $body = null,
        ?array $meta = null,
        ?string $fromStatus = null,
        ?string $toStatus = null,
    ): CampaignEvent {
        return CampaignEvent::create([
            'tenant_id' => $campaign->tenant_id,
            'campaign_id' => $campaign->id,
            'type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'body' => $body,
            'meta' => $meta,
            'user_id' => $userId,
        ]);
    }
}
