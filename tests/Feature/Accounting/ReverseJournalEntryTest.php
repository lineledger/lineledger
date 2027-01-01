<?php

use App\Actions\Accounting\ReverseJournalEntry;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\FundType;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Fund;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    // The dates below are in 2026, which has to be the current fiscal year.
    $this->travelTo('2026-07-15 12:00:00');

    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function postedEntry(): JournalEntry
{
    $entry = JournalEntry::create([
        'entry_no' => 'JE-000001',
        'entry_date' => '2026-03-31',
        'memo' => 'Accrual',
    ]);

    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();

    $entry->lines()->create(['account_id' => $bank->id, 'debit_cents' => 10000, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 10000, 'line_order' => 1]);

    return app(JournalPoster::class)->post($entry);
}

it('creates a balanced draft reversal with swapped debits and credits', function () {
    $original = postedEntry();

    $reversal = app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));

    expect($reversal->is_posted)->toBeFalse()
        ->and($reversal->entry_date->toDateString())->toBe('2026-04-01')
        ->and($reversal->reverses_entry_id)->toBe($original->id)
        ->and($reversal->isBalanced())->toBeTrue();

    $originalLines = $original->fresh()->lines->keyBy('account_id');
    foreach ($reversal->lines as $line) {
        expect($line->debit_cents)->toBe($originalLines[$line->account_id]->credit_cents)
            ->and($line->credit_cents)->toBe($originalLines[$line->account_id]->debit_cents);
    }
});

it('leaves the original posted and not voided', function () {
    $original = postedEntry();

    app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));

    expect($original->fresh()->is_posted)->toBeTrue()
        ->and($original->fresh()->isVoided())->toBeFalse();
});

it('stamps the original reversed_by_entry_id only once the reversal is posted', function () {
    $original = postedEntry();

    $reversal = app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));

    // Draft reversal: original not yet linked.
    expect($original->fresh()->reversed_by_entry_id)->toBeNull();

    app(JournalPoster::class)->post($reversal);

    expect($original->fresh()->reversed_by_entry_id)->toBe($reversal->id);
});

it('offers Reverse only for posted, non-voided entries on the show page', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);

    $posted = postedEntry();

    $draft = JournalEntry::create(['entry_no' => 'JE-000002', 'entry_date' => '2026-03-31']);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $draft->lines()->create(['account_id' => $bank->id, 'debit_cents' => 5000, 'credit_cents' => 0, 'line_order' => 0]);
    $draft->lines()->create(['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 5000, 'line_order' => 1]);

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $posted])
        ->assertSeeHtml('data-test="reverse-entry-button"');

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $draft])
        ->assertDontSeeHtml('data-test="reverse-entry-button"');
});

it('creates the reversal through the show page action', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($owner);

    $original = postedEntry();

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $original])
        ->assertSet('reverseDate', '2026-04-01')
        ->set('reverseDate', '2026-04-15')
        ->call('reverse')
        ->assertHasNoErrors();

    $reversal = JournalEntry::query()->where('reverses_entry_id', $original->id)->firstOrFail();
    expect($reversal->is_posted)->toBeFalse()
        ->and($reversal->entry_date->toDateString())->toBe('2026-04-15');
});

it('preserves the fund dimension on the reversal lines', function () {
    // Regression guard: reversal copied class_id/location_id but dropped fund_id,
    // corrupting the nonprofit fund dimension on the reversing entry.
    $fund = Fund::create(['name' => 'Building Fund', 'fund_type' => FundType::Restricted, 'is_default' => false, 'is_active' => true]);

    $entry = JournalEntry::create(['entry_no' => 'JE-FUND', 'entry_date' => '2026-03-31', 'memo' => 'Restricted gift']);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $entry->lines()->create(['account_id' => $bank->id, 'debit_cents' => 10000, 'credit_cents' => 0, 'line_order' => 0, 'fund_id' => $fund->id]);
    $entry->lines()->create(['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 10000, 'line_order' => 1, 'fund_id' => $fund->id]);
    $original = app(JournalPoster::class)->post($entry);

    $reversal = app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));

    expect($reversal->lines)->toHaveCount(2)
        ->and($reversal->lines->pluck('fund_id')->unique()->values()->all())->toBe([$fund->id]);
});

it('refuses to post a reversal of an entry that has since been voided', function () {
    $original = postedEntry();
    $reversal = app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));

    app(JournalPoster::class)->void($original->fresh());

    expect(fn () => app(JournalPoster::class)->post($reversal->fresh()))
        ->toThrow(PostingValidationException::class, 'has been voided');

    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    expect($reversal->fresh()->isPosted())->toBeFalse()
        ->and($income->balance_cents)->toBe(0);
});

