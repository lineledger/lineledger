<?php

namespace App\Services\Deletion;

use App\Contracts\ClientSafeException;
use Throwable;

/**
 * One reason a transaction can't be deleted, with a link to the record to fix
 * first when there is one.
 *
 * $clientMessage is what an API caller is told instead, when the message gives
 * detail about a record their key may not be able to read (a reconciliation, a
 * tax return, a stock item, a fixed asset).
 */
final class DeletionBlocker
{
    public function __construct(
        public readonly string $message,
        public readonly ?string $url = null,
        public readonly ?string $clientMessage = null,
    ) {}

    /**
     * The reason an exception gives, with its client-safe version for the API.
     */
    public static function fromException(ClientSafeException&Throwable $e): self
    {
        return new self($e->getMessage(), clientMessage: $e->clientSafeMessage());
    }

    public function clientSafeMessage(): string
    {
        return $this->clientMessage ?? $this->message;
    }

    /**
     * @return array{message: string, url: ?string}
     */
    public function toArray(): array
    {
        return ['message' => $this->message, 'url' => $this->url];
    }
}
