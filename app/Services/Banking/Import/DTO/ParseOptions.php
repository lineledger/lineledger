<?php

namespace App\Services\Banking\Import\DTO;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Services\Banking\Import\Support\StatementDateParser;

/**
 * Inputs to a full parse: the confirmed column mapping (tabular), whether the
 * optional AI layer may be used, the company's home currency for amount scaling,
 * how to read a date that could be day first or month first, and whether the
 * account is a credit card (whose balance is what is owed).
 */
final readonly class ParseOptions
{
    public function __construct(
        public ?ColumnMapping $mapping = null,
        public bool $useAi = false,
        public string $homeCurrency = 'CAD',
        public bool $dayFirst = false,
        public bool $creditCard = false,
    ) {}

    public static function forAccount(?Account $account, ?ColumnMapping $mapping = null, bool $useAi = false): self
    {
        $company = $account?->company;

        return new self(
            mapping: $mapping,
            useAi: $useAi,
            homeCurrency: $company->currency_code ?? 'CAD',
            dayFirst: $company !== null && StatementDateParser::numericOrder($company->jurisdiction->shortDateFormat()) === 'dmy',
            creditCard: $account?->getAttribute('subtype') === AccountSubtype::CreditCard,
        );
    }
}
