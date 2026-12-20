<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use RuntimeException;

class ReconciliationOutOfBalanceException extends RuntimeException implements ClientSafeException
{
    public static function from(int $differenceCents): self
    {
        $diff = abs($differenceCents) / 100;

        return new self(__('Reconciliation is out of balance by :diff. Adjust marked items until the difference is zero.', ['diff' => $diff]));
    }

    public function clientSafeMessage(): string
    {
        return __('The reconciliation is out of balance; adjust marked items until the difference is zero.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::ReconciliationOutOfBalance;
    }
}
