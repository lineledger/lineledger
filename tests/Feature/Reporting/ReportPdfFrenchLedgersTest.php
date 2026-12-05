<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

/*
 * Sub-ledger, list and banking report PDFs print in the organization's
 * document language, like its invoices: an English-speaking viewer of a
 * French organization downloads French PDFs.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['locale' => 'fr']);
    $this->user = User::factory()->create(['locale' => 'en']);
    actAsCompanyOwner($this->company, $this->user);
    app()->instance('current_company', $this->company);

    // Capture each PDF view as it is composed, then render it again in the
    // locale it was composed in, to read the HTML dompdf was given.
    $this->composed = [];
    View::composer(['pdf.reports.*', 'pdf.reconciliations.*'], function ($view) {
        if (! str_starts_with($view->getName(), 'pdf.reports._')) {
            $this->composed[] = ['name' => $view->getName(), 'data' => $view->getData(), 'locale' => App::getLocale()];
        }
    });
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * Run a page export as an English-speaking viewer; return the PDF's HTML.
 *
 * @param  array<string, mixed>  $params
 */
function frenchLedgerPdfHtml(string $component, array $params, string $method = 'exportPdf'): string
{
    Locales::using('en', function () use ($component, $params, $method) {
        Livewire::actingAs(test()->user)
            ->test($component, ['company' => test()->company] + $params)
            ->call($method)
            ->assertFileDownloaded();
    });

    expect(test()->composed)->not->toBeEmpty();
    $render = test()->composed[0];
    expect($render['locale'])->toBe('fr');

    test()->composed = [];

    return Locales::using($render['locale'], fn () => view($render['name'], $render['data'])->render());
}

it('prints the AR aging PDF in French', function () {
    $html = frenchLedgerPdfHtml('pages::reports.ar-aging', []);

    expect($html)
        ->toContain('Vieillissement CC')
        ->toContain('Courant')
        ->toContain('Aucune facture ouverte à cette date.')
        ->toContain('Généré')
        ->not->toContain('No open invoices')
        ->not->toContain('Generated');
});

it('prints the transactions PDF in French', function () {
    $html = frenchLedgerPdfHtml('pages::reports.transactions', []);

    expect($html)
        ->toContain('Opérations')
        ->toContain('N° d’écriture')
        ->toContain('Débit')
        ->toContain('Aucune opération ne correspond à ces filtres.')
        ->not->toContain('Entry #')
        ->not->toContain('No transactions match');
});

it('prints the sales tax PDF in French, agency names included', function () {
    $html = frenchLedgerPdfHtml('pages::reports.sales-tax', []);

    expect($html)
        ->toContain('Taxe de vente')
        ->toContain('Administration')
        ->toContain('Montant net dû')
        ->toContain('Agence du revenu du Canada')
        ->not->toContain('Net owing')
        ->not->toContain('Canada Revenue Agency');
});

it('prints the bank reconciliation PDF in French', function () {
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $reconciliation = BankReconciliation::factory()->completed()->create(['account_id' => $bank->id]);

    $html = frenchLedgerPdfHtml('pages::banking.reconciliation-show', ['reconciliation' => $reconciliation]);

    expect($html)
        ->toContain('Rapprochement bancaire')
        ->toContain('Sommaire')
        ->toContain('Solde pointé')
        ->toContain('Dépôts et autres crédits')
        ->toContain('Chèques et paiements')
        ->not->toContain('Beginning balance')
        ->not->toContain('Deposits and Other Credits');
});

it('keeps English report PDFs for an English organization', function () {
    $this->company->update(['locale' => 'en']);

    Locales::using('fr', function () {
        Livewire::actingAs($this->user)
            ->test('pages::reports.ar-aging', ['company' => $this->company])
            ->call('exportPdf');
    });

    $render = $this->composed[0];
    $html = Locales::using($render['locale'], fn () => view($render['name'], $render['data'])->render());

    expect($render['locale'])->toBe('en')
        ->and($html)->toContain('AR Aging')
        ->toContain('No open invoices as of this date.');
});
