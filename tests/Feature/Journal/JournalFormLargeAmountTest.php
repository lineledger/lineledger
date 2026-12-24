<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('answers a pasted amount that is far too large with a validation error', function () {
    $account = fn (AccountSubtype $subtype): int => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()->id;

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::journal.form', ['company' => $this->company])
        ->set('lines.0.account_id', $account(AccountSubtype::Expense))
        ->set('lines.0.debit', '99999999999999999999')
        ->set('lines.1.account_id', $account(AccountSubtype::Bank))
        ->set('lines.1.credit', '99999999999999999999')
        ->assertOk()
        ->call('saveDraft')
        ->assertHasErrors(['lines.0.debit', 'lines.1.credit']);

    expect(JournalEntry::query()->count())->toBe(0);
});
