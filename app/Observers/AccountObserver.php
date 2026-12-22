<?php

namespace App\Observers;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Support\Gifi\GifiCatalog;

class AccountObserver
{
    /**
     * Seed a sensible GIFI line from the account's subtype when none was supplied,
     * so every account (chart seeding, manual creation, imports) lands on the GIFI
     * Statement out of the box. Fully editable afterward, including clearing it.
     */
    public function creating(Account $account): void
    {
        if ($account->gifi_code === null && $account->subtype !== null) {
            $account->gifi_code = GifiCatalog::defaultForSubtype($account->subtype);
        }

        $this->assignRole($account);
    }

    public function updating(Account $account): void
    {
        if ($account->isDirty(['name', 'is_system'])) {
            $this->assignRole($account);
        }
    }

    /**
     * A system account is given its role with its seeded name, and keeps it under
     * any other. So a seeded or copied chart needs nothing more, and an account
     * whose role an upgrade couldn't work out gets it once its owner has named it
     * that again. An account that is no longer a system account loses the role.
     */
    private function assignRole(Account $account): void
    {
        if (! $account->getAttribute('is_system')) {
            if ($account->getAttribute('system_role') !== null) {
                $account->setAttribute('system_role', null);
            }

            return;
        }

        if ($account->getAttribute('system_role') !== null || ($role = AccountRole::named($account)) === null) {
            return;
        }

        $companyId = ! $account->exists && app()->bound('current_company') ? app('current_company')->id : $account->company_id;
        $taken = Account::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_system', true)
            ->where('system_role', $role->value)
            ->exists();

        if (! $taken) {
            $account->setAttribute('system_role', $role);
        }
    }

    /**
     * Keep report-section assignments consistent when an account is re-typed.
     * A section is anchored to a subtype (balance sheet) or bucket (income
     * statement); if the account's type/subtype changes so it no longer belongs
     * to its section's anchor, drop the assignment. The report would otherwise
     * route it to "Unassigned" at render time anyway — this keeps the stored
     * data clean. saveQuietly avoids re-triggering observers.
     */
    public function updated(Account $account): void
    {
        if ($account->report_section_id === null) {
            return;
        }

        if (! $account->wasChanged(['type', 'subtype'])) {
            return;
        }

        $section = $account->reportSection()->first();

        if ($section !== null && ! $section->accepts($account)) {
            $account->forceFill(['report_section_id' => null])->saveQuietly();
        }
    }
}
