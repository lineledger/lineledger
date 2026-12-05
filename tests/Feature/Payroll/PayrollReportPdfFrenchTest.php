<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

/*
 * Payroll filing reports (PD7A, Revenu Québec, T4/T4A summaries, ROE) are the
 * employer's own documents: their PDFs print in the organization's document
 * language, whoever downloads them — like its invoices and financial reports.
 */

beforeEach(function () {
    $this->travelTo('2026-07-10 12:00:00');

    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'address_region' => 'QC',
        'features_payroll' => true,
        'locale' => 'fr',
    ]);
    $this->user = User::factory()->create(['locale' => 'en']);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->rendered = [];
    View::composer('pdf.reports.*', function ($view) {
        $this->rendered[$view->getName()] = ['locale' => App::getLocale(), 'data' => $view->getData()];
    });
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('prints the PD7A in the organization document language for an English viewer', function () {
    Locales::using('en', fn () => Livewire::actingAs($this->user)
        ->test('pages::payroll.reports.pd7a', ['company' => $this->company])
        ->call('exportPdf')
        ->assertFileDownloaded());

    $pd7a = $this->rendered['pdf.reports.payroll-remittance-pd7a'];

    // The remitting period is named in French too (the last closed month).
    expect($pd7a['locale'])->toBe('fr')
        ->and($pd7a['data']['periodLabel'])->toBe('juin 2026');

    $html = Locales::using('fr', fn () => view('pdf.reports.payroll-remittance-pd7a', $pd7a['data'])->render());

    expect($html)->toContain('PD7A — Relevé de compte de retenues à la source courantes')
        ->toContain('Période de versement : juin 2026')
        ->toContain('Aucun cycle de paie comptabilisé dans cette période.')
        ->not->toContain('Statement of Account')
        ->not->toContain('Remitting period');
});

it('keeps the PD7A in English for an organization whose documents are in English', function () {
    $this->company->update(['locale' => 'en']);

    Locales::using('fr', fn () => Livewire::actingAs($this->user)
        ->test('pages::payroll.reports.pd7a', ['company' => $this->company])
        ->call('exportPdf'));

    expect($this->rendered['pdf.reports.payroll-remittance-pd7a']['locale'])->toBe('en')
        ->and($this->rendered['pdf.reports.payroll-remittance-pd7a']['data']['periodLabel'])->toBe('June 2026');
});

it('prints the Revenu Québec remittance and the T4 summary in the document language', function () {
    Locales::using('en', function () {
        Livewire::actingAs($this->user)
            ->test('pages::payroll.reports.revenu-quebec', ['company' => $this->company])
            ->call('exportPdf');

        Livewire::actingAs($this->user)
            ->test('pages::payroll.reports.t4', ['company' => $this->company, 'year' => 2025])
            ->call('exportSummaryPdf');
    });

    expect($this->rendered['pdf.reports.payroll-remittance-revenu-quebec']['locale'])->toBe('fr')
        ->and($this->rendered['pdf.reports.t4-summary']['locale'])->toBe('fr');

    $html = Locales::using('fr', fn () => view('pdf.reports.t4-summary', $this->rendered['pdf.reports.t4-summary']['data'])->render());

    expect($html)->toContain('Sommaire T4 2025')
        ->toContain('Cotisations de l’employeur au RPC :')
        ->not->toContain('T4 Summary')
        ->not->toContain('Employer CPP contributions');
});

it('translates the ROE worksheet, T4 slip and T4A summary templates', function () {
    $roe = Locales::using('fr', fn () => view('pdf.reports.roe', [
        'company' => $this->company,
        'roe' => [
            'employee' => 'Remi Remit', 'sin_last4' => '1234', 'first_day' => '2026-01-05',
            'last_day' => '2026-06-30', 'final_period_end' => '2026-06-30', 'reason_label' => 'K — Other',
            'total_insurable_hours' => 40, 'total_insurable_earnings_cents' => 200000, 'block_15b_periods' => 27,
            'periods' => [['period_end' => '2026-06-30', 'insurable_hours' => 40, 'insurable_earnings_cents' => 200000]],
        ],
    ])->render());

    expect($roe)->toContain('Relevé d’emploi — Feuille de travail')
        ->toContain('Bloc 15C — Rémunération assurable par période de paie')
        ->toContain('(27 dernières périodes de paie)')
        ->not->toContain('Worksheet')
        ->not->toContain('Block 1');

    $slip = Locales::using('fr', fn () => view('pdf.reports.t4-slip', [
        'company' => $this->company,
        'year' => 2025,
        'slip' => [
            'name' => 'Remi Remit', 'sin_last4' => '1234', 'province' => 'QC',
            'box14' => 100, 'box16' => 0, 'box16a' => 0, 'box17' => 5, 'box17a' => 0, 'box18' => 0,
            'box22' => 0, 'box24' => 0, 'box26' => 0, 'box55' => 1, 'box56' => 1, 'other' => [40 => 100],
        ],
        'facsimile' => true,
    ])->render());

    expect($slip)->toContain('T4 — État de la rémunération payée')
        ->toContain('Case 14 — Revenus d’emploi')
        ->toContain('Case 40')
        ->toContain('FAC-SIMILÉ')
        ->not->toContain('Statement of Remuneration')
        ->not->toContain('Box 14');

    $t4a = Locales::using('fr', fn () => view('pdf.reports.t4a', [
        'company' => $this->company,
        'year' => 2025,
        'rows' => [['name' => 'Contractor', 'tax_number' => '', 'meets_threshold' => false, 'box048_cents' => 30000]],
        'totals' => ['count' => 1, 'total' => 30000],
    ])->render());

    expect($t4a)->toContain('Sommaire T4A 2025')
        ->toContain('moins de 500 $')
        ->toContain('Case 048 — Honoraires ou autres sommes pour services rendus')
        ->not->toContain('Fees for services')
        ->not->toContain('below $500');
});
