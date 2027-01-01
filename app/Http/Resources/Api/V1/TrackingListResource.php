<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Classification;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class or a location.
 *
 * @property Classification|Location $resource
 */
class TrackingListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'is_active' => (bool) $this->resource->is_active,
            'created_at' => $this->resource->created_at?->copy()->utc()->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->copy()->utc()->toIso8601String(),
        ];
    }
}
