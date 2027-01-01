<?php

namespace App\Enums;

/**
 * The REST resources exposed by the v1 API. The case value is the route URI
 * segment, and resource-level scopes are expressed as `{resource}:{action}`
 * (e.g. `invoices:write`). Each resource belongs to one coarse {@see ApiAbility}
 * domain; a domain grant (e.g. `sales:write`) is a superset that satisfies every
 * resource scope under it — see CompanyApiKey::hasAbility. Webhook endpoints and
 * reports are the exceptions: they belong to none, and a key has them only by name.
 */
enum ApiResource: string
{
    // Sales / AR
    case Customers = 'customers';
    case SalesOrders = 'sales-orders';
    case Invoices = 'invoices';
    case Receipts = 'receipts';
    case SalesReceipts = 'sales-receipts';
    case CreditMemos = 'credit-memos';

    // Purchases / AP
    case Vendors = 'vendors';
    case Employees = 'employees';
    case Bills = 'bills';
    case BillPayments = 'bill-payments';

    // Banking
    case Cheques = 'cheques';
    case Deposits = 'deposits';
    case Transfers = 'transfers';
    case BankReconciliations = 'bank-reconciliations';

    // Accounting / GL
    case Accounts = 'accounts';
    case JournalEntries = 'journal-entries';
    case Assets = 'assets';
    case AssetCategories = 'asset-categories';

    // Inventory
    case Items = 'items';
    case StockAdjustments = 'stock-adjustments';

    // Tax
    case TaxCodes = 'tax-codes';
    case TaxAgencies = 'tax-agencies';
    case TaxReturns = 'tax-returns';
    case TaxReturnPayments = 'tax-return-payments';

    // Settings / Lists
    case PaymentTerms = 'payment-terms';
    case PaymentMethods = 'payment-methods';

    // What a line can be tracked under (read only)
    case Classes = 'classes';
    case Locations = 'locations';
    case Funds = 'funds';

    // Granted by name only
    case WebhookEndpoints = 'webhook-endpoints';

    // Reports (read only, granted by name)
    case Reports = 'reports';

    /**
     * The coarse domain (an ApiAbility prefix, e.g. "sales") this resource
     * belongs to, or null when it belongs to none. A domain grant is a superset
     * of every resource scope under it.
     *
     * Webhook endpoints have none. Registering one sends what happens in the
     * organization to an address of the caller's choosing for as long as it
     * stands, which is more than anyone who ticked "settings" for payment terms
     * and methods agreed to, and keys with that scope exist from before there
     * were webhooks.
     *
     * Reports have none either, because they span the domains: `reports:read`
     * opens every one, while each report also takes its own domain's scope
     * (routes/api.php), so `accounting:read` doesn't show who owes what.
     */
    public function domain(): ?string
    {
        return match ($this) {
            self::Customers, self::SalesOrders, self::Invoices, self::Receipts, self::SalesReceipts, self::CreditMemos => 'sales',
            self::Vendors, self::Employees, self::Bills, self::BillPayments => 'purchases',
            self::Cheques, self::Deposits, self::Transfers, self::BankReconciliations => 'banking',
            self::Accounts, self::JournalEntries, self::Assets, self::AssetCategories => 'accounting',
            self::Items, self::StockAdjustments => 'inventory',
            self::TaxCodes, self::TaxAgencies, self::TaxReturns, self::TaxReturnPayments => 'tax',
            self::PaymentTerms, self::PaymentMethods, self::Classes, self::Locations, self::Funds => 'settings',
            self::WebhookEndpoints, self::Reports => null,
        };
    }

    /**
     * Human-friendly label for the settings UI (e.g. "Sales orders").
     */
    public function label(): string
    {
        return match ($this) {
            self::Customers => __('Customers'),
            self::SalesOrders => __('Sales orders'),
            self::Invoices => __('Invoices'),
            self::Receipts => __('Receipts'),
            self::SalesReceipts => __('Sales receipts'),
            self::CreditMemos => __('Credit memos'),
            self::Vendors => __('Vendors'),
            self::Employees => __('Employees'),
            self::Bills => __('Bills'),
            self::BillPayments => __('Bill payments'),
            self::Cheques => __('Cheques'),
            self::Deposits => __('Deposits'),
            self::Transfers => __('Transfers'),
            self::BankReconciliations => __('Bank reconciliations'),
            self::Accounts => __('Accounts'),
            self::JournalEntries => __('Journal entries'),
            self::Assets => __('Assets'),
            self::AssetCategories => __('Asset categories'),
            self::Items => __('Items'),
            self::StockAdjustments => __('Stock adjustments'),
            self::TaxCodes => __('Tax codes'),
            self::TaxAgencies => __('Tax agencies'),
            self::TaxReturns => __('Tax returns'),
            self::TaxReturnPayments => __('Tax return payments'),
            self::PaymentTerms => __('Payment terms'),
            self::PaymentMethods => __('Payment methods'),
            self::Classes => __('Classes'),
            self::Locations => __('Locations'),
            self::Funds => __('Funds'),
            self::WebhookEndpoints => __('Webhook endpoints'),
            self::Reports => __('Reports'),
        };
    }

    /**
     * Whether the resource can only be read: it has no write scope. Reports, and
     * the classes, locations and funds people keep in the web app.
     */
    public function isReadOnly(): bool
    {
        return in_array($this, [self::Reports, self::Classes, self::Locations, self::Funds], true);
    }

    /**
     * Every resource-level scope string (`{resource}:read` and `:write`),
     * useful for validating the abilities a key may be granted.
     *
     * @return array<int, string>
     */
    public static function scopeValues(): array
    {
        $scopes = [];

        foreach (self::cases() as $resource) {
            $scopes[] = "{$resource->value}:read";

            if (! $resource->isReadOnly()) {
                $scopes[] = "{$resource->value}:write";
            }
        }

        return $scopes;
    }
}
