<?php

namespace App\Support\Access;

use App\Enums\Activity;
use App\Enums\PermissionAction;

/**
 * What each /api/v1 route needs, in the same activity terms as the web app:
 * index/show View, store Create, update Modify, destroy (void a posted
 * document, or delete a draft) Delete, and the extra actions per their
 * meaning. Each inner list is "any one of"; every list must be met.
 *
 * Read by EnsureApiPermission against the permissions of the person who
 * created the key. ApiPermissionCoverageTest fails when an API route has no
 * entry here.
 */
final class ApiRoutePermissionMap
{
    /**
     * API resource URI → activity.
     *
     * @var array<string, Activity>
     */
    public const array RESOURCES = [
        'customers' => Activity::Customers,
        'sales-orders' => Activity::SalesOrders,
        'invoices' => Activity::Invoices,
        'receipts' => Activity::Receipts,
        'sales-receipts' => Activity::SalesReceipts,
        'credit-memos' => Activity::CreditMemos,
        'vendors' => Activity::Vendors,
        'employees' => Activity::Employees,
        'bills' => Activity::Bills,
        'bill-payments' => Activity::BillPayments,
        'cheques' => Activity::Cheques,
        'deposits' => Activity::Deposits,
        'transfers' => Activity::Transfers,
        'bank-reconciliations' => Activity::Reconciliation,
        'accounts' => Activity::Accounts,
        'journal-entries' => Activity::Journal,
        'items' => Activity::Items,
        'tax-codes' => Activity::TaxCodes,
        'tax-agencies' => Activity::TaxCodes,
        'payment-terms' => Activity::OtherLists,
        'payment-methods' => Activity::OtherLists,
        'webhook-endpoints' => Activity::ApiKeys,
        'tax-returns' => Activity::TaxReturns,
        'tax-return-payments' => Activity::TaxReturns,
        'assets' => Activity::Assets,
        'asset-categories' => Activity::OtherLists,
        'stock-adjustments' => Activity::InventoryAdjustments,
    ];

    /**
     * Lists the API only reads → activity. Their records have no version, no
     * metadata and no events, so they stand apart from RESOURCES, where every
     * record has all three.
     *
     * @var array<string, Activity>
     */
    public const array READ_ONLY_LISTS = [
        'classes' => Activity::TrackingLists,
        'locations' => Activity::TrackingLists,
        'funds' => Activity::TrackingLists,
    ];

    /**
     * What the route needs, or null for a route this map doesn't cover.
     *
     * @return list<list<Requirement>>|null
     */
    /**
     * GET /reports/{name} → what the key's creator needs: the activity the web
     * report and the MCP tool ask for. The general ledger shows running
     * balances, so it also needs View balance on accounts.
     *
     * @return list<list<Requirement>>|null
     */
    private static function report(string $name): ?array
    {
        $view = fn (Activity $activity, PermissionAction $action = PermissionAction::View): array => [new Requirement($activity, $action)];

        return match ($name) {
            'trial-balance', 'profit-and-loss', 'balance-sheet', 'cash-flow' => [$view(Activity::ReportsFinancial)],
            'general-ledger' => [$view(Activity::ReportsFinancial), $view(Activity::Accounts, PermissionAction::ViewBalance)],
            'ar-aging' => [$view(Activity::ReportsSales)],
            'ap-aging' => [$view(Activity::ReportsPurchases)],
            'sales-tax' => [$view(Activity::TaxReturns)],
            default => null,
        };
    }

    public static function for(?string $routeName): ?array
    {
        if ($routeName === null || ! str_starts_with($routeName, 'api.v1.')) {
            return null;
        }

        // Checking a key needs nothing of its own: GET /me only reports what
        // the key and its creator may do (ApiKeyAccess), so any valid key may ask.
        if ($routeName === 'api.v1.me') {
            return [];
        }

        // The deletions feed needs nothing of its own: DeletionController shows
        // each row only if the key's creator may view that resource.
        if ($routeName === 'api.v1.deletions.index') {
            return [];
        }

        // Nor does a batch: each of its operations is dispatched to its own
        // route and checked against that route's entry here.
        if ($routeName === 'api.v1.batch') {
            return [];
        }

        // Swapping a connect code needs no key, so there is no creator to cap
        // yet: ExchangeConnectCode checks the approver may still create keys.
        if ($routeName === 'api.v1.connect.token') {
            return [];
        }

        $parts = explode('.', substr($routeName, strlen('api.v1.')));

        // Reports: the same activities the web reports and MCP tools ask for.
        if (count($parts) === 2 && $parts[0] === 'reports') {
            return self::report($parts[1]);
        }

        // Invoice lines are part of the invoices a member may view.
        if ($routeName === 'api.v1.invoice-lines.index') {
            return [[new Requirement(Activity::Invoices, PermissionAction::View)]];
        }

        // Refunding a sales receipt writes two more documents, and needs all
        // three: the credit memo for what is given back, and the customer
        // refund receipt that pays it back. (The 'refund' rule below is the
        // invoice's and the credit memo's, whose refund is a cheque or a receipt.)
        if ($routeName === 'api.v1.sales-receipts.refund') {
            return [
                [new Requirement(Activity::SalesReceipts, PermissionAction::Modify)],
                [new Requirement(Activity::CreditMemos, PermissionAction::Create)],
                [new Requirement(Activity::Receipts, PermissionAction::Create)],
            ];
        }

        if (count($parts) === 2 && isset(self::READ_ONLY_LISTS[$parts[0]])) {
            return $parts[1] === 'index' ? [[new Requirement(self::READ_ONLY_LISTS[$parts[0]], PermissionAction::View)]] : null;
        }

        if (count($parts) !== 2 || ! isset(self::RESOURCES[$parts[0]])) {
            return null;
        }

        [$resource, $verb] = $parts;
        $activity = self::RESOURCES[$resource];
        $on = fn (PermissionAction $action, ?Activity $other = null): array => [new Requirement($other ?? $activity, $action)];

        return match ($verb) {
            // deliveries: a webhook endpoint's delivery log.
            'index', 'show', 'deliveries' => [$on(PermissionAction::View)],
            'store' => [$on(PermissionAction::Create)],
            // ping and rotate: a webhook endpoint's test event and new secret.
            'update', 'post', 'complete', 'file', 'ping', 'rotate' => [$on(PermissionAction::Modify)],
            'destroy', 'void', 'cancel' => [$on(PermissionAction::Delete)],
            // A refund writes a refund cheque or a customer refund receipt.
            'refund' => [$on(PermissionAction::Modify), [
                new Requirement(Activity::Cheques, PermissionAction::Create),
                new Requirement(Activity::Receipts, PermissionAction::Create),
            ]],
            // Fulfilling a sales order turns it into an invoice.
            'fulfill' => [$on(PermissionAction::Modify), $on(PermissionAction::Create, Activity::Invoices)],
            default => null,
        };
    }
}
