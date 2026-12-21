<?php

namespace App\Services\Currency;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use RuntimeException;

/**
 * Thrown when no rate (manual override, stored global, or provider fetch) can be
 * resolved for a currency pair on a date. Callers surface this to force the user
 * to enter a manual rate rather than guessing. The message names only the two
 * currencies and the date, so the API returns it too: the client can send the
 * rate itself.
 */
class MissingExchangeRateException extends RuntimeException implements ClientSafeException
{
    public static function for(string $base, string $quote, string $date): self
    {
        return new self(__('No exchange rate available for :base→:quote on or before :date.', ['base' => $base, 'quote' => $quote, 'date' => $date]));
    }

    public function clientSafeMessage(): string
    {
        return $this->getMessage();
    }

    public function problemType(): ProblemType
    {
        return ProblemType::PostingRejected;
    }
}
