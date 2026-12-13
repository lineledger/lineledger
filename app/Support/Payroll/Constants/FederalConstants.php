<?php

namespace App\Support\Payroll\Constants;

/**
 * Federal CPP / CPP2 / EI and income-tax constants from CRA's T4127 "Payroll
 * Deductions Formulas", keyed by the effective date of the table (CRA revises
 * Jan 1 and, when needed, Jul 1). All money is integer cents; rates are decimal
 * strings applied with bcmath.
 *
 * IMPORTANT — these figures must be verified against the official T4127 edition
 * for the effective date before production payroll. Adding a new period is a
 * data-only change: append one entry keyed by its effective date.
 *
 * A table covers pay dates until the next one and never past December 31 of its
 * own year ({@see PayrollTableCoverage}), so payroll is refused from January 1
 * until that year's table is appended.
 *
 * Tax brackets are stored as [up_to_cents (null = top bracket), rate] or, from
 * 2027, [up_to_cents, rate, k_cents]. Without k_cents the CRA constant "K"
 * (bracket adjustment) is derived in code from the bracket edges. With it, the
 * engine uses K as T4127 Table 8.1 prints it, rounded to whole dollars, so the
 * tax matches CRA's formulas and PDOC to the cent; payroll:verify-constants
 * checks each published K lies within $1 of the derived one.
 */