it('refuses to post a second reversal of the same entry', function () {
    $original = postedEntry();
    $first = app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));
    $second = app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));

    app(JournalPoster::class)->post($first);

    expect(fn () => app(JournalPoster::class)->post($second->fresh()))
        ->toThrow(PostingValidationException::class, "reversed by entry {$first->entry_no}");

    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    expect($second->fresh()->isPosted())->toBeFalse()
        ->and($original->fresh()->reversed_by_entry_id)->toBe($first->id)
        ->and($income->balance_cents)->toBe(0);
});

it('reverses an entry again once its first reversal has been voided', function () {
    $poster = app(JournalPoster::class);
    $original = postedEntry();
    $first = $poster->post(app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01')));
    $poster->void($first);

    $second = $poster->post(app(ReverseJournalEntry::class)->handle($original->fresh(), CarbonImmutable::parse('2026-04-02')));

    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    expect($original->fresh()->reversed_by_entry_id)->toBe($second->id)
        ->and($income->balance_cents)->toBe(0);
});

it('refuses to void an entry whose reversal is posted, until that reversal is voided', function () {
    $poster = app(JournalPoster::class);
    $income = fn (): int => Account::query()->where('subtype', AccountSubtype::Income->value)->first()->balance_cents;
    $original = postedEntry();
    $reversal = $poster->post(app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01')));

    expect(fn () => $poster->void($original->fresh()))
        ->toThrow(PostingValidationException::class, "Void entry {$reversal->entry_no} first")
        ->and($original->fresh()->isVoided())->toBeFalse()
        ->and($income())->toBe(0);

    $poster->void($reversal->fresh());
    $void = $poster->void($original->fresh());

    expect($original->fresh()->isVoided())->toBeTrue()
        ->and($original->fresh()->reversed_by_entry_id)->toBe($void->id)
        ->and($income())->toBe(0);
});

it('refuses to start a reversal of an entry that is voided, reversed or still a draft', function () {
    $poster = app(JournalPoster::class);
    $reverse = app(ReverseJournalEntry::class);
    $date = CarbonImmutable::parse('2026-04-01');

    $original = postedEntry();
    $reversal = $poster->post($reverse->handle($original, $date));
    expect(fn () => $reverse->handle($original->fresh(), $date))->toThrow(PostingValidationException::class, "reversed by entry {$reversal->entry_no}");

    $poster->void($reversal);
    $poster->void($original->fresh());
    expect(fn () => $reverse->handle($original->fresh(), $date))->toThrow(PostingValidationException::class, 'has been voided');

    $draft = JournalEntry::create(['entry_no' => 'JE-DRAFT', 'entry_date' => '2026-03-31']);
    expect(fn () => $reverse->handle($draft, $date))->toThrow(PostingValidationException::class);
});

it('stops offering Reverse on the page once the entry is reversed, and says why if it is asked anyway', function () {
    actAsCompanyOwner($this->company);
    $original = postedEntry();
    $page = Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $original])
        ->assertSeeHtml('data-test="reverse-entry-button"');

    $reversal = app(JournalPoster::class)->post(app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01')));

    // The page that was open before the reversal was posted.
    $page->call('reverse')->assertOk()->assertNoRedirect()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($params['slots']['text'] ?? '', "reversed by entry {$reversal->entry_no}"));

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $original->fresh()])
        ->assertDontSeeHtml('data-test="reverse-entry-button"')
        ->assertSeeHtml('data-test="void-entry-button"');

    expect(JournalEntry::query()->where('reverses_entry_id', $original->id)->count())->toBe(1);
});

it('explains the refusal on the form that posts the draft reversal', function () {
    actAsCompanyOwner($this->company);
    $original = postedEntry();
    $reversal = app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse('2026-04-01'));
    app(JournalPoster::class)->void($original->fresh());

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $reversal])
        ->call('postEntry')
        ->assertOk()
        ->assertHasErrors('lines')
        ->assertNoRedirect()
        ->assertSee("Entry {$original->entry_no} has been voided");

    expect($reversal->fresh()->isPosted())->toBeFalse();
});

it('names the reversing and reversed entries by number, not record id', function () {
    $original = postedEntry();
    $original->update(['entry_no' => 'JE-004711']);
    $reversal = app(JournalPoster::class)->void($original);

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $original->fresh()])
        ->assertSeeInOrder(['Reversed by', $reversal->entry_no])
        ->assertDontSee('#'.$reversal->id.'</a>', false);

    Livewire::test('pages::journal.show', ['company' => $this->company, 'entry' => $reversal->fresh()])
        ->assertSeeInOrder(['Reverses', 'JE-004711'])
        ->assertDontSee('#'.$original->id.'</a>', false);
});
