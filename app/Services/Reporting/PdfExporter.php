<?php

namespace App\Services\Reporting;

use App\Enums\PaperSize;
use App\Models\Company;
use App\Models\ReportGroup;
use App\Support\DocumentNumbers;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Renders a Blade view to a PDF and returns a BinaryFileResponse.
 *
 * Livewire actions can't return a plain Response whose body is raw binary —
 * the framework tries to JSON-encode it and fails on non-UTF-8 bytes. Writing
 * the PDF to a temp file and returning response()->download() avoids that
 * because Livewire forwards BinaryFileResponse directly to the client.
 *
 * Every PDF prints on its organization's paper size (Company::paperSize()):
 * the company in the view data, else the bound one, else a report group's
 * first company. See PaperSize for the documents that keep their own size.
 * The same organization's money format applies to every number the template
 * prints (DocumentNumbers).
 */
class PdfExporter
{
    /**
     * Render a Blade view to raw PDF bytes — for attaching to emails or storing.
     *
     * @param  array<string, mixed>  $data
     */
    public function raw(string $view, array $data): string
    {
        return $this->load($view, $data)->output();
    }

    public function download(string $view, array $data, string $filename): BinaryFileResponse
    {
        $tmp = $this->tempFile();

        try {
            $this->load($view, $data)->save($tmp);
        } catch (\Throwable $e) {
            @unlink($tmp);

            throw $e;
        }

        return response()
            ->download($tmp, $filename, ['Content-Type' => 'application/pdf'])
            ->deleteFileAfterSend(true);
    }

    /**
     * Download already-rendered PDF bytes (e.g. an official-template slip from
     * FPDI rather than a Blade view) through the same Livewire-safe
     * BinaryFileResponse path as download().
     */
    public function downloadRaw(string $pdfBytes, string $filename): BinaryFileResponse
    {
        $tmp = $this->tempFile();

        if (file_put_contents($tmp, $pdfBytes) === false) {
            @unlink($tmp);

            throw new \RuntimeException(__('Could not write the PDF to a temporary file.'));
        }

        return response()
            ->download($tmp, $filename, ['Content-Type' => 'application/pdf'])
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function load(string $view, array $data): DomPdf
    {
        $company = self::companyFor($data);

        // loadView() renders the Blade template right away, so the scope
        // covers every number it prints.
        return DocumentNumbers::using($company, fn (): DomPdf => Pdf::loadView($view, $data))
            ->setPaper(($company?->paperSize() ?? PaperSize::Letter)->value, 'portrait');
    }

    /**
     * The paper size for a render's view data.
     *
     * @param  array<string, mixed>  $data
     */
    public static function paperFor(array $data): PaperSize
    {
        return self::companyFor($data)?->paperSize() ?? PaperSize::Letter;
    }

    /**
     * The organization a render belongs to: the company in the view data,
     * else the bound one, else a report group's first company.
     *
     * @param  array<string, mixed>  $data
     */
    private static function companyFor(array $data): ?Company
    {
        $company = $data['company'] ?? null;

        if (! $company instanceof Company && app()->bound('current_company')) {
            $company = app('current_company');
        }

        if (! $company instanceof Company && ($data['group'] ?? null) instanceof ReportGroup) {
            $company = $data['group']->companies()->orderBy('companies.id')->first();
        }

        return $company instanceof Company ? $company : null;
    }

    /** A guaranteed temp path (tempnam returning false fails loud, not later). */
    private function tempFile(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pdf-');

        if ($tmp === false) {
            throw new \RuntimeException(__('Could not create a temporary file for the PDF.'));
        }

        return $tmp;
    }

    /**
     * Renders a Blade view to a PDF and returns it inline so the browser opens
     * its own PDF viewer (and print dialog) rather than downloading the file.
     */
    public function inline(string $view, array $data, string $filename): Response
    {
        return new Response($this->load($view, $data)->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }
}
