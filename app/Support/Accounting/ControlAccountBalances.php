<?php

namespace App\Support\Accounting;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Contact;
use App\Scopes\CompanyScope;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\ContactBalances;
use App\Services\Posting\InvoiceReconciler;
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
        $roles = self::accounts($companyId);

        if ($roles === [] || $contactIds === []) {
            return [];
        }

        $rows = DB::table('journal_lines')
            ->whereIn('account_id', array_keys($roles))
            ->where('is_posted', true)
            ->when(
                $contactIds === null,
                fn ($query) => $query->whereNotNull('contact_id'),
                fn ($query) => $query->whereIntegerInRaw('contact_id', $contactIds ?? []),
            )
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
}
