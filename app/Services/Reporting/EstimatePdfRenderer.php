<?php

namespace App\Services\Reporting;

use App\Models\Company;
use App\Models\Estimate;
use App\Support\Locales;
use App\Support\Tax\LineTaxBreakdown;
use Illuminate\Http\Response;

/**
 * Single source for rendering an estimate to PDF. Used by the staff print
 * route, estimate emails and the customer's page, so the document is identical
 * everywhere ({@see InvoicePdfRenderer} does the same for invoices).
 */
class EstimatePdfRenderer
{
    private const VIEW = 'pdf.estimates.estimate';

    public function __construct(protected PdfExporter $pdf) {}

    public function filename(Estimate $estimate): string
    {
        return 'estimate-'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $estimate->estimate_no).'.pdf';
    }

    /**
     * Inline response (browser PDF viewer / print dialog).
     */
    public function inline(Company $company, Estimate $estimate): Response
    {
        return Locales::forContactDocument($estimate->contact, $company, fn (): Response => $this->pdf->inline(
            self::VIEW,
            $this->data($company, $estimate),
            $this->filename($estimate),
        ));
    }

    /**
     * Raw PDF bytes — for attaching to an email.
     */
    public function raw(Company $company, Estimate $estimate): string
    {
        return Locales::forContactDocument($estimate->contact, $company, fn (): string => $this->pdf->raw(
            self::VIEW,
            $this->data($company, $estimate),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Company $company, Estimate $estimate): array
    {
        $estimate->loadMissing('lines.taxCode', 'lines.item', 'contact', 'terms', 'salesRep');

        return [
            'company' => $company,
            'estimate' => $estimate,
            'settings' => $company->invoiceSettingsOrNew(),
            'taxSummary' => LineTaxBreakdown::forLines($estimate->lines),
        ];
    }
}
