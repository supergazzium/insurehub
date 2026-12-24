<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupportCaseChase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SupportCaseChase
 */
class SupportCaseChaseResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'target' => $this->target,
            'channel' => $this->channel,
            'note' => $this->note,
            'carrierId' => $this->carrier_id !== null ? (string) $this->carrier_id : null,
            'carrierCode' => $this->carrier?->code,
            'daysWaiting' => $this->days_waiting,
            'byName' => $this->createdBy?->name,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
