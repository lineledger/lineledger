<?php

namespace App\Enums;

/**
 * How amounts and other numbers print on an organization's documents:
 * invoices, statements, reports and the other PDFs, plus the amounts in
 * customer emails. Screens keep 1,234.56 whatever the setting.
 *
 * A company that never chose stores null: its documents then follow their
 * own language, so a French invoice prints 1 234,56 $ while the same
 * organization's English invoice prints $1,234.56 (forLanguage()). Picking a
 * format applies it to every document in every language.
 */
enum MoneyFormat: string
{
    case CommaPeriod = 'comma_period';
    case SpaceComma = 'space_comma';
    case PeriodComma = 'period_comma';

    /** The format a document in $locale uses when its organization has not chosen one. */
    public static function forLanguage(string $locale): self
    {
        return $locale === 'fr' ? self::SpaceComma : self::CommaPeriod;
    }

    public function thousandsSeparator(): string
    {
        return match ($this) {
            self::CommaPeriod => ',',
            self::SpaceComma => "\u{00A0}",
            self::PeriodComma => '.',
        };
    }

    public function decimalSeparator(): string
    {
        return $this === self::CommaPeriod ? '.' : ',';
    }

    /**
     * Whether the currency symbol (and a percent sign) follows the number
     * after a no-break space, as in French: 1 234,56 $ and 9,975 %.
     */
    public function symbolAfter(): bool
    {
        return $this !== self::CommaPeriod;
    }

    /** Same arguments as number_format(): number(1234.5, 2) is "1,234.50" or "1 234,50". */
    public function number(int|float $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, $this->decimalSeparator(), $this->thousandsSeparator());
    }

    /**
     * Put a currency symbol on an already formatted amount: $1,234.56, or
     * 1 234,56 $ when it follows. A country-marked dollar follows the French
     * way too: CA$1,234.56 becomes 1 234,56 $ CA.
     */
    public function withSymbol(string $amount, string $symbol): string
    {
        if ($symbol === '') {
            return $amount;
        }

        if (! $this->symbolAfter()) {
            return $symbol.$amount;
        }

        if (preg_match('/^([A-Z]{2})\$$/', $symbol, $country) === 1) {
            $symbol = "\$\u{00A0}".$country[1];
        }

        return $amount."\u{00A0}".$symbol;
    }

    /** A rate already written with a decimal point ("9.975"), as a percentage: 9.975% or 9,975 %. */
    public function percent(string $rate): string
    {
        $rate = str_replace('.', $this->decimalSeparator(), $rate);

        return $this->symbolAfter() ? $rate."\u{00A0}%" : $rate.'%';
    }

    /** The setting's label: an example amount in this format. */
    public function example(string $symbol = '$'): string
    {
        return $this->withSymbol($this->number(1234.56, 2), $symbol);
    }

    /**
     * @return array<string, string> value => example
     */
    public static function options(string $symbol = '$'): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->example($symbol);
        }

        return $options;
    }
}
