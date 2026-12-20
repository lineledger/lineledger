<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use Carbon\CarbonInterface;
use RuntimeException;

class ReconciliationLockedException extends RuntimeException implements ClientSafeException
{
    public static function for(string $accountName, CarbonInterface $statementDate): self
    {
        return new self(
            __('This transaction includes a line reconciled on the :account reconciliation through :date. Undo that reconciliation to change or void it, or post a separate adjusting entry.', ['account' => $accountName, 'date' => $statementDate->toDateString()])
        );
    }

    public function clientSafeMessage(): string
    {
        return __('This transaction includes a reconciled bank line. Undo that reconciliation to change or void it, or post a separate adjusting entry.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::ReconciledLine;
    }
}
