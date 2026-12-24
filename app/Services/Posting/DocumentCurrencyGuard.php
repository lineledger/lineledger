<?php

namespace App\Services\Posting;

use App\Enums\BillType;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use Illuminate\Validation\ValidationException;

/**
 * Amounts in two currencies are never taken off each other: what a payment pays
 * is counted cent for cent, so 100.00 CAD would close an invoice for 100.00 USD.
 *
 * A document is therefore made in the currency of its customer or vendor, whose
 * payments are in it too, and money is applied only to a document in its own
 * currency. {@see DocumentContactGuard} keeps it so when a document moves to
 * somebody else. Earlier releases could leave one in another currency, and
 * payments applied to it. Those stay as they are and can be voided or deleted.
 */
final class DocumentCurrencyGuard
{
    /**
     * Why money in $currency (null for the home currency) can't be applied to
     * this document; null when it can.
     */
    public function refusal(Company $company, Invoice|Bill $document, ?string $currency): ?string
    {
        $of = $this->code($company, $document->getAttribute('currency_code'));
        $paid = $this->code($company, $currency);

        if ($of === $paid) {
            return null;
        }

        $names = [
            'no' => (string) ($document instanceof Invoice ? $document->invoice_no : $document->bill_no),
            'currency' => $of,
            'payment' => $paid,
        ];

        return match (true) {
            $document instanceof Invoice => __('Invoice :no is in :currency and the payment is in :payment, so it can\'t be applied. Void the invoice and enter it again for a customer who uses :currency.', $names),
            $document->getAttribute('bill_type') === BillType::Reimbursement => __('Reimbursement :no is in :currency and the payment is in :payment, so it can\'t be applied. Void the reimbursement and enter it again in :payment.', $names),
            default => __('Bill :no is in :currency and the payment is in :payment, so it can\'t be applied. Void the bill and enter it again for a vendor who uses :currency.', $names),
        };
    }

    /**
     * Why a document for this contact can't be in $currency; null when it can,
     * or when nobody said which currency it is in.
     */
    public function contactRefusal(Company $company, ?Contact $contact, ?string $currency): ?string
    {
        if ($contact === null || blank($currency)) {
            return null;
        }

        $of = $this->code($company, $currency);
        $uses = $this->code($company, $contact->currency_code);

        return $of === $uses ? null : __(
            'These amounts are in :currency, but :contact uses :other. Choose someone who uses :currency, or enter the amounts in :other.',
            ['currency' => $of, 'contact' => $contact->display_name, 'other' => $uses],
        );
    }

    /**
     * Refuse a currency named with a new or edited document that isn't its own:
     * a new one takes the currency of its customer or vendor, a saved one keeps
     * what it has.
     *
     * @param  ?string  $named  the currency that came with the amounts, if any
     *
     * @throws ValidationException
     */
    public function ensureOwnCurrency(Company $company, Invoice|Bill|null $existing, int $contactId, ?string $named): void
    {
        if (blank($named)) {
            return;
        }

        if ($existing === null) {
            $reason = $this->contactRefusal($company, Contact::query()->find($contactId), $named);
        } else {
            $kept = $this->code($company, $existing->getAttribute('currency_code'));
            $reason = $this->code($company, $named) === $kept ? null : __(
                'This is in :currency, the currency it was created in, and can\'t change to :other. Enter it again instead.',
                ['currency' => $kept, 'other' => $this->code($company, $named)],
            );
        }

        if ($reason !== null) {
            throw ValidationException::withMessages(['currency_code' => $reason]);
        }
    }

    private function code(Company $company, ?string $code): string
    {
        return mb_strtoupper(trim((string) (filled($code) ? $code : $company->currency_code)));
    }
}
