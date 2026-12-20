<?php

namespace App\Services\Posting;

use App\Enums\ChequeStatus;
use App\Enums\ReceiptStatus;
use App\Models\Cheque;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\JournalLine;
use App\Support\Currency;
use Illuminate\Support\Collection;

/**
 * What a refund of a foreign-currency credit memo takes off Accounts
 * Receivable, in home cents.
 *
 * The credit memo credited its currency's receivable at its own rate, so its
 * refund takes the credit out again at that rate, whatever rate the money
 * leaves the bank at. The poster books the home-cents difference between the
 * two as a realized exchange gain or loss, as a payment does against the
 * invoices it clears.
 *
 * Each refund clears what the memo's refunds come to so far, itself included,
 * less what the others have cleared. A credit paid back in parts then rounds
 * once, not once per part, and the refund that uses up the last of it leaves
 * the receivable at zero in both currencies, whichever order they are posted,
 * voided or recorded again in.
 */
class RefundedCredit
{
    /**
     * The foreign-currency credit memo this refund pays back; null for a
     * home-currency credit memo, a payment's refund, or no refund at all.
     */
    public function foreignMemo(Cheque|CustomerReceipt $refund): ?CreditMemo
    {
        $memo = $refund->credit_memo_id === null ? null : $refund->creditMemo;

        return $memo !== null && $memo->isForeignCurrency() ? $memo : null;
    }

    /**
     * The home cents each of this refund's receivable legs clears, in order.
     *
     * @param  list<int>  $foreignCents  each leg's foreign amount, positive as it leaves the receivable
     * @return list<int>
     */
    public function homeCents(CreditMemo $memo, Cheque|CustomerReceipt $refund, int $arAccountId, array $foreignCents): array
    {
        [$foreign, $home] = $this->clearedByOthers($memo, $refund, $arAccountId);

        $cleared = [];

        foreach ($foreignCents as $cents) {
            $foreign += $cents;
            $now = Currency::toHomeCents($foreign, (string) $memo->fx_rate) - $home;
            $home += $now;
            $cleared[] = $now;
        }

        return $cleared;
    }

    /**
     * The receivable lines of one refund that clear the memo's credit: the ones
     * for its customer, as a refund cheque can carry another customer's line
     * too. A credit memo can move to another customer after it was refunded; its
     * refunds still name the one who was paid, so then it is all of them.
     *
     * @template TLine of array<string, mixed>|JournalLine
     *
     * @param  Collection<int, TLine>  $lines  the refund's lines on the receivable account
     * @return Collection<int, TLine>
     */
    public function creditLines(CreditMemo $memo, Collection $lines): Collection
    {
        $own = $lines->where('contact_id', $memo->contact_id);

        return $own->isNotEmpty() ? $own : $lines;
    }

    /**
     * What the memo's other posted refunds have taken off the receivable, read
     * from their own entries: foreign cents, then home cents.
     *
     * @return array{0: int, 1: int}
     */
    private function clearedByOthers(CreditMemo $memo, Cheque|CustomerReceipt $refund, int $arAccountId): array
    {
        $entryIds = $memo->refundCheques()
            ->where('status', ChequeStatus::Posted->value)
            ->when($refund instanceof Cheque, fn ($query) => $query->whereKeyNot($refund->getKey()))
            ->pluck('journal_entry_id')
            ->concat($memo->refundReceipts()
                ->where('status', ReceiptStatus::Posted->value)
                ->when($refund instanceof CustomerReceipt, fn ($query) => $query->whereKeyNot($refund->getKey()))
                ->pluck('journal_entry_id'))
            ->filter()
            ->all();

        $lines = JournalLine::query()
            ->whereIn('journal_entry_id', $entryIds)
            ->where('account_id', $arAccountId)
            ->get(['journal_entry_id', 'contact_id', 'debit_cents', 'credit_cents', 'foreign_debit_cents', 'foreign_credit_cents'])
            ->toBase()
            ->groupBy('journal_entry_id')
            ->flatMap(fn (Collection $entryLines): Collection => $this->creditLines($memo, $entryLines)->values());

        return [
            (int) $lines->sum('foreign_debit_cents') - (int) $lines->sum('foreign_credit_cents'),
            (int) $lines->sum('debit_cents') - (int) $lines->sum('credit_cents'),
        ];
    }
}
