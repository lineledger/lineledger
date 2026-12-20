<?php

namespace App\Support\Accounting;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\VendorCredit;
use App\Scopes\CompanyScope;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\ContactBalances;
use App\Services\Posting\InvoiceReconciler;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What customers owe and vendors are owed on the posted ledger: the balance of
 * an organization's A/R and A/P control accounts per contact, every date and
 * every currency's control account included. The same figure
 * {@see Contact::recomputeArBalance()} and {@see Contact::recomputeApBalance()}
 * work out for one contact, for many at once.
 *
 * {@see ContactBalances} keeps the cached balances equal to it; the reconcilers
 * ({@see InvoiceReconciler}, {@see BillReconciler}) hold documents against it.
 */
final class ControlAccountBalances
{
    /**
     * What the entries of these documents do to a control account is told by the
     * documents: an invoice is owed, a payment or credit memo settles, and a
     * negative payment refunds what one of them held.
     */
    private const DOCUMENTS = [
        ControlAccountRoles::CUSTOMER => [Invoice::class, CustomerReceipt::class, CreditMemo::class],
        ControlAccountRoles::VENDOR => [Bill::class, BillPayment::class, VendorCredit::class],
    ];

    /**
     * Every A/R and A/P account of the organization, whichever one is bound.
     *
     * @return array<int, string> account id => ControlAccountRoles::CUSTOMER or VENDOR
     */
    public static function accounts(int $companyId): array
    {
        $roles = [];

        foreach ([ControlAccountRoles::CUSTOMER => AccountSubtype::AccountsReceivable, ControlAccountRoles::VENDOR => AccountSubtype::AccountsPayable] as $role => $subtype) {
            $ids = Account::query()
                ->withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $companyId)
                ->where('subtype', $subtype->value)
                ->pluck('id');

            foreach ($ids as $id) {
                $roles[(int) $id] = $role;
            }
        }

