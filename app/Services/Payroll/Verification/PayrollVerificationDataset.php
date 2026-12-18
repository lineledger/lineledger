<?php

namespace App\Services\Payroll\Verification;

use App\Enums\PayFrequency;
use App\Services\Payroll\Data\YtdTotals;
use App\Services\Proof\ProofScenario;
use App\Support\Money;

/**
 * The curated reference matrix the payroll engine is verified against — the
 * payroll analog of the accounting {@see ProofScenario}s.
 *
 * Structure:
 *  - A full 12-province × 4-frequency grid at a representative mid income. CPP
 *    and EI are exact (their formulas are simple and unambiguous, so they double
 *    as PDOC references); income tax is left null ('awaiting') — a complete
 *    PDOC to-do list. Paste each CRA Payroll Deductions Online Calculator figure
 *    to lock it.
 *  - A Quebec 4-frequency grid: QPP/Quebec-EI/QPIP exact, Quebec income tax
 *    awaiting Revenu Québec WebRAS (the Quebec PDOC analog).
 *  - Income-tax anchors: a few cases whose income tax is hand-derived from the
 *    T4127 formula (source 'formula').
 *  - Edge cases: the annual CPP/CPP2/EI maximums.
 *
 * Federal basic personal amount (2025) = $16,129. Provincial claims use each
 * province's basic personal amount. The 2026 and 2027 cases further down use
 * those years' amounts and tables.
 */
class PayrollVerificationDataset
{
    private const FED_BPA = 1612900;

    /** Quebec 2025 source-deductions personal amount (TP-1015.3), cents. */
    private const QUEBEC_BPA = 1857100;

    /** Province → 2025 basic personal amount (cents). Quebec uses {@see QUEBEC_BPA}. */
    private const PROVINCE_BPA = [
        'AB' => 2232300, 'BC' => 1293200, 'MB' => 1596900, 'SK' => 1899100,
        'NB' => 1339600, 'NL' => 1106700, 'NS' => 848100, 'ON' => 1274700,
        'PE' => 1425000, 'NT' => 1784200, 'NU' => 1927400, 'YT' => 1612900,
    ];

    private const PROVINCE_NAMES = [
        'AB' => 'Alberta', 'BC' => 'British Columbia', 'MB' => 'Manitoba', 'SK' => 'Saskatchewan',
        'NB' => 'New Brunswick', 'NL' => 'Newfoundland and Labrador', 'NS' => 'Nova Scotia', 'ON' => 'Ontario',
        'PE' => 'Prince Edward Island', 'NT' => 'Northwest Territories', 'NU' => 'Nunavut', 'YT' => 'Yukon',
    ];

    /**
     * Per-frequency grid point: the representative per-period gross plus the
     * exact employee CPP and EI it produces (province-independent; income ≈ $60–65k/yr).
     * The CPP/QPP comments subtract the per-period basic exemption as T4127
     * Chapter 1 has it: $3,500 / P with the third decimal dropped, so 6730
     * (weekly), 13461 (biweekly), 14583 (semi-monthly) and 29166 (monthly) cents.
     *
     * @var array<string, array{gross: int, cpp: int, ei: int}>
     */
    private const GRID = [
        'weekly' => ['gross' => 125000, 'cpp' => 7037, 'ei' => 2050],       // (125000 − 6730) × 5.95%
        'biweekly' => ['gross' => 250000, 'cpp' => 14074, 'ei' => 4100],    // (250000 − 13461) × 5.95%
        'semi_monthly' => ['gross' => 250000, 'cpp' => 14007, 'ei' => 4100], // (250000 − 14583) × 5.95%
        'monthly' => ['gross' => 500000, 'cpp' => 28015, 'ei' => 8200],     // (500000 − 29166) × 5.95%
    ];

    /**
     * Quebec per-frequency grid point: the representative per-period gross plus the
     * exact employee QPP (6.40%), Quebec EI (1.31%) and QPIP (0.494%). Quebec
     * income tax is left awaiting (Revenu Québec WebRAS) — see {@see quebecGrid()}.
     *
     * @var array<string, array{gross: int, qpp: int, ei: int, qpip: int}>
     */
    private const QUEBEC_GRID = [
        'weekly' => ['gross' => 125000, 'qpp' => 7569, 'ei' => 1638, 'qpip' => 618],        // (125000 − 6730) × 6.40%
        'biweekly' => ['gross' => 250000, 'qpp' => 15138, 'ei' => 3275, 'qpip' => 1235],    // (250000 − 13461) × 6.40%
        'semi_monthly' => ['gross' => 250000, 'qpp' => 15067, 'ei' => 3275, 'qpip' => 1235], // (250000 − 14583) × 6.40%
        'monthly' => ['gross' => 500000, 'qpp' => 30133, 'ei' => 6550, 'qpip' => 2470],     // (500000 − 29166) × 6.40%
    ];

    // ── 2026 (T4127 122nd/123rd editions) ────────────────────────────────────
    // The 2026 mirror of the constants above, so the 2026-07-01 tables are
    // exercised (every 2026 case sets payDate '2026-07-15'). CPP is unchanged
    // (5.95% on YMPE $74,600, $3,500 exemption); EI drops 1.64% → 1.63%; QPP is
    // 6.30%, Quebec EI 1.30%, QPIP employee 0.430%. Provincial BPAs are the 2026
    // amounts (NL and PE are the prorated Jul–Dec figures).