final class FederalConstants
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private const PERIODS = [
        // T4127 120th edition, effective Jan 1 2025.
        '2025-01-01' => [
            'cpp' => [
                'rate' => '0.0595',          // employee = employer (base 4.95% + first-additional 1.00%)
                'base_rate' => '0.0495',     // base portion that yields the income-tax credit
                'first_additional_rate' => '0.0100', // enhanced portion, deductible from income
                'basic_exemption_cents' => 350000,   // $3,500
                'max_pensionable_cents' => 7130000,  // YMPE $71,300
                'max_contribution_cents' => 403410,  // (71,300 − 3,500) × 5.95% = $4,034.10
            ],
            'cpp2' => [
                'rate' => '0.04',
                'lower_cents' => 7130000,    // YMPE $71,300
                'upper_cents' => 8120000,    // YAMPE $81,200
                'max_contribution_cents' => 39600, // (81,200 − 71,300) × 4% = $396.00
            ],
            'ei' => [
                'rate' => '0.0164',
                'max_insurable_cents' => 6570000, // $65,700
                'max_premium_cents' => 107748,    // $1,077.48
                'employer_factor' => '1.4',
            ],
            'tax' => [
                'brackets' => [
                    [5737500, '0.15'],   // up to $57,375
                    [11475000, '0.205'], // up to $114,750
                    [17788200, '0.26'],  // up to $177,882
                    [25341400, '0.29'],  // up to $253,414
                    [null, '0.33'],      // remainder
                ],
                'lowest_rate' => '0.15',
                'bpa_max_cents' => 1612900, // $16,129
                'bpa_min_cents' => 1453800, // $14,538
                'bpa_phaseout_low_cents' => 17788200,  // $177,882 (bottom of 29% bracket)
                'bpa_phaseout_high_cents' => 25341400, // $253,414 (bottom of 33% bracket)
                'canada_employment_max_cents' => 147100, // CEA $1,471
            ],
        ],
        // T4127 121st edition, effective Jul 1 2025: lowest federal rate cut
        // 15% → 14% (full-year 2025 blends to 14.5% on the T1 return; source
        // deductions use 14% from the first July payroll). CPP/CPP2/EI and the
        // BPA dollar amounts are unchanged mid-year — only the rate moves.
        '2025-07-01' => [
            'cpp' => [
                'rate' => '0.0595',
                'base_rate' => '0.0495',
                'first_additional_rate' => '0.0100',
                'basic_exemption_cents' => 350000,
                'max_pensionable_cents' => 7130000,
                'max_contribution_cents' => 403410,
            ],
            'cpp2' => [
                'rate' => '0.04',
                'lower_cents' => 7130000,
                'upper_cents' => 8120000,
                'max_contribution_cents' => 39600,
            ],
            'ei' => [
                'rate' => '0.0164',
                'max_insurable_cents' => 6570000,
                'max_premium_cents' => 107748,
                'employer_factor' => '1.4',
            ],
            'tax' => [
                'brackets' => [
                    [5737500, '0.14'],   // up to $57,375 — rate cut to 14%
                    [11475000, '0.205'], // up to $114,750
                    [17788200, '0.26'],  // up to $177,882
                    [25341400, '0.29'],  // up to $253,414
                    [null, '0.33'],      // remainder
                ],
                'lowest_rate' => '0.14', // credits (K1/K2/K4) follow the lowest rate
                'bpa_max_cents' => 1612900, // $16,129
                'bpa_min_cents' => 1453800, // $14,538
                'bpa_phaseout_low_cents' => 17788200,  // $177,882
                'bpa_phaseout_high_cents' => 25341400, // $253,414
                'canada_employment_max_cents' => 147100, // CEA $1,471
            ],
        ],
        // T4127 122nd edition, effective Jan 1 2026: brackets/BPA/CEA indexed by
        // 2.0%; lowest rate 14% (full year). CPP YMPE → $74,600, YAMPE → $85,000;
        // EI MIE → $68,900 at 1.63%.
        '2026-01-01' => [
            'cpp' => [
                'rate' => '0.0595',
                'base_rate' => '0.0495',
                'first_additional_rate' => '0.0100',
                'basic_exemption_cents' => 350000,   // $3,500 (unchanged)
                'max_pensionable_cents' => 7460000,  // YMPE $74,600
                'max_contribution_cents' => 423045,  // (74,600 − 3,500) × 5.95% = $4,230.45
            ],
            'cpp2' => [
                'rate' => '0.04',
                'lower_cents' => 7460000,    // YMPE $74,600
                'upper_cents' => 8500000,    // YAMPE $85,000
                'max_contribution_cents' => 41600, // (85,000 − 74,600) × 4% = $416.00
            ],
            'ei' => [
                'rate' => '0.0163',
                'max_insurable_cents' => 6890000, // $68,900
                'max_premium_cents' => 112307,    // $1,123.07
                'employer_factor' => '1.4',
            ],
            'tax' => [
                'brackets' => [
                    [5852300, '0.14'],   // up to $58,523
                    [11704500, '0.205'], // up to $117,045
                    [18144000, '0.26'],  // up to $181,440
                    [25848200, '0.29'],  // up to $258,482
                    [null, '0.33'],      // remainder
                ],
                'lowest_rate' => '0.14',
                'bpa_max_cents' => 1645200, // $16,452
                'bpa_min_cents' => 1482900, // $14,829
                'bpa_phaseout_low_cents' => 18144000,  // $181,440 (bottom of 29% bracket)
                'bpa_phaseout_high_cents' => 25848200, // $258,482 (bottom of 33% bracket)
                'canada_employment_max_cents' => 150100, // CEA $1,501
            ],
        ],
        // T4127 123rd edition, effective Jul 1 2026: no federal income-tax, CPP or
        // EI change (the mid-year changes were provincial — BC/NL/PE). Duplicated
        // from 2026-01-01 for explicit per-period coverage.
        '2026-07-01' => [
            'cpp' => [
                'rate' => '0.0595',
                'base_rate' => '0.0495',
                'first_additional_rate' => '0.0100',
                'basic_exemption_cents' => 350000,
                'max_pensionable_cents' => 7460000,
                'max_contribution_cents' => 423045,
            ],
            'cpp2' => [
                'rate' => '0.04',
                'lower_cents' => 7460000,
                'upper_cents' => 8500000,
                'max_contribution_cents' => 41600,
            ],
            'ei' => [
                'rate' => '0.0163',
                'max_insurable_cents' => 6890000,
                'max_premium_cents' => 112307,
                'employer_factor' => '1.4',
            ],
            'tax' => [
                'brackets' => [
                    [5852300, '0.14'],   // up to $58,523
                    [11704500, '0.205'], // up to $117,045
                    [18144000, '0.26'],  // up to $181,440
                    [25848200, '0.29'],  // up to $258,482
                    [null, '0.33'],      // remainder
                ],
                'lowest_rate' => '0.14',
                'bpa_max_cents' => 1645200, // $16,452
                'bpa_min_cents' => 1482900, // $14,829
                'bpa_phaseout_low_cents' => 18144000,  // $181,440
                'bpa_phaseout_high_cents' => 25848200, // $258,482
                'canada_employment_max_cents' => 150100, // CEA $1,501
            ],
        ],
        // T4127 124th edition, effective Jan 1 2027: base CPP rate cut 4.95% → 4.75%
        // (total 5.95% → 5.75%; the 1% first-additional and 4% CPP2 rates are
        // unchanged), YMPE $76,700 / YAMPE $87,400; EI $70,800 at 1.64%; brackets,
        // BPA and CEA indexed by 2.6% (Tables 8.1–8.3, 8.7 and the BPAF formula).
        '2027-01-01' => [
            'cpp' => [
                'rate' => '0.0575',          // base 4.75% + first-additional 1.00%
                'base_rate' => '0.0475',
                'first_additional_rate' => '0.0100',
                'basic_exemption_cents' => 350000,   // $3,500 (unchanged)
                'max_pensionable_cents' => 7670000,  // YMPE $76,700
                'max_contribution_cents' => 420900,  // (76,700 − 3,500) × 5.75% = $4,209.00
            ],
            'cpp2' => [
                'rate' => '0.04',
                'lower_cents' => 7670000,    // YMPE $76,700
                'upper_cents' => 8740000,    // YAMPE $87,400
                'max_contribution_cents' => 42800, // (87,400 − 76,700) × 4% = $428.00
            ],
            'ei' => [
                'rate' => '0.0164',
                'max_insurable_cents' => 7080000, // $70,800
                'max_premium_cents' => 116112,    // $1,161.12
                'employer_factor' => '1.4',
            ],
            'tax' => [
                'brackets' => [
                    [6004400, '0.14', 0],             // up to $60,044
                    [12008800, '0.205', 390300],      // up to $120,088
                    [18615700, '0.26', 1050800],      // up to $186,157
                    [26520300, '0.29', 1609200],      // up to $265,203
                    [null, '0.33', 2670100],          // remainder
                ],
                'lowest_rate' => '0.14',
                'bpa_max_cents' => 1687900, // $16,879
                'bpa_min_cents' => 1521400, // $15,214
                'bpa_phaseout_low_cents' => 18615700,  // $186,157 (bottom of 29% bracket)
                'bpa_phaseout_high_cents' => 26520300, // $265,203 (bottom of 33% bracket)
                'canada_employment_max_cents' => 154000, // CEA $1,540
            ],
        ],
    ];

    /**
     * The federal constants effective on the given date, or null if no table
     * covers it: before the first table, or in a year whose table isn't loaded.
     *
     * @return array<string, mixed>|null
     */
    public static function for(string $payDate): ?array
    {
        return PayrollTableCoverage::select(self::PERIODS, $payDate);
    }

    /**
     * The last pay date the loaded federal tables cover (Y-m-d).
     */
    public static function coveredThrough(): ?string
    {
        return PayrollTableCoverage::coveredThrough(self::PERIODS);
    }

    /**
     * The federal basic personal amount (maximum BPAF) of every table effective
     * on or before the given date: the current one and each earlier one. A TD1
     * total claim equal to one of them claims the basic amount only (claim
     * code 1), from whichever year's form it came. See
     * {@see PayrollConstantSet::isFederalBasicClaim()}.
     *
     * @return list<int>
     */
    public static function basicPersonalAmountsOnOrBefore(string $date): array
    {
        $amounts = [];

        foreach (self::PERIODS as $effective => $values) {
            if ($effective <= $date) {
                $amounts[] = (int) $values['tax']['bpa_max_cents'];
            }
        }

        return array_values(array_unique($amounts));
    }

    /**
     * @return array<int, string> Effective dates of every loaded table.
     */
    public static function loadedPeriods(): array
    {
        return array_keys(self::PERIODS);
    }
}
