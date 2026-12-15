<?php

namespace App\Support\Translation;

/**
 * Report labels that callers translate through a variable
 * (e.g. `__($activity->label())`), registered so KeyExtractor sees them and
 * lang/fr.json keeps their French. The enums themselves return English.
 */
final class ReportCopy
{
    /**
     * @return list<string>
     */
    public static function strings(): array
    {
        return [
            // App\Enums\CashFlowActivity::label()
            __('Operating Activities'),
            __('Investing Activities'),
            __('Financing Activities'),

            // App\Support\Reporting\ReportDatePresets::options() — "Custom" and "All" are used directly
            __('This Month'),
            __('This Month-to-date'),
            __('This Fiscal Quarter'),
            __('This Fiscal Quarter-to-date'),
            __('This Fiscal Year'),
            __('This Fiscal Year-to-date'),
            __('Last Month'),
            __('Last Fiscal Quarter'),
            __('Last Fiscal Year'),
            __('Last Fiscal Year-to-date'),
        ];
    }
}
