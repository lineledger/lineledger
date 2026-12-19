<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\WebhookEndpoint;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WebhookEndpoint
 */
class WebhookEndpointResource extends JsonResource
{
    use HasVersionFields;

    /** The signing secret, on the two responses that show it: create and rotate. */
    private ?string $secret = null;

    public function withSecret(?string $secret): static
    {
        $this->secret = $secret;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'description' => $this->description,
            'events' => $this->events,
            'status' => $this->status->value,
            // Why LineLedger paused it (its creator lost access, its key was
            // revoked); null when a person did, or it isn't paused.
            'paused_reason' => $this->paused_reason,
            // Shown once, when the endpoint is created or its secret rotated.
            ...($this->secret !== null ? ['secret' => $this->secret] : []),
            'consecutive_failures' => (int) $this->consecutive_failures,
            'failing_since' => self::utc($this->failing_since),
            'last_success_at' => self::utc($this->last_success_at),
            'last_failure_at' => self::utc($this->last_failure_at),
            'last_failure_reason' => $this->last_failure_reason,
            'disabled_at' => self::utc($this->disabled_at),
            ...$this->versionFields(),
        ];
    }

    private static function utc(?CarbonInterface $value): ?string
    {
        return $value?->copy()->utc()->toIso8601String();
    }
}
