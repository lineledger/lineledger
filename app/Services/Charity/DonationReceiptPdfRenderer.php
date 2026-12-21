<?php

namespace App\Services\Charity;

use App\Models\Company;
use App\Models\DonationReceipt;
use App\Services\Reporting\PdfExporter;
use App\Support\Contacts\AddressLines;
use App\Support\Locales;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * Renders an official CRA donation receipt to PDF. Single source for every way
 * out of the app, so the document is identical everywhere and none of them can
 * give out one without a registration number ({@see DonationReceipt::whyNotPrintable()}).
 */
class DonationReceiptPdfRenderer
{
    public function __construct(protected PdfExporter $pdf) {}

    public function filename(DonationReceipt $receipt): string
    {
        return 'donation-receipt-'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $receipt->receipt_no).'.pdf';
    }

    public function inline(Company $company, DonationReceipt $receipt): Response
    {
        $receipt->loadMissing('contact');

        return Locales::forContactDocument($receipt->contact, $company, fn (): Response => $this->pdf->inline('pdf.donations.receipt', $this->data($company, $receipt), $this->filename($receipt)));
    }

    public function raw(Company $company, DonationReceipt $receipt): string
    {
        $receipt->loadMissing('contact');

        return Locales::forContactDocument($receipt->contact, $company, fn (): string => $this->pdf->raw('pdf.donations.receipt', $this->data($company, $receipt)));
    }

    /**
     * Where a receipt issued today is issued: the charity's city. The CRA asks for
     * the city, town or municipality, so a province alone is no place.
     */
    public static function placeOf(Company $company): ?string
    {
        return filled($company->address_city)
            ? AddressLines::locality($company->address_city, $company->address_region, null, $company->address_country, $company)
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Company $company, DonationReceipt $receipt): array
    {
        if (($refusal = $receipt->whyNotPrintable($company)) !== null) {
            throw new RuntimeException($refusal);
        }

        $receipt->loadMissing('contact');

        return [
            'company' => $company,
            'receipt' => $receipt,
            'charityNumber' => $receipt->charityNumberFor($company),
            'charityAddress' => AddressLines::oneLine([
                'line1' => $company->address_line1,
                'line2' => $company->address_line2,
                'city' => $company->address_city,
                'region' => $company->address_region,
                'postal_code' => $company->address_postal_code,
            ], $company),
            'issuedPlace' => $receipt->issued_place ?? self::placeOf($company),
            'donorAddress' => AddressLines::format([
                'line1' => $receipt->donor_line1,
                'line2' => $receipt->donor_line2,
                'city' => $receipt->donor_city,
                'region' => $receipt->donor_region,
                'postal_code' => $receipt->donor_postal_code,
                'country' => $receipt->donor_country,
            ], $company),
        ];
    }
}
