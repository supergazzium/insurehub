<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Campaign;
use App\Support\CampaignDateBasis;
use App\Support\CampaignMetric;
use App\Support\CampaignStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Campaign
 */
class CampaignResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        $metric = (string) $this->metric;

        return [
            'id' => (string) $this->id,
            'campaignCode' => $this->campaign_code,
            'name' => $this->name,
            'rewardName' => $this->reward_name,
            'piecesPerSlot' => (int) $this->pieces_per_slot,
            'description' => $this->description,

            // Quota. `remaining` is null when unlimited — the card shows the
            // ไม่จำกัด badge rather than a number. Deliberately distinct from
            // "how much is left to reach the target".
            'unlimited' => (bool) $this->unlimited,
            'quota' => $this->quota === null ? null : (int) $this->quota,
            'reservedCount' => (int) $this->reserved_count,
            'remainingQuota' => $this->remainingQuota(),

            'startDate' => $this->start_date?->toDateString(),
            'endDate' => $this->end_date?->toDateString(),
            'dateBasis' => $this->date_basis,
            'dateBasisLabel' => CampaignDateBasis::label((string) $this->date_basis),

            'metric' => $metric,
            'metricLabel' => $metric === '' ? null : CampaignMetric::label($metric),
            'metricUnit' => $metric === '' ? null : CampaignMetric::unit($metric),
            'targetCases' => $this->target_cases === null ? null : (int) $this->target_cases,
            'targetPremiumSatang' => $this->target_premium_satang === null ? null : (int) $this->target_premium_satang,

            'status' => $this->status,
            'statusLabel' => CampaignStatus::label((string) $this->status),
            'allowedTransitions' => CampaignStatus::allowedFrom((string) $this->status),
            'isEditable' => CampaignStatus::isEditable((string) $this->status),
            'statusChangedAt' => $this->status_changed_at?->toIso8601String(),
            'cutoffAt' => $this->cutoff_at?->toIso8601String(),
            'finalizedAt' => $this->finalized_at?->toIso8601String(),
            'terminatedAt' => $this->terminated_at?->toIso8601String(),
            'terminateReason' => $this->terminate_reason,

            'createdByUserId' => $this->created_by_user_id === null ? null : (string) $this->created_by_user_id,
            'approvedByUserId' => $this->approved_by_user_id === null ? null : (string) $this->approved_by_user_id,
            'approvedAt' => $this->approved_at?->toIso8601String(),
            'publishedAt' => $this->published_at?->toIso8601String(),

            // Counts come from withCount() on the listing endpoints.
            'audienceCount' => $this->whenCounted('audiences'),
            'participantCount' => $this->whenCounted('participants'),
            'productCount' => $this->whenCounted('campaignProducts'),

            'products' => ProductBriefResource::collection($this->whenLoaded('products')),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
