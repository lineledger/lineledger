<?php

use App\Enums\AccountType;
use App\Models\Company;
use App\Models\User;
use App\Services\Reporting\CombinedReportCalculator;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

/*
 * The financial statement PDFs print in the organization's document language.
 * Each page's export is captured (view data + locale) and the template is then
 * rendered to HTML in that locale, so the assertions read the PDF's own words.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['locale' => 'fr']);
    $this->user = User::factory()->create(['locale' => 'en']);
    actAsCompanyOwner($this->company, $this->user);

    // The organization's own today: the reports run to it, and after midnight
    // UTC that is still the day before the server's.
    postEntry($this->company, $this->company->currentDateTime()->toDateString(), [
        ['account' => acctOfType($this->company, AccountType::Asset), 'debit' => 10000],
        ['account' => acctOfType($this->company, AccountType::Income), 'credit' => 10000],
    ]);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * Run a report page's PDF export as an English viewer and return the HTML its
 * template renders, in the locale the export rendered it in.
 */
function frenchStatementHtml(Company $company, User $user, string $page, string $view): string
{
    $captured = null;
    View::composer($view, function ($v) use (&$captured) {
        $captured ??= ['locale' => App::getLocale(), 'data' => $v->getData()];
    });

    Locales::using('en', fn () => Livewire::actingAs($user)
        ->test($page, ['company' => $company])
        ->call('exportPdf')
        ->assertFileDownloaded());

    expect($captured)->not->toBeNull()
        ->and($captured['locale'])->toBe('fr');

    return Locales::using($captured['locale'], fn () => view($view, $captured['data'])->render());
}

it('prints the balance sheet in French', function () {
    $html = frenchStatementHtml($this->company, $this->user, 'pages::reports.balance-sheet', 'pdf.reports.balance-sheet');

    expect($html)
        ->toContain(__('Balance Sheet', locale: 'fr'))
        ->toContain(__('Assets', locale: 'fr'))
        ->toContain(__('Liabilities', locale: 'fr'))
        ->toContain(__('Generated', locale: 'fr'))
        ->not->toContain('>Balance Sheet<')
        ->not->toContain('>Liabilities<')
        ->not->toContain('as of ');
});

it('prints the trial balance in French', function () {
    $html = frenchStatementHtml($this->company, $this->user, 'pages::reports.trial-balance', 'pdf.reports.trial-balance');

    expect($html)
        ->toContain(__('Trial Balance', locale: 'fr'))
        ->toContain(__('Debit', locale: 'fr'))
        ->toContain(__('Totals', locale: 'fr'))
        ->toContain(__('Asset', locale: 'fr'))
        ->not->toContain('>Account<')
        ->not->toContain('>Totals<');
});

it('prints the cash flow statement in French', function () {
    $html = frenchStatementHtml($this->company, $this->user, 'pages::reports.cash-flow', 'pdf.reports.cash-flow');

    expect($html)
        ->toContain(__('Cash Flow Statement', locale: 'fr'))
        ->toContain(__('Operating Activities', locale: 'fr'))
        ->toContain(__('Net change in cash', locale: 'fr'))
        ->not->toContain('Operating Activities')
        ->not->toContain('Cash at end of period');
});

it('translates the combined statements', function () {
    $s = combinedScenario();
    $calc = app(CombinedReportCalculator::class);
    $asOf = CarbonImmutable::create(2026, 4, 1);

    $html = Locales::using('fr', fn () => view('pdf.reports.combined-income-statement', [
        'group' => $s['group'],
        'report' => $calc->incomeStatement($s['group'], CarbonImmutable::create(2026, 1, 1), $asOf),
        'startDate' => '2026-01-01',
        'endDate' => '2026-04-01',
    ])->render());

    expect($html)
        ->toContain(__('Combined Income Statement', locale: 'fr'))
        ->toContain(__('Amount', locale: 'fr'))
        ->toContain(__('Generated', locale: 'fr'))
        ->not->toContain('Combined Income Statement')
        ->not->toContain('>Line<');
});
