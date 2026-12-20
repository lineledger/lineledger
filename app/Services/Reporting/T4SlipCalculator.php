<?php

namespace App\Services\Reporting;

use App\Enums\PayRunStatus;
use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates a calendar year of POSTED pay-run lines into T4 slips, one per
 * employee and province of employment, mapping the persisted effective amounts
 * to the CRA T4 boxes. Reads stored actuals only — never re-runs the engine —
 * so a slip equals what was actually paid and remitted (including overrides).
 *
 * Box map:
 *   10  Province of employment     → the line's own province: "Fill out separate T4 slips for each province or
 *       territory if your employee worked in more than one province or territory in the year"
 *   14  Employment income          → sum of gross (+ taxable bases-only benefits, − earnings not taxable federally),
 *       except on Indian Act exempt lines
 *   71  Indian Act exempt income   → the same sum on Indian Act exempt lines (RC4120, "Indians – Employment")
 *   16  Employee CPP               → cpp_employee (effective; 0 for Quebec)
 *   16A Employee CPP2              → cpp2_employee (effective; 0 for Quebec)
 *   17  Employee QPP               → qpp_employee (effective; Quebec only)
 *   18  Employee EI                → ei_employee (effective)
 *   22  Income tax deducted        → federal + provincial + additional (effective; Quebec tax is on the RL-1, not here)
 *   24  EI insurable earnings      → ei_insurable (capped per period at the MIE)
 *   26  CPP pensionable earnings   → cpp_pensionable (capped per period at YAMPE), plus the small pays older
 *       releases stored without it ({@see SmallPayPensionableEarnings})
 *   55  Employee QPIP premiums     → qpip_employee (effective; Quebec only)
 *   56  QPIP insurable earnings    → qpip_insurable (capped per period at the QPIP MIE; Quebec only)
 *   20  RPP / 44 union / 46 charitable / 40 taxable benefits → from deduction/earning t4_box;
 *       on Indian Act exempt lines RPP goes to code 94 and union dues to code 95
 *
 * A line is Indian Act exempt when its stamped indian_act_exempt is true, or,
 * on a line calculated before that stamp existed (null), when the employee's
 * profile is. RC4120 "Indians – Employment": "Do not report an amount in box 14
 * for tax-exempt employment income. Instead, in the Other information area, use
 * code 71"; RPP contributions and union dues relating to it are reported "using
 * code 94" and "using code 95". CPP/QPP, EI and PPIP boxes report what was
 * actually deducted, so box 26 is 0 when no CPP was deducted on exempt income.
 */
class T4SlipCalculator
{
    private const POSTED = [PayRunStatus::Posted->value, PayRunStatus::Paid->value];

    /**
     * Whether a joined pay_run_lines row (prl) is Indian Act exempt: its own
     * stamp, else (lines calculated before the stamp existed) the profile's.
     */
    private const INDIAN_ACT_EXEMPT = 'COALESCE(prl.indian_act_exempt, epp.indian_act_exempt, 0)';

    /** Boxes that move to an Indian Act "Other information" code on exempt income (RC4120). */
    private const INDIAN_ACT_EXEMPT_BOXES = ['20' => '94', '44' => '95'];

    public function __construct(private SmallPayPensionableEarnings $smallPays) {}

