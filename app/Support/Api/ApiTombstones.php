<?php

namespace App\Support\Api;

use App\Models\Account;
use App\Models\ApiTombstone;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\BankReconciliation;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\SalesOrder;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Models\Transfer;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookEventRecorder;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes the tombstones GET /api/v1/deletions lists. Every API model records
 * its own on delete (RecordsApiTombstones); recordJournalEntries() covers the
 * entries TransactionDeleter removes with a builder delete, which fires no
 * model events. A restored soft-deleted record takes its tombstone back.
 *
 * A tombstone written here is also what webhooks report as
 * `<resource>.deleted` (WebhookEventRecorder), and a restore as `.updated`.
 */
final class ApiTombstones
{
    /**
     * The API resource each model is served as, and the column holding its
     * document number (null for list records). Contacts map to their roles.
     *
     * @var array<class-string<Model>, array{0: string|null, 1: string|null}>
     */
    public const array MODELS = [
        Account::class => ['accounts', null],
        Asset::class => ['assets', 'asset_no'],
        AssetCategory::class => ['asset-categories', null],
        BankReconciliation::class => ['bank-reconciliations', null],
        Bill::class => ['bills', 'bill_no'],
        BillPayment::class => ['bill-payments', 'payment_no'],
        Cheque::class => ['cheques', 'cheque_no'],
        Contact::class => [null, null],
        CreditMemo::class => ['credit-memos', 'credit_memo_no'],
        CustomerReceipt::class => ['receipts', 'receipt_no'],
        Deposit::class => ['deposits', 'deposit_no'],
        Invoice::class => ['invoices', 'invoice_no'],
        Item::class => ['items', null],
        JournalEntry::class => ['journal-entries', 'entry_no'],
        PaymentMethod::class => ['payment-methods', null],
        PaymentTerm::class => ['payment-terms', null],
        SalesOrder::class => ['sales-orders', 'order_no'],
        SalesReceipt::class => ['sales-receipts', 'sales_receipt_no'],
        StockAdjustment::class => ['stock-adjustments', 'adjustment_no'],
        TaxAgency::class => ['tax-agencies', null],
        TaxCode::class => ['tax-codes', null],
        TaxReturn::class => ['tax-returns', 'tax_return_no'],
        TaxReturnPayment::class => ['tax-return-payments', 'payment_no'],
        Transfer::class => ['transfers', 'transfer_no'],
        WebhookEndpoint::class => ['webhook-endpoints', null],
    ];

    /**
     * The contact flag behind each of the three resources a contact is served as.
     *
     * @var array<string, string>
     */
    public const array CONTACT_ROLES = [
        'is_customer' => 'customers',
        'is_vendor' => 'vendors',
        'is_employee' => 'employees',
    ];

    public static function record(Model $model): void
    {
        $companyId = $model->getAttribute('company_id');

        if ($companyId === null || ! isset(self::MODELS[$model::class])) {
            return;
        }

        [, $numberColumn] = self::MODELS[$model::class];
        $now = now();
        $rows = [];

        foreach (self::resourcesFor($model) as $resource) {
            $rows[] = [
                'company_id' => (int) $companyId,
                'resource' => $resource,
                'resource_id' => (int) $model->getKey(),
                'document_number' => $numberColumn === null ? null : self::number($model->getAttribute($numberColumn)),
                'deleted_at' => $now,
            ];
        }

        // Nothing inserted means the record already had its tombstone (a
        // soft-deleted record deleted for good): it was reported then.
        if ($rows !== [] && ApiTombstone::query()->insertOrIgnore($rows) > 0) {
            WebhookEventRecorder::capture($model, WebhookEvents::DELETED);
        }
    }

    /**
     * @param  list<int>  $entryIds
     */
    public static function recordJournalEntries(int $companyId, array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        $now = now();
        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $entryIds)
            ->get(['id', 'entry_no', 'row_version']);

        $rows = $entries->map(fn (JournalEntry $entry): array => [
            'company_id' => $companyId,
            'resource' => 'journal-entries',
            'resource_id' => (int) $entry->id,
            'document_number' => self::number($entry->entry_no),
            'deleted_at' => $now,
        ])->all();

        if ($rows !== [] && ApiTombstone::query()->insertOrIgnore($rows) > 0) {
            foreach ($entries as $entry) {
                WebhookEventRecorder::captureDeleted($companyId, 'journal-entries', (int) $entry->id, self::number($entry->entry_no), (int) $entry->row_version);
            }
        }
    }

    public static function forget(Model $model): void
    {
        $companyId = $model->getAttribute('company_id');

        if ($companyId === null || ! isset(self::MODELS[$model::class])) {
            return;
        }

        ApiTombstone::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('resource', self::resourcesFor($model, everyRole: true))
            ->where('resource_id', $model->getKey())
            ->delete();

        WebhookEventRecorder::capture($model, WebhookEvents::UPDATED, revive: true);
    }

    /**
     * The record's document number as the API reports it, or null for a list
     * record (and for a model the API doesn't serve).
     */
    public static function documentNumber(Model $model): ?string
    {
        $numberColumn = self::MODELS[$model::class][1] ?? null;

        return $numberColumn === null ? null : self::number($model->getAttribute($numberColumn));
    }

    /**
     * @return list<string>
     */
    private static function resourcesFor(Model $model, bool $everyRole = false): array
    {
        if ($model instanceof Contact) {
            return array_values(array_filter(array_map(
                fn (string $flag, string $resource): ?string => ($everyRole || $model->getAttribute($flag)) ? $resource : null,
                array_keys(self::CONTACT_ROLES),
                self::CONTACT_ROLES,
            )));
        }

        return [(string) self::MODELS[$model::class][0]];
    }

    private static function number(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : mb_substr((string) $value, 0, 255);
    }
}
