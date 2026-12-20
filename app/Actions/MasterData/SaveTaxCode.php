<?php

namespace App\Actions\MasterData;

use App\Enums\TaxAppliesTo;
use App\Models\TaxCode;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a sales-tax code. Shared by the Livewire tax-codes page
 * and the API. The rate is supplied already normalized to basis points
 * (1% = 100 bps) so the Action stays framework-agnostic; callers convert.
 *
 * Expected $data shape:
 *   code:             string
 *   name:             string
 *   rate_basis_points: int|float  (basis points, up to 3 decimals — e.g. 997.5 for QST)
 *   agency_id:        ?int        (absent on an update → the code keeps its agency)
 *   applies_to:       string  (TaxAppliesTo value)
 *   is_recoverable:   ?bool
 *   is_active:        ?bool
 *
 * An active code that charges sales tax, or recoverable tax on purchases, needs
 * its agency: without one the tax has no payable account and no document with it
 * can be posted ({@see TaxCode::lacksAgency()}).
 */
final class SaveTaxCode
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException when the code needs an agency and has none
     */
    public function handle(array $data, ?TaxCode $taxCode = null): TaxCode
    {
        $attributes = [
            'code' => $data['code'],
            'name' => $data['name'],
            'rate_basis_points' => round((float) $data['rate_basis_points'], 3),
            'applies_to' => TaxAppliesTo::from($data['applies_to']),
        ];

        if (array_key_exists('agency_id', $data)) {
            $attributes['agency_id'] = $data['agency_id'] ?: null;
        }

        if (array_key_exists('is_recoverable', $data)) {
            $attributes['is_recoverable'] = (bool) $data['is_recoverable'];
        }

        if (array_key_exists('is_active', $data)) {
            $attributes['is_active'] = (bool) $data['is_active'];
        }

        if (! $taxCode || ! $taxCode->exists) {
            $taxCode = new TaxCode([
                'agency_id' => null,
                'is_recoverable' => true,
                'is_active' => true,
            ]);
        }

        $taxCode->fill($attributes);

        if ($taxCode->is_active && $taxCode->lacksAgency()) {
            throw ValidationException::withMessages(['agency_id' => $taxCode->applies_to === TaxAppliesTo::PurchaseOnly
                ? __('Tax on this code is recoverable, so it needs a tax agency to claim it back from. Choose one, or turn off Recoverable if you can\'t claim this tax back.')
                : __('This code charges tax on sales, so it needs a tax agency: the tax posts to that agency\'s payable account until you pay it. Choose one, or add it first.')]);
        }

        $taxCode->save();

        return $taxCode;
    }
}
