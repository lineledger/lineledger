<?php

namespace App\Services\Posting;

use App\Exceptions\Posting\ReceiptOnDepositException;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\SalesReceipt;
use App\Services\Webhooks\WebhookEventRecorder;
use Illuminate\Support\Facades\DB;

/**
 * What a deposit holding a receipt means for the receipt itself.
 *
 * A customer payment or a sales receipt received into Undeposited Funds stays
 * there until a deposit takes it: the deposit's entry credits Undeposited
 * Funds for the receipt's amount and debits the bank. From then on the two
 * have to agree. Voiding the receipt, or changing its amount or the account it
 * was received into, would leave the bank holding money for a sale that is
 * gone or is another size, with Undeposited Funds out by the difference, and
 * nothing in the ledger check to notice. So those are refused while a deposit
 * that still stands (a draft or posted one, not voided or deleted) holds the
 * receipt; anything else about the receipt can still be edited.
 *
 * Both checks lock the receipt's row first, the row
 * DepositPoster::ensureReceiptLinesDepositable() locks, so a deposit taking
 * the receipt at the same moment waits and then sees it as it now is.
 */
final class DepositedReceipts
{
    /**
     * The deposit that holds the receipt, or null when none does.
     */
    public function holding(CustomerReceipt|SalesReceipt $receipt): ?Deposit
    {
        return $receipt->holdingDepositLine()->with('deposit')->first()?->deposit;
    }

    /**
     * Before a void: refuse while a deposit holds the receipt.
     *
     * @throws ReceiptOnDepositException
     */
    public function ensureNotHeld(CustomerReceipt|SalesReceipt $receipt): void
    {
        $this->lock($receipt);

        $deposit = $this->holding($receipt);

        if ($deposit === null) {
            return;
        }

        throw new ReceiptOnDepositException($receipt instanceof SalesReceipt
            ? __('This sales receipt is on deposit :no. Remove it from the deposit, or delete the deposit, first, then void the sales receipt.', ['no' => $deposit->deposit_no])
            : __('This payment is on deposit :no. Remove it from the deposit, or delete the deposit, first, then void the payment.', ['no' => $deposit->deposit_no]));
    }

    /**
     * During an edit: refuse a new amount, or a new account to receive it
     * into, while a deposit holds the receipt. $amountCents and $accountId are
     * what the receipt had before the edit; the receipt carries what it has now.
     *
     * @throws ReceiptOnDepositException
     */
    public function ensureUnchangedWhileHeld(CustomerReceipt|SalesReceipt $receipt, int $amountCents, int $accountId): void
    {
        $now = $receipt instanceof SalesReceipt ? (int) $receipt->total_cents : (int) $receipt->amount_cents;

        if ($now === $amountCents && (int) $receipt->deposit_to_account_id === $accountId) {
            return;
        }

        $deposit = $this->holding($receipt);

        if ($deposit === null) {
            return;
        }

        throw new ReceiptOnDepositException($receipt instanceof SalesReceipt
            ? __('This sales receipt is on deposit :no, so its total and the account it was received into can\'t change. Remove it from the deposit, or delete the deposit, first.', ['no' => $deposit->deposit_no])
            : __('This payment is on deposit :no, so its amount and the account it was received into can\'t change. Remove it from the deposit, or delete the deposit, first.', ['no' => $deposit->deposit_no]));
    }

    /**
     * Take the row lock a deposit takes before it puts the receipt on a line.
     */
    public function lock(CustomerReceipt|SalesReceipt $receipt): void
    {
        $receipt->newQueryWithoutScopes()->whereKey($receipt->getKey())->lockForUpdate()->value($receipt->getKeyName());
    }

    /**
     * The receipts a deposit's lines name, by kind.
     *
     * @param  iterable<DepositLine|array<string, mixed>>  $lines
     * @return array{customer: list<int>, sales: list<int>}
     */
    public static function idsOn(iterable $lines): array
    {
        $ids = ['customer' => [], 'sales' => []];

        foreach ($lines as $line) {
            if (! empty($line['customer_receipt_id'])) {
                $ids['customer'][] = (int) $line['customer_receipt_id'];
            } elseif (! empty($line['sales_receipt_id'])) {
                $ids['sales'][] = (int) $line['sales_receipt_id'];
            }
        }

        return ['customer' => array_values(array_unique($ids['customer'])), 'sales' => array_values(array_unique($ids['sales']))];
    }

    /**
     * Move the version and updated_at of receipts a deposit has just taken or
     * let go. Nothing on the receipt's own row changed, but what a client may
     * do with it did: an If-Match read before the deposit must not let a void
     * through after it, and a sync has to see the receipt again.
     *
     * @param  array{customer: list<int>, sales: list<int>}  $ids
     * @param  int  $companyId  the deposit's organization, which is the receipts' too
     */
    public function markChanged(array $ids, int $companyId): void
    {
        foreach ([CustomerReceipt::class => $ids['customer'], SalesReceipt::class => $ids['sales']] as $model => $keys) {
            if ($keys === []) {
                continue;
            }

            $instance = new $model;

            // A builder update fires no events: move the API version by hand.
            $model::withoutGlobalScopes()->whereIn($instance->getKeyName(), $keys)->toBase()->update([
                'row_version' => DB::raw('row_version + 1'),
                $instance->getUpdatedAtColumn() => $instance->freshTimestampString(),
            ]);

            // …and tell webhooks, which hear of a version move from the model.
            foreach ($keys as $key) {
                WebhookEventRecorder::captureUpdatedById($model, $companyId, $key);
            }
        }
    }

    /**
     * The receipts in one list of ids and not the other: what a rewrite of a
     * deposit's lines took or let go.
     *
     * @param  array{customer: list<int>, sales: list<int>}  $before
     * @param  array{customer: list<int>, sales: list<int>}  $after
     * @return array{customer: list<int>, sales: list<int>}
     */
    public static function changedBetween(array $before, array $after): array
    {
        // array_merge() renumbers, so each result is a plain list again.
        $difference = fn (string $kind): array => array_merge(
            array_diff($before[$kind], $after[$kind]),
            array_diff($after[$kind], $before[$kind]),
        );

        return ['customer' => $difference('customer'), 'sales' => $difference('sales')];
    }
}
