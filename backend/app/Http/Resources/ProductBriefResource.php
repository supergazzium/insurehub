<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Minimal product shape for campaign product pickers / chips.
 *
 * @mixin Product
 */
class ProductBriefResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'productTypeId' => $this->product_type_id === null ? null : (string) $this->product_type_id,
            'type' => $this->type,
        ];
    }
}
