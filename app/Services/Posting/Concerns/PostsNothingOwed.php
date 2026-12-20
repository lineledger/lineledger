<?php

namespace App\Services\Posting\Concerns;

use App\Exceptions\Posting\PostingValidationException;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\SalesReceipt;
use App\Models\SalesReceiptLine;

/**
 * A sale that comes to 0.00: an order a coupon paid for, a free sample, an
 * order a gift card covered. Nobody owes or paid anything, but the goods left
 * the shelf and the sales, the discount, the tax and the gift card are still to
 * be booked, so an invoice or a sales receipt posts with a total of zero.
 *
 * Its journal entry holds the lines that aren't zero. When every one of them is
 * (a service given away), the entry keeps the income lines at 0.00: the sale
 * still has its entry, to open, void, repost or delete like any other, and
 * having one is what tells it from a draft ({@see JournalEntry::isBalanced()}
 * lets these entries, and the reversals of them, come to nothing).
 */
trait PostsNothingOwed
{
    /**
     * Refuse a sale with nothing on it, or with a total below zero. On one that
     * comes to 0.00 a line counts once it says something: an item, a
     * description or a price, even one discounted to nothing. The blank line a new form starts with doesn't,
     * nor does a Subtotal or Payment line, which sells nothing by itself.
     *
     * @throws PostingValidationException
     */
    protected function ensureSomethingSold(Invoice|SalesReceipt $sale): void
    {
        $total = (int) $sale->total_cents;

        if ($total > 0) {
            return;
        }

        if ($total < 0) {
            throw PostingValidationException::zeroTotal($sale instanceof Invoice
                ? __('The invoice total is below zero, so it can\'t be posted. Use a credit memo for a net credit.')
                : __('The sales receipt total is below zero, so it can\'t be posted.'));
        }

        $sold = $sale->lines->contains(fn (InvoiceLine|SalesReceiptLine $line): bool => $line->line_type->postsIncome()
            && ($line->item_id !== null || filled($line->description) || (int) $line->unit_price_cents !== 0 || (int) $line->line_subtotal_cents !== 0));

        if (! $sold) {
            throw PostingValidationException::zeroTotal(__('There is nothing to post: add at least one line with an item, a description or an amount.'));
        }
    }

    /**
     * On a sale that comes to 0.00, take out the lines that are zero: what the
     * customer owes or paid first of all, so a bank account or Undeposited Funds
     * never shows a payment of 0.00 to clear. Called once the entry's lines are
     * written. An entry left with nothing keeps its income lines, at 0.00.
     */
    protected function dropZeroLines(Invoice|SalesReceipt $sale, JournalEntry $entry): void
    {
        if ((int) $sale->total_cents !== 0) {
            return;
        }

        $lines = $entry->lines()->get();
        $zero = $lines->filter(fn (JournalLine $line): bool => (int) $line->debit_cents === 0 && (int) $line->credit_cents === 0);

        // The first line is what the customer owes (an invoice) or paid.
        $drop = $zero->count() === $lines->count() ? $lines->take(1) : $zero;

        JournalLine::query()->whereKey($drop->modelKeys())->delete();
    }
}
