<?php

namespace App\Support\Translation;

/**
 * Names of records that callers translate through a variable, registered so
 * KeyExtractor sees them and lang/fr.json keeps their French. The sources keep
 * the English: it is a key there, or it is also stored on ledger entries.
 */
final class RecordCopy
{
    /**
     * App\Support\EditLocks\EditLockables::nouns(), for use inside a sentence.
     * The nouns not listed here are used as literals elsewhere.
     *
     * @return list<string>
     */
    public static function editLockNouns(): array
    {
        return [
            __('asset'),
            __('asset category'),
            __('bank rule'),
            __('budget'),
            __('class'),
            __('deadline'),
            __('deadline occurrence'),
            __('donation receipt'),
            __('form style'),
            __('fund'),
            __('invoice template'),
            __('item'),
            __('item category'),
            __('journal entry template'),
            __('location'),
            __('member'),
            __('membership level'),
            __('payment term'),
            __('payroll schedule'),
            __('record'),
            __('recurring journal entry'),
            __('recurring transaction'),
            __('role'),
            __('tax agency'),
            __('time-off policy'),
        ];
    }

    /**
     * Text a new organization's own records start with: payment terms
     * (App\Observers\CompanyObserver) and account descriptions (the defaults in
     * App\Support\Defaults, and EnableCompanyCurrency).
     *
     * @return list<string>
     */
    public static function seededText(): array
    {
        return [
            __('Due on receipt'),
            __('Period-end revaluation of open foreign balances (reversed next period).'),
            __('Principal owing on bank loans. For loan payments, split principal to this account and interest to an interest expense account.'),
            __('Realized foreign exchange gains and losses on settlement.'),
        ];
    }

    /**
     * Livewire's page links, whose view ships with the package.
     *
     * @return list<string>
     */
    public static function pagination(): array
    {
        return [
            __('Go to page :page'),
        ];
    }

    /**
     * App\Support\Currency's names.
     *
     * @return list<string>
     */
    public static function currencies(): array
    {
        return [
            __('Canadian Dollar'),
            __('US Dollar'),
            __('Euro'),
            __('British Pound'),
            __('Australian Dollar'),
            __('New Zealand Dollar'),
            __('Swiss Franc'),
            __('Japanese Yen'),
            __('Mexican Peso'),
            __('Indian Rupee'),
            __('Singapore Dollar'),
            __('Hong Kong Dollar'),
            __('Chinese Yuan'),
            __('South African Rand'),
            __('Brazilian Real'),
            __('Swedish Krona'),
            __('Norwegian Krone'),
            __('Danish Krone'),
        ];
    }

    /**
     * App\Enums\Country::regions(), where French has a name of its own. The list
     * itself stays in English for the CRA files built from it.
     *
     * @return list<string>
     */
    public static function regions(): array
    {
        return [
            __('British Columbia'),
            __('New Brunswick'),
            __('Newfoundland and Labrador'),
            __('Nova Scotia'),
            __('Northwest Territories'),
            __('Prince Edward Island'),
            __('Quebec'),
            __('England'),
            __('Scotland'),
            __('Wales'),
            __('Northern Ireland'),
            __('Isle of Man'),
        ];
    }

    /**
     * App\Enums\StockAdjustmentReason::label(), which the poster also writes
     * into the journal entry's memo.
     *
     * @return list<string>
     */
    public static function stockAdjustmentReasons(): array
    {
        return [
            __('Damage'),
            __('Opening balance'),
            __('Other'),
            __('Recount'),
            __('Shrinkage'),
            __('Write-off'),
        ];
    }

    /**
     * What an import will do with a row, as its preview shows. The importers keep
     * the English, which some of them count by.
     *
     * @return list<string>
     */
    public static function importActions(): array
    {
        return [
            __('create'),
            __('left out (no such item type)'),
            __('left out (price is a percentage)'),
            __('merge'),
            __('remove'),
            __('skip (exists)'),
            __('unchanged'),
            __('update'),
        ];
    }

    /**
     * A table group of App\Services\Backup\BackupTableRegistry, as the restore
     * preview heads its record count.
     */
    public static function backupGroup(string $group): string
    {
        return match ($group) {
            'assets' => __('Fixed assets'),
            'core' => __('Core'),
            'deadlines' => __('Deadlines'),
            'gl' => __('General ledger'),
            'inventory' => __('Inventory'),
            'payroll' => __('Payroll'),
            'polymorphic' => __('Attachments'),
            'purchases' => __('Purchases'),
            'reconciliation' => __('Reconciliation'),
            'recurring' => __('Recurring'),
            'sales' => __('Sales'),
            'tax' => __('Tax'),
            'user_affordances' => __('People and preferences'),
            default => ucfirst($group),
        };
    }

    /**
     * App\Services\Reporting\VendorActivityBuilder::DOCUMENTS and
     * ContactStatementBuilder::DOCUMENT_META.
     *
     * @return list<string>
     */
    public static function statementDocuments(): array
    {
        return [
            __('Bill'),
            __('Bill Payment'),
            __('Cheque'),
            __('Credit Memo'),
            __('Deposit'),
            __('Expense'),
            __('Invoice'),
            __('Payment'),
            __('Receipt'),
            __('Vendor Credit'),
        ];
    }

    /**
     * A sales-tax line's document, for display. ReportCalculator writes the
     * label in English ("Void of Invoice INV-12") and a filed return keeps it.
     */
    public static function taxDocument(string $label): string
    {
        if (str_starts_with($label, 'Void of ')) {
            return __('Void of :document', ['document' => self::taxDocument(substr($label, 8))]);
        }

        if (preg_match('/^Tax return (.+) adjustments$/u', $label, $match) === 1) {
            return __('Tax return :no adjustments', ['no' => $match[1]]);
        }

        $names = [
            'Invoice' => __('Invoice'),
            'Bill' => __('Bill'),
            'Cheque' => __('Cheque'),
            'Sales receipt' => __('Sales receipt'),
            'Credit memo' => __('Credit memo'),
            'Vendor credit' => __('Vendor credit'),
            'Expense' => __('Expense'),
            'Deposit' => __('Deposit'),
            'Tax payment' => __('Tax payment'),
            'Opening balance' => __('Opening balance'),
            'Journal' => __('Journal'),
        ];

        foreach ($names as $english => $translated) {
            if ($label === $english || str_starts_with($label, $english.' ')) {
                return $translated.substr($label, strlen($english));
            }
        }

        return $label;
    }
}
