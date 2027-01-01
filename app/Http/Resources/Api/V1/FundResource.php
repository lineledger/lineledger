<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Fund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Fund
 */
class FundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'fund_type' => $this->fund_type->value,
            'is_default' => (bool) $this->is_default,
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at?->copy()->utc()->toIso8601String(),
            'updated_at' => $this->updated_at?->copy()->utc()->toIso8601String(),
        ];
    }
}
