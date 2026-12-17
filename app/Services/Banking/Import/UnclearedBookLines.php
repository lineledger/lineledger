<?php

namespace App\Services\Banking\Import;

use App\Models\Account;
use App\Models\JournalLine;
use App\Services\Banking\AccountCurrencyAmounts;
use Carbon\CarbonImmutable;

/**
 * The ledger lines on a bank account that a statement line could be: posted,
 * not voided and not yet cleared, grouped by their signed book-delta in the
 * account's currency for O(1) amount lookups.
 *
 * The reversal a void posted is left out too: like the voided cheque, it never
 * reaches the bank. So, on a foreign-currency account, is a line that is zero
 * in that currency — a revaluation, which moves only the home value, or one
 * recorded without its foreign amount — since no statement line is it.
 */
final class UnclearedBookLines
{
    /**
     * @return array<int, list<array{id: int, entry_id: int, date: CarbonImmutable}>> keyed by signed cents
     */
    public function byAmount(Account $account, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $amounts = AccountCurrencyAmounts::for($account);

        $rows = $amounts->withAmounts(JournalLine::query()
            ->where('account_id', $account->id)
            ->where('is_posted', true)
            ->whereNull('cleared_at')
            ->whereNull('bank_reconciliation_id')
            ->when($from, fn ($q) => $q->whereDate('entry_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->whereDate('entry_date', '<=', $to->toDateString()))
            ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
            ->withoutUnsettledVoids())
            ->get(['id', 'journal_entry_id', 'entry_date', 'debit_cents', 'credit_cents']);

        $byAmount = [];
        foreach ($rows as $row) {
            $signed = $amounts->signedCents($row);

            if ($amounts->foreign && $signed === 0) {
                continue;
            }

            $byAmount[$signed][] = [
                'id' => (int) $row->id,
                'entry_id' => (int) $row->journal_entry_id,
                'date' => CarbonImmutable::parse($row->entry_date),
            ];
        }

        return $byAmount;
    }
}
