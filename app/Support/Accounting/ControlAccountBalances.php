<?php

namespace App\Support\Accounting;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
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
     * @param  list<int>  $exceptEntryIds  journal entries to leave out: those of the payment being edited
     * @return array<int, array<string, array{home: int, foreign: int}>> contact id => role => balance
     */
    public static function byContact(int $companyId, ?array $contactIds = null, array $exceptEntryIds = []): array
    {
        return $contactIds === [] ? [] : self::sums($companyId, fn (Builder $lines) => $lines
            ->where('is_posted', true)
            ->when(
                $contactIds === null,
                fn (Builder $query) => $query->whereNotNull('contact_id'),
                fn (Builder $query) => $query->whereIntegerInRaw('contact_id', $contactIds ?? []),
            )
            ->when($exceptEntryIds !== [], fn (Builder $query) => $query->whereNotIn('journal_entry_id', $exceptEntryIds)));
    }

    /**
     * What each contact is owed in home cents for reimbursements. They are owed on
     * {@see Account::scopeEmployeeReimbursementsPayable()}, the account BillPoster
     * and BillPaymentPoster settle them against, not on Accounts Payable, so
     * neither byContact() nor `ap_balance_cents` has them. A contact with no line
     * there is absent.
     *
     * @param  list<int>  $contactIds
     * @param  list<int>  $exceptEntryIds  as byContact()
     * @return array<int, int> contact id => cents owed, negative for an advance or overpayment
     */
    public static function reimbursements(int $companyId, array $contactIds, array $exceptEntryIds = []): array
    {
        if ($contactIds === []) {
            return [];
        }

        $accountIds = Account::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $companyId)
            ->employeeReimbursementsPayable()
            ->pluck('id');

        return $accountIds->isEmpty() ? [] : DB::table('journal_lines')
            ->whereIn('account_id', $accountIds)
            ->where('is_posted', true)
            ->whereIntegerInRaw('contact_id', $contactIds)
            ->when($exceptEntryIds !== [], fn (Builder $query) => $query->whereNotIn('journal_entry_id', $exceptEntryIds))
            ->groupBy('contact_id')
            ->selectRaw('contact_id, SUM(credit_cents - debit_cents) as owed')
            ->pluck('owed', 'contact_id')
            ->map(fn ($cents): int => (int) $cents)
            ->all();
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
     * new charge doesn't look as if credit had been used. Only what is in the
     * contact's own currency counts ({@see ContactCurrency}), with what payments
     * applied across currencies did to it ({@see ContactCurrency::settledAcross()}).
     *
     * A charge is whatever adds to the balance and is neither one of DOCUMENTS
     * nor a refund that says which credit it pays back: a manual or recurring
     * entry, a cheque, expense or deposit line on the control account, a grant
     * award, an entry from an imported history. Nobody can tell from such a line
     * whether it charged the contact or paid credit back, so it counts as a
     * charge. An entry and what reverses it are taken together, however often: an
     * accrual that was reversed charges nothing, a write-off that was reversed is
     * credit gone, and one whose reversal was reversed too is credit again.
     *
     * @param  list<int>  $contactIds
     * @return array<int, array<string, array{home: int, foreign: int}>> as byContact()
     */
    public static function withoutCharges(Company $company, array $contactIds): array
    {
        $balances = $contactIds === [] ? [] : self::sums((int) $company->id, fn (Builder $lines) => ContactCurrency::controlLines($lines, $company)
            ->where('is_posted', true)
            ->whereIntegerInRaw('contact_id', $contactIds));

        foreach ([ControlAccountRoles::CUSTOMER, ControlAccountRoles::VENDOR] as $role) {
            foreach (ContactCurrency::settledAcross($company, $role, $contactIds) as $contactId => $across) {
                $balances[$contactId][$role] ??= ['home' => 0, 'foreign' => 0];
                $balances[$contactId][$role][$across['unit']] += $across['cents'];
            }
        }

        foreach (self::charges($company, $contactIds) as $contactId => $roles) {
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
    private static function charges(Company $company, array $contactIds): array
    {
        $accounts = self::accounts((int) $company->id);
        $charges = [];

        foreach (self::DOCUMENTS as $role => $documents) {
            $accountIds = array_keys($accounts, $role, true);

            if ($accountIds === [] || $contactIds === []) {
                continue;
            }

            foreach (self::undocumented($company, $documents, $role, $accountIds, $contactIds) as $contactId => $nets) {
                foreach ($nets as $net) {
                    $charge = $charges[$contactId][$role] ?? ['home' => 0, 'foreign' => 0];
                    $charges[$contactId][$role] = [
                        'home' => $charge['home'] + max(0, $net['home']),
                        'foreign' => $charge['foreign'] + max(0, $net['foreign']),
                    ];
                }
            }
        }

        return $charges;
    }

    /**
     * What each entry no document tells about adds to the contacts' balances,
     * together with the entry that reverses it, the one that reverses that, and
     * so on: they count as one, under the first of them. Only the sums that may
     * come to a charge are given.
     *
     * @param  list<class-string>  $documents  one role's DOCUMENTS
     * @param  list<int>  $accountIds
     * @param  list<int>  $contactIds
     * @return array<int, array<int, array{home: int, foreign: int}>> contact id => first entry id => net
     */
    private static function undocumented(Company $company, array $documents, string $role, array $accountIds, array $contactIds): array
    {
        // What the line adds to the balance: a debit on a receivable, a credit on a payable.
        [$home, $foreign] = $role === ControlAccountRoles::CUSTOMER
            ? ['SUM(l.debit_cents - l.credit_cents)', 'SUM(l.foreign_debit_cents - l.foreign_credit_cents)']
            : ['SUM(l.credit_cents - l.debit_cents)', 'SUM(l.foreign_credit_cents - l.foreign_debit_cents)'];

        // An entry is summed with the one it reverses.
        $sums = fn (): Builder => DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('journal_entries as origin', 'origin.id', '=', DB::raw('COALESCE(e.reverses_entry_id, e.id)'))
            ->whereIn('l.account_id', $accountIds)
            ->where('l.is_posted', true)
            ->whereIntegerInRaw('l.contact_id', $contactIds)
            ->tap(fn (Builder $query) => ContactCurrency::controlLines($query, $company, 'l'))
            ->tap(fn (Builder $query) => self::withoutDocuments($query, $documents))
            ->groupBy('l.contact_id', 'origin.id', 'origin.reverses_entry_id')
            ->selectRaw("l.contact_id as contact_id, origin.id as entry_id, origin.reverses_entry_id as reverses_id, {$home} as home, {$foreign} as foreign_units");

        $rows = $sums()->havingRaw("{$home} > 0 OR {$foreign} > 0 OR origin.reverses_entry_id IS NOT NULL")->get();

        // A reversal that was itself reversed is rare. Its sum belongs to the
        // first entry of its chain, whose own wasn't read if it takes away.
        $first = self::firstEntries($rows->whereNotNull('reverses_id')->pluck('reverses_id', 'entry_id')->all(), $documents);

        if ($first !== []) {
            $rows = $rows->concat($sums()->whereIntegerInRaw('origin.id', array_values(array_unique($first)))->get())
                ->unique(fn (object $row): string => $row->contact_id.':'.$row->entry_id);
        }

        $nets = [];

        foreach ($rows as $row) {
            $entryId = $first[(int) $row->entry_id] ?? (int) $row->entry_id;
            $net = $nets[(int) $row->contact_id][$entryId] ?? ['home' => 0, 'foreign' => 0];
            $nets[(int) $row->contact_id][$entryId] = [
                'home' => $net['home'] + (int) $row->home,
                'foreign' => $net['foreign'] + (int) $row->foreign_units,
            ];
        }

        return $nets;
    }

    /**
     * The first entry of the chain each reversal belongs to. A chain starts after
     * a document's entry and its void, which the document tells about: whatever
     * reverses that void is an entry of its own.
     *
     * @param  array<int, int>  $reverses  entry id => the entry it reverses
     * @param  list<class-string>  $documents
     * @return array<int, int> entry id => first entry id
     */
    private static function firstEntries(array $reverses, array $documents): array
    {
        $parents = [];

        for ($step = $reverses; $step !== []; $step = $next) {
            $found = self::withoutDocuments(DB::table('journal_entries as origin'), $documents)
                ->whereIntegerInRaw('origin.id', array_values(array_unique($step)))
                ->pluck('origin.reverses_entry_id', 'origin.id');
            $next = [];

            foreach ($step as $entryId => $reversedId) {
                if (! $found->has($reversedId)) {
                    continue;
                }

                $parents[$entryId] = (int) $reversedId;

                if ($found[$reversedId] !== null && ! isset($parents[$reversedId]) && ! isset($step[$reversedId])) {
                    $next[(int) $reversedId] = (int) $found[$reversedId];
                }
            }
        }

        return array_map(function (int $entryId) use ($parents): int {
            while (isset($parents[$entryId])) {
                $entryId = $parents[$entryId];
            }

            return $entryId;
        }, $parents);
    }

    /**
     * Leave out the entries (as `origin`) of these documents, and of the cheques
     * that pay back a credit memo or a payment.
     *
     * @param  list<class-string>  $documents
     */
    private static function withoutDocuments(Builder $query, array $documents): Builder
    {
        return $query
            ->where(fn (Builder $source) => $source->whereNull('origin.source_type')->orWhereNotIn('origin.source_type', $documents))
            ->whereNotExists(fn (Builder $refund) => $refund->selectRaw('1')
                ->from('cheques as c')
                ->whereColumn('c.id', 'origin.source_id')
                ->where('origin.source_type', Cheque::class)
                ->where(fn (Builder $credit) => $credit->whereNotNull('c.credit_memo_id')->orWhereNotNull('c.refunded_receipt_id')));
    }
}