    /** Federal basic personal amount (2026), cents — max BPAF $16,452. */
    private const FED_BPA_2026 = 1645200;

    /** Quebec 2026 source-deductions personal amount (TP-1015.3), cents. */
    private const QUEBEC_BPA_2026 = 1895200;

    /** Province → 2026 basic personal amount (cents); NL/PE are prorated Jul–Dec. */
    private const PROVINCE_BPA_2026 = [
        'AB' => 2276900, 'BC' => 1321600, 'MB' => 1578000, 'SK' => 2038100,
        'NB' => 1366400, 'NL' => 1500000, 'NS' => 1193200, 'ON' => 1298900,
        'PE' => 1500000, 'NT' => 1819800, 'NU' => 1965900, 'YT' => 1645200,
    ];

    /**
     * 2026 per-frequency grid point: gross plus exact employee CPP (5.95%) and EI
     * (1.63%). Province-independent (CPP/EI don't depend on the TD1 claim).
     *
     * @var array<string, array{gross: int, cpp: int, ei: int}>
     */
    private const GRID_2026 = [
        'weekly' => ['gross' => 125000, 'cpp' => 7037, 'ei' => 2038],       // (125000 − 6730) × 5.95%; 125000 × 1.63%
        'biweekly' => ['gross' => 250000, 'cpp' => 14074, 'ei' => 4075],    // (250000 − 13461) × 5.95%
        'semi_monthly' => ['gross' => 250000, 'cpp' => 14007, 'ei' => 4075], // (250000 − 14583) × 5.95%
        'monthly' => ['gross' => 500000, 'cpp' => 28015, 'ei' => 8150],     // (500000 − 29166) × 5.95%
    ];

    /**
     * 2026 Quebec per-frequency grid point: gross plus exact QPP (6.30%), Quebec EI
     * (1.30%) and QPIP employee (0.430%).
     *
     * @var array<string, array{gross: int, qpp: int, ei: int, qpip: int}>
     */
    private const QUEBEC_GRID_2026 = [
        'weekly' => ['gross' => 125000, 'qpp' => 7451, 'ei' => 1625, 'qpip' => 538],        // (125000 − 6730) × 6.30%
        'biweekly' => ['gross' => 250000, 'qpp' => 14902, 'ei' => 3250, 'qpip' => 1075],    // (250000 − 13461) × 6.30%
        'semi_monthly' => ['gross' => 250000, 'qpp' => 14831, 'ei' => 3250, 'qpip' => 1075], // (250000 − 14583) × 6.30%
        'monthly' => ['gross' => 500000, 'qpp' => 29663, 'ei' => 6500, 'qpip' => 2150],     // (500000 − 29166) × 6.30%
    ];

    // ── 2027 (T4127 124th edition; Revenu Québec TP-1015 2027-01) ───────────
    // Every 2027 case sets payDate '2027-01-15'. Base CPP drops 4.95% → 4.75%
    // (5.75% in all, YMPE $76,700); EI 1.64% on $70,800; QPP stays 6.30%, Quebec
    // EI 1.29%, QPIP employee 0.430%. The 2027 tables carry the published bracket
    // constants (K/KP), so the formula anchors below follow T4127 to the cent.

    /** Federal basic personal amount (2027), cents — max BPAF $16,879. */
    private const FED_BPA_2027 = 1687900;

    /** Quebec 2027 basic personal amount (TP-1015.3-V line 10), cents. */
    private const QUEBEC_BPA_2027 = 1954900;

    /** Province → 2027 basic personal amount (cents), T4127 Table 8.2. */
    private const PROVINCE_BPA_2027 = [
        'AB' => 2322500, 'BC' => 1321600, 'MB' => 1578000, 'SK' => 2141100,
        'NB' => 1401900, 'NL' => 1549500, 'NS' => 1235000, 'ON' => 1326100,
        'PE' => 1500000, 'NT' => 1867200, 'NU' => 2017000, 'YT' => 1687900,
    ];

    /**
     * 2027 per-frequency grid point: gross plus exact employee CPP (5.75%) and EI
     * (1.64%). Province-independent (CPP/EI don't depend on the TD1 claim).
     *
     * @var array<string, array{gross: int, cpp: int, ei: int}>
     */
    private const GRID_2027 = [
        'weekly' => ['gross' => 130000, 'cpp' => 7088, 'ei' => 2132],       // (130000 − 6730) × 5.75%; 130000 × 1.64%
        'biweekly' => ['gross' => 250000, 'cpp' => 13601, 'ei' => 4100],    // (250000 − 13461) × 5.75%
        'semi_monthly' => ['gross' => 250000, 'cpp' => 13536, 'ei' => 4100], // (250000 − 14583) × 5.75%
        'monthly' => ['gross' => 500000, 'cpp' => 27073, 'ei' => 8200],     // (500000 − 29166) × 5.75%
    ];

