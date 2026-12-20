<?php

namespace App\Support\Accounting;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\Posting\DocumentCurrencyGuard;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Narrows a query to what is in the currency its customer or vendor uses, the
 * only one their documents and their credit can be held against each other in.
 * A document an earlier release left in another currency
 * ({@see DocumentCurrencyGuard}) is neither closed by that credit nor takes any.
 */
final class ContactCurrency
{
    /**
     * @template TDocument of Invoice|Bill
     *
     * @param  EloquentBuilder<TDocument>  $documents
     * @return EloquentBuilder<TDocument>
     */
    public static function documents(EloquentBuilder $documents, Company $company): EloquentBuilder
    {
        $table = $documents->getModel()->getTable();
        $home = mb_strtoupper((string) $company->currency_code);

        return $documents->whereExists(fn (Builder $contact) => $contact->selectRaw('1')
            ->from('contacts as payee')
            ->whereColumn('payee.id', $table.'.contact_id')
            ->whereRaw("COALESCE(NULLIF(payee.currency_code, ''), ?) = COALESCE(NULLIF({$table}.currency_code, ''), ?)", [$home, $home]));
    }

    /**
     * Lines on A/R and A/P control accounts: for a home-currency contact those on
     * a home-currency account, for a foreign one those with an amount in their
     * currency.
     *
     * @param  string  $table  the journal_lines table, as the query names it
     */
    public static function controlLines(Builder $lines, Company $company, string $table = 'journal_lines'): Builder
    {
        $home = mb_strtoupper((string) $company->currency_code);

        return $lines->whereExists(fn (Builder $contact) => $contact->selectRaw('1')
            ->from('contacts as payee')
            ->crossJoin('accounts as control')
            ->whereColumn('payee.id', $table.'.contact_id')
            ->whereColumn('control.id', $table.'.account_id')
            ->where(fn (Builder $currency) => $currency
                ->whereColumn($table.'.currency_code', 'payee.currency_code')
                ->orWhereRaw("COALESCE(NULLIF(payee.currency_code, ''), ?) = ? AND COALESCE(NULLIF(control.currency_code, ''), ?) = ?", [$home, $home, $home, $home])));
    }
}
