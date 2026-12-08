<?php

namespace App\Support\Accounting;

use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\SaveReceipt;
use App\Exceptions\Posting\PostingValidationException;
use App\Services\Currency\FixedExchangeRate;
use App\Support\Currency;

/**
 * The exchange-rate columns a customer payment or a bill payment saves, from
 * the rate its caller sent. Shared by {@see SaveReceipt} and
 * {@see SaveBillPayment} so the two treat a rate the same way.
 *
 * A payment converts at its own rate: the one the bank actually used, typed
 * on the payment, or else the rate on file for its date, which the poster
 * locks the first time the payment posts. Either way the rate lives on the
 * payment only; nothing here reads or writes the organization's rates.
 *
 *   foreign payment, rate sent      the rate replaces any stored one
 *   foreign payment, no rate sent   the stored rate, if any, is left alone
 *   home payment, rate sent         refused
 *   home payment, no rate sent      nothing
 *
 * Whenever the payment ends up with a rate, home_amount_cents is its amount
 * at that rate, so the two never drift apart when only the amount is edited.
 * A rate sent again unchanged is not rewritten: the column hands a stored
 * rate back with all eight decimals ("1.35000000"), and writing "1.35" over
 * it would log a change of rate that never happened. Pure: no queries.
 */
final class PaymentExchangeRate
{
    /**
     * @param  bool  $foreign  whether the payment is in a foreign currency
     * @param  mixed  $given  the caller's fx_rate; null or blank means none was sent
     * @param  mixed  $stored  the fx_rate already saved on the payment, null when it has none
     * @param  string|null  $fixedReason  why the stored rate can't change ({@see FixedExchangeRate}), or null when it can
     * @return array{fx_rate?: string, home_amount_cents?: int} columns to merge into the payment's header
     *
     * @throws PostingValidationException
     */
    public static function columns(bool $foreign, mixed $given, mixed $stored, int $amountCents, ?string $fixedReason = null): array
    {
        $storedRate = $foreign && $stored !== null ? Currency::normalizeRate($stored) : null;

        if (blank($given)) {
            return $storedRate === null ? [] : ['home_amount_cents' => Currency::toHomeCents($amountCents, $storedRate)];
        }

        if (! $foreign) {
            throw new PostingValidationException(__('This payment is in the home currency, so it takes no exchange rate.'));
        }

        $rate = Currency::normalizeRate($given);

        if ($rate === null) {
            throw new PostingValidationException(__('Enter an exchange rate above zero, with at most 8 decimal places.'));
        }

        if ($fixedReason !== null && $storedRate !== null && $rate !== $storedRate) {
            throw new PostingValidationException($fixedReason);
        }

        return [
            ...($rate === $storedRate ? [] : ['fx_rate' => $rate]),
            'home_amount_cents' => Currency::toHomeCents($amountCents, $rate),
        ];
    }
}