    /**
     * 2027 Quebec per-frequency grid point: gross plus exact QPP (6.30%), Quebec EI
     * (1.29%) and QPIP employee (0.430%).
     *
     * @var array<string, array{gross: int, qpp: int, ei: int, qpip: int}>
     */
    private const QUEBEC_GRID_2027 = [
        'weekly' => ['gross' => 125000, 'qpp' => 7451, 'ei' => 1613, 'qpip' => 538],        // (125000 − 6730) × 6.30%; 125000 × 1.29%
        'biweekly' => ['gross' => 250000, 'qpp' => 14902, 'ei' => 3225, 'qpip' => 1075],    // (250000 − 13461) × 6.30%
        'semi_monthly' => ['gross' => 250000, 'qpp' => 14831, 'ei' => 3225, 'qpip' => 1075], // (250000 − 14583) × 6.30%
        'monthly' => ['gross' => 500000, 'qpp' => 29663, 'ei' => 6450, 'qpip' => 2150],     // (500000 − 29166) × 6.30%
    ];

    /**
     * @return list<PayrollCheck>
     */
    public static function checks(): array
    {
        return [
            ...self::grid(),
            ...self::quebecGrid(),
            ...self::taxAnchors(),
            ...self::edgeCases(),
            ...self::grid2026(),
            ...self::quebecGrid2026(),
            ...self::taxAnchors2026(),
            ...self::td1Claims2026(),
            ...self::grid2027(),
            ...self::quebecGrid2027(),
            ...self::taxAnchors2027(),
            ...self::edgeCases2027(),
            ...self::quebecWorkedExamples2027(),
        ];
    }

    /**
     * 2026 TD1 claim anchors: the basic claim, claim code 0 and a partial claim
     * for the same Ontario biweekly $1,500 pay. Income tax is hand-derived from
     * the T4127 122nd edition Option 1 formulas (Chapter 2: TC is "the total
     * claim amount on Form TD1"; Tables 8.9 and 8.18: claim code 0 → TC/TCP
     * 0.00). Every step is worked in tests/Unit/Payroll/Td1TotalClaimTest.php:
     * A = $38,645.00, K2 = $335.01, K4 = $210.14, K2P = $120.84, Ontario Health
     * Premium $450, no surtax and no factor S. The Jul 2026 federal and Ontario
     * tables are unchanged from Jan 2026.
     *
     * @return list<PayrollCheck>
     */
    private static function td1Claims2026(): array
    {
        $case = fn (string $id, string $label, int $federalClaim, int $provincialClaim, int $federalTax, int $provincialTax, string $notes) => new PayrollCheck(
            id: $id,
            label: $label,
            province: 'ON',
            frequency: PayFrequency::Biweekly,
            grossPerPeriodCents: 150000,
            federalClaimCents: $federalClaim,
            provincialClaimCents: $provincialClaim,
            ytd: YtdTotals::none(),
            expectedCppEmployeeCents: 8124,      // (150000 − 13461) × 5.95%
            expectedCpp2EmployeeCents: 0,
            expectedEiEmployeeCents: 2445,       // 150000 × 1.63%
            expectedFederalTaxCents: $federalTax,
            expectedProvincialTaxCents: $provincialTax,
            source: 'formula',
            payDate: '2026-07-15',
            notes: $notes,
        );

        return [
            $case(
                'on-biweekly-1500-tax-2026',
                'Ontario · biweekly · $1,500 gross (2026 basic TD1 claims)',
                self::FED_BPA_2026,
                self::PROVINCE_BPA_2026['ON'],
                9853,   // T3 = $2,561.87 → $98.53 a pay
                6249,   // T2 = $1,174.78 + $450 OHP → $62.49 a pay
                'Claim code 1: K1 = 0.14 × $16,452 = $2,303.28; K1P = 0.0505 × $12,989 = $655.94.',
            ),
            $case(
                'on-biweekly-1500-claim-code-0-2026',
                'Ontario · biweekly · $1,500 gross (2026 TD1 claims of $0, second job)',
                0,
                0,
                18712,  // T3 = $4,865.15 → $187.12 a pay
                8772,   // T2 = $1,830.73 + $450 OHP → $87.72 a pay
                'Claim code 0 on both TD1s: K1 = K1P = 0 (T4127 Tables 8.9 and 8.18).',
            ),
            $case(
                'on-biweekly-1500-partial-claim-2026',
                'Ontario · biweekly · $1,500 gross (2026 partial federal TD1 claim of $8,000)',
                800000,
                self::PROVINCE_BPA_2026['ON'],
                14404,  // T3 = $3,745.15 → $144.04 a pay
                6249,
                'A newcomer\'s prorated federal claim: TC = $8,000, so K1 = 0.14 × $8,000 = $1,120.00.',
            ),
        ];
    }

    /**
     * The Quebec frequency grid: QPP/Quebec-EI/QPIP verified to the cent (their
     * formulas are unambiguous), Quebec income tax awaiting WebRAS confirmation.
     *
     * @return list<PayrollCheck>
     */
    private static function quebecGrid(): array
    {
        $checks = [];

        foreach (self::QUEBEC_GRID as $frequencyValue => $point) {
            $frequency = PayFrequency::from($frequencyValue);
            $gross = Money::fromCents($point['gross'])->format();

            $checks[] = new PayrollCheck(
                id: 'qc-'.$frequencyValue,
                label: 'Quebec · '.$frequency->label().' · '.$gross.' gross',
                province: 'QC',
                frequency: $frequency,
                grossPerPeriodCents: $point['gross'],
                federalClaimCents: self::FED_BPA,
                provincialClaimCents: self::QUEBEC_BPA,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 0,        // Quebec has no CPP
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: $point['ei'],
                expectedFederalTaxCents: null,      // abated federal — awaiting WebRAS
                expectedProvincialTaxCents: 0,      // Quebec tax is its own component
                source: 'formula',
                expectedQppEmployeeCents: $point['qpp'],
                expectedQpipEmployeeCents: $point['qpip'],
                expectedQuebecTaxCents: null,       // awaiting Revenu Québec WebRAS
            );
        }

        return $checks;
    }

