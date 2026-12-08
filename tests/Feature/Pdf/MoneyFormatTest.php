<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\MoneyFormat;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\ReminderTier;
use App\Models\User;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Services\Reporting\Render\ReportRenderer;
use App\Support\DocumentNumbers;
use App\Support\Locales;
use App\Support\Tax\LineTaxBreakdown;
use Livewire\Livewire;
use Smalot\PdfParser\Parser;

/*
 * An organization's money format: how amounts print on its documents. Left on
 * Automatic, each document follows its own language (1 234,56 $ in French,
 * $1,234.56 in English); a chosen format applies to every document. Screens
 * keep 1,234.56.
 */

/** A PDF's text with every kind of space (a no-break one included) as one plain space. */
function moneyFormatPdfText(string $bytes): string
{
    return (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', (new Parser)->parseContent($bytes)->getText());
}

/** A draft invoice for one line of 1,234.56, no tax. */
function moneyFormatInvoice(Company $company, ?string $contactLocale = null): Invoice
{
    app()->instance('current_company', $company);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $customer = Contact::query()->create([
        'display_name' => 'Client '.uniqid(),
        'is_customer' => true,
        'locale' => $contactLocale,
    ]);

    return app(SaveInvoice::class)->handle([
        'contact_id' => $customer->id,
        'invoice_date' => '2026-06-01',
        'due_date' => '2026-06-30',
        'lines' => [['account_id' => $income->id, 'quantity' => '1.5', 'unit_price_cents' => 82304]],
    ]);
}

afterEach(fn () => app()->forgetInstance('current_company'));

it('writes numbers, symbols and rates in each format', function () {
    expect(MoneyFormat::CommaPeriod->example())->toBe('$1,234.56')
        ->and(MoneyFormat::SpaceComma->example())->toBe("1\u{00A0}234,56\u{00A0}$")
        ->and(MoneyFormat::PeriodComma->example('€'))->toBe("1.234,56\u{00A0}€")
        ->and(MoneyFormat::SpaceComma->withSymbol('5,00', 'CA$'))->toBe("5,00\u{00A0}$\u{00A0}CA")
        ->and(MoneyFormat::CommaPeriod->withSymbol('5.00', 'CA$'))->toBe('CA$5.00')
        ->and(MoneyFormat::SpaceComma->percent('9.975'))->toBe("9,975\u{00A0}%")
        ->and(MoneyFormat::CommaPeriod->percent('9.975'))->toBe('9.975%')
        ->and(MoneyFormat::forLanguage('fr'))->toBe(MoneyFormat::SpaceComma)
        ->and(MoneyFormat::forLanguage('en'))->toBe(MoneyFormat::CommaPeriod);
});

it('keeps 1,234.56 outside a document, even in French', function () {
    Locales::using('fr', function () {
        expect(DocumentNumbers::number(1234.56, 2))->toBe('1,234.56')
            ->and(DocumentNumbers::quantity('1.5000'))->toBe('1.5')
            ->and(LineTaxBreakdown::labelWithRate('TVP', 7))->toBe('TVP 7.00%');
    });
});

it('follows the document language inside a document until the organization picks a format', function () {
    $company = Company::factory()->create(['locale' => 'fr']);

    Locales::forOrganizationDocument($company, function () {
        expect(DocumentNumbers::number(1234.56, 2))->toBe("1\u{00A0}234,56")
            ->and(DocumentNumbers::quantity('1.5000'))->toBe('1,5')
            ->and(DocumentNumbers::quantity(1234.5, 2, grouped: true))->toBe("1\u{00A0}234,50")
            ->and(LineTaxBreakdown::labelWithRate('TVP', 7))->toBe("TVP 7,00\u{00A0}%")
            // A document with no organization in hand carries on the enclosing one's format.
            ->and(DocumentNumbers::using(null, fn () => DocumentNumbers::number(1234.56, 2)))->toBe("1\u{00A0}234,56");
    });

    $company->update(['money_format' => MoneyFormat::PeriodComma]);

    Locales::forOrganizationDocument($company->fresh(), function () {
        expect(DocumentNumbers::number(1234.56, 2))->toBe('1.234,56');
    });
});

it('prints a French invoice in the French format and an English one in the English format', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create(['locale' => 'fr']);

    $french = moneyFormatPdfText(app(InvoicePdfRenderer::class)->raw($company, moneyFormatInvoice($company)));
    $english = moneyFormatPdfText(app(InvoicePdfRenderer::class)->raw($company, moneyFormatInvoice($company, 'en')));

    expect($french)->toContain('1 234,56 $')
        ->toContain('823,04')
        ->toContain(' 1,5 ')
        ->not->toContain('1,234.56')
        ->and($english)->toContain('$1,234.56')
        ->toContain('823.04')
        ->not->toContain('1 234,56');
});

