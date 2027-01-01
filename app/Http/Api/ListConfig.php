<?php

namespace App\Http\Api;

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\AssetStatus;
use App\Enums\BankReconciliationStatus;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\ChequeStatus;
use App\Enums\CreditMemoStatus;
use App\Enums\DepositStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ItemType;
use App\Enums\ReceiptStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SalesReceiptStatus;
use App\Enums\TaxReturnPaymentStatus;
use App\Enums\TaxReturnStatus;
use App\Enums\TransferStatus;
use App\Enums\WebhookEndpointStatus;
use BackedEnum;
use InvalidArgumentException;

/**
 * How each /api/v1 list endpoint filters, searches and sorts, in one place.
 * The controllers pass ListConfig::for('{resource}') to applyApiListFilters,
 * and OpenApiSpecTest checks that the spec's `sort` and `status` enums, its
 * "Searches: …" phrase and its filter parameters say exactly what is here, so
 * the two can't drift.
 *
 * Per resource:
 *  - date_column:   what ?from / ?to filter (absent: no date filter)
 *  - status:        the status enum ?status filters on (absent: no status filter)
 *  - status_values: the stored values ?status accepts, when narrower than the
 *                   enum (a sales order's partial/closed are derived, never stored)
 *  - search:        the columns ?search matches with LIKE
 *  - filters:       exact-match filters, query parameter (also the column) =>
 *                   a ListFilter kind, or an enum class for one or several of
 *                   its values. A value a filter can't use is a 422. A list
 *                   whose records carry their own number (`…_no`), a reference,
 *                   `contact_id` or `is_active` takes it as a filter
 *                   (OpenApiSpecTest).
 *  - sortable:      the columns ?sort accepts
 *  - default_sort:  [column, direction] when ?sort is absent (default id desc)
 */
