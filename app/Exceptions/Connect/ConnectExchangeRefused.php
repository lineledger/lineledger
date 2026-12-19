<?php

namespace App\Exceptions\Connect;

use App\Actions\Connect\ExchangeConnectCode;
use App\Support\Api\ProblemType;
use RuntimeException;

/**
 * A connect code that wasn't swapped for a key ({@see ExchangeConnectCode}).
 * The message is written for the app that sent it and names nothing internal.
 */
class ConnectExchangeRefused extends RuntimeException
{
    public function __construct(public readonly ProblemType $problemType, string $message)
    {
        parent::__construct($message);
    }
}
