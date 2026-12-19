<?php

namespace App\Livewire\Concerns;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Contact;
use App\Models\TaxCode;

/**
 * Picking the vendor on a purchase form (bill, expense, cheque, purchase order,
 * vendor credit, recurring bill) fills the lines from the vendor's record: the
 * Default expense account and the default taxes. Only blanks are filled, so
 * whatever is already on a line stays.
 *
 * The host declares `public array $lines`, each line carrying `account_id` and
 * `tax_code_id` and `secondary_tax_code_id`, and the updatedLines() and recalcLine() methods.
 */
trait FillsVendorLineDefaults
{
    protected function fillVendorLineDefaults(?Contact $vendor): void
    {
        if ($vendor === null) {
            return;
        }

        $taxCodeIds = TaxCode::defaultsForPurchases($vendor->default_tax_code_id, $vendor->default_secondary_tax_code_id);
        $accountId = $this->vendorDefaultAccountId($vendor);

        foreach (array_keys($this->lines) as $i) {
            // The tax goes first: the vendor's own outranks the account's default.
            $fillsTax = $taxCodeIds[0] !== null && empty($this->lines[$i]['tax_code_id']);

            if ($fillsTax) {
                [$this->lines[$i]['tax_code_id'], $this->lines[$i]['secondary_tax_code_id']] = $taxCodeIds;
            }

            if ($accountId !== null && empty($this->lines[$i]['account_id'])) {
                $this->lines[$i]['account_id'] = $accountId;

                // As if picked by hand, so the account brings its default taxes
                // and Business use %. Recalculates the line too.
                $this->updatedLines($accountId, $i.'.account_id');
            } elseif ($fillsTax) {
                $this->recalcLine($i);
            }
        }
    }

    /**
     * The vendor's default account, if a purchase line may still use it: active,
     * and neither an income nor a control account.
     */
    private function vendorDefaultAccountId(Contact $vendor): ?int
    {
        if ($vendor->default_expense_account_id === null) {
            return null;
        }

        return Account::query()
            ->whereKey($vendor->default_expense_account_id)
            ->selectableForItemAccount()
            ->where('type', '!=', AccountType::Income->value)
            ->where('is_active', true)
            ->value('id');
    }
}