it('prints every invoice in the format the organization picked', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create([
        'locale' => 'fr',
        'money_format' => MoneyFormat::CommaPeriod,
    ]);

    $text = moneyFormatPdfText(app(InvoicePdfRenderer::class)->raw($company, moneyFormatInvoice($company)));

    expect($text)->toContain('$1,234.56')
        ->toContain('FACTURE')
        ->not->toContain('1 234,56');
});

it('prints report PDFs in the money format', function () {
    $company = Company::factory()->create(['locale' => 'fr']);
    actAsCompanyOwner($company);
    $income = acctOfType($company, AccountType::Income);
    $bank = acctOfType($company, AccountType::Asset);
    // The organization's own today: the report runs to it, and after midnight
    // UTC that is still the day before the server's.
    postEntry($company, $company->currentDateTime()->toDateString(), [
        ['account' => $bank, 'debit' => 123456],
        ['account' => $income, 'credit' => 123456],
    ]);
    app()->instance('current_company', $company);

    $text = moneyFormatPdfText(app(ReportRenderer::class)->render($company, 'reports.income-statement', [], 'pdf')->bytes);

    expect($text)->toContain('1 234,56')->not->toContain('1,234.56');
});

it('writes the amount in a reminder email the way the customer reads it', function () {
    $company = Company::factory()->create(['locale' => 'fr', 'currency_code' => 'CAD']);
    $invoice = moneyFormatInvoice($company);
    $tier = new ReminderTier(['body' => 'Solde : :amount']);

    expect($tier->renderBody($invoice->fresh()))->toBe("Solde : 1\u{00A0}234,56 CAD");
});

it('lets an owner pick a money format, or go back to automatic', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    $owner = actAsCompanyOwner($company);
    app()->instance('current_company', $company);

    Livewire::actingAs($owner)
        ->test('pages::companies.edit', ['company' => $company])
        ->assertSet('moneyFormat', '')
        ->assertSee(__('Money format'))
        ->set('moneyFormat', 'space_comma')
        ->call('updateCompany')
        ->assertHasNoErrors();

    expect($company->fresh()->money_format)->toBe(MoneyFormat::SpaceComma);

    Livewire::actingAs($owner)
        ->test('pages::companies.edit', ['company' => $company->fresh()])
        ->assertSet('moneyFormat', 'space_comma')
        ->set('moneyFormat', '')
        ->call('updateCompany')
        ->assertHasNoErrors();

    expect($company->fresh()->money_format)->toBeNull();
});

it('rejects a money format it does not offer', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    $owner = actAsCompanyOwner($company);
    app()->instance('current_company', $company);

    Livewire::actingAs($owner)
        ->test('pages::companies.edit', ['company' => $company])
        ->set('moneyFormat', 'apostrophe_period')
        ->call('updateCompany')
        ->assertHasErrors('moneyFormat');

    expect($company->fresh()->money_format)->toBeNull();
});

it('does not let a member without settings access change the money format', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    $member = User::factory()->create();
    $company->members()->attach($member, ['role' => CompanyRole::Custom->value]);
    app()->instance('current_company', $company);

    Livewire::actingAs($member)
        ->test('pages::companies.edit', ['company' => $company])
        ->set('moneyFormat', 'space_comma')
        ->call('updateCompany')
        ->assertForbidden();

    expect($company->fresh()->money_format)->toBeNull();
});
