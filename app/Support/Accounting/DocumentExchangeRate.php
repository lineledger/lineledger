<?php

namespace App\Support\Accounting;

use App\Exceptions\Posting\PostingValidationException;
use App\Services\Currency\FixedExchangeRate;
use App\Support\Currency;

/**
 * The exchange rate a foreign-currency document saves, from the rate its
 * caller sent: invoices, bills, credit memos, vendor credits, sales receipts,
 * cheques, expenses and deposits. {@see PaymentExchangeRate} is the payments'
 * version, which also keeps their home amount.
 *
 * A document converts at the rate saved on it. Its form fills in the rate on
 * file for the document date and lets the user type another. A caller that
 * sends no rate (the API, recurring documents, conversions) leaves the poster
 * to lock the rate on file the first time the document posts. Either way the
 * rate is the document's own; nothing here reads or writes the organization's
 * rates.
 *
 *   foreign document, rate sent      the rate replaces any stored one
 *   foreign document, no rate sent   a stored rate stays, unless it was for another currency
 *   home document, rate sent         refused
 *   home document, no rate sent      a stored rate left from a foreign currency is cleared
 *
 * A stored rate other documents depend on ({@see FixedExchangeRate}) can't be
 * replaced: a different rate is refused with the reason. A rate sent again
 * unchanged is not rewritten, as in PaymentExchangeRate. Pure: no queries.
 */
final class DocumentExchangeRate
{
    /**
     * @param  bool  $foreign  whether the document is in a foreign currency
     * @param  mixed  $given  the caller's fx_rate; null or blank means none was sent
     * @param  mixed  $stored  the fx_rate already saved on the document, null when it has none
     * @param  bool  $storedApplies  false when the stored rate was for another currency, such as a cheque moved to a bank account in another currency
     * @param  string|null  $fixedReason  why the stored rate can't change, or null when it can
     * @return array{fx_rate?: string|null} the column to merge into the document's header
     *
     * @throws PostingValidationException
     */
    public static function columns(bool $foreign, mixed $given, mixed $stored, bool $storedApplies = true, ?string $fixedReason = null): array
    {
        $storedRate = $foreign && $storedApplies && $stored !== null ? Currency::normalizeRate($stored) : null;

        if (blank($given)) {
            // A rate for another currency, or on a document now in the home
            // currency, means nothing: clear it so the poster locks afresh.
            return $stored !== null && $storedRate === null ? ['fx_rate' => null] : [];
        }

        if (! $foreign) {
            throw new PostingValidationException(__('This transaction is in the home currency, so it takes no exchange rate.'));
        }

        $rate = Currency::normalizeRate($given);

        if ($rate === null) {
            throw new PostingValidationException(__('Enter an exchange rate above zero, with at most 8 decimal places.'));
        }

        if ($rate === $storedRate) {
            return [];
        }

        if ($fixedReason !== null && $storedRate !== null) {
            throw new PostingValidationException($fixedReason);
        }

        return ['fx_rate' => $rate];
    }
}
