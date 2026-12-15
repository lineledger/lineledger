<?php

namespace App\Support;

final readonly class GlobalSearchResult
{
    /**
     * @param  string  $type  machine key (invoice, cheque, …)
     * @param  string  $label  the row's headline: the document number, or the type when it has none
     * @param  string|null  $secondary  who: the contact, payee or account
     * @param  string|null  $meta  badge text: a translated status, or a contact's role
     * @param  int|null  $amountCents  the figure shown at the right
     * @param  string|null  $date  the record's date, Y-m-d
     * @param  string|null  $context  more detail: bank account, memo, "from Cheque 1042"
     * @param  string|null  $metaColor  badge colour
     * @param  string|null  $typeLabel  singular type name ("Cheque"), shown under Best match
     * @param  string|null  $number  the document number, for an exact best match
     */
    public function __construct(
        public string $type,
        public string $label,
        public ?string $secondary,
        public ?string $meta,
        public ?int $amountCents,
        public string $url,
        public ?string $date = null,
        public ?string $context = null,
        public ?string $metaColor = null,
        public ?string $typeLabel = null,
        public ?string $number = null,
    ) {}
}
