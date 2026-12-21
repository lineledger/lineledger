<?php

use App\Actions\Deadlines\AddSuggestedDeadlines;
use App\Enums\LegalStructure;
use App\Enums\OrganizationType;
use App\Models\Company;
use App\Models\Deadline;
use App\Services\Deadlines\Suggestions\CanadaCatalog;
use App\Services\Deadlines\Suggestions\SuggestionChoices;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * A deadline added from the suggestions stays when the organization's filing
 * profile changes; the Deadlines page says so, and changes nothing itself.
 */

/** @param list<string> $keys */
function deadlineFilingProfileCompany(OrganizationType $type, ?LegalStructure $structure, ?string $number, array $keys): Company
{
    $company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => $type,
        'legal_structure' => $structure,
        'charity_registration_number' => $number,
    ]);
    app()->instance('current_company', $company);
    test()->actingAs(actAsCompanyOwner($company));
    app(AddSuggestedDeadlines::class)->handle($company, new SuggestionChoices, $keys, null, '2026-01-01');

    return $company;
}

afterEach(fn () => app()->forgetInstance('current_company'));

it('says when a T1044 deadline no longer applies, and that the T3010 is missing', function () {
    $company = deadlineFilingProfileCompany(OrganizationType::NonProfit, LegalStructure::NonProfitCorporation, null, ['ca.t2.return', 'ca.t1044']);
    $page = fn () => Livewire::test('pages::deadlines.index', ['company' => $company->fresh()]);
    $before = Deadline::query()->orderBy('id')->get()->toArray();

    $page()->assertDontSeeHtml('deadline-filing-mismatch');

    $company->update(['legal_structure' => LegalStructure::RegisteredCharity, 'charity_registration_number' => '123456789RR0001']);

    $page()->assertSeeHtml('deadline-filing-mismatch')
        ->assertSeeInOrder(['no longer apply', 'T2 corporation income tax return', 'T1044 non-profit information return', 'These returns do', 'T3010 charity information return', 'not on your list yet'])
        ->assertSeeHtml(route('deadlines.suggestions', ['company' => $company->slug]));

    expect(Deadline::query()->orderBy('id')->get()->toArray())->toBe($before);

    app(AddSuggestedDeadlines::class)->handle($company->fresh(), new SuggestionChoices, ['ca.t3010'], null, '2026-01-01');
    $page()->assertSeeHtml('deadline-filing-mismatch')->assertDontSee('not on your list yet');

    // Settled once the old ones are archived.
    Deadline::query()->whereIn('template_key', ['ca.t2.return', 'ca.t1044'])->update(['archived_at' => now()]);
    $page()->assertDontSeeHtml('deadline-filing-mismatch');
});

it('leaves the T1044 and the T3010 alone while it isn\'t known whether the CRA registered the charity', function (LegalStructure $structure) {
    $company = deadlineFilingProfileCompany(OrganizationType::Charity, $structure, '123456789RR0001', ['ca.t3010']);
    Deadline::factory()->create(['template_key' => 'ca.t1044', 'title' => 'T1044']);
    $company->update(['charity_registration_number' => null]);

    Livewire::test('pages::deadlines.index', ['company' => $company->fresh()])->assertDontSeeHtml('deadline-filing-mismatch');
})->with([LegalStructure::RegisteredCharity, LegalStructure::NonProfitCorporation]);

it('says nothing about deadlines that don\'t depend on the filing profile', function () {
    $company = deadlineFilingProfileCompany(OrganizationType::Charity, LegalStructure::RegisteredCharity, '123456789RR0001', ['ca.t3010']);
    Deadline::factory()->create(['template_key' => 'ca.gst_hst.instalments']);
    Deadline::factory()->create(['template_key' => null, 'title' => 'T1044']);

    Livewire::test('pages::deadlines.index', ['company' => $company])->assertDontSeeHtml('deadline-filing-mismatch');
});

it('knows every deadline the catalog offers from the filing profile', function () {
    preg_match_all("/new SuggestedDeadline\\('([^']+)'/", Str::after((string) file_get_contents((string) (new ReflectionClass(CanadaCatalog::class))->getFileName()), 'function incomeTax('), $offered);

    expect($offered[1])->toEqualCanonicalizing([...CanadaCatalog::FILING_PROFILE_KEYS, 'ca.t5018']);
});
