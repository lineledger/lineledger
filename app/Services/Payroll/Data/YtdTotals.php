<?php

namespace App\Services\Payroll\Data;

/**
 * Year-to-date amounts (before this pay period) that the engine needs to enforce
 * the annual CPP/EI maximums and the CPP2 band, plus the Quebec QPP/QPIP
 * maximums (QPP shares the pensionable accumulator with CPP; QPIP needs its own
 * insurable accumulator because its $98,000 cap differs from the EI MIE). All
 * integer cents.
 */
final readonly class YtdTotals
{
    public function __construct(
        public int $pensionableCents = 0,
        public int $insurableCents = 0,
        public int $cppEmployeeCents = 0,
        public int $cpp2EmployeeCents = 0,
        public int $eiEmployeeCents = 0,
        public int $qppEmployeeCents = 0,
        public int $qpp2EmployeeCents = 0,
        public int $qpipEmployeeCents = 0,
        public int $qpipInsurableCents = 0,
        // Bonus-method taxable income already paid this year — positions a
        // later bonus's annual-tax delta in the right bracket.
        public int $bonusTaxableCents = 0,
        // The same for provincial tax; null means the federal figure.
        public ?int $provincialBonusTaxableCents = null,
        // The part of insurableCents known to have been paid in Quebec, and outside
        // it: the year's EI maximum depends on it after a move. Any rest counts as
        // the pay's own province.
        public int $quebecInsurableCents = 0,
        public int $outsideQuebecInsurableCents = 0,
    ) {}

    public static function none(): self
    {
        return new self;
    }

    /**
     * A stable digest of every accumulator, stored on a pay-run line when it is
     * calculated so posting can tell whether the year-to-date it was calculated
     * against has changed since.
     */
    public function fingerprint(): string
    {
        $totals = [
            $this->pensionableCents,
            $this->insurableCents,
            $this->cppEmployeeCents,
            $this->cpp2EmployeeCents,
            $this->eiEmployeeCents,
            $this->qppEmployeeCents,
            $this->qpp2EmployeeCents,
            $this->qpipEmployeeCents,
            $this->qpipInsurableCents,
            $this->bonusTaxableCents,
        ];

        // Only when it differs, so fingerprints stored before it existed still match.
        if ($this->provincialBonusTaxableCents !== null && $this->provincialBonusTaxableCents !== $this->bonusTaxableCents) {
            $totals[] = $this->provincialBonusTaxableCents;
        }

        // Only for an employee paid on both sides, for the same reason.
        if ($this->quebecInsurableCents > 0 && $this->outsideQuebecInsurableCents > 0) {
            $totals[] = 'qc:'.$this->quebecInsurableCents;
        }

        return hash('sha256', implode('|', $totals));
    }
}
