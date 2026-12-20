<?php

namespace App\Support\Tax;

use App\Enums\Country;
use App\Enums\LegalStructure;
use App\Enums\OrganizationType;
use App\Enums\TaxForm;
use App\Models\Company;

/**
 * The single source of truth for which CRA return(s) a company files and the
 * financial-statement capabilities that follow. Which form applies is a function
 * of the company's jurisdiction, organization type, and legal tier:
 *
 *   Corporation (for-profit) ........... T2 (GIFI S100/S125)
 *   Non-profit corporation ............. T2 (GIFI S100/S125) + T1044 info return
 *   Unincorporated NPO / club .......... T1044 info return only (no GIFI)
 *   Registered charity ................. T3010 (no GIFI); {@see Company::isRegisteredCharity()}
 *   Partnership ........................ T5013 (GIFI S100/S125)
 *   Sole proprietorship ................ T2125 (GIFI-based lines + CCA)
 *   Other / non-Canadian ............... none
 *
 * Company helpers (usesGifi/filesT5013/filesT2125/mapsGifiCodes) delegate here so
 * the matrix lives in exactly one place. Report gating, mount guards, the account
 * form, and the Tax & filing settings page all read from this.
 */
final class FilingProfile
{
    private function __construct(
        public readonly bool $isCanadian,
        public readonly OrganizationType $orgType,
        public readonly ?LegalStructure $legalStructure,
        public readonly bool $isRegisteredCharity,
        private readonly bool $isSetUpAsCharity,
        private readonly bool $hasCharityNumber,
    ) {}

    public static function for(Company $company): self
    {
        return new self(
            $company->jurisdiction === Country::Canada,
            $company->organization_type ?? OrganizationType::Other,
            $company->resolvedLegalStructure(),
            $company->isRegisteredCharity(),
            $company->isSetUpAsCharity(),
            filled($company->charity_registration_number),
        );
    }

    /** Files the GIFI Statement (T2 — corporations and non-profit corporations). */
    public function filesGifiStatement(): bool
    {
        if (! $this->isCanadian) {
            return false;
        }

        return $this->orgType === OrganizationType::Corporation
            || ($this->orgType === OrganizationType::NonProfit && $this->legalStructure === LegalStructure::NonProfitCorporation);
    }

    /** Files the T5013 partnership return (financials are GIFI S100/S125). */
    public function filesT5013(): bool
    {
        return $this->isCanadian && $this->orgType === OrganizationType::Partnership;
    }

    /** Files the T2125 statement of business activities (sole proprietors). */
    public function filesT2125(): bool
    {
        return $this->isCanadian && $this->orgType === OrganizationType::SoleProprietorship;
    }

    /** Files the T3010 registered-charity return. */
    public function filesT3010(): bool
    {
        return $this->isRegisteredCharity;
    }

    /**
     * Its legal structure says the CRA has registered it, but the registration
     * number isn't on file yet. It owes the CRA a T3010 all the same, so it is
     * still reminded of the deadline; the report and the receipts wait for the
     * number. A Charity with another legal structure doesn't say that: the CRA may
     * not have registered it, and then it can't file a T3010 ({@see self::filesT1044()}).
     */
    public function awaitsCharityNumber(): bool
    {
        return $this->mayBeRegisteredCharity() && $this->legalStructure === LegalStructure::RegisteredCharity;
    }

    /** Set up as a charity, but nothing on file shows that the CRA has registered it: it files the T3010 if so, and maybe a T1044 if not. */
    public function mayBeRegisteredCharity(): bool
    {
        return $this->isSetUpAsCharity && ! $this->isRegisteredCharity;
    }

    /** What keeps the organization from being a registered charity here, and what to change; null when it is one. */
    public function whyNotRegisteredCharity(): ?string
    {
        return match (true) {
            $this->isRegisteredCharity => null,
            ! $this->isCanadian || ! $this->orgType->isNonProfit() => __('The T3010 and official donation receipts are only for registered charities in Canada.'),
            $this->mayBeRegisteredCharity() => __('No CRA charity registration number is on file for your organization. If the CRA has registered it as a charity, enter the number in your organization settings: it then files the T3010 and can issue official donation receipts. If not, the T1044 may apply instead.'),
            default => __('The T3010 and official donation receipts are only for registered charities, and your legal structure is :structure. If the CRA has registered your organization as a charity, change the legal structure to Registered charity and enter its registration number in your organization settings.', [
                'structure' => $this->legalStructure?->label() ?? __('Not specified'),
            ]),
        };
    }

    /**
     * The same, but only when something on file says it is a charity (its type, its
     * legal structure or a registration number), for pages any non-profit sees.
     */
    public function charityNotice(): ?string
    {
        $mayBeCharity = $this->isSetUpAsCharity
            || ($this->isCanadian && $this->orgType->isNonProfit() && $this->hasCharityNumber);

        return $mayBeCharity ? $this->whyNotRegisteredCharity() : null;
    }

    /**
     * Whether a non-profit/club must also file the T1044 information return. We
     * surface it as guidance for every NPO tier (the thresholds are the user's to
     * assess); registered charities file the T3010 instead, not the T1044,
     * whatever their legal structure.
     */
    public function filesT1044(): bool
    {
        return $this->isCanadian
            && $this->orgType->isNonProfit()
            && ! $this->isRegisteredCharity
            && $this->legalStructure !== LegalStructure::RegisteredCharity;
    }

    /**
     * Whether per-account GIFI line mapping is useful — i.e. the company files a
     * return whose financial statement is built on GIFI line codes (T2, T5013,
     * or T2125).
     */
    public function mapsGifiCodes(): bool
    {
        return $this->filesGifiStatement() || $this->filesT5013() || $this->filesT2125();
    }

    /** The headline return this company files, for display. */
    public function primaryForm(): ?TaxForm
    {
        return match (true) {
            $this->filesGifiStatement() => TaxForm::T2,
            $this->filesT5013() => TaxForm::T5013,
            $this->filesT2125() => TaxForm::T2125,
            $this->filesT3010() => TaxForm::T3010,
            default => null,
        };
    }

    /**
     * Every applicable form with a short note. The primary return comes first,
     * followed by any additional information returns (e.g. the T1044).
     *
     * @return list<array{form: TaxForm, primary: bool, note: string}>
     */
    public function forms(): array
    {
        $forms = [];

        $primary = $this->primaryForm();

        if ($primary !== null) {
            $forms[] = ['form' => $primary, 'primary' => true, 'note' => __('Your primary annual return.')];
        }

        if ($this->filesT1044()) {
            $forms[] = ['form' => TaxForm::T1044, 'primary' => false, 'note' => __('May be required if you meet CRA income or asset thresholds.')];
        }

        return $forms;
    }
}
