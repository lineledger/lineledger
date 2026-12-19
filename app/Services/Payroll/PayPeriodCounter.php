<?php

namespace App\Services\Payroll;

use App\Enums\PayRunStatus;
use App\Models\PayrollSchedule;
use App\Models\PayRun;
use Carbon\CarbonImmutable;

/**
 * T4127 factor P: how many pay periods the pay date's calendar year has. Weekly
 * pay has "52 (or 53 where applicable)" and biweekly "26 (or 27 where
 * applicable)"; 2027 has 53 Fridays. P annualizes the income tax and divides the
 * $3,500 CPP/QPP exemption, so one too few leaves every pay short of tax.
 *
 * It never changes what anyone earns: a salary is still divided by the schedule's
 * usual 52 or 26 (see CalculatePayRun).
 *
 * CRA settles the count at the start of the year and keeps it, so in order:
 *  1. the count someone chose on the pay run;
 *  2. the count the schedule's previous pay run that year used;
 *  3. the schedule's paydays in that year.
 *
 * Pay dates before 2027 keep the usual count, so an earlier year doesn't change
 * partway through or recalculate differently.
 */
class PayPeriodCounter
{
    public const FIRST_YEAR = 2027;

    /**
     * Furthest a pay date can sit from its scheduled payday (moved for a holiday or
     * weekend) and still be taken as that payday.
     */
    private const MAX_SHIFT_DAYS = 4;

    public function for(PayRun $run, PayrollSchedule $schedule): int
    {
        $frequency = $schedule->frequency;
        $usual = $frequency->periodsPerYear();
        $days = $frequency->daysPerPeriod();

        if ($run->pay_periods_override !== null && in_array($run->pay_periods_override, $frequency->payPeriodOptions(), true)) {
            return $run->pay_periods_override;
        }

        $payDate = CarbonImmutable::parse($run->pay_date);

        if ($days === null || $payDate->year < self::FIRST_YEAR) {
            return $usual;
        }

        return $this->usedEarlierInYear($run, $schedule, $payDate)
            ?? min($usual + 1, max($usual, $this->paydaysInYear($run, $schedule, $payDate, $days)));
    }

    private function usedEarlierInYear(PayRun $run, PayrollSchedule $schedule, CarbonImmutable $payDate): ?int
    {
        return PayRun::query()
            ->where('payroll_schedule_id', $schedule->id)
            ->whereKeyNot($run->getKey())
            ->where('status', '!=', PayRunStatus::Void->value)
            ->whereNotNull('pay_periods_per_year')
            ->where('pay_date', '>=', $payDate->startOfYear()->toDateString())
            ->where('pay_date', '<', $payDate->toDateString())
            ->orderByDesc('pay_date')
            ->orderByDesc('id')
            ->first()
            ?->pay_periods_per_year;
    }

    private function paydaysInYear(PayRun $run, PayrollSchedule $schedule, CarbonImmutable $payDate, int $days): int
    {
        // Count from the scheduled payday, not a date moved for a holiday: a
        // Friday payroll paid on one Thursday still follows the Fridays.
        $offset = (int) $schedule->default_pay_offset_days;
        $payday = CarbonImmutable::parse($run->period_end_date)->addDays($offset);

        if (abs($payday->diffInDays($payDate)) > self::MAX_SHIFT_DAYS) {
            $payday = $payDate;
        }

        if ($payday->year !== $payDate->year) {
            // This payday was moved into the year from the one beside it, so it is
            // paid on top of the year's own scheduled paydays.
            $payday = $payday->year < $payDate->year ? $payday->addDays($days) : $payday->subDays($days);

            return $this->scheduledPaydays($payday, $days) + 1;
        }

        $count = $this->scheduledPaydays($payday, $days);
        $first = $payday->subDays(intdiv($payday->dayOfYear - 1, $days) * $days);

        // January 1 is a holiday, so its payday is often paid on December 31 and
        // belongs to the year before.
        $firstPaidLastYear = $first->lt($payday) && PayRun::query()
            ->where('payroll_schedule_id', $schedule->id)
            ->whereKeyNot($run->getKey())
            ->where('status', '!=', PayRunStatus::Void->value)
            ->whereDate('period_end_date', $first->subDays($offset)->toDateString())
            ->where('pay_date', '<', $payDate->startOfYear()->toDateString())
            ->exists();

        return $firstPaidLastYear ? $count - 1 : $count;
    }

    /** Paydays in the payday's own year, every $days days either side of it. */
    private function scheduledPaydays(CarbonImmutable $payday, int $days): int
    {
        return intdiv($payday->dayOfYear - 1, $days) + intdiv($payday->daysInYear - $payday->dayOfYear, $days) + 1;
    }
}