    /**
     * The full province × frequency grid: CPP/EI verified, income tax awaiting.
     *
     * @return list<PayrollCheck>
     */
    private static function grid(): array
    {
        $checks = [];

        foreach (self::PROVINCE_BPA as $province => $bpa) {
            foreach (self::GRID as $frequencyValue => $point) {
                $frequency = PayFrequency::from($frequencyValue);
                $gross = Money::fromCents($point['gross'])->format();

                $checks[] = new PayrollCheck(
                    id: mb_strtolower($province).'-'.$frequencyValue,
                    label: self::PROVINCE_NAMES[$province].' · '.$frequency->label().' · '.$gross.' gross',
                    province: $province,
                    frequency: $frequency,
                    grossPerPeriodCents: $point['gross'],
                    federalClaimCents: self::FED_BPA,
                    provincialClaimCents: $bpa,
                    ytd: YtdTotals::none(),
                    expectedCppEmployeeCents: $point['cpp'],
                    expectedCpp2EmployeeCents: 0,
                    expectedEiEmployeeCents: $point['ei'],
                    expectedFederalTaxCents: null,   // awaiting CRA PDOC reference
                    expectedProvincialTaxCents: null,
                    source: 'awaiting',
                );
            }
        }

        return $checks;
    }

    /**
     * Cases whose income tax is hand-derived from the T4127 formula.
     *
     * @return list<PayrollCheck>
     */
    private static function taxAnchors(): array
    {
        return [
            new PayrollCheck(
                id: 'ab-biweekly-2000-tax',
                label: 'Alberta · biweekly · $2,000 gross (income tax anchor)',
                province: 'AB',
                frequency: PayFrequency::Biweekly,
                grossPerPeriodCents: 200000,
                federalClaimCents: self::FED_BPA,
                provincialClaimCents: 2232300,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 11099,      // (200000 − 13461) × 5.95%
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 3280,        // 200000 × 1.64%
                expectedFederalTaxCents: 17689,       // formula (T4127 Option 1)
                expectedProvincialTaxCents: 9976,     // formula
                source: 'formula',
            ),
            new PayrollCheck(
                id: 'on-biweekly-2000-tax',
                label: 'Ontario · biweekly · $2,000 gross (income tax anchor, incl. health premium)',
                province: 'ON',
                frequency: PayFrequency::Biweekly,
                grossPerPeriodCents: 200000,
                federalClaimCents: self::FED_BPA,
                provincialClaimCents: 1274700,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 11099,
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 3280,
                expectedFederalTaxCents: 17689,
                expectedProvincialTaxCents: 9206,     // formula (Ontario tax + OHP)
                source: 'formula',
            ),
            new PayrollCheck(
                id: 'ab-lowincome-zero-tax',
                label: 'Alberta · weekly · $200 gross (below both BPAs → no tax)',
                province: 'AB',
                frequency: PayFrequency::Weekly,
                grossPerPeriodCents: 20000,
                federalClaimCents: self::FED_BPA,
                provincialClaimCents: 2232300,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 790,        // (20000 − 6730) × 5.95%
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 328,         // 20000 × 1.64%
                expectedFederalTaxCents: 0,           // annual ≈ $10.4k < $16,129 BPA
                expectedProvincialTaxCents: 0,        // annual ≈ $10.4k < $22,323 BPA
                source: 'formula',
            ),
        ];
    }

    /**
     * The annual CPP / CPP2 / EI maximum edge cases.
     *
     * @return list<PayrollCheck>
     */
    private static function edgeCases(): array
    {
        return [
            new PayrollCheck(
                id: 'cpp-cpp2-annual-maximums',
                label: 'CPP and CPP2 both stop once their annual maximums are reached',
                province: 'AB',
                frequency: PayFrequency::Biweekly,
                grossPerPeriodCents: 200000,
                federalClaimCents: self::FED_BPA,
                provincialClaimCents: 2232300,
                // YTD pensionable at YAMPE with both base CPP and CPP2 already maxed.
                ytd: new YtdTotals(pensionableCents: 8120000, cppEmployeeCents: 403410, cpp2EmployeeCents: 39600),
                expectedCppEmployeeCents: 0,          // 2025 max $4,034.10
                expectedCpp2EmployeeCents: 0,         // 2025 CPP2 max $396.00
                expectedEiEmployeeCents: 3280,
                expectedFederalTaxCents: null,
                expectedProvincialTaxCents: null,
                source: 'pdoc',
            ),
            new PayrollCheck(
                id: 'cpp2-second-band',
                label: 'CPP2 applies in the (YMPE, YAMPE] band',
                province: 'AB',
                frequency: PayFrequency::Biweekly,
                grossPerPeriodCents: 200000,
                federalClaimCents: self::FED_BPA,
                provincialClaimCents: 2232300,
                ytd: new YtdTotals(pensionableCents: 7130000, cppEmployeeCents: 403410),
                expectedCppEmployeeCents: 0,
                expectedCpp2EmployeeCents: 8000,      // 200000 × 4%
                expectedEiEmployeeCents: 3280,
                expectedFederalTaxCents: null,
                expectedProvincialTaxCents: null,
                source: 'pdoc',
            ),
            new PayrollCheck(
                id: 'ei-annual-maximum',
                label: 'EI stops once the annual maximum premium is reached',
                province: 'AB',
                frequency: PayFrequency::Biweekly,
                grossPerPeriodCents: 200000,
                federalClaimCents: self::FED_BPA,
                provincialClaimCents: 2232300,
                ytd: new YtdTotals(eiEmployeeCents: 107748),
                expectedCppEmployeeCents: 11099,
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 0,            // 2025 max $1,077.48
                expectedFederalTaxCents: null,
                expectedProvincialTaxCents: null,
                source: 'pdoc',
            ),
        ];
    }

