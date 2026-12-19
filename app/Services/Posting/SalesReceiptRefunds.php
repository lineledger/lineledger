<?php

namespace App\Services\Posting;

use App\Actions\Sales\RefundSalesReceipt;
use App\Enums\CreditMemoStatus;
use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\SalesReceiptRefundedException;
use App\Models\CreditMemo;
use App\Models\CreditMemoLine;
use App\Models\SalesReceipt;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What its refunds mean for a sales receipt.
 *
 * A sales receipt has no receivable, so it is refunded with a credit memo
 * that is paid back at once ({@see RefundSalesReceipt}); the credit memo names
 * the receipt in credit_memos.sales_receipt_id. A refund that stands is such a
 * credit memo that isn't void. While one stands:
 *
 *  - the receipt can't be voided: the void would reverse the whole sale and
 *    leave the refund paying back money the books no longer say came in;
 *  - its total can't be edited below what the refunds come to, nor its tax
 *    below the tax they gave back, nor its date past the date of one, nor can
 *    it move to a customer other than theirs;
 *  - and the credit memo itself can't be edited up past the part of the sale
 *    its sibling refunds have left, nor to more tax than the sale charged, nor
 *    dated before the sale.
 *
 * Voiding the refund's receipt and then its credit memo frees the sales
 * receipt again. (Deleting the sales receipt is refused by its deletion
 * handler while any credit memo row still names it, void or not.)
 *
 * Each check is made with the sales receipt's row locked, the row a new refund
 * locks before it begins ({@see ReceiptRowLocks}), so one of the two goes
 * first and the other finds what it left. It looks for the refunds with a
 * locking read, because a plain one would look in its transaction's snapshot,
 * which can be older than a refund recorded while it waited.
 */
final class SalesReceiptRefunds
{
    public function __construct(private DepositedReceipts $depositedReceipts) {}

    /**
     * The refunds of the receipt that stand, oldest first, as the database now
     * has them: the same credit memos the receipt reports as its refunds, read
     * with a locking read once the receipt's own row is locked.
     *
     * Not before adding a credit memo in the same transaction: a locking read
     * that finds nothing locks the gap, and the refunds of two sales that had
     * each locked one gap would wait for each other to write in it. A new refund
     * therefore asks {@see self::ensureWithinReceipt()} once it is written.
     *
     * @return Collection<int, CreditMemo>
     */
    public function standing(SalesReceipt $receipt): Collection
    {
        return $receipt->refundCreditMemos()->lockForUpdate()->get();
    }

    /**
     * Before a void, with the receipt's row locked: refuse while a refund stands.
     *
     * @throws SalesReceiptRefundedException
     */
    public function ensureNotRefunded(SalesReceipt $receipt): void
    {
        $refunds = $this->standing($receipt);

        if ($refunds->isEmpty()) {
            return;
        }

        throw new SalesReceiptRefundedException(trans_choice(
            '{1} This sales receipt has been refunded by credit memo :numbers. Void that credit memo and its refund first, then void the sales receipt.|[2,*] This sales receipt has been refunded by credit memos :numbers. Void those credit memos and their refunds first, then void the sales receipt.',
            $refunds->count(),
            ['numbers' => $refunds->pluck('credit_memo_no')->implode(', ')],
        ));
    }

    /**
     * During an edit of the receipt, with its row locked: refuse a total below
     * what its refunds come to, or less tax than they gave back. The receipt
     * carries its new total.
     *
     * @throws SalesReceiptRefundedException
     * @throws ValidationException
     */
    public function ensureTotalCoversRefunds(SalesReceipt $receipt): void
    {
        $refunds = $this->standing($receipt);
        $refunded = (int) $refunds->sum('total_cents');

        if ($refunded === 0) {
            return;
        }

        if ((int) $receipt->total_cents >= $refunded) {
            if (($tax = $this->excessTax($receipt, $refunds)) !== null) {
                throw ValidationException::withMessages(['lines' => __(
                    'This sale would charge :charged in tax, but :refunded of tax has been refunded on it. Void its refund first if the sale needs less tax.',
                    ['charged' => Money::fromCents((int) $receipt->tax_cents)->toDecimalString(), 'refunded' => Money::fromCents($tax)->toDecimalString()],
                )]);
            }

            return;
        }

        throw new SalesReceiptRefundedException(trans_choice(
            '{1} :amount of this sales receipt has been refunded (credit memo :numbers), so its total can\'t go below that. Void that credit memo and its refund first if the sale needs to be smaller.|[2,*] :amount of this sales receipt has been refunded (credit memos :numbers), so its total can\'t go below that. Void those credit memos and their refunds first if the sale needs to be smaller.',
            $refunds->count(),
            [
                'amount' => Money::fromCents($refunded)->toDecimalString(),
                'numbers' => $refunds->pluck('credit_memo_no')->implode(', '),
            ],
        ));
    }