        return $roles;
    }

    /**
     * Each contact's balance in home cents and in foreign units, positive for
     * money owed: by the customer on a receivable, to the vendor on a payable.
     * A contact with no line on a control account is absent.
     *
     * @param  list<int>|null  $contactIds  null for everyone
     * @return array<int, array<string, array{home: int, foreign: int}>> contact id => role => balance
     */
    public static function byContact(int $companyId, ?array $contactIds = null): array
    {
        return $contactIds === [] ? [] : self::sums($companyId, fn (Builder $lines) => $lines
            ->where('is_posted', true)
            ->when(
                $contactIds === null,
                fn (Builder $query) => $query->whereNotNull('contact_id'),
                fn (Builder $query) => $query->whereIntegerInRaw('contact_id', $contactIds ?? []),
            ));
    }

    /**
     * What one entry's saved lines do to each contact's balance.
     *
     * @return array<int, array<string, array{home: int, foreign: int}>> as byContact()
     */
    public static function ofEntry(int $companyId, int $entryId): array
    {
        return self::sums($companyId, fn (Builder $lines) => $lines
            ->where('journal_entry_id', $entryId)
            ->whereNotNull('contact_id'));
    }

    /**
     * @param  Closure(Builder): mixed  $which  narrows the journal lines to add up
     * @return array<int, array<string, array{home: int, foreign: int}>> as byContact()
     */
    private static function sums(int $companyId, Closure $which): array
    {
        $roles = self::accounts($companyId);

        if ($roles === []) {
            return [];
        }

        $rows = DB::table('journal_lines')
            ->whereIn('account_id', array_keys($roles))
            ->tap($which)
            ->groupBy('contact_id', 'account_id')
            ->selectRaw('contact_id, account_id, SUM(debit_cents - credit_cents) as home, SUM(foreign_debit_cents - foreign_credit_cents) as foreign_units')
            ->get();

        $balances = [];

        foreach ($rows as $row) {
            $role = $roles[(int) $row->account_id];
            // A payable is a credit balance.
            $sign = $role === ControlAccountRoles::CUSTOMER ? 1 : -1;

            $balance = $balances[(int) $row->contact_id][$role] ?? ['home' => 0, 'foreign' => 0];
            $balances[(int) $row->contact_id][$role] = [
                'home' => $balance['home'] + $sign * (int) $row->home,
                'foreign' => $balance['foreign'] + $sign * (int) $row->foreign_units,
            ];
        }

        return $balances;
    }

    /**
     * {@see byContact()} without the charges no invoice or bill stands for: what
     * is left is the documents' own, less the credit that has settled them. So
     * the documents' total less this is the credit the contact still holds, and a
     * new charge doesn't look as if credit had been used.
     *
     * A charge is whatever adds to the balance and is neither one of DOCUMENTS
     * nor a refund that says which credit it pays back: a manual or recurring
     * entry, a cheque, expense or deposit line on the control account, a grant
     * award, an entry from an imported history. Nobody can tell from such a line
     * whether it charged the contact or paid credit back, so it counts as a
     * charge. An entry and what reverses it are taken together: an accrual that
     * was reversed charges nothing, a write-off that was reversed is credit gone.
     *
     * @param  list<int>  $contactIds
     * @return array<int, array<string, array{home: int, foreign: int}>> as byContact()
     */
    public static function withoutCharges(int $companyId, array $contactIds): array
    {
        $balances = self::byContact($companyId, $contactIds);

        foreach (self::charges($companyId, $contactIds) as $contactId => $roles) {
            foreach ($roles as $role => $charge) {
                $balances[$contactId][$role] = [
                    'home' => ($balances[$contactId][$role]['home'] ?? 0) - $charge['home'],
                    'foreign' => ($balances[$contactId][$role]['foreign'] ?? 0) - $charge['foreign'],
                ];
            }
        }

        return $balances;
    }

    /**
     * @param  list<int>  $contactIds
     * @return array<int, array<string, array{home: int, foreign: int}>> as byContact()
     */
    private static function charges(int $companyId, array $contactIds): array
    {
        $accounts = self::accounts($companyId);
        $charges = [];

        foreach (self::DOCUMENTS as $role => $documents) {
            $accountIds = array_keys($accounts, $role, true);

            if ($accountIds === [] || $contactIds === []) {
                continue;
            }

            // What the line adds to the balance: a debit on a receivable, a credit on a payable.
            [$home, $foreign] = $role === ControlAccountRoles::CUSTOMER
                ? ['SUM(l.debit_cents - l.credit_cents)', 'SUM(l.foreign_debit_cents - l.foreign_credit_cents)']
                : ['SUM(l.credit_cents - l.debit_cents)', 'SUM(l.foreign_credit_cents - l.foreign_debit_cents)'];

            $rows = DB::table('journal_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                // The entry this one reverses, or itself.
                ->leftJoin('journal_entries as origin', 'origin.id', '=', DB::raw('COALESCE(e.reverses_entry_id, e.id)'))
                ->whereIn('l.account_id', $accountIds)
                ->where('l.is_posted', true)
                ->whereIntegerInRaw('l.contact_id', $contactIds)
                ->where(fn (Builder $query) => $query->whereNull('origin.source_type')->orWhereNotIn('origin.source_type', $documents))
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')
                    ->from('cheques as c')
                    ->whereColumn('c.id', 'origin.source_id')
                    ->where('origin.source_type', Cheque::class)
                    ->where(fn (Builder $refund) => $refund->whereNotNull('c.credit_memo_id')->orWhereNotNull('c.refunded_receipt_id')))
                ->groupByRaw('l.contact_id, COALESCE(e.reverses_entry_id, e.id)')
                ->havingRaw("{$home} > 0 OR {$foreign} > 0")
                ->selectRaw("l.contact_id as contact_id, {$home} as home, {$foreign} as foreign_units")
                ->get();

            foreach ($rows as $row) {
                $charge = $charges[(int) $row->contact_id][$role] ?? ['home' => 0, 'foreign' => 0];
                $charges[(int) $row->contact_id][$role] = [
                    'home' => $charge['home'] + max(0, (int) $row->home),
                    'foreign' => $charge['foreign'] + max(0, (int) $row->foreign_units),
                ];
            }
        }

        return $charges;
    }
}