    /**
     * The 2026 province × frequency grid: CPP/EI verified at 2026 rates, income
     * tax awaiting a CRA PDOC reference. payDate '2026-07-15' selects the
     * 2026-07-01 tables.
     *
     * @return list<PayrollCheck>
     */
    private static function grid2026(): array
    {
        $checks = [];

        foreach (self::PROVINCE_BPA_2026 as $province => $bpa) {
            foreach (self::GRID_2026 as $frequencyValue => $point) {
                $frequency = PayFrequency::from($frequencyValue);
                $gross = Money::fromCents($point['gross'])->format();

                $checks[] = new PayrollCheck(
                    id: mb_strtolower($province).'-'.$frequencyValue.'-2026',
                    label: self::PROVINCE_NAMES[$province].' · '.$frequency->label().' · '.$gross.' gross (2026)',
                    province: $province,
                    frequency: $frequency,
                    grossPerPeriodCents: $point['gross'],
                    federalClaimCents: self::FED_BPA_2026,
                    provincialClaimCents: $bpa,
                    ytd: YtdTotals::none(),
                    expectedCppEmployeeCents: $point['cpp'],
                    expectedCpp2EmployeeCents: 0,
                    expectedEiEmployeeCents: $point['ei'],
                    expectedFederalTaxCents: null,   // awaiting CRA PDOC reference
                    expectedProvincialTaxCents: null,
                    source: 'awaiting',
                    payDate: '2026-07-15',
                );
            }
        }

        return $checks;
    }

    /**
     * The 2026 Quebec frequency grid: QPP/Quebec-EI/QPIP verified to the cent at
     * 2026 rates, Quebec income tax awaiting Revenu Québec WebRAS.
     *
     * @return list<PayrollCheck>
     */
    private static function quebecGrid2026(): array
    {
        $checks = [];

        foreach (self::QUEBEC_GRID_2026 as $frequencyValue => $point) {
            $frequency = PayFrequency::from($frequencyValue);
            $gross = Money::fromCents($point['gross'])->format();

            $checks[] = new PayrollCheck(
                id: 'qc-'.$frequencyValue.'-2026',
                label: 'Quebec · '.$frequency->label().' · '.$gross.' gross (2026)',
                province: 'QC',
                frequency: $frequency,
                grossPerPeriodCents: $point['gross'],
                federalClaimCents: self::FED_BPA_2026,
                provincialClaimCents: self::QUEBEC_BPA_2026,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 0,        // Quebec has no CPP
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: $point['ei'],
                expectedFederalTaxCents: null,      // abated federal — awaiting WebRAS
                expectedProvincialTaxCents: 0,
                source: 'formula',
                payDate: '2026-07-15',
                expectedQppEmployeeCents: $point['qpp'],
                expectedQpipEmployeeCents: $point['qpip'],
                expectedQuebecTaxCents: null,       // awaiting Revenu Québec WebRAS
            );
        }

        return $checks;
    }

