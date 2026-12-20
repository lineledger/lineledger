<?php

namespace App\Enums;

/**
 * Why one row of a bank statement file was left out of the import. Stored by
 * value on the import, so the person sees the reason in their own language.
 */
enum StatementRowProblem: string
{
    case Date = 'date';
    case MissingDate = 'missing_date';
    case Amount = 'amount';
    case MissingAmount = 'missing_amount';
    case Columns = 'columns';
    case Balance = 'balance';
    case MaybeTotal = 'maybe_total';
    case Direction = 'direction';

    public function label(): string
    {
        return match ($this) {
            self::Date => __('The date can’t be read, or that day doesn’t exist.'),
            self::MissingDate => __('The row has an amount but no date.'),
            self::Amount => __('The amount can’t be read.'),
            self::MissingAmount => __('The row has a date but no amount.'),
            self::Columns => __('The row has more columns than the headings.'),
            self::Balance => __('The amount doesn’t agree with the running balance.'),
            self::MaybeTotal => __('The row may be a total rather than a transaction.'),
            self::Direction => __('The row doesn’t say whether it is money in or money out.'),
        };
    }
}
