<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\WebhookDeliveryStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event sent, or still to be sent, to one endpoint. The row is both the
 * log a person reads and the retry queue: `payload` is the exact body, so a
 * retry signs the same bytes, and `next_attempt_at` is when a pending delivery
 * is next due.
 *
 * @property int $id
 * @property int $company_id
 * @property int $webhook_endpoint_id
 * @property string $event_id
 * @property string $event_type
 * @property string|null $resource
 * @property string $payload
 * @property WebhookDeliveryStatus $status
 * @property int $attempts
 * @property CarbonInterface|null $next_attempt_at
 * @property CarbonInterface|null $last_attempt_at
 * @property int|null $response_status
 * @property string|null $error
 * @property int|null $duration_ms
 * @property CarbonInterface|null $delivered_at
 * @property CarbonInterface|null $created_at
 */
class WebhookDelivery extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }

    /**
     * The body as data, for the log.
     *
     * @return array<string, mixed>
     */
    public function payloadData(): array
    {
        $data = json_decode($this->payload, true);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => WebhookDeliveryStatus::class,
            'attempts' => 'integer',
            'response_status' => 'integer',
            'duration_ms' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }
}