    /**
     * @return array<int, array{
     *   contact_id: int, name: string, sin_last4: ?string, province: string,
     *   box14: int, box16: int, box16a: int, box17: int, box17a: int, box18: int, box22: int,
     *   box24: int, box26: int, box55: int, box56: int, other: array<int|string, int>
     * }>
     */
    public function slipsForYear(Company $company, int $year): array
    {
        $exempt = self::INDIAN_ACT_EXEMPT;

        $lineTotals = DB::table('pay_run_lines as prl')
            ->join('pay_runs as pr', 'pr.id', '=', 'prl.pay_run_id')
            ->leftJoin('employee_payroll_profiles as epp', 'epp.id', '=', 'prl.employee_payroll_profile_id')
            ->where('prl.company_id', $company->id)
            ->whereIn('pr.status', self::POSTED)
            ->whereYear('pr.pay_date', $year)
            ->groupBy('prl.contact_id', 'prl.province_of_employment')
            ->selectRaw("
                prl.contact_id AS contact_id,
                prl.province_of_employment AS province,
                COALESCE(SUM(CASE WHEN {$exempt} = 1 THEN 0 ELSE prl.gross_cents END), 0) AS box14,
                COALESCE(SUM(CASE WHEN {$exempt} = 1 THEN prl.gross_cents ELSE 0 END), 0) AS code71,
                COALESCE(SUM(COALESCE(prl.cpp_employee_override_cents, prl.cpp_employee_computed_cents)), 0) AS box16,
                COALESCE(SUM(COALESCE(prl.cpp2_employee_override_cents, prl.cpp2_employee_computed_cents)), 0) AS box16a,
                COALESCE(SUM(COALESCE(prl.qpp_employee_override_cents, prl.qpp_employee_computed_cents)), 0) AS box17,
                COALESCE(SUM(COALESCE(prl.qpp2_employee_override_cents, prl.qpp2_employee_computed_cents)), 0) AS box17a,
                COALESCE(SUM(COALESCE(prl.ei_employee_override_cents, prl.ei_employee_computed_cents)), 0) AS box18,
                COALESCE(SUM(COALESCE(prl.federal_tax_override_cents, prl.federal_tax_computed_cents)
                    + COALESCE(prl.provincial_tax_override_cents, prl.provincial_tax_computed_cents)
                    + COALESCE(prl.additional_tax_override_cents, prl.additional_tax_computed_cents)), 0) AS box22,
                COALESCE(SUM(prl.ei_insurable_cents), 0) AS box24,
                COALESCE(SUM(prl.cpp_pensionable_cents), 0) AS box26,
                COALESCE(SUM(COALESCE(prl.qpip_employee_override_cents, prl.qpip_employee_computed_cents)), 0) AS box55,
                COALESCE(SUM(prl.qpip_insurable_cents), 0) AS box56
            ")
            ->get();

        if ($lineTotals->isEmpty()) {
            return [];
        }

        $contactIds = $lineTotals->pluck('contact_id')->unique()->values()->all();
        $otherBoxes = $this->otherBoxes($company, $year, $contactIds);
        $adjustments = $this->incomeAdjustments($company, $year, $contactIds);
        $smallPays = $this->smallPays->forYear($company, $year);

        $contacts = DB::table('contacts')
            ->leftJoin('employee_payroll_profiles as epp', 'epp.contact_id', '=', 'contacts.id')
            ->where('contacts.company_id', $company->id)
            ->whereIn('contacts.id', $contactIds)
            ->get(['contacts.id', 'contacts.display_name', 'epp.sin_last4'])
            ->keyBy('id');

        $slips = [];

        foreach ($lineTotals as $row) {
            $contactId = (int) $row->contact_id;
            $province = (string) $row->province;
            $contact = $contacts->get($contactId);
            $other = $otherBoxes[$contactId][$province] ?? [];
            $adjustment = $adjustments[$contactId][$province] ?? ['taxable' => 0, 'exempt' => 0];

            // Indian Act exempt employment income (benefits included) is code
            // 71, never box 14.
            $code71 = (int) $row->code71 + $adjustment['exempt'];

            if ($code71 !== 0) {
                $other['71'] = ($other['71'] ?? 0) + $code71;
            }

            $slips[] = [
                'contact_id' => $contactId,
                'name' => (string) ($contact->display_name ?? ''),
                'sin_last4' => $contact->sin_last4 ?? null,
                'province' => $province,
                // Taxable benefits sit in gross_cents-excluded bases-only earnings; they
                // ARE employment income, so box 14 adds them back. Boxes 24/26 already
                // include them via the insurable/pensionable columns.
                'box14' => (int) $row->box14 + $adjustment['taxable'],
                'box16' => (int) $row->box16,
                'box16a' => (int) $row->box16a,
                'box17' => (int) $row->box17,
                'box17a' => (int) $row->box17a,
                'box18' => (int) $row->box18,
                'box22' => (int) $row->box22,
                'box24' => (int) $row->box24,
                'box26' => (int) $row->box26 + ($smallPays[$contactId][$province] ?? 0),
                'box55' => (int) $row->box55,
                'box56' => (int) $row->box56,
                'other' => $other,
            ];
        }

        usort($slips, fn ($a, $b) => [$a['name'], $a['contact_id'], $a['province']] <=> [$b['name'], $b['contact_id'], $b['province']]);

        return $this->withoutEmptySlips($slips);
    }

    /**
     * Leave out a slip with nothing on it (a pay run line with no pay) when the
     * employee has another slip that year. Their only slip stays.
     *
     * @param  array<int, array<string, mixed>>  $slips
     * @return array<int, array<string, mixed>>
     */
    private function withoutEmptySlips(array $slips): array
    {
        $hasAmount = fn (array $slip): bool => array_filter([
            ...array_filter($slip, fn (string $key): bool => str_starts_with($key, 'box'), ARRAY_FILTER_USE_KEY),
            ...array_values($slip['other']),
        ]) !== [];

        $kept = [];

        foreach (collect($slips)->groupBy('contact_id') as $own) {
            $filled = $own->filter($hasAmount);
            $kept = [...$kept, ...($filled->isNotEmpty() ? $filled : $own->take(1))];
        }

        return $kept;
    }

    /**
     * Year totals across all slips, for the T4 Summary. The employer's share:
     * box 27 (CPP, base and first additional), box 27A (CPP2), their sum as
     * employer_cpp, and employer_ei (box 19).
     *
     * @return array{slip_count: int, box14: int, box16: int, box16a: int, box17: int, box17a: int, box18: int, box22: int, box24: int, box26: int, box55: int, box56: int, employer_cpp: int, box27: int, box27a: int, employer_ei: int}
     */
    public function summary(Company $company, int $year): array
    {
        $slips = $this->slipsForYear($company, $year);
        $employer = $this->employerContributions($company, $year);

        return [
            'slip_count' => count($slips),
            'box14' => array_sum(array_column($slips, 'box14')),
            'box16' => array_sum(array_column($slips, 'box16')),
            'box16a' => array_sum(array_column($slips, 'box16a')),
            'box17' => array_sum(array_column($slips, 'box17')),
            'box17a' => array_sum(array_column($slips, 'box17a')),
            'box18' => array_sum(array_column($slips, 'box18')),
            'box22' => array_sum(array_column($slips, 'box22')),
            'box24' => array_sum(array_column($slips, 'box24')),
            'box26' => array_sum(array_column($slips, 'box26')),
            'box55' => array_sum(array_column($slips, 'box55')),
            'box56' => array_sum(array_column($slips, 'box56')),
            'employer_cpp' => $employer['employer_cpp'],
            'box27' => $employer['box27'],
            'box27a' => $employer['box27a'],
            'employer_ei' => $employer['employer_ei'],
        ];
    }

    /**
     * The employer's CPP and EI for the year from posted pay runs: box 27
     * (CPP, base and first additional), box 27A (CPP2) and their sum, which
     * the T4 Summary PDF prints, and box 19 (EI). The CRA XML reports boxes 27
     * and 27A apart.
     *
     * @return array{employer_cpp: int, box27: int, box27a: int, employer_ei: int}
     */
    public function employerContributions(Company $company, int $year): array
    {
        $employer = DB::table('pay_run_lines as prl')
            ->join('pay_runs as pr', 'pr.id', '=', 'prl.pay_run_id')
            ->where('prl.company_id', $company->id)
            ->whereIn('pr.status', self::POSTED)
            ->whereYear('pr.pay_date', $year)
            ->selectRaw('
                COALESCE(SUM(COALESCE(prl.cpp_employer_override_cents, prl.cpp_employer_computed_cents)), 0) AS er_cpp,
                COALESCE(SUM(COALESCE(prl.cpp2_employer_override_cents, prl.cpp2_employer_computed_cents)), 0) AS er_cpp2,
                COALESCE(SUM(COALESCE(prl.ei_employer_override_cents, prl.ei_employer_computed_cents)), 0) AS er_ei
            ')
            ->first();

        $cpp = (int) ($employer->er_cpp ?? 0);
        $cpp2 = (int) ($employer->er_cpp2 ?? 0);

        return [
            'employer_cpp' => $cpp + $cpp2,
            'box27' => $cpp,
            'box27a' => $cpp2,
            'employer_ei' => (int) ($employer->er_ei ?? 0),
        ];
    }

    /**
     * "Other information" box totals per slip, from earning/deduction rows
     * tagged with a t4_box (RPP, union dues, charitable, taxable benefits, etc.).
     *
     * @param  array<int, int>  $contactIds
     * @return array<int, array<string, array<int|string, int>>> Keyed by contact, province, then box code (numeric codes such as "40" become int keys)
     */
    private function otherBoxes(Company $company, int $year, array $contactIds): array
    {
        $rows = collect();

        foreach (['pay_run_line_earnings', 'pay_run_line_deductions', 'pay_run_line_contributions'] as $table) {
            $rows = $rows->merge(
                DB::table($table.' as x')
                    ->join('pay_run_lines as prl', 'prl.id', '=', 'x.pay_run_line_id')
                    ->join('pay_runs as pr', 'pr.id', '=', 'prl.pay_run_id')
                    ->leftJoin('employee_payroll_profiles as epp', 'epp.id', '=', 'prl.employee_payroll_profile_id')
                    ->where('x.company_id', $company->id)
                    ->whereIn('pr.status', self::POSTED)
                    ->whereYear('pr.pay_date', $year)
                    ->whereNotNull('x.t4_box')
                    ->where('x.t4_box', '!=', '14') // box 14 is the headline employment income
                    ->whereIn('prl.contact_id', $contactIds)
                    ->groupBy('prl.contact_id', 'prl.province_of_employment', 'x.t4_box', 'prl.indian_act_exempt', 'epp.indian_act_exempt')
                    ->selectRaw('prl.contact_id AS contact_id, prl.province_of_employment AS province, x.t4_box AS t4_box, prl.indian_act_exempt AS line_exempt, epp.indian_act_exempt AS profile_exempt, COALESCE(SUM(x.amount_cents), 0) AS amount')
                    ->get()
            );
        }

        $result = [];

        foreach ($rows as $row) {
            $exempt = (bool) ($row->line_exempt ?? $row->profile_exempt ?? false);
            // RPP contributions and union dues on Indian Act exempt income are
            // codes 94 and 95, not boxes 20 and 44 (RC4120).
            $box = $exempt ? (self::INDIAN_ACT_EXEMPT_BOXES[$row->t4_box] ?? $row->t4_box) : $row->t4_box;

            $contactId = (int) $row->contact_id;
            $province = (string) $row->province;

            $result[$contactId][$province][$box] = ($result[$contactId][$province][$box] ?? 0) + (int) $row->amount;
        }

        return $result;
    }

    /**
     * What employment income adds to or takes from gross pay, per slip, split by
     * whether the line is Indian Act exempt ({@see incomeAdjustmentSql()}).
     *
     * @param  array<int, int>  $contactIds
     * @return array<int, array<string, array{taxable: int, exempt: int}>>
     */
    private function incomeAdjustments(Company $company, int $year, array $contactIds): array
    {
        $exempt = self::INDIAN_ACT_EXEMPT;
        $amount = self::incomeAdjustmentSql('taxable_federal');
        $result = [];

        $rows = DB::table('pay_run_line_earnings as e')
            ->join('pay_run_lines as prl', 'prl.id', '=', 'e.pay_run_line_id')
            ->join('pay_runs as pr', 'pr.id', '=', 'prl.pay_run_id')
            ->leftJoin('employee_payroll_profiles as epp', 'epp.id', '=', 'prl.employee_payroll_profile_id')
            ->where('e.company_id', $company->id)
            ->whereIn('pr.status', self::POSTED)
            ->whereYear('pr.pay_date', $year)
            ->whereIn('prl.contact_id', $contactIds)
            ->groupBy('prl.contact_id', 'prl.province_of_employment')
            ->selectRaw("
                prl.contact_id AS contact_id,
                prl.province_of_employment AS province,
                COALESCE(SUM(CASE WHEN {$exempt} = 1 THEN 0 ELSE {$amount} END), 0) AS taxable,
                COALESCE(SUM(CASE WHEN {$exempt} = 1 THEN {$amount} ELSE 0 END), 0) AS exempt
            ")
            ->get();

        foreach ($rows as $row) {
            $result[(int) $row->contact_id][(string) $row->province] = ['taxable' => (int) $row->taxable, 'exempt' => (int) $row->exempt];
        }

        return $result;
    }

    /**
     * SQL for what one earning row (e) changes between gross_cents and employment
     * income under $flag (taxable_federal for T4 box 14, taxable_provincial for
     * RL-1 box A):
     *  - a taxable benefit given in kind (bases-only) isn't in gross, so it adds;
     *  - cash pay whose box is off is in gross but isn't income there, so it comes out;
     *  - net-pay-only amounts (reimbursements) are in neither.
     * Rows calculated before the two flags were stored fall back to is_taxable.
     *
     * @param  'taxable_federal'|'taxable_provincial'  $flag
     */
    public static function incomeAdjustmentSql(string $flag): string
    {
        $taxable = "COALESCE(e.{$flag}, e.is_taxable) = 1";

        return "(CASE
            WHEN e.add_to_bases_only = 1 THEN (CASE WHEN {$taxable} THEN e.amount_cents ELSE 0 END)
            WHEN e.add_to_net_pay_only = 1 OR {$taxable} THEN 0
            ELSE -e.amount_cents
        END)";
    }
}
