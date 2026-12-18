<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\CustomerStatementType;
use App\Enums\RegistrationNumberPosition;
use App\Support\Reporting\StatementColumns;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * `statement_columns` holds the company's default optional customer-statement
 * columns, keyed by CustomerStatementType value; null (or a missing type)
 * means the StatementColumns defaults.
 *
 * @property array<string, list<string>>|null $statement_columns
 * @property RegistrationNumberPosition|null $tax_number_position
 */
#[Fillable([
    'company_id',
    'default_sales_account_id',
    'number_suffix',
    'show_logo',
    'show_company_info',
    'show_company_name',
    'show_legal_name',
    'show_company_address',
    'show_company_phone',
    'show_company_email',
    'show_company_website',
    'show_tax_number',
    'tax_number_position',
    'show_item_column',
    'show_qty_column',
    'show_tax_column',
    'show_terms',
    'show_template',
    'show_sales_rep',
    'show_customer_po',
    'show_contract_contact',
    'show_ship_date',
    'show_ship_via',
    'show_fob',
    'show_tracking_no',
    'show_memo',
    'show_customer_message',
    'show_service_date_column',
    'hide_zero_qty_lines',
    'show_account_column',
    'show_unit_column',
    'show_discount_column',
    'show_markup_column',
    'show_class_column',
    'show_location_column',
    'show_document_discount',
    'show_payment_schedule',
    'footer_message',
    'email_from_address',
    'email_from_name',
    'email_default_message',
    'estimate_email_default_message',
    'email_cc_self',
    'email_include_link',
    'payment_instructions',
    'statement_columns',
])]
class InvoiceSetting extends Model
{
    use BelongsToCompany;

    /**
     * The default sales account, or null once it has been deactivated: a new line
     * shouldn't be coded to an account its own dropdown no longer offers.
     */
    public function activeDefaultSalesAccountId(): ?int
    {
        if ($this->default_sales_account_id === null) {
            return null;
        }

        return Account::query()
            ->whereKey($this->default_sales_account_id)
            ->where('is_active', true)
            ->value('id');
    }

    /**
     * Where the sales documents print the registration numbers; the footer
     * when nothing is saved.
     */
    public function registrationNumberPosition(): RegistrationNumberPosition
    {
        return $this->tax_number_position ?? RegistrationNumberPosition::Footer;
    }

    /**
     * Default values for a company that has never customised its invoice.
     *
     * @return array<string, bool|string|null>
     */
    public static function defaults(): array
    {
        return [
            'default_sales_account_id' => null,
            'number_suffix' => null,
            'show_logo' => true,
            'show_company_info' => true,
            'show_company_name' => true,
            'show_legal_name' => false,
            'show_company_address' => true,
            'show_company_phone' => true,
            'show_company_email' => false,
            'show_company_website' => false,
            'show_tax_number' => true,
            'tax_number_position' => RegistrationNumberPosition::Footer->value,
            'show_item_column' => true,
            'show_qty_column' => true,
            // Hidden by default — owners re-show these from the invoice Fields menu.
            'show_tax_column' => false,
            'show_terms' => false,
            'show_template' => true,
            'show_sales_rep' => true,
            'show_customer_po' => false,
            'show_contract_contact' => false,
            'show_ship_date' => false,
            'show_ship_via' => false,
            'show_fob' => false,
            'show_tracking_no' => false,
            'show_memo' => true,
            'show_customer_message' => true,
            'show_service_date_column' => false,
            'hide_zero_qty_lines' => false,
            'show_account_column' => true,
            'show_unit_column' => true,
            'show_discount_column' => false,
            'show_markup_column' => false,
            // On by default, but only rendered when the company tracks the dimension.
            'show_class_column' => true,
            'show_location_column' => true,
            'show_document_discount' => false,
            'show_payment_schedule' => true,
            'footer_message' => null,
            'email_from_address' => null,
            'email_from_name' => null,
            'email_default_message' => null,
            'estimate_email_default_message' => null,
            'email_cc_self' => false,
            'email_include_link' => true,
            'payment_instructions' => null,
            'statement_columns' => null,
        ];
    }

    /**
     * The company's saved optional statement columns for a type, or null when
     * none are saved (the caller then falls back to the built-in defaults).
     *
     * @return list<string>|null
     */
    public function statementColumnsFor(CustomerStatementType $type): ?array
    {
        $saved = $this->statement_columns[$type->value] ?? null;

        return is_array($saved) ? StatementColumns::sanitize($type, $saved) : null;
    }

    /**
     * Save $keys as the company's default optional statement columns for a
     * type, leaving the other type's default untouched.
     *
     * @param  array<int|string, mixed>  $keys
     */
    public function saveStatementColumns(CustomerStatementType $type, array $keys): void
    {
        $this->statement_columns = [
            ...(is_array($this->statement_columns) ? $this->statement_columns : []),
            $type->value => StatementColumns::sanitize($type, $keys),
        ];

        $this->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'show_logo' => 'boolean',
            'show_company_info' => 'boolean',
            'show_company_name' => 'boolean',
            'show_legal_name' => 'boolean',
            'show_company_address' => 'boolean',
            'show_company_phone' => 'boolean',
            'show_company_email' => 'boolean',
            'show_company_website' => 'boolean',
            'show_tax_number' => 'boolean',
            'tax_number_position' => RegistrationNumberPosition::class,
            'show_item_column' => 'boolean',
            'show_qty_column' => 'boolean',
            'show_tax_column' => 'boolean',
            'show_service_date_column' => 'boolean',
            'hide_zero_qty_lines' => 'boolean',
            'show_account_column' => 'boolean',
            'show_unit_column' => 'boolean',
            'show_discount_column' => 'boolean',
            'show_markup_column' => 'boolean',
            'show_class_column' => 'boolean',
            'show_location_column' => 'boolean',
            'show_document_discount' => 'boolean',
            'show_payment_schedule' => 'boolean',
            'show_terms' => 'boolean',
            'show_template' => 'boolean',
            'show_sales_rep' => 'boolean',
            'show_customer_po' => 'boolean',
            'show_contract_contact' => 'boolean',
            'show_ship_date' => 'boolean',
            'show_ship_via' => 'boolean',
            'show_fob' => 'boolean',
            'show_tracking_no' => 'boolean',
            'show_memo' => 'boolean',
            'show_customer_message' => 'boolean',
            'email_cc_self' => 'boolean',
            'email_include_link' => 'boolean',
            'statement_columns' => 'array',
        ];
    }
}
