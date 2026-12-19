<?php

namespace App\Http\Resources\Api\V1;

use App\Models\WebhookDelivery;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One delivery in an endpoint's log. `id` is what the receiver saw as
 * `LineLedger-Delivery`; `payload` is the body it was sent.
 *
 * @mixin WebhookDelivery
 */
class WebhookDeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'webhook_endpoint_id' => (int) $this->webhook_endpoint_id,
            'event_id' => $this->event_id,
            'event_type' => $this->event_type,
            'status' => $this->status->value,
            'attempts' => (int) $this->attempts,
            'response_status' => $this->response_status,
            'error' => $this->error,
            'duration_ms' => $this->duration_ms,
            'next_attempt_at' => self::utc($this->next_attempt_at),
            'last_attempt_at' => self::utc($this->last_attempt_at),
            'delivered_at' => self::utc($this->delivered_at),
            'created_at' => self::utc($this->created_at),
            'payload' => (object) $this->payloadData(),
        ];
    }

    private static function utc(?CarbonInterface $value): ?string
    {
        return $value?->copy()->utc()->toIso8601String();
    }
}
