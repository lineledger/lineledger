<?php

namespace App\Enums;

/**
 * The page size an organization's PDFs print on: invoices, statements,
 * reports and the other dompdf documents. The values are dompdf's paper names.
 *
 * North America prints on Letter, so a Canadian or American organization
 * defaults to it; everyone else defaults to A4. A company that never chose
 * stores null and follows its country (see Company::paperSize()).
 *
 * Documents printed on someone else's form keep that form's size: cheques
 * (Intuit Letter stock), the CRA and Revenu Québec slip templates, and the UK
 * statutory accounts (A4 for Companies House).
 */
enum PaperSize: string
{
    case Letter = 'letter';
    case Legal = 'legal';
    case A4 = 'a4';

    public function label(): string
    {
        return match ($this) {
            self::Letter => __('Letter (8.5 × 11 in)'),
            self::Legal => __('Legal (8.5 × 14 in)'),
            self::A4 => __('A4 (210 × 297 mm)'),
        };
    }

    public static function defaultFor(Country $country): self
    {
        return match ($country) {
            Country::Canada, Country::UnitedStates => self::Letter,
            Country::UnitedKingdom => self::A4,
        };
    }

    /**
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
