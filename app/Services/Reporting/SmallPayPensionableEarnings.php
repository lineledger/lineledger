<?php

namespace App\Services\Reporting;

use App\Enums\PayRunStatus;
use App\Models\Company;
use App\Support\Payroll\Constants\PayrollConstantsRepository;
use App\Support\Payroll\PensionPlanAges;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pensionable earnings that pay runs calculated before 1.6.0 left at zero: a pay
 * at or under the period's share of the $3,500 basic exemption owes no CPP or
 * QPP, and those releases also stored no pensionable earnings for it. They are
 * still pensionable, so T4 box 26 and RL-1 box G count them.
 *
 * The posted runs themselves never change; this works the amount out from the
 * pay's own earnings. A pay run calculated since 1.6.0 records its pay periods
 * (pay_periods_per_year) and stores the right amount, so only runs without that
 * count are looked at. A pay is left out when its zero has another reason: it is
 * over the exemption, the employee is CPP/QPP exempt or outside the plan's ages,
 * or the year's maximum was already reached. The exempt switch is the profile's
 * as it is today, so it doesn't count for an employee with pensionable earnings
 * posted that year: it was turned on later (an RR-50-V election, say).
 */
class SmallPayPensionableEarnings
{
    private const POSTED = [PayRunStatus::Posted->value, PayRunStatus::Paid->value];

    public function __construct(private PayrollConstantsRepository $constants) {}

    /**
     * Missing pensionable cents for the year, by contact then province.
     *
     * @return array<int, array<string, int>>
     */
    public function forYear(Company $company, int $year): array
    {
        $pays = DB::table('pay_run_line_earnings as e')
            ->join('pay_run_lines as prl', 'prl.id', '=', 'e.pay_run_line_id')
            ->join('pay_runs as pr', 'pr.id', '=', 'prl.pay_run_id')
            ->join('payroll_schedules as ps', 'ps.id', '=', 'pr.payroll_schedule_id')
            ->join('employee_payroll_profiles as epp', 'epp.id', '=', 'prl.employee_payroll_profile_id')
            ->where('prl.company_id', $company->id)
            ->whereIn('pr.status', self::POSTED)
            ->whereYear('pr.pay_date', $year)
            ->whereNull('pr.pay_periods_per_year')
            ->where('prl.cpp_pensionable_cents', 0)
            ->where('e.is_pensionable', true)
            ->groupBy('prl.id', 'prl.contact_id', 'prl.province_of_employment', 'pr.id', 'pr.pay_date', 'ps.periods_per_year', 'epp.cpp_exempt', 'epp.date_of_birth', 'epp.cpt30_election_date', 'epp.opening_balances_as_of', 'epp.opening_pensionable_cents')
            ->orderBy('pr.pay_date')
            ->orderBy('pr.id')
            ->selectRaw('prl.contact_id, prl.province_of_employment AS province, pr.pay_date, ps.periods_per_year AS periods, epp.cpp_exempt, epp.date_of_birth, epp.cpt30_election_date, epp.opening_balances_as_of, epp.opening_pensionable_cents, SUM(e.amount_cents) AS pensionable')
            ->get();

        if ($pays->isEmpty()) {
            return [];
        }

        $posted = DB::table('pay_run_lines as prl')
            ->join('pay_runs as pr', 'pr.id', '=', 'prl.pay_run_id')
            ->where('prl.company_id', $company->id)
            ->whereIn('pr.status', self::POSTED)
            ->whereYear('pr.pay_date', $year)
            ->whereIn('prl.contact_id', $pays->pluck('contact_id')->unique()->all())
            ->groupBy('prl.contact_id')
            ->selectRaw('prl.contact_id, SUM(prl.cpp_pensionable_cents) AS used')
            ->pluck('used', 'contact_id')
            ->map(fn ($cents): int => (int) $cents)
            ->all();

        $used = $posted;
        $missing = [];

        foreach ($pays as $pay) {
            $contactId = (int) $pay->contact_id;
            $province = (string) $pay->province;
            $payDate = CarbonImmutable::parse($pay->pay_date);
            $constants = $this->constants->resolve($province, $payDate);
            $cents = (int) $pay->pensionable;

            $exempt = ((bool) $pay->cpp_exempt && ($posted[$contactId] ?? 0) === 0) || PensionPlanAges::exempts(
                $payDate,
                $constants->isQuebec(),
                $pay->date_of_birth !== null ? CarbonImmutable::parse($pay->date_of_birth) : null,
                $pay->cpt30_election_date !== null ? CarbonImmutable::parse($pay->cpt30_election_date) : null,
            );

            if ($exempt || $cents <= 0 || $cents > intdiv($constants->cppBasicExemptionCents(), max(1, (int) $pay->periods))) {
                continue;
            }

            $opening = $pay->opening_balances_as_of !== null && CarbonImmutable::parse($pay->opening_balances_as_of)->year === $year
                ? (int) $pay->opening_pensionable_cents
                : 0;
            $cents = min($cents, max(0, $constants->yampeCents() - $opening - ($used[$contactId] ?? 0)));

            $used[$contactId] = ($used[$contactId] ?? 0) + $cents;
            $missing[$contactId][$province] = ($missing[$contactId][$province] ?? 0) + $cents;
        }

        return $missing;
    }
}
