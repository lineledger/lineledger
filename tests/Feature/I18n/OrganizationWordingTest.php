<?php

use App\Models\Company;
use App\Models\User;
use App\Notifications\LedgerIntegrityAlert;
use App\Support\Translation\KeyExtractor;
use Livewire\Livewire;

/*
 * The interface calls a tenant an organization; the code calls it a company.
 */

it('says organization, not company, wherever a person reads about their organization', function () {
    // Where "company" is right: the law, a contact's employer, a sample's name, a command or a file.
    $phrases = [
        '/Demo Company|“Office Supply Company”|QuickBooks company/',
        '/Companies (House|Registry|Acts?)/',
        '/\b(limited|private|small|big|insurance|card) compan(y|ies)\b/i',
        '/\bcompany (numbers?|card|information|details|on the Isle of Man)\b/i',
        '/\bcompany’s accounting reference date\b/',
        '/--company=|\{company-slug\}|companies\.jsonl|companies:purge-deleted|company_(deleted|restored|purged|member_role_changed)|per-company lines above/',
        '/:company\b/',
    ];
    $strings = [
        'Company', // the column on the customer and vendor contact lists
        'Company name', // a customer's, vendor's or member's
        'Name, company or email…',
        'Company profile', // the MCP tool's title, and the text that names it
        'People and companies you invoice.',
        'Company Tax Return (CT600)',
        'Companies file accounts with Companies House every year.',
        'Companies with profits over £1.5 million pay in instalments instead.',
        'Every company files a confirmation statement at least once every 12 months.',
    ];
    $starts = [
        'One naming note before you start.',
        'Fill in any contact details you have: Company name',
        'On the Profile tab',
        'The Lists group holds plain reference exports',
        'The last five listings exist so an assistant',
        'Under Contact, choose New contact',
    ];

    $wrong = collect(KeyExtractor::keys())
        ->reject(fn (string $key) => in_array($key, $strings, true) || str($key)->startsWith($starts))
        ->filter(fn (string $key) => preg_match('/\bcompan(y|ies)\b/i', (string) preg_replace($phrases, '', $key)) === 1)
        ->values()
        ->all();

    expect($wrong)->toBe([], 'Say "organization" for the tenant. If "company" is right here, add it to the list in this test.');
});

it('labels the last step of the setup wizard with the organization’s name and type', function () {
    $user = User::factory()->create();
    $user->companies()->detach();

    Livewire::actingAs($user)
        ->test('pages::welcome.setup-wizard')
        ->set('companyName', 'Edgemont Photo Club')
        ->set('step', 8)
        ->assertSeeInOrder(['Ready to create your organization', 'Organization name', 'Edgemont Photo Club', 'Jurisdiction', 'Organization type']);
});

it('names the organization in the message for a missing name', function (string $locale, string $message) {
    $user = User::factory()->create(['locale' => $locale]);
    $company = Company::factory()->create();
    actAsCompanyOwner($company, $user);
    app()->setLocale($locale);

    Livewire::actingAs($user)
        ->test('pages::companies.edit', ['company' => $company])
        ->set('companyName', '')
        ->call('updateCompany')
        ->assertSee($message);
})->with([
    'English' => ['en', 'The organization name field is required.'],
    'French' => ['fr', 'nom de l’organisation'],
]);

it('heads the settings menu for the current organization', function () {
    $company = Company::factory()->create();

    $this->actingAs(actAsCompanyOwner($company))
        ->get(route('settings.invoices', ['company' => $company]))
        ->assertOk()
        ->assertSeeInOrder(['Organizations', 'This organization', 'Users and roles']);
});

it('says organization in the ledger integrity alert', function () {
    $mail = (new LedgerIntegrityAlert([7 => ['Out of balance']]))->toMail(new stdClass);

    expect($mail->introLines)->toContain('1 organization reported integrity issues during the nightly check.', '**Organization 7:**');
});
