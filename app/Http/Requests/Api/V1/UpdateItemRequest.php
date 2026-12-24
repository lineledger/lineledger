<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ItemType;
use App\Models\Company;
use App\Models\Item;
use App\Rules\PaymentDepositAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateItemRequest extends FormRequest
{
    use AcceptsMetadata;

    public function authorize(): bool
    {
        return app()->bound('current_api_key');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $company = app('current_company');
        assert($company instanceof Company);

        $inCompany = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company->id);

        return [
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'type' => ['sometimes', Rule::enum(ItemType::class)],
            'income_account_id' => [Rule::requiredIf(fn (): bool => $this->itemType()->requiresIncomeAccount()), 'nullable', 'integer', $inCompany('accounts')],
            'expense_account_id' => ['nullable', 'integer', $inCompany('accounts')],
            'default_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'default_secondary_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'default_price_cents' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'default_rate_pct' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'deposit_account_id' => [Rule::requiredIf(fn (): bool => $this->itemType() === ItemType::Payment), 'nullable', 'integer', new PaymentDepositAccount($this->savedDepositAccountId())],
            'payment_method_id' => ['nullable', 'integer', $inCompany('payment_methods')],
            'is_active' => ['sometimes', 'boolean'],

            'track_inventory' => ['sometimes', 'boolean'],
            'inventory_asset_account_id' => ['required_if:track_inventory,true', 'nullable', 'integer', $inCompany('accounts')],
            'cogs_account_id' => ['required_if:track_inventory,true', 'nullable', 'integer', $inCompany('accounts')],
            'reorder_point' => ['nullable', 'numeric', 'min:0'],
            'opening_qty' => ['nullable', 'numeric', 'min:0'],
            'opening_cost_cents' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
        ];
    }

    /**
     * The type the item will have: the one sent, else (on an update) the one it
     * has, else Inventory or Service from track_inventory, as SaveItem decides.
     */
    protected function itemType(): ItemType
    {
        $sent = ItemType::tryFrom((string) $this->input('type', ''));

        if ($sent !== null) {
            return $sent;
        }

        $item = $this->route('item');

        if ($item instanceof Item && ! $this->has('track_inventory')) {
            return $item->type;
        }

        return $this->boolean('track_inventory') ? ItemType::Inventory : ($item instanceof Item && $item->type !== ItemType::Inventory ? $item->type : ItemType::Service);
    }

    protected function savedDepositAccountId(): ?int
    {
        $item = $this->route('item');

        return $item instanceof Item ? $item->deposit_account_id : null;
    }
}