    /**
     * 2026 income-tax anchors. The BC cases are hand-derived from the T4127 123rd
     * edition — the prorated 6.14% lowest rate and the factor-S tax reduction. The
     * PE (>$200k) and NL (prorated $15,000 BPA) cases exercise the July-2026
     * changes but leave income tax awaiting a PDOC reference.
     *
     * @return list<PayrollCheck>
     */
    private static function taxAnchors2026(): array
    {
        return [
            new PayrollCheck(
                id: 'bc-semimonthly-2500-2026',
                label: 'British Columbia · semi-monthly · $2,500 gross (2026 prorated 6.14%)',
                province: 'BC',
                frequency: PayFrequency::SemiMonthly,
                grossPerPeriodCents: 250000,
                federalClaimCents: self::FED_BPA_2026,
                provincialClaimCents: 1321600,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 14007,
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 4075,
                expectedFederalTaxCents: 22243,     // formula (T4127 Option 1)
                expectedProvincialTaxCents: 11448,  // 6.14% prorated; income above the factor-S ceiling
                source: 'formula',
                payDate: '2026-07-15',
            ),
            new PayrollCheck(
                id: 'bc-semimonthly-1100-factor-s-2026',
                label: 'British Columbia · semi-monthly · $1,100 gross (2026 factor-S reduction → $0 provincial)',
                province: 'BC',
                frequency: PayFrequency::SemiMonthly,
                grossPerPeriodCents: 110000,
                federalClaimCents: self::FED_BPA_2026,
                provincialClaimCents: 1321600,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 5677,
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 1793,
                expectedFederalTaxCents: 3882,      // formula
                expectedProvincialTaxCents: 0,      // factor S ($805 prorated) fully offsets the BC tax
                source: 'formula',
                payDate: '2026-07-15',
            ),
            new PayrollCheck(
                id: 'pe-monthly-20000-2026',
                label: 'Prince Edward Island · monthly · $20,000 gross (2026 new >$200k 21% bracket)',
                province: 'PE',
                frequency: PayFrequency::Monthly,
                grossPerPeriodCents: 2000000,
                federalClaimCents: self::FED_BPA_2026,
                provincialClaimCents: 1500000,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 117265,   // (2000000 − 29166) × 5.95%, uncapped this period
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 32600,     // 2000000 × 1.63%
                expectedFederalTaxCents: null,
                expectedProvincialTaxCents: null,   // PDOC: exercises the new PE >$200k prorated 21% bracket
                source: 'awaiting',
                payDate: '2026-07-15',
                notes: 'PDOC to-do: annualized income ~$237k lands in PE\'s new over-$200k bracket (prorated 21%).',
            ),
            new PayrollCheck(
                id: 'nl-biweekly-1500-2026',
                label: 'Newfoundland and Labrador · biweekly · $1,500 gross (2026 prorated $15,000 BPA)',
                province: 'NL',
                frequency: PayFrequency::Biweekly,
                grossPerPeriodCents: 150000,
                federalClaimCents: self::FED_BPA_2026,
                provincialClaimCents: 1500000,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 8124,     // (150000 − 13461) × 5.95%
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: 2445,      // 150000 × 1.63%
                expectedFederalTaxCents: null,
                expectedProvincialTaxCents: null,   // PDOC: exercises the prorated $15,000 NL BPA
                source: 'awaiting',
                payDate: '2026-07-15',
                notes: 'PDOC to-do: the prorated $15,000 NL basic personal amount raises the tax-free floor.',
            ),
        ];
    }

    /**
     * The 2027 province × frequency grid: CPP/EI verified at 2027 rates, income
     * tax awaiting a CRA PDOC reference. payDate '2027-01-15' selects the
     * 2027-01-01 tables.
     *
     * @return list<PayrollCheck>
     */
    private static function grid2027(): array
    {
        $checks = [];

        foreach (self::PROVINCE_BPA_2027 as $province => $bpa) {
            foreach (self::GRID_2027 as $frequencyValue => $point) {
                $frequency = PayFrequency::from($frequencyValue);
                $gross = Money::fromCents($point['gross'])->format();

                $checks[] = new PayrollCheck(
                    id: mb_strtolower($province).'-'.$frequencyValue.'-2027',
                    label: self::PROVINCE_NAMES[$province].' · '.$frequency->label().' · '.$gross.' gross (2027)',
                    province: $province,
                    frequency: $frequency,
                    grossPerPeriodCents: $point['gross'],
                    federalClaimCents: self::FED_BPA_2027,
                    provincialClaimCents: $bpa,
                    ytd: YtdTotals::none(),
                    expectedCppEmployeeCents: $point['cpp'],
                    expectedCpp2EmployeeCents: 0,
                    expectedEiEmployeeCents: $point['ei'],
                    expectedFederalTaxCents: null,   // awaiting CRA PDOC reference
                    expectedProvincialTaxCents: null,
                    source: 'awaiting',
                    payDate: '2027-01-15',
                );
            }
        }

        return $checks;
    }

    /**
     * The 2027 Quebec frequency grid: QPP/Quebec-EI/QPIP verified to the cent at
     * 2027 rates, Quebec income tax awaiting Revenu Québec WebRAS.
     *
     * @return list<PayrollCheck>
     */
    private static function quebecGrid2027(): array
    {
        $checks = [];

        foreach (self::QUEBEC_GRID_2027 as $frequencyValue => $point) {
            $frequency = PayFrequency::from($frequencyValue);
            $gross = Money::fromCents($point['gross'])->format();

            $checks[] = new PayrollCheck(
                id: 'qc-'.$frequencyValue.'-2027',
                label: 'Quebec · '.$frequency->label().' · '.$gross.' gross (2027)',
                province: 'QC',
                frequency: $frequency,
                grossPerPeriodCents: $point['gross'],
                federalClaimCents: self::FED_BPA_2027,
                provincialClaimCents: self::QUEBEC_BPA_2027,
                ytd: YtdTotals::none(),
                expectedCppEmployeeCents: 0,        // Quebec has no CPP
                expectedCpp2EmployeeCents: 0,
                expectedEiEmployeeCents: $point['ei'],
                expectedFederalTaxCents: null,      // abated federal — awaiting WebRAS
                expectedProvincialTaxCents: 0,
                source: 'formula',
                payDate: '2027-01-15',
                expectedQppEmployeeCents: $point['qpp'],
                expectedQpipEmployeeCents: $point['qpip'],
                expectedQuebecTaxCents: null,       // awaiting Revenu Québec WebRAS
            );
        }

        return $checks;
    }

