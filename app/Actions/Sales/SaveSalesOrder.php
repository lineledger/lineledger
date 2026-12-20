<?php

namespace App\Actions\Sales;

use App\Enums\SalesDocumentKind;
use App\Enums\SalesOrderStatus;
use App\Models\SalesOrder;
use App\Services\Posting\DocumentNumberGenerator;
use App\Support\Accounting\KeptLineAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates a sales order header and its line items, recalculating
 * totals. Sales orders are non-posting (no GL hand-off) — fulfillment happens
 * later by generating invoices via {@see FulfillSalesOrder}. This is the only
 * write path for a sales order's data.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:       int
 *   sales_rep_id:     ?int     (employee credited with the sale)
 *   order_no:         ?string  (null → auto-generated)
 *   order_date:       string
 *   expected_date:    ?string
 *   ship_date:        ?string
 *   ship_via:         ?string
 *   fob:              ?string
 *   tracking_no:      ?string
 *   customer_po:      ?string
 *   contract_contact: ?string  (who at the customer the contract was signed with)
 *   terms_id:         ?int
 *   memo:             ?string
 *   customer_message: ?string
 *   lines: array<int, array{
 *     item_id: ?int, account_id: int, description: ?string, service_date: ?string,
 *     quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     class_id: ?int, location_id: ?int
 *   }>
 */
final class SaveSalesOrder
{
    /**
     * Header fields an update may leave out of $data, and they then stay as saved: the
     * API has no field for some of them. Null clears one.
     */
    private const array KEPT_WHEN_LEFT_OUT = [
        'sales_rep_id', 'expected_date', 'ship_date', 'ship_via', 'fob', 'tracking_no',
        'customer_po', 'contract_contact', 'terms_id', 'memo', 'customer_message',
    ];

    public function __construct(
        protected SalesLineBuilder $lineBuilder,
        protected DocumentNumberGenerator $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  ?Model  $madeFrom  the document a new one is made from, whose line amounts it keeps ({@see KeptLineAmounts})
     */
    public function handle(array $data, ?SalesOrder $salesOrder = null, ?Model $madeFrom = null): SalesOrder
    {
        return DB::transaction(function () use ($data, $salesOrder, $madeFrom): SalesOrder {
            $company = app('current_company');
            $orderDate = CarbonImmutable::parse($data['order_date']);

            if ($salesOrder?->exists) {
                $data += $salesOrder->only(self::KEPT_WHEN_LEFT_OUT);
            }

            $header = [
                'contact_id' => $data['contact_id'],
                'sales_rep_id' => $data['sales_rep_id'] ?? null,
                'order_date' => $orderDate->toDateString(),
                'expected_date' => ! empty($data['expected_date'])
                    ? CarbonImmutable::parse($data['expected_date'])->toDateString()
                    : null,
                'ship_date' => ! empty($data['ship_date'])
                    ? CarbonImmutable::parse($data['ship_date'])->toDateString()
                    : null,
                'ship_via' => $data['ship_via'] ?? null,
                'fob' => $data['fob'] ?? null,
                'tracking_no' => $data['tracking_no'] ?? null,
                'customer_po' => $data['customer_po'] ?? null,
                'contract_contact' => $data['contract_contact'] ?? null,
                'terms_id' => $data['terms_id'] ?? null,
                'memo' => $data['memo'] ?? null,
                'customer_message' => $data['customer_message'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // sales order too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['order_no'] ?? null)) {
                $header['order_no'] = $data['order_no'];
            }

            if ($salesOrder && $salesOrder->exists) {
                $salesOrder->update($header);
            } else {
                $salesOrder = SalesOrder::create($header + [
                    'order_no' => $data['order_no']
                        ?? $this->numbers->next($company, SalesOrder::class, 'order_no', 'SO'),
                    'status' => SalesOrderStatus::Open,
                ]);
            }

            $kept = KeptLineAmounts::of($madeFrom ?? $salesOrder);
            $salesOrder->lines()->delete();
            // Lines are rewritten without touching the header: move its version.
            if (! $salesOrder->wasRecentlyCreated) {
                $salesOrder->bumpRowVersion();
            }

            foreach ($this->lineBuilder->build($data['lines'], SalesDocumentKind::SalesOrder, kept: $kept) as $row) {
                $salesOrder->lines()->create($row);
            }

            $salesOrder->refresh();
            $salesOrder->recalculateTotals();

            return $salesOrder;
        });
    }
}
