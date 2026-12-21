<?php

namespace App\Support\Accounting;

use App\Models\JournalLine;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\ReceiptPoster;
use App\Support\Currency;

/**
 * The realized exchange gain or loss on a customer payment or a bill payment
 * in a foreign currency, in home cents.
 *
 * A foreign invoice or bill is booked at the rate locked when it posted, and
 * the payment converts at its own rate. The home-currency difference between
 * the two is realized when the payment posts, to the organization's Exchange
 * Gain or Loss account ({@see ReceiptPoster}, {@see BillPaymentPoster}).
 *
 * Sign convention, the same for receipts and bill payments: **positive is a
 * gain, negative is a loss**, 0 is neither.
 *
 *   receivable   paid at a higher rate than invoiced: more home currency
 *                arrives than the invoice was booked at, a gain
 *   payable      paid at a lower rate than billed: less home currency leaves
 *                than the bill was booked at, a gain
 *
 * {@see bookedCents()} is the ledger's figure for the whole payment. The two
 * share methods split it by application for display; each share rounds on its
 * own, while the poster has the last payment of an invoice or bill clear what
 * the others left of it, so a share can differ from the booked figure by a cent
 * or two. Where they disagree the booked figure is the true one. Pure: no
 * queries.
 */
final class RealizedExchange
{
    /**
     * The gain (+) or loss (−) booked on a payment's journal entry: what its
     * lines on the Exchange Gain or Loss account credit, less what they debit.
     * 0 when the entry has no such line, as on a home-currency payment or one
     * paid at the document's own rate, or when the organization has no
     * Exchange Gain or Loss account.
     *
     * Pass the payment's own entry. A voided payment's entry still carries
     * the line; the reversal that cancels it is a separate entry.
     *
     * @param  iterable<JournalLine>  $lines  the lines of the payment's journal entry
     * @param  int|null  $exchangeAccountId  the company's exchange_gain_loss_account_id
     */
    public static function bookedCents(iterable $lines, ?int $exchangeAccountId): int
    {
        if ($exchangeAccountId === null) {
            return 0;
        }

        $cents = 0;

        foreach ($lines as $line) {
            if ((int) $line->account_id === $exchangeAccountId) {
                $cents += (int) $line->credit_cents - (int) $line->debit_cents;
            }
        }

        return $cents;
    }

    /**
     * One invoice application's share of a customer payment's gain (+) or
     * loss (−): the applied amount at the payment's rate, less the same amount
     * at the invoice's rate.
     *
     * @param  int  $appliedForeignCents  what the payment applies to the invoice, in the payment's currency
     * @param  string  $paymentRate  the payment's fx_rate, home units per 1 foreign unit
     * @param  string|null  $documentRate  the invoice's fx_rate; null for an invoice with no locked rate,
     *                                     which the poster clears at the payment's rate (no difference)
     */
    public static function receivableShareCents(int $appliedForeignCents, string $paymentRate, ?string $documentRate): int
    {
        return self::difference($appliedForeignCents, $paymentRate, $documentRate);
    }

    /**
     * One bill application's share of a bill payment's gain (+) or loss (−):
     * the applied amount at the bill's rate, less the same amount at the
     * payment's rate. The receivable figure with the sign flipped, since
     * paying out fewer home units than were booked is the gain.
     *
     * @param  int  $appliedForeignCents  what the payment applies to the bill, in the payment's currency
     * @param  string  $paymentRate  the payment's fx_rate, home units per 1 foreign unit
     * @param  string|null  $documentRate  the bill's fx_rate; null for a bill with no locked rate,
     *                                     which the poster clears at the payment's rate (no difference)
     */
    public static function payableShareCents(int $appliedForeignCents, string $paymentRate, ?string $documentRate): int
    {
        return -self::difference($appliedForeignCents, $paymentRate, $documentRate);
    }

    /**
     * The applied amount's home value at the payment's rate, less its home
     * value at the document's rate, each rounded as the poster rounds it.
     */
    private static function difference(int $appliedForeignCents, string $paymentRate, ?string $documentRate): int
    {
        if ($documentRate === null) {
            return 0;
        }

        return Currency::toHomeCents($appliedForeignCents, $paymentRate)
            - Currency::toHomeCents($appliedForeignCents, $documentRate);
    }
}
