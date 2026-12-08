<?php

use App\Enums\AccountType;
use App\Models\Company;
use App\Models\User;
use App\Services\Reporting\Render\ReportRenderer;
use App\Support\Locales;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

/*
 * Report PDFs are the organization's own documents: they print in its
 * document language (Settings → Organization), whoever downloads them, the
 * way its invoices already go out. The page on screen stays in the viewer's
 * language.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['locale' => 'fr']);
    $this->user = User::factory()->create(['locale' => 'en']);
    actAsCompanyOwner($this->company, $this->user);
    app()->instance('current_company', $this->company);

    $this->rendered = [];
    View::composer('pdf.reports._layout', function ($view) {
        $this->rendered[] = ['locale' => App::getLocale(), 'title' => $view->getData()['title'] ?? null];
    });
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('renders a report PDF in the organization document language for an English viewer', function () {
    Locales::using('en', function () {
        Livewire::actingAs($this->user)
            ->test('pages::reports.income-statement', ['company' => $this->company])
            ->call('exportPdf')
            ->assertFileDownloaded();

        expect(App::getLocale())->toBe('en');
    });

    expect($this->rendered)->toHaveCount(1)
        ->and($this->rendered[0]['locale'])->toBe('fr')
        ->and($this->rendered[0]['title'])->toBe(__('Income Statement', locale: 'fr'))
        ->and($this->rendered[0]['title'])->not->toBe('Income Statement');
});

it('keeps the page on screen in the viewer language after a download', function () {
    // A seeded account: its name is stored in English and translated as the
    // report is built, so a report built for the French PDF must not reach
    // the English page.
    $income = acctOfType($this->company, AccountType::Income);
    $bank = acctOfType($this->company, AccountType::Asset);
    // The organization's own today: the report runs to it, and after midnight
    // UTC that is still the day before the server's.
    postEntry($this->company, $this->company->currentDateTime()->toDateString(), [
        ['account' => $bank, 'debit' => 10000],
        ['account' => $income, 'credit' => 10000],
    ]);
    app()->instance('current_company', $this->company);

    $english = $income->fresh()->name;
    $french = Locales::using('fr', fn () => $income->fresh()->displayName());
    expect($french)->not->toBe($english);

    Locales::using('en', function () use ($english, $french) {
        Livewire::actingAs($this->user)
            ->test('pages::reports.income-statement', ['company' => $this->company])
            ->assertSee($english)
            ->call('exportPdf')
            ->assertFileDownloaded()
            ->assertSee($english)
            ->assertDontSee($french);
    });
});

it('renders in English when the organization documents are in English', function () {
    $this->company->update(['locale' => 'en']);

    Locales::using('fr', function () {
        Livewire::actingAs($this->user)
            ->test('pages::reports.income-statement', ['company' => $this->company])
            ->call('exportPdf');
    });

    expect($this->rendered[0]['locale'])->toBe('en')
        ->and($this->rendered[0]['title'])->toBe('Income Statement');
});

it('renders a scheduled or emailed report in the organization document language', function () {
    app()->forgetInstance('current_company');

    $artifact = app(ReportRenderer::class)->render($this->company, 'reports.income-statement', [], 'pdf');

    expect($artifact->bytes)->toStartWith('%PDF')
        ->and($this->rendered[0]['locale'])->toBe('fr')
        ->and(App::getLocale())->toBe(config('app.locale'));
});
