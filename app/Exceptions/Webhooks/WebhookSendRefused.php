<?php

namespace App\Exceptions\Webhooks;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use RuntimeException;

/**
 * Something was asked to be sent to a webhook endpoint that may not be sent
 * it: the endpoint is paused or disabled, or the event is about a resource the
 * endpoint may no longer be told about. The message says which.
 */
class WebhookSendRefused extends RuntimeException implements ClientSafeException
{
    public function clientSafeMessage(): string
    {
        return $this->getMessage();
    }

    public function problemType(): ProblemType
    {
        return ProblemType::InvalidState;
    }
}
