<?php

namespace App\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

enum PayFrequency: string
{
    case Weekly = 'weekly';
    case Biweekly = 'biweekly';
    case SemiMonthly = 'semi_monthly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Weekly => __('Weekly'),
            self::Biweekly => __('Biweekly'),
            self::SemiMonthly => __('Semi-monthly'),
            self::Monthly => __('Monthly'),
        };
    }

    /**
     * The usual number of pay periods in a calendar year; a salary is divided by it.
     * Some years hold one more weekly or biweekly payday, which tax and CPP follow:
     * see App\Services\Payroll\PayPeriodCounter.
     */
    public function periodsPerYear(): int
    {
        return match ($this) {
            self::Weekly => 52,
            self::Biweekly => 26,
            self::SemiMonthly => 24,
            self::Monthly => 12,
        };
    }

    /**
     * Days from one payday to the next, or null when pay follows the calendar month.
     */
    public function daysPerPeriod(): ?int
    {
        return match ($this) {
            self::Weekly => 7,
            self::Biweekly => 14,
            self::SemiMonthly, self::Monthly => null,
        };
    }

    /**
     * The pay-period counts a calendar year can have: 52 or 53, 26 or 27, 24, 12.
     *
     * @return list<int>
     */
    public function payPeriodOptions(): array
    {
        $usual = $this->periodsPerYear();

        return $this->daysPerPeriod() === null ? [$usual] : [$usual, $usual + 1];
    }

    /**
     * The period-end date immediately following the given period end.
     */
    public function nextPeriodEnd(CarbonInterface $periodEnd): CarbonImmutable
    {
        $date = CarbonImmutable::parse($periodEnd);

        return match ($this) {
            self::Weekly => $date->addWeek(),
            self::Biweekly => $date->addWeeks(2),
            self::SemiMonthly => $date->day <= 15 ? $date->endOfMonth()->startOfDay() : $date->addMonth()->setDay(15),
            self::Monthly => $date->addMonthNoOverflow()->endOfMonth()->startOfDay(),
        };
    }

    /**
     * The period-start date for a period ending on the given date — the inverse
     * of {@see nextPeriodEnd()}. Semi-monthly periods run 1st–15th and 16th–end
     * of month; monthly periods run the full calendar month.
     */
    public function periodStartFor(CarbonInterface $periodEnd): CarbonImmutable
    {
        $date = CarbonImmutable::parse($periodEnd);

        return match ($this) {
            self::Weekly => $date->subDays(6)->startOfDay(),
            self::Biweekly => $date->subDays(13)->startOfDay(),
            self::SemiMonthly => $date->day <= 15 ? $date->startOfMonth() : $date->setDay(16)->startOfDay(),
            self::Monthly => $date->startOfMonth(),
        };
    }
}
