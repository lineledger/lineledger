<?php

namespace App\Actions\MasterData;

use App\Enums\Country;
use App\Models\Company;
use App\Models\TaxCode;
use Illuminate\Validation\ValidationException;

/**
 * Nova Scotia's HST went from 15% to 14% on April 1, 2025 (CRA, GST/HST Notice
 * 342: https://www.canada.ca/en/revenue-agency/services/forms-publications/publications/notice342/nova-scotia-hst-rate-decrease-questions-answers-general-transitional-rules-personal-property-services.html).
 * New organizations start with a 14% code; those set up before 1.6.0 have a 15%
 * one. A tax code has one rate and older documents use it, so the old code is
 * never changed: this adds a 14% code beside it, when someone asks for it on the
 * tax codes page.
 */
final class AddNovaScotiaHstCode
{
    private const OLD_BASIS_POINTS = 1500.0;

    private const BASIS_POINTS = 1400.0;

    /** HST is still 15% here. Until 1.6.0 these had only the Nova Scotia code for it. */
    private const STILL_AT_OLD_RATE = ['NB', 'NL', 'PE'];

    /** Those provinces in a code's name: English or French, in full or as initials. */
    private const NAMES_STILL_AT_OLD_RATE = '/(?i:new brunswick|nouveau[ -]brunswick|newfoundland|labrador|terre[ -]neuve|prince edward|prince[ -][ée]douard)'
        .'|(?<!\pL)(?:NB|NL|PEI?|N\.[ -]?B\.|(?:T\.[ -]?)?N\.[ -]?L\.|P\.[ -]?E\.[ -]?I\.|[IÎ]\.[ -]?P\.[ -]?[EÉ]\.)(?!\pL)/u';

    public function __construct(private readonly SaveTaxCode $saveTaxCode) {}

    /**
     * The organization's active Nova Scotia code still at 15%, or null when it
     * has none or already has a 14% code. No other Canadian rate is 14%, so any
     * code at that rate counts, whatever it is called. Null too where 15% is
     * still right: in the other Atlantic provinces, or when the code was renamed
     * for one of them.
     */
    public function outdatedCode(Company $company): ?TaxCode
    {
        if ($company->jurisdiction !== Country::Canada || in_array($company->address_region, self::STILL_AT_OLD_RATE, true)) {
            return null;
        }

        $codes = TaxCode::query()->orderBy('id')->get();

        if ($codes->contains(fn (TaxCode $code): bool => (float) $code->rate_basis_points === self::BASIS_POINTS)) {
            return null;
        }

        return $codes->first(fn (TaxCode $code): bool => $code->is_active
            && (float) $code->rate_basis_points === self::OLD_BASIS_POINTS
            && ($code->code === 'HST-NS' || preg_match('/nova scotia|nouvelle-[ée]cosse/iu', $code->name) === 1)
            && preg_match(self::NAMES_STILL_AT_OLD_RATE, $code->name) !== 1);
    }

    /**
     * Add the 14% code, set up like the 15% one. Null when there is nothing to
     * add, so a second click adds nothing.
     *
     * @throws ValidationException when the old code has no agency and needs one
     */
    public function handle(Company $company): ?TaxCode
    {
        $old = $this->outdatedCode($company);

        if ($old === null) {
            return null;
        }

        return $this->saveTaxCode->handle([
            'code' => $this->freeCode(),
            'name' => 'HST Nova Scotia (14%)',
            'rate_basis_points' => self::BASIS_POINTS,
            'agency_id' => $old->agency_id,
            'applies_to' => $old->applies_to->value,
            'is_recoverable' => $old->is_recoverable,
        ]);
    }

    private function freeCode(): string
    {
        $code = 'HST-NS';

        for ($n = 1; TaxCode::query()->where('code', $code)->exists(); $n++) {
            $code = $n === 1 ? 'HST-NS-14' : 'HST-NS-14-'.$n;
        }

        return $code;
    }
}
