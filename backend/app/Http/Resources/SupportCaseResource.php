<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupportCase;
use App\Support\SupportCaseFollowUp;
use App\Support\SupportCaseStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SupportCase
 */
class SupportCaseResource extends JsonResource
{
    /**
     * Follow-up verdict for this case. `insurers` is eager-loaded by every
     * endpoint that returns a case, so this adds no queries.
     *
     * @return array<string,mixed>
     */
    private function followUp(): array
    {
        // `tenant` is eager-loaded by the endpoints; relationLoaded keeps a
        // stray caller from triggering one query per row.
        $tenant = $this->resource->relationLoaded('tenant') ? $this->resource->tenant : null;
        $verdict = SupportCaseFollowUp::evaluate(
            $this->resource,
            SupportCaseFollowUp::thresholds($tenant),
        );

        return [
            'needsFollowUp' => $verdict['needsFollowUp'],
            'followUpReasons' => $verdict['reasons'],
            'daysWaiting' => $verdict['daysWaiting'],
            'followUpLabel' => $verdict['dueLabel'],
        ];
    }

    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'caseNo' => $this->case_no,
            'customerId' => $this->customer_id !== null ? (string) $this->customer_id : null,
            'customerName' => $this->customer_name,
            'customerPhone' => $this->customer_phone,
            'customerEmail' => $this->customer_email,
            'agentId' => $this->agent_id !== null ? (string) $this->agent_id : null,
            'agentCode' => $this->whenLoaded('agent', fn () => $this->agent?->agent_code),
            'agentName' => $this->whenLoaded('agent', function (): ?string {
                if ($this->agent === null) {
                    return null;
                }
                $name = trim(($this->agent->first_name ?? '').' '.($this->agent->last_name ?? ''));

                return $name !== '' ? $name : null;
            }),
            'ownerUserId' => $this->owner_user_id !== null ? (string) $this->owner_user_id : null,
            'ownerName' => $this->whenLoaded('owner', fn () => $this->owner?->name ?? null),
            'productNote' => $this->product_note,
            'targetPremium' => $this->target_premium !== null ? (float) $this->target_premium : null,
            'requirements' => $this->requirements,
            'status' => $this->status,
            'statusLabel' => SupportCaseStatus::label((string) $this->status),
            'allowedTransitions' => SupportCaseStatus::allowedFrom((string) $this->status),
            'lostReason' => $this->lost_reason,
            'lostNote' => $this->lost_note,
            'wonCarrierId' => $this->won_carrier_id !== null ? (string) $this->won_carrier_id : null,
            'wonAttachmentId' => $this->won_attachment_id !== null ? (string) $this->won_attachment_id : null,
            'convertedPolicyId' => $this->converted_policy_id !== null ? (string) $this->converted_policy_id : null,
            'nextAction' => $this->next_action,
            'nextActionDue' => $this->next_action_due?->toDateString(),
            // ติดตามงาน — derived server-side so the queue can flag a case that
            // has gone quiet even when nobody typed a due date (spec §12).
            ...$this->followUp(),
            // ทวง N ครั้ง · ล่าสุด … — mirrors the Collections display.
            'chaseCount' => $this->whenLoaded('chases', fn () => $this->chases->count()),
            'lastChasedAt' => $this->whenLoaded(
                'chases',
                fn () => $this->chases->max('created_at')?->toIso8601String(),
            ),
            'chases' => SupportCaseChaseResource::collection($this->whenLoaded('chases')),
            'statusChangedAt' => $this->status_changed_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'insurers' => SupportCaseInsurerResource::collection($this->whenLoaded('insurers')),
            'events' => SupportCaseEventResource::collection($this->whenLoaded('events')),
        ];
    }
}
