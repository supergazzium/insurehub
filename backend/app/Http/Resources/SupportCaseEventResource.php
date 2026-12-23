<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupportCaseEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SupportCaseEvent
 */
class SupportCaseEventResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'type' => $this->type,
            'fromStatus' => $this->from_status,
            'toStatus' => $this->to_status,
            'body' => $this->body,
            'meta' => $this->meta,
            'userId' => $this->user_id !== null ? (string) $this->user_id : null,
            'userName' => $this->user?->name ?? null,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
