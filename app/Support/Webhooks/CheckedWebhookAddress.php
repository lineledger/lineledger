<?php

namespace App\Support\Webhooks;

use App\Actions\Webhooks\SaveWebhookEndpoint;
use App\Exceptions\Http\OutboundUrlRefused;
use App\Http\Middleware\CheckWebhookAddress;
use App\Support\Http\OutboundUrlGuard;
use Illuminate\Validation\ValidationException;

/**
 * An address as someone typed it, and what {@see OutboundUrlGuard} made of it.
 *
 * Checking an address looks its host name up, which can take seconds when the
 * name server is slow, and must never happen while a database transaction is
 * open: every API write locks the organization's row, so one slow name would
 * hold up all of them. So the check is made first and its outcome carried to
 * {@see SaveWebhookEndpoint}, which turns a refusal into the validation error it
 * always was, at the point where it always did. For an API write, which is
 * already inside a transaction by the time the action runs, the route
 * middleware {@see CheckWebhookAddress} makes it.
 */
final readonly class CheckedWebhookAddress
{
    private function __construct(
        public string $typed,
        private ?string $url,
        private ?string $refusal,
    ) {}

    /**
     * Look the address up and check it. Call this outside any transaction.
     */
    public static function check(OutboundUrlGuard $guard, string $typed): self
    {
        try {
            return new self($typed, $guard->resolve($typed)->url, null);
        } catch (OutboundUrlRefused $refused) {
            return new self($typed, null, $refused->getMessage());
        }
    }

    /**
     * The address in the form it is stored and called.
     *
     * @throws ValidationException when it may not be called
     */
    public function url(): string
    {
        return $this->url ?? throw ValidationException::withMessages(['url' => [(string) $this->refusal]]);
    }
}
