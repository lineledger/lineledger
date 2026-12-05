<?php

use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\PaperSize;
use App\Models\Company;
use App\Models\ReportGroup;
use App\Models\User;
use App\Services\Reporting\PdfExporter;
use Livewire\Livewire;

/*
 * Every dompdf PDF prints on its organization's paper size: Letter in Canada
 * and the US, A4 elsewhere, unless the organization picks another one.
 */

/** The first page's size in points, [width, height]. */
function pdfPageSize(string $pdf): array
{
    preg_match('#/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)\s*\]#', $pdf, $m);

    return [round((float) ($m[1] ?? 0)), round((float) ($m[2] ?? 0))];
}

function paperSizeListPdf(?Company $company): string
{
    return app(PdfExporter::class)->raw('pdf.reports.list-table', array_filter([
        'company' => $company,
        'title' => 'Open Invoices',
        'headers' => [['label' => 'Invoice']],
        'rows' => [[['value' => 'INV-1']]],
    ]));
}

afterEach(fn () => app()->forgetInstance('current_company'));

it('defaults North American organizations to Letter and the rest to A4', function () {
    expect(PaperSize::defaultFor(Country::Canada))->toBe(PaperSize::Letter)
        ->and(PaperSize::defaultFor(Country::UnitedStates))->toBe(PaperSize::Letter)
        ->and(PaperSize::defaultFor(Country::UnitedKingdom))->toBe(PaperSize::A4);
});

it('follows the country until the organization picks a size', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();

    expect($company->paper_size)->toBeNull()
        ->and($company->paperSize())->toBe(PaperSize::Letter);

    $company->update(['paper_size' => PaperSize::A4]);

    expect($company->fresh()->paperSize())->toBe(PaperSize::A4);
});

it('prints a Canadian organization on Letter', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();

    expect(pdfPageSize(paperSizeListPdf($company)))->toBe([612.0, 792.0]);
});

it('prints a UK organization on A4', function () {
    $company = Company::factory()->forCountry(Country::UnitedKingdom)->create();

    expect(pdfPageSize(paperSizeListPdf($company)))->toBe([595.0, 842.0]);
});

it('prints on the size the organization picked', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'ON')->create(['paper_size' => PaperSize::Legal]);

    expect(pdfPageSize(paperSizeListPdf($company)))->toBe([612.0, 1008.0]);
});

it('falls back to the bound organization when the view data has none', function () {
    $company = Company::factory()->forCountry(Country::UnitedKingdom)->create();
    app()->instance('current_company', $company);

    expect(PdfExporter::paperFor([]))->toBe(PaperSize::A4);
});

it('uses a report group organization when no organization is bound', function () {
    $company = Company::factory()->forCountry(Country::UnitedKingdom)->create();
    $group = ReportGroup::factory()->create();
    $group->companies()->attach($company);

    expect(PdfExporter::paperFor(['group' => $group]))->toBe(PaperSize::A4)
        ->and(PdfExporter::paperFor([]))->toBe(PaperSize::Letter);
});

it('lets an owner change the paper size in the organization settings', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    $owner = actAsCompanyOwner($company);
    app()->instance('current_company', $company);

    Livewire::actingAs($owner)
        ->test('pages::companies.edit', ['company' => $company])
        ->assertSet('paperSize', 'letter')
        ->assertSee(__('Paper size'))
        ->set('paperSize', 'a4')
        ->call('updateCompany')
        ->assertHasNoErrors();

    expect($company->fresh()->paperSize())->toBe(PaperSize::A4);
});

it('rejects a paper size it does not offer', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    $owner = actAsCompanyOwner($company);
    app()->instance('current_company', $company);

    Livewire::actingAs($owner)
        ->test('pages::companies.edit', ['company' => $company])
        ->set('paperSize', 'tabloid')
        ->call('updateCompany')
        ->assertHasErrors('paperSize');

    expect($company->fresh()->paper_size)->toBeNull();
});

it('does not let a member without settings access change it', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    $member = User::factory()->create();
    $company->members()->attach($member, ['role' => CompanyRole::Custom->value]);
    app()->instance('current_company', $company);

    Livewire::actingAs($member)
        ->test('pages::companies.edit', ['company' => $company])
        ->set('paperSize', 'a4')
        ->call('updateCompany')
        ->assertForbidden();

    expect($company->fresh()->paper_size)->toBeNull();
});