    /**
     * 2027 income-tax anchors, hand-derived from the T4127 124th edition Option 1
     * formulas with the Table 8.1 constants (K, KP) and Table 8.2 amounts, working
     * from CRA's published figures rather than the app's tables. No anchor has a
     * K5P for Alberta (K1P + K2P is under $4,993.92).
     *
     * @return list<PayrollCheck>
     */
    private static function taxAnchors2027(): array
    {
        $case = fn (string $id, string $label, string $province, PayFrequency $frequency, int $gross, int $federalClaim, int $provincialClaim, int $cpp, int $ei, int $federalTax, int $provincialTax, string $notes) => new PayrollCheck(
            id: $id,
            label: $label,
            province: $province,
            frequency: $frequency,
            grossPerPeriodCents: $gross,
            federalClaimCents: $federalClaim,
            provincialClaimCents: $provincialClaim,
            ytd: YtdTotals::none(),
            expectedCppEmployeeCents: $cpp,
            expectedCpp2EmployeeCents: 0,
            expectedEiEmployeeCents: $ei,
            expectedFederalTaxCents: $federalTax,
            expectedProvincialTaxCents: $provincialTax,
            source: 'formula',
            payDate: '2027-01-15',
            notes: $notes,
        );

        return [
            $case(
                'on-biweekly-1500-tax-2027',
                'Ontario · biweekly · $1,500 gross (2027 basic TD1 claims)',
                'ON', PayFrequency::Biweekly, 150000, self::FED_BPA_2027, self::PROVINCE_BPA_2027['ON'],
                7851,   // (1500 − 134.61) × 5.75%
                2460,   // 1500 × 1.64%
                9639,   // A = $38,645.00; T3 = $2,506.02 → $96.39 a pay
                6209,   // T4 = $1,164.44 + $450 OHP → $62.09 a pay
                'Claim code 1: K1 = 0.14 × $16,879 = $2,363.06; K1P = 0.0505 × $13,261 = $669.68.',
            ),
            $case(
                'on-biweekly-1500-claim-code-0-2027',
                'Ontario · biweekly · $1,500 gross (2027 TD1 claims of $0, second job)',
                'ON', PayFrequency::Biweekly, 150000, 0, 0,
                7851,
                2460,
                18727,  // T3 = $4,869.08 → $187.27 a pay
                8785,   // T4 = $1,834.12 + $450 OHP → $87.85 a pay
                'Claim code 0 on both TD1s: K1 = K1P = 0 (T4127 Tables 8.9 and 8.18).',
            ),
            $case(
                'on-biweekly-5000-surtax-2027',
                'Ontario · biweekly · $5,000 gross (2027 both surtax tiers)',
                'ON', PayFrequency::Biweekly, 500000, self::FED_BPA_2027, self::PROVINCE_BPA_2027['ON'],
                27976,  // (5000 − 134.61) × 5.75%
                8200,
                75904,  // A = $128,735.00, 26% bracket with K = $10,508; T3 = $19,735.10 → $759.04
                41758,  // T4 = $8,994.92; V1 = 0.20 × $3,054.92 + 0.36 × $1,391.92 = $1,112.08; OHP $750
                'Ontario surtax (V1) on T4 over both thresholds: 20% over $5,940 plus 36% over $7,603.',
            ),
            $case(
                'on-biweekly-1000-factor-s-2027',
                'Ontario · biweekly · $1,000 gross (2027 low-income tax reduction)',
                'ON', PayFrequency::Biweekly, 100000, self::FED_BPA_2027, self::PROVINCE_BPA_2027['ON'],
                4976,   // (1000 − 134.61) × 5.75%
                1640,
                3156,   // A = $25,775.10; T3 = $820.51 → $31.56 a pay
                3080,   // T4 = $556.45; S = 2 × $306 − $556.45 = $55.55; OHP $300 → $30.80 a pay
                'Factor S on the 2027 S2 of $306 (T4127 Table 8.2); the health premium is not reduced.',
            ),
            $case(
                'yt-biweekly-1500-2027',
                'Yukon · biweekly · $1,500 gross (2027 Canada employment credit)',
                'YT', PayFrequency::Biweekly, 150000, self::FED_BPA_2027, self::PROVINCE_BPA_2027['YT'],
                7851,
                2460,
                9639,
                4406,   // T4 = $2,473.28 − K1P $1,080.26 − K2P $148.86 − K4P $98.56 = $1,145.60
                'K4P = 0.064 × the Canada employment amount of $1,540 (T4127, Yukon).',
            ),
            $case(
                'bc-semimonthly-2500-2027',
                'British Columbia · semi-monthly · $2,500 gross (2027 full-year 5.60%)',
                'BC', PayFrequency::SemiMonthly, 250000, self::FED_BPA_2027, self::PROVINCE_BPA_2027['BC'],
                13536,  // (2500 − 145.83) × 5.75%
                4100,
                21787,  // A = $59,435.02; T3 = $5,228.77 → $217.87 a pay
                10721,  // 7.7% bracket, KP = $1,058; T4 = $2,573.01, above the factor-S ceiling
                'BC indexation is paused for 2027: brackets and BPA stay at their 2026 values.',
            ),
            $case(
                'bc-semimonthly-1100-factor-s-2027',
                'British Columbia · semi-monthly · $1,100 gross (2027 factor-S reduction → $0 provincial)',
                'BC', PayFrequency::SemiMonthly, 110000, self::FED_BPA_2027, self::PROVINCE_BPA_2027['BC'],
                5486,   // (1100 − 145.83) × 5.75%
                1804,
                3635,   // A = $26,171.02; T3 = $872.40 → $36.35 a pay
                0,      // T4 = $640.33; S = $690 − ($26,171.02 − $25,570) × 3.56% = $668.60 ≥ T4
                'Factor S at the full-year 2027 S2 of $690 (T4127 Table 8.2).',
            ),
            $case(
                'ab-biweekly-2000-2027',
                'Alberta · biweekly · $2,000 gross (2027 income tax anchor)',
                'AB', PayFrequency::Biweekly, 200000, self::FED_BPA_2027, self::PROVINCE_BPA_2027['AB'],
                10726,  // (2000 − 134.61) × 5.75%
                3280,
                16121,  // A = $51,515.00; T3 = $4,191.52 → $161.21 a pay
                7733,   // 8% on the first $62,424; T4 = $2,010.68 → $77.33 a pay
                'Alberta\'s 8% bracket, BPA $23,225; K5P = 0 because K1P + K2P is under $4,993.92.',
            ),
        ];
    }

