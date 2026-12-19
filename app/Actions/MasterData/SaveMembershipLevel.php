<?php

namespace App\Actions\MasterData;

use App\Enums\RecurrenceFrequency;
use App\Models\MembershipLevel;
use App\Models\TaxCode;

/**
 * Creates or updates a membership level (tier). Shared by the Livewire settings
 * page and the API.
 *
 * Expected $data shape:
 *   name:                string
 *   default_dues_cents:  ?int
 *   billing_frequency:   ?string
 *   revenue_account_id:  ?int
 *   default_terms_id:    ?int
 *   default_tax_code_id: ?int
 *   default_secondary_tax_code_id: ?int (a second default, e.g. QST beside GST)
 *   is_active:           ?bool
 */
final class SaveMembershipLevel
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?MembershipLevel $level = null): MembershipLevel
    {
        $attributes = ['name' => $data['name']];

        foreach (['default_dues_cents', 'billing_frequency', 'revenue_account_id', 'default_terms_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $attributes[$key] = $data[$key];
            }
        }

        if (array_key_exists('default_tax_code_id', $data) || array_key_exists('default_secondary_tax_code_id', $data)) {
            [$attributes['default_tax_code_id'], $attributes['default_secondary_tax_code_id']] = TaxCode::compactPair(
                array_key_exists('default_tax_code_id', $data) ? $data['default_tax_code_id'] : $level?->default_tax_code_id,
                array_key_exists('default_secondary_tax_code_id', $data) ? $data['default_secondary_tax_code_id'] : $level?->default_secondary_tax_code_id,
            );
        }

        if (array_key_exists('is_active', $data)) {
            $attributes['is_active'] = (bool) $data['is_active'];
        }

        if ($level && $level->exists) {
            $level->update($attributes);

            return $level;
        }

        return MembershipLevel::create($attributes + [
            'default_dues_cents' => (int) ($data['default_dues_cents'] ?? 0),
            'billing_frequency' => $data['billing_frequency'] ?? RecurrenceFrequency::Annual->value,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }
}
