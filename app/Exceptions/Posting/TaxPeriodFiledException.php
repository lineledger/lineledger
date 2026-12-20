<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use Carbon\CarbonInterface;
use RuntimeException;

class TaxPeriodFiledException extends RuntimeException implements ClientSafeException
{
    public static function for(string $agencyName, CarbonInterface $entryDate, CarbonInterface $periodStart, CarbonInterface $periodEnd): self
    {
        return new self(
            __('A tax return for :agency covering :start to :end has been filed; posting on :date with that agency\'s tax codes is blocked. Void the return first to allow edits.', ['agency' => $agencyName, 'start' => $periodStart->toDateString(), 'end' => $periodEnd->toDateString(), 'date' => $entryDate->toDateString()])
        );
    }

    /**
     * A line sits on the agency's payable account, whether or not it names a
     * tax code.
     */
    public static function forPayableAccount(string $agencyName, CarbonInterface $entryDate, CarbonInterface $periodStart, CarbonInterface $periodEnd): self
    {
        return new self(__('The :agency tax return for :start to :end is filed, and an entry on :date would change that agency’s tax payable account. Use a date outside the period, or void the return first. To record a payment to the agency, use Record payment on the return.', [
            'agency' => $agencyName,
            'start' => $periodStart->toDateString(),
            'end' => $periodEnd->toDateString(),
            'date' => $entryDate->toDateString(),
        ]));
    }

    public function clientSafeMessage(): string
    {
        return __('A filed tax return covers this date; void the return before posting.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::TaxPeriodFiled;
    }
}