    /**
     * During an edit of the receipt, with its row locked: refuse a date after
     * that of a refund, which would then give the sale back before it was made.
     * Asked of the credit memo and of the card refund that pays it back, as the
     * two can come to differ. The receipt carries its new date.
     *
     * @throws ValidationException
     */
    public function ensureNotDatedAfterRefunds(SalesReceipt $receipt): void
    {
        $soldOn = $this->day($receipt->receipt_date);

        foreach ($this->standing($receipt) as $memo) {
            if ($this->day($memo->credit_memo_date) < $soldOn) {
                throw ValidationException::withMessages(['receipt_date' => __(
                    'Credit memo :no, dated :date, refunds this sales receipt, so the sale can\'t be dated after that.',
                    ['no' => $memo->credit_memo_no, 'date' => $this->day($memo->credit_memo_date)],
                )]);
            }

            foreach ($memo->refundReceipts()->where('status', '!=', ReceiptStatus::Void->value)->orderBy('id')->get() as $refund) {
                if ($this->day($refund->receipt_date) < $soldOn) {
                    throw ValidationException::withMessages(['receipt_date' => __(
                        'Refund :no, dated :date, pays this sales receipt back, so the sale can\'t be dated after that.',
                        ['no' => $refund->receipt_no, 'date' => $this->day($refund->receipt_date)],
                    )]);
                }
            }
        }
    }

    /**
     * During an edit of the receipt that changed its customer, with its row
     * locked: refuse a customer other than the one its refunds were made out to.
     * The receipt carries its new customer.
     *
     * @throws ValidationException
     */
    public function ensureCustomerKeepsRefunds(SalesReceipt $receipt): void
    {
        foreach ($this->standing($receipt) as $memo) {
            if ((int) $memo->contact_id !== (int) $receipt->contact_id) {
                throw ValidationException::withMessages(['contact_id' => __(
                    'Credit memo :no refunds this sales receipt to another customer, so the sale can\'t move. Void that credit memo and its refund first.',
                    ['no' => $memo->credit_memo_no],
                )]);
            }
        }
    }

    /**
     * The tax $refunds give back when it is more than the sale charged, else
     * null. Tax that was never charged would come off the next return. Tax is
     * rounded on each line, so a sale refunded in parts can come to a cent more
     * for each tax on a line: that much is let through.
     *
     * @param  Collection<int, CreditMemo>  $refunds
     */
    private function excessTax(SalesReceipt $receipt, Collection $refunds): ?int
    {
        $refunded = (int) $refunds->sum('tax_cents');

        if ($refunded <= (int) $receipt->tax_cents) {
            return null;
        }

        $roundings = $refunds->loadMissing('lines')->flatMap(fn (CreditMemo $memo) => $memo->lines)
            ->sum(fn (CreditMemoLine $line): int => ($line->tax_code_id === null ? 0 : 1) + ($line->secondary_tax_code_id === null ? 0 : 1));

        return $refunded > (int) $receipt->tax_cents + $roundings ? $refunded : null;
    }

    /**
     * For a new refund's credit memo, once it is tied to the sale, and during an
     * edit of one, with the sale's row locked and then its own: refuse a date
     * before the sale, a total above the part of the sale its sibling refunds
     * have left, and more tax than the sale charged. A no-op for a credit memo that refunds no sales
     * receipt, and for a void one. The credit memo carries its new date and
     * total.
     *
     * @throws SalesReceiptRefundedException
     * @throws ValidationException
     */
    public function ensureWithinReceipt(CreditMemo $memo): void
    {
        if ($memo->sales_receipt_id === null || $memo->status === CreditMemoStatus::Void) {
            return;
        }

        $receipt = SalesReceipt::query()->lockForUpdate()->find($memo->sales_receipt_id);

        if ($receipt === null) {
            return;
        }

        $soldOn = $this->day($receipt->receipt_date);

        if ($this->day($memo->credit_memo_date) < $soldOn) {
            throw ValidationException::withMessages(['credit_memo_date' => __(
                'This credit memo refunds sales receipt :no, dated :date, so it can\'t be dated before that.',
                ['no' => $receipt->sales_receipt_no, 'date' => $soldOn],
            )]);
        }

        $others = $this->standing($receipt)->reject(fn (CreditMemo $other): bool => $other->is($memo));
        $left = (int) $receipt->total_cents - (int) $others->sum('total_cents');

        if ((int) $memo->total_cents <= $left) {
            if (($tax = $this->excessTax($receipt, $others->push($memo))) !== null) {
                throw ValidationException::withMessages(['lines' => __(
                    'This sale charged :charged in tax, and its refunds would give back :refunded of tax. Refund no more tax than the sale charged.',
                    ['charged' => Money::fromCents((int) $receipt->tax_cents)->toDecimalString(), 'refunded' => Money::fromCents($tax)->toDecimalString()],
                )]);
            }

            return;
        }

        throw new SalesReceiptRefundedException(__(
            'This credit memo refunds sales receipt :no, and :amount of that sale is left to refund, so its total can\'t be more than that.',
            ['no' => $receipt->sales_receipt_no, 'amount' => Money::fromCents(max(0, $left))->toDecimalString()],
        ));
    }

    /**
     * Move the version and updated_at of a sales receipt one of whose refunds
     * was made, changed, voided or deleted. Nothing on the receipt's own row
     * changed, but what it reports (refunded_cents, its refunds) and what a
     * client may do with it did: an If-Match read before the refund must not
     * let a void through after it, and a sync has to see the receipt again.
     *
     * @param  int  $companyId  the refund's organization, which is the receipt's too
     */
    public function markChanged(int|string|null $salesReceiptId, int $companyId): void
    {
        if ($salesReceiptId === null) {
            return;
        }

        $this->depositedReceipts->markChanged(['customer' => [], 'sales' => [(int) $salesReceiptId]], $companyId);
    }

    private function day(mixed $date): string
    {
        return CarbonImmutable::parse($date)->toDateString();
    }
}
