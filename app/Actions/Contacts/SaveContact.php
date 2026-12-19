<?php

namespace App\Actions\Contacts;

use App\Models\Contact;
use App\Models\TaxCode;

/**
 * Creates or updates a Contact in a given role (customer / vendor / employee /
 * other name).
 * Shared by the Livewire directory pages and the API. A contact may hold
 * multiple roles, so updating in one role never clears the others.
 *
 * Expected $data shape:
 *   display_name, company_name, first_name, last_name, email, phone,
 *   tax_number, notes, is_active,
 *   billing_address: {line1,line2,city,region,postal_code,country},
 *   shipping_address: {...},
 *   default_terms_id, default_tax_code_id,
 *   default_secondary_tax_code_id (absent keeps the stored one while the first is unchanged),
 *   default_income_account_id, default_expense_account_id,
 *   invoice_email_message, estimate_email_message (absent leaves them alone on update)
 */
final class SaveContact
{
    /**
     * @param  array<string, mixed>  $data
     * @param  'is_customer'|'is_vendor'|'is_employee'|'is_other_name'  $role
     */
    public function handle(array $data, string $role, ?Contact $contact = null): Contact
    {
        $attributes = [
            'display_name' => $data['display_name'],
            'company_name' => $data['company_name'] ?? null,
            'account_no' => $data['account_no'] ?? null,
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'tax_number' => $data['tax_number'] ?? null,
            'notes' => $data['notes'] ?? null,

            'billing_line1' => $data['billing_address']['line1'] ?? null,
            'billing_line2' => $data['billing_address']['line2'] ?? null,
            'billing_city' => $data['billing_address']['city'] ?? null,
            'billing_region' => $data['billing_address']['region'] ?? null,
            'billing_postal_code' => $data['billing_address']['postal_code'] ?? null,
            'billing_country' => $data['billing_address']['country'] ?? null,

            'shipping_line1' => $data['shipping_address']['line1'] ?? null,
            'shipping_line2' => $data['shipping_address']['line2'] ?? null,
            'shipping_city' => $data['shipping_address']['city'] ?? null,
            'shipping_region' => $data['shipping_address']['region'] ?? null,
            'shipping_postal_code' => $data['shipping_address']['postal_code'] ?? null,
            'shipping_country' => $data['shipping_address']['country'] ?? null,

            'default_terms_id' => $data['default_terms_id'] ?? null,
            'default_income_account_id' => $data['default_income_account_id'] ?? null,
            'default_expense_account_id' => $data['default_expense_account_id'] ?? null,
        ];

        // A client that predates the second code sends only the first. The stored
        // second one belongs beside the stored first, so it stays with it and goes
        // when the first changes: QST has no place beside a newly picked HST.
        $primaryTaxId = $data['default_tax_code_id'] ?? null;
        $secondaryTaxId = match (true) {
            array_key_exists('default_secondary_tax_code_id', $data) => $data['default_secondary_tax_code_id'],
            $primaryTaxId !== null && (int) $primaryTaxId === (int) $contact?->default_tax_code_id => $contact?->default_secondary_tax_code_id,
            default => null,
        };
        [$attributes['default_tax_code_id'], $attributes['default_secondary_tax_code_id']] = TaxCode::compactPair($primaryTaxId, $secondaryTaxId);

        if (array_key_exists('is_active', $data)) {
            $attributes['is_active'] = (bool) $data['is_active'];
        }

        // Outbound email consent. Absent means "leave alone" on update, and the
        // column default (off) on create — never silently opt a customer in.
        foreach (['invoice_emails_enabled', 'reminder_emails_enabled'] as $preference) {
            if (array_key_exists($preference, $data)) {
                $attributes[$preference] = (bool) $data[$preference];
            }
        }

        // Absent means "leave alone" here too, so a client that predates the
        // field can't wipe a message typed in the app.
        foreach (['invoice_email_message', 'estimate_email_message'] as $message) {
            if (array_key_exists($message, $data)) {
                $attributes[$message] = filled($data[$message]) ? trim($data[$message]) : null;
            }
        }

        if ($contact && $contact->exists) {
            // A contact transacts in exactly one currency; it can only be changed
            // while the contact still has no transactions on the books.
            if (array_key_exists('currency_code', $data) && $contact->canChangeCurrency()) {
                $attributes['currency_code'] = $this->normalizeCurrency($data['currency_code']);
            }

            $contact->update($attributes + [$role => true]);

            return $contact;
        }

        return Contact::create($attributes + [
            $role => true,
            'is_active' => $data['is_active'] ?? true,
            'currency_code' => $this->normalizeCurrency($data['currency_code'] ?? null),
        ]);
    }

    /**
     * Uppercase the code, or null for the home currency / empty input.
     */
    private function normalizeCurrency(?string $code): ?string
    {
        $code = $code !== null ? mb_strtoupper(trim($code)) : null;

        if ($code === null || $code === '' || app('current_company')->isHomeCurrency($code)) {
            return null;
        }

        return $code;
    }
}
