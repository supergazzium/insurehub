<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupportCaseInsurer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SupportCaseInsurer
 */
class SupportCaseInsurerResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'carrierId' => (string) $this->carrier_id,
            'carrierCode' => $this->carrier?->code ?? '',
            'carrierName' => $this->carrier?->name ?? '',
            'state' => $this->state,
            'askedAt' => $this->asked_at?->toIso8601String(),
            'repliedAt' => $this->replied_at?->toIso8601String(),
            'note' => $this->note,
        ];
    }
}