    /**
     * The 2027 annual CPP / CPP2 / EI maximums ($4,209.00, $428.00, $1,161.12).
     *
     * @return list<PayrollCheck>
     */
    private static function edgeCases2027(): array
    {
        $case = fn (string $id, string $label, YtdTotals $ytd, int $cpp, int $cpp2, int $ei) => new PayrollCheck(
            id: $id,
            label: $label,
            province: 'AB',
            frequency: PayFrequency::Biweekly,
            grossPerPeriodCents: 200000,
            federalClaimCents: self::FED_BPA_2027,
            provincialClaimCents: self::PROVINCE_BPA_2027['AB'],
            ytd: $ytd,
            expectedCppEmployeeCents: $cpp,
            expectedCpp2EmployeeCents: $cpp2,
            expectedEiEmployeeCents: $ei,
            expectedFederalTaxCents: null,
            expectedProvincialTaxCents: null,
            source: 'formula',
            payDate: '2027-01-15',
        );

        return [
            $case(
                'cpp-cpp2-annual-maximums-2027',
                'CPP and CPP2 both stop once their 2027 annual maximums are reached',
                new YtdTotals(pensionableCents: 8740000, cppEmployeeCents: 420900, cpp2EmployeeCents: 42800),
                0, 0, 3280,
            ),
            $case(
                'cpp2-second-band-2027',
                'CPP2 applies in the 2027 (YMPE $76,700, YAMPE $87,400] band',
                new YtdTotals(pensionableCents: 7670000, cppEmployeeCents: 420900),
                0, 8000, 3280,   // 200000 × 4%
            ),
            $case(
                'ei-annual-maximum-2027',
                'EI stops once the 2027 annual maximum premium is reached',
                new YtdTotals(eiEmployeeCents: 116112),
                10726, 0, 0,
            ),
        ];
    }

    /**
     * Revenu Québec's own worked example, TP-1015.F-V (2027-01), Appendix 1
     * (income tax) and Appendix 3 (QPP): $4,100 biweekly, an RPP contribution of
     * $200 a pay (factor F) and $21,830 on line 10 of TP-1015.3-V. These are the
     * pays without the Appendix's labour-fund share credits (Q, Q1), which the
     * engine doesn't model: the 22nd pay (QPP maxed, the last $52 of QPP2 is
     * deducted as CSA) and the 23rd to 26th (QPP and QPP2 both maxed).
     *
     * @return list<PayrollCheck>
     */
    private static function quebecWorkedExamples2027(): array
    {
        $case = fn (string $id, string $label, YtdTotals $ytd, int $quebecTax, string $notes) => new PayrollCheck(
            id: $id,
            label: $label,
            province: 'QC',
            frequency: PayFrequency::Biweekly,
            grossPerPeriodCents: 410000,
            federalClaimCents: self::FED_BPA_2027,
            provincialClaimCents: 2183000,
            ytd: $ytd,
            expectedCppEmployeeCents: 0,
            expectedCpp2EmployeeCents: 0,
            expectedEiEmployeeCents: null,
            expectedFederalTaxCents: null,
            expectedProvincialTaxCents: 0,
            source: 'formula',
            payDate: '2027-01-15',
            notes: $notes,
            expectedQppEmployeeCents: 0,
            expectedQpipEmployeeCents: null,
            expectedQuebecTaxCents: $quebecTax,
            deductionsPerPeriodCents: 20000,
        );

        return [
            $case(
                'qc-tp1015f-pay-22-2027',
                'Quebec · biweekly · $4,100 gross, $200 RPP (TP-1015.F 2027 example, 22nd pay)',
                new YtdTotals(pensionableCents: 8610000, qppEmployeeCents: 461160, qpp2EmployeeCents: 37600),
                49488,
                'Revenu Québec: I = 26 × ($4,100 − $200 − $57.50 − $52) = $98,553; Y = 0.19 × I − $2,802 − 0.14 × $21,830 = $12,866.87; $494.88 a pay.',
            ),
            $case(
                'qc-tp1015f-pay-23-2027',
                'Quebec · biweekly · $4,100 gross, $200 RPP (TP-1015.F 2027 example, last 4 pays)',
                new YtdTotals(pensionableCents: 9020000, qppEmployeeCents: 461160, qpp2EmployeeCents: 42800),
                50476,
                'Revenu Québec: I = 26 × ($4,100 − $200 − $57.50) = $99,905; Y = $13,123.75; $504.76 a pay.',
            ),
        ];
    }
}
