<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use Carbon\CarbonInterface;
use RuntimeException;

class PeriodLockedException extends RuntimeException implements ClientSafeException
{
    public static function for(CarbonInterface $entryDate, CarbonInterface $lockDate): self
    {
        return new self(
            __('Entry date :date is on or before the organization’s lock date :lock; posting is blocked.', ['date' => $entryDate->toDateString(), 'lock' => $lockDate->toDateString()])
        );
    }

    public function clientSafeMessage(): string
    {
        return __('The accounting period for this date is locked; posting is blocked.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::PeriodLocked;
    }
}
