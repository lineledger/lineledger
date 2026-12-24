<?php

use App\Models\Company;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['email' => 'office@acme.test']);
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function saveAdditionalEmails(string $typed)
{
    return Livewire::test('pages::companies.edit', ['company' => test()->company->fresh()])
        ->set('additionalEmails', $typed)
        ->call('updateCompany');
}

it('saves several addresses, without repeats or the main one', function () {
    saveAdditionalEmails(' books@acme.test, owner@acme.test,Books@acme.test, OFFICE@acme.test')->assertHasNoErrors();

    expect($this->company->fresh())
        ->email->toBe('office@acme.test')
        ->additional_emails->toBe(['books@acme.test', 'owner@acme.test']);

    Livewire::test('pages::companies.edit', ['company' => $this->company->fresh()])
        ->assertSet('additionalEmails', 'books@acme.test, owner@acme.test');

    saveAdditionalEmails('')->assertHasNoErrors();
    expect($this->company->fresh()->additional_emails)->toBeNull();
});

it('refuses a malformed address or too many', function (string $typed) {
    saveAdditionalEmails($typed)->assertHasErrors('additionalEmails');

    expect($this->company->fresh()->additional_emails)->toBeNull();
})->with(['books@acme.test, nope', 'a@a.test, b@a.test, c@a.test, d@a.test, e@a.test']);
