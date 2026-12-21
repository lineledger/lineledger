<?php

namespace App\Services\Posting;

use App\Models\Bill;
use App\Models\Contact;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Whether a saved document can move to another customer or vendor: the Actions
 * ask before they write anything, and the reason is shown on the contact.
 *
 * What a contact owes is the documents less the payments under their name, so an
 * invoice or bill can't leave the payments that paid it behind. The payments an
 * invoice's own Payment lines recorded move with it ({@see InvoicePaymentLineSync}).
 *
 * Nor can a document go to a contact in another currency. It keeps the currency
 * it was created in, a payment is made in the contact's, and what one takes off
 * the other is counted cent for cent.
 */
final class DocumentContactGuard
{
    public function __construct(
        private ReceiptPoster $receipts,
        private BillPaymentPoster $billPayments,
    ) {}

    /**
     * @param  ?Model  $document  as saved; null for a new one, which nothing holds
     *
     * @throws ValidationException
     */
    public function ensureCanMove(?Model $document, int $contactId): void
    {
        if ($document === null || $contactId === (int) $document->getAttribute('contact_id')) {
            return;
        }

        $reason = $this->payments($document) ?? $this->currency($document, $contactId);

        if ($reason !== null) {
            throw ValidationException::withMessages(['contact_id' => $reason]);
        }
    }

    private function payments(Model $document): ?string
    {
        $numbers = match (true) {
            $document instanceof Invoice => $this->receipts->separateReceiptNumbers($document),
            $document instanceof Bill => $this->billPayments->paymentNumbers($document),
            default => [],
        };

        if ($numbers === []) {
            return null;
        }

        $payments = ['payments' => implode(', ', array_slice($numbers, 0, 5)).(count($numbers) > 5 ? ', …' : '')];

        return $document instanceof Invoice
            ? __('This invoice has payments applied to it (:payments), so it can\'t move to another customer. Take it off each payment first.', $payments)
            : __('This bill has payments applied to it (:payments), so it can\'t move to another payee. Take it off each payment first.', $payments);
    }

    private function currency(Model $document, int $contactId): ?string
    {
        $contact = Contact::query()->find($contactId);

        if ($contact === null) {
            return null;
        }

        $home = app('current_company')->currency_code;
        $currency = mb_strtoupper((string) ($document->getAttribute('currency_code') ?? $home));
        $other = mb_strtoupper((string) ($contact->currency_code ?? $home));

        return $other === $currency ? null : __(
            ':contact uses :other and this is in :currency, so it can\'t move to them. Choose someone who uses :currency, or enter it again for :contact.',
            ['contact' => $contact->display_name, 'other' => $other, 'currency' => $currency],
        );
    }
}
