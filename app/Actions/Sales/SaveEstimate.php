<?php

namespace App\Actions\Sales;

use App\Enums\EstimateStatus;
use App\Enums\SalesDocumentKind;
use App\Models\Estimate;
use App\Services\Posting\DocumentNumberGenerator;
use App\Support\Accounting\KeptLineAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates an estimate header and its line items, recalculating totals.
 * Estimates are non-posting, so there is no GL hand-off — this is the only write
 * path for an estimate's data.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:       int
 *   sales_rep_id:     ?int     (employee credited with the sale)
 *   estimate_no:      ?string  (null → auto-generated)
 *   estimate_date:    string
 *   expires_on:       ?string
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
final class SaveEstimate
{
    public function __construct(
        protected SalesLineBuilder $lineBuilder,
        protected DocumentNumberGenerator $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Estimate $estimate = null): Estimate
    {
        return DB::transaction(function () use ($data, $estimate): Estimate {
            $company = app('current_company');
            $estimateDate = CarbonImmutable::parse($data['estimate_date']);

            $header = [
                'contact_id' => $data['contact_id'],
                'sales_rep_id' => $data['sales_rep_id'] ?? null,
                'estimate_date' => $estimateDate->toDateString(),
                'expires_on' => ! empty($data['expires_on'])
                    ? CarbonImmutable::parse($data['expires_on'])->toDateString()
                    : null,
                'customer_po' => $data['customer_po'] ?? null,
                'contract_contact' => $data['contract_contact'] ?? null,
                'terms_id' => $data['terms_id'] ?? null,
                'memo' => $data['memo'] ?? null,
                'customer_message' => $data['customer_message'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // estimate too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['estimate_no'] ?? null)) {
                $header['estimate_no'] = $data['estimate_no'];
            }

            if ($estimate && $estimate->exists) {
                $estimate->update($header);

                // It is someone else's quote now: the links already emailed to
                // the previous customer stop opening it.
                if ($estimate->wasChanged('contact_id')) {
                    $estimate->emails()->reorder()->update(['token_hash' => null]);
                }
            } else {
                $estimate = Estimate::create($header + [
                    'estimate_no' => $data['estimate_no']
                        ?? $this->numbers->next($company, Estimate::class, 'estimate_no', 'EST'),
                    'status' => EstimateStatus::Pending,
                ]);
            }

            $kept = KeptLineAmounts::of($estimate);
            $estimate->lines()->delete();

            foreach ($this->lineBuilder->build($data['lines'], SalesDocumentKind::Estimate, kept: $kept) as $row) {
                $estimate->lines()->create($row);
            }

            $estimate->refresh();
            $estimate->recalculateTotals();

            return $estimate;
        });
    }
}