final class ListConfig
{
    /**
     * @var array<string, array{date_column?: string, status?: class-string<BackedEnum>, status_values?: list<string>, search: list<string>, filters?: array<string, ListFilter|class-string<BackedEnum>>, sortable: list<string>, default_sort?: array{0: string, 1: string}}>
     */
    private const array LISTS = [
        // customers, vendors and employees share one contact list.
        'contacts' => [
            'search' => ['display_name', 'company_name', 'email', 'account_no'],
            'filters' => ['email' => ListFilter::Text, 'account_no' => ListFilter::Text, 'is_active' => ListFilter::Boolean],
            'sortable' => ['display_name', 'created_at', 'id'],
            'default_sort' => ['display_name', 'asc'],
        ],
        'sales-orders' => [
            'date_column' => 'order_date',
            'status' => SalesOrderStatus::class,
            'status_values' => ['open', 'cancelled'],
            'search' => ['order_no', 'memo'],
            'filters' => ['order_no' => ListFilter::Text, 'contact_id' => ListFilter::Id],
            'sortable' => ['order_date', 'expected_date', 'order_no', 'total_cents', 'id'],
        ],
        'invoices' => [
            'date_column' => 'invoice_date',
            'status' => InvoiceStatus::class,
            'search' => ['invoice_no', 'memo'],
            'filters' => ['invoice_no' => ListFilter::Text, 'contact_id' => ListFilter::Id],
            'sortable' => ['invoice_date', 'due_date', 'invoice_no', 'total_cents', 'id'],
        ],
        'receipts' => [
            'date_column' => 'receipt_date',
            'status' => ReceiptStatus::class,
            'search' => ['receipt_no', 'reference', 'memo'],
            'filters' => ['receipt_no' => ListFilter::Text, 'reference' => ListFilter::Text, 'contact_id' => ListFilter::Id],
            'sortable' => ['receipt_date', 'receipt_no', 'amount_cents', 'id'],
        ],
        // A paid sale with no invoice; `receipts` above are payments against invoices.
        'sales-receipts' => [
            'date_column' => 'receipt_date',
            'status' => SalesReceiptStatus::class,
            'search' => ['sales_receipt_no', 'reference', 'memo'],
            'filters' => ['sales_receipt_no' => ListFilter::Text, 'reference' => ListFilter::Text, 'contact_id' => ListFilter::Id],
            'sortable' => ['receipt_date', 'sales_receipt_no', 'total_cents', 'id'],
        ],
        'credit-memos' => [
            'date_column' => 'credit_memo_date',
            'status' => CreditMemoStatus::class,
            'search' => ['credit_memo_no', 'memo'],
            'filters' => ['credit_memo_no' => ListFilter::Text, 'contact_id' => ListFilter::Id],
            'sortable' => ['credit_memo_date', 'credit_memo_no', 'total_cents', 'id'],
        ],
        'bills' => [
            'date_column' => 'bill_date',
            'status' => BillStatus::class,
            'search' => ['bill_no', 'vendor_reference', 'memo'],
            'filters' => ['bill_no' => ListFilter::Text, 'vendor_reference' => ListFilter::Text, 'contact_id' => ListFilter::Id],
            'sortable' => ['bill_date', 'due_date', 'bill_no', 'total_cents', 'id'],
        ],
        'bill-payments' => [
            'date_column' => 'payment_date',
            'status' => BillPaymentStatus::class,
            'search' => ['payment_no', 'reference', 'memo'],
            'filters' => ['payment_no' => ListFilter::Text, 'reference' => ListFilter::Text, 'contact_id' => ListFilter::Id],
            'sortable' => ['payment_date', 'payment_no', 'amount_cents', 'id'],
        ],
        'cheques' => [
            'date_column' => 'cheque_date',
            'status' => ChequeStatus::class,
            'search' => ['cheque_no', 'payee_name', 'memo'],
            'filters' => ['cheque_no' => ListFilter::Text],
            'sortable' => ['cheque_date', 'cheque_no', 'amount_cents', 'id'],
        ],
        'deposits' => [
            'date_column' => 'deposit_date',
            'status' => DepositStatus::class,
            'search' => ['deposit_no', 'memo'],
            'filters' => ['deposit_no' => ListFilter::Text],
            'sortable' => ['deposit_date', 'deposit_no', 'amount_cents', 'id'],
        ],
        'transfers' => [
            'date_column' => 'transfer_date',
            'status' => TransferStatus::class,
            'search' => ['transfer_no', 'memo'],
            'filters' => ['transfer_no' => ListFilter::Text],
            'sortable' => ['transfer_date', 'transfer_no', 'from_amount_cents', 'id'],
        ],
        'bank-reconciliations' => [
            'date_column' => 'statement_date',
            'status' => BankReconciliationStatus::class,
            'search' => [],
            'sortable' => ['statement_date', 'completed_at', 'id'],
            'default_sort' => ['statement_date', 'desc'],
        ],
        // balance_cents sorts only for a key whose creator may view balances;
        // otherwise it is ignored like any unknown column (AccountController).
        'accounts' => [
            'search' => ['code', 'name'],
            'filters' => ['type' => AccountType::class, 'subtype' => AccountSubtype::class, 'is_active' => ListFilter::Boolean],
            'sortable' => ['code', 'name', 'balance_cents', 'id'],
            'default_sort' => ['code', 'asc'],
        ],
        'journal-entries' => [
            'date_column' => 'entry_date',
            'search' => ['entry_no', 'memo'],
            'filters' => ['entry_no' => ListFilter::Text],
            'sortable' => ['entry_date', 'entry_no', 'id'],
            'default_sort' => ['entry_date', 'desc'],
        ],
        'items' => [
            'search' => ['name', 'sku'],
            'filters' => ['sku' => ListFilter::Text, 'type' => ItemType::class, 'is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'sku', 'default_price_cents', 'id'],
            'default_sort' => ['name', 'asc'],
        ],
        'tax-codes' => [
            'search' => ['code', 'name'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['code', 'name', 'rate_basis_points', 'id'],
            'default_sort' => ['code', 'asc'],
        ],
        'tax-agencies' => [
            'search' => ['name', 'registration_number'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'id'],
            'default_sort' => ['name', 'asc'],
        ],
        'payment-terms' => [
            'search' => ['name'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'days', 'id'],
            'default_sort' => ['days', 'asc'],
        ],
        'payment-methods' => [
            'search' => ['name'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'id'],
            'default_sort' => ['name', 'asc'],
        ],
        // What a line can be tracked under: read only, no single-record route.
        'classes' => [
            'search' => ['name'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'id'],
            'default_sort' => ['name', 'asc'],
        ],
        'locations' => [
            'search' => ['name'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'id'],
            'default_sort' => ['name', 'asc'],
        ],
        'funds' => [
            'search' => ['name'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'id'],
            'default_sort' => ['name', 'asc'],
        ],
        'webhook-endpoints' => [
            'status' => WebhookEndpointStatus::class,
            'search' => ['url', 'description'],
            'sortable' => ['created_at', 'id'],
        ],
        'tax-returns' => [
            'date_column' => 'period_end',
            'status' => TaxReturnStatus::class,
            'search' => ['tax_return_no', 'filing_reference'],
            'filters' => ['tax_return_no' => ListFilter::Text],
            'sortable' => ['period_end', 'period_start', 'tax_return_no', 'net_cents', 'id'],
        ],
        'tax-return-payments' => [
            'date_column' => 'payment_date',
            'status' => TaxReturnPaymentStatus::class,
            'search' => ['payment_no', 'reference'],
            'filters' => ['payment_no' => ListFilter::Text, 'reference' => ListFilter::Text],
            'sortable' => ['payment_date', 'payment_no', 'total_cents', 'id'],
        ],
        'assets' => [
            'date_column' => 'acquired_date',
            'status' => AssetStatus::class,
            'search' => ['asset_no', 'name', 'serial_number', 'location'],
            'filters' => ['asset_no' => ListFilter::Text, 'is_active' => ListFilter::Boolean],
            'sortable' => ['acquired_date', 'asset_no', 'name', 'cost_cents', 'id'],
        ],
        'asset-categories' => [
            'search' => ['name', 'description'],
            'filters' => ['is_active' => ListFilter::Boolean],
            'sortable' => ['name', 'created_at', 'id'],
            'default_sort' => ['name', 'asc'],
        ],
        'stock-adjustments' => [
            'date_column' => 'adjustment_date',
            'search' => ['adjustment_no', 'notes'],
            'filters' => ['adjustment_no' => ListFilter::Text],
            'sortable' => ['adjustment_date', 'adjustment_no', 'id'],
        ],
    ];

    /**
     * The list's configuration in the shape applyApiListFilters takes.
     *
     * @return array{date_column: string|null, status_column: string|null, search: list<string>, filters: array<string, array{kind: ListFilter, values: list<string>}>, sortable: list<string>, default_sort: array{0: string, 1: string}}
     */
    public static function for(string $list): array
    {
        $config = self::LISTS[$list] ?? throw new InvalidArgumentException("No list configuration for [{$list}].");

        return [
            'date_column' => $config['date_column'] ?? null,
            'status_column' => isset($config['status']) ? 'status' : null,
            'search' => $config['search'],
            'filters' => self::filters($list),
            'sortable' => $config['sortable'],
            'default_sort' => $config['default_sort'] ?? ['id', 'desc'],
        ];
    }

    /**
     * Every configured list name.
     *
     * @return list<string>
     */
    public static function lists(): array
    {
        return array_keys(self::LISTS);
    }

    /**
     * The values ?status accepts, or null when the list has no status filter.
     *
     * @return list<string>|null
     */
    public static function statusValues(string $list): ?array
    {
        $config = self::LISTS[$list] ?? throw new InvalidArgumentException("No list configuration for [{$list}].");

        if (! isset($config['status'])) {
            return null;
        }

        return $config['status_values'] ?? array_map(fn (BackedEnum $case): string => (string) $case->value, $config['status']::cases());
    }

    /**
     * The list's exact-match filters: query parameter => its kind and, for an
     * enum filter, the values it accepts (empty for the other kinds).
     *
     * @return array<string, array{kind: ListFilter, values: list<string>}>
     */
    public static function filters(string $list): array
    {
        $config = self::LISTS[$list] ?? throw new InvalidArgumentException("No list configuration for [{$list}].");

        return array_map(
            fn (ListFilter|string $filter): array => $filter instanceof ListFilter
                ? ['kind' => $filter, 'values' => []]
                : ['kind' => ListFilter::Enum, 'values' => array_map(fn (BackedEnum $case): string => (string) $case->value, $filter::cases())],
            $config['filters'] ?? [],
        );
    }

    /**
     * The list a /api/v1 collection path serves (`/vendors` → contacts).
     */
    public static function forPath(string $path): string
    {
        $resource = trim($path, '/');

        return in_array($resource, ['customers', 'vendors', 'employees'], true) ? 'contacts' : $resource;
    }
}
