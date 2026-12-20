<?php

use App\Actions\Charity\SaveDonationReceipt;
use App\Actions\Fundraising\EnsureFundraisingAccounts;
use App\Actions\Fundraising\SaveDonation;
use App\Actions\Fundraising\SaveGrant;
use App\Actions\Membership\SaveMember;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\MoneyFormat;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Donation;
use App\Models\DonationReceipt;
use App\Models\Grant;
use App\Models\MembershipLevel;
use App\Services\Fundraising\GrantPoster;
use App\Support\Money;
use Livewire\Livewire;

/*
 * The amounts on the membership, donation, grant and receipt forms: opening a
 * saved record and saving it again keeps every one to the cent, and an amount
 * that can't be read is an error on its field, never 0 and never blank.
 */

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'charity_registration_number' => '123456789RR0001',
        'features_fundraising' => true,
        'features_membership' => true,
        'fiscal_year_start_month' => 1,
    ]);
    app()->instance('current_company', $this->company);
    app(EnsureFundraisingAccounts::class)->handle($this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('type', AccountType::Income->value)->orderBy('code')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->setLocale('en');
});

dataset('money formats', [
    'English' => ['en', MoneyFormat::CommaPeriod],
    'French' => ['fr', MoneyFormat::SpaceComma],
]);

dataset('unreadable amounts', [
    'the app\'s own English format' => ['CA$50.00'],
    'the app\'s own French format' => ["50,00\u{00A0}\$"],
    'text' => ['fifty'],
    'three decimals' => ['50.005'],
]);

/** Put the app and the organization's documents in one language's money format. */
function nonProfitAmountsIn(string $locale, MoneyFormat $format): void
{
    test()->company->update(['money_format' => $format]);
    app()->setLocale($locale);

    expect(Money::fromCents(123456)->format())->toBe($locale === 'fr' ? "1\u{00A0}234,56\u{00A0}\$" : 'CA$1,234.56');
}

function nonProfitAmountsLevel(int $cents = 123456): MembershipLevel
{
    return MembershipLevel::factory()->create(['name' => 'Individual', 'default_dues_cents' => $cents, 'revenue_account_id' => test()->income->id]);
}

function nonProfitAmountsReceipt(array $overrides = []): DonationReceipt
{
    return app(SaveDonationReceipt::class)->handle(array_merge([
        'donor_name' => 'Jane Donor',
        'gift_type' => 'cash',
        'gift_date' => '2026-03-01',
        'amount_cents' => 500000,
        'advantage_cents' => 123456,
        'advantage_description' => 'Gala dinner',
    ], $overrides));
}

function nonProfitAmountsDonation(): Donation
{
    return app(SaveDonation::class)->handle([
        'donation_date' => '2026-03-01',
        'amount_cents' => 123456,
        'deposit_to_account_id' => test()->bank->id,
    ]);
}

function nonProfitAmountsGrant(int $cents = 1481472): Grant
{
    return app(SaveGrant::class)->handle([
        'name' => 'Operating Grant',
        'award_amount_cents' => $cents,
        'is_restricted' => true,
        'deposit_to_account_id' => test()->bank->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
    ]);
}

it('keeps a membership level\'s dues when the level is edited', function (string $locale, MoneyFormat $format) {
    $level = nonProfitAmountsLevel();
    nonProfitAmountsIn($locale, $format);

    Livewire::test('pages::settings.lists.membership-levels', ['company' => $this->company])
        ->call('openEdit', $level->id)
        ->assertSet('f_dues', '1234.56')
        ->set('f_name', 'Individual (renamed)')
        ->call('save')
        ->assertHasNoErrors();

    expect($level->fresh()->name)->toBe('Individual (renamed)')
        ->and($level->fresh()->default_dues_cents)->toBe(123456);
})->with('money formats');

it('keeps a member\'s dues override when the member is edited', function (string $locale, MoneyFormat $format) {
    $member = app(SaveMember::class)->handle([
        'contact_id' => Contact::factory()->create()->id,
        'membership_level_id' => nonProfitAmountsLevel(10000)->id,
        'dues_cents' => 123456,
    ]);
    nonProfitAmountsIn($locale, $format);

    Livewire::test('pages::members.form', ['company' => $this->company, 'member' => $member])
        ->assertSet('dues', '1234.56')
        ->set('notes', 'Moved house')
        ->call('save')
        ->assertHasNoErrors();

    expect($member->fresh()->notes)->toBe('Moved house')
        ->and($member->fresh()->dues_cents)->toBe(123456);
})->with('money formats');

it('keeps a dues override of zero apart from no override', function () {
    $level = nonProfitAmountsLevel(10000);
    $free = app(SaveMember::class)->handle(['contact_id' => Contact::factory()->create()->id, 'membership_level_id' => $level->id, 'dues_cents' => 0]);
    $standard = app(SaveMember::class)->handle(['contact_id' => Contact::factory()->create()->id, 'membership_level_id' => $level->id]);

    foreach ([$free, $standard] as $member) {
        Livewire::test('pages::members.form', ['company' => $this->company, 'member' => $member])->call('save')->assertHasNoErrors();
    }

    expect($free->fresh()->dues_cents)->toBe(0)
        ->and($standard->fresh()->dues_cents)->toBeNull();
});

it('keeps a donation receipt\'s amount when the draft is edited', function (string $locale, MoneyFormat $format) {
    $receipt = nonProfitAmountsReceipt(['amount_cents' => 123456, 'advantage_cents' => 0, 'advantage_description' => null]);
    nonProfitAmountsIn($locale, $format);

    Livewire::test('pages::donation-receipts.form', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->assertSet('amount', '1234.56')
        ->set('notes', 'Table 4')
        ->call('save')
        ->assertHasNoErrors();

    expect($receipt->fresh()->notes)->toBe('Table 4')
        ->and($receipt->fresh()->amount_cents)->toBe(123456)
        ->and($receipt->fresh()->eligible_amount_cents)->toBe(123456);
})->with('money formats');

it('keeps a donation receipt\'s advantage when the draft is edited', function (string $locale, MoneyFormat $format) {
    $receipt = nonProfitAmountsReceipt();
    nonProfitAmountsIn($locale, $format);

    Livewire::test('pages::donation-receipts.form', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->assertSet('advantage', '1234.56')
        ->set('notes', 'Table 4')
        ->call('save')
        ->assertHasNoErrors();

    expect($receipt->fresh()->advantage_cents)->toBe(123456)
        ->and($receipt->fresh()->eligible_amount_cents)->toBe(376544);
})->with('money formats');

it('keeps a donation\'s amount when the draft is edited', function (string $locale, MoneyFormat $format) {
    $donation = nonProfitAmountsDonation();
    nonProfitAmountsIn($locale, $format);

    Livewire::test('pages::donations.form', ['company' => $this->company, 'donation' => $donation])
        ->assertSet('amount', '1234.56')
        ->set('notes', 'Cheque 12')
        ->call('save')
        ->assertHasNoErrors();

    expect($donation->fresh()->notes)->toBe('Cheque 12')
        ->and($donation->fresh()->amount_cents)->toBe(123456);
})->with('money formats');

it('keeps a grant\'s award when the draft is edited', function (string $locale, MoneyFormat $format) {
    $grant = nonProfitAmountsGrant(123456);
    nonProfitAmountsIn($locale, $format);

    Livewire::test('pages::grants.form', ['company' => $this->company, 'grant' => $grant])
        ->assertSet('award', '1234.56')
        ->set('notes', 'Signed agreement on file')
        ->call('save')
        ->assertHasNoErrors();

    expect($grant->fresh()->notes)->toBe('Signed agreement on file')
        ->and($grant->fresh()->award_amount_cents)->toBe(123456);
})->with('money formats');

it('recognizes the amount the grant\'s Recognize dialog filled in', function (string $locale, MoneyFormat $format) {
    $grant = nonProfitAmountsGrant(1481472);
    app(GrantPoster::class)->postAward($grant);
    nonProfitAmountsIn($locale, $format);

    Livewire::test('pages::grants.show', ['company' => $this->company, 'grant' => $grant->fresh()])
        ->call('openRecognize')
        ->assertSet('recognizeAmount', '1234.56')
        ->set('recognizeDate', '2026-06-30')
        ->call('recognize')
        ->assertHasNoErrors();

    expect($grant->fresh()->recognized_to_date_cents)->toBe(123456);
})->with('money formats');

it('fills in no more than the grant has left to recognize', function () {
    $grant = nonProfitAmountsGrant(120000);
    app(GrantPoster::class)->postAward($grant);

    $page = Livewire::test('pages::grants.show', ['company' => $this->company, 'grant' => $grant->fresh()])
        ->set('recognizeAmount', '1150.00')
        ->set('recognizeDate', '2026-06-30')
        ->call('recognize')
        ->assertHasNoErrors();

    $page->call('openRecognize')->assertSet('recognizeAmount', '50.00')->call('recognize')->assertHasNoErrors();

    expect($grant->fresh()->deferredBalanceCents())->toBe(0);
});

it('refuses membership dues it can\'t read', function (string $amount) {
    $level = nonProfitAmountsLevel();

    Livewire::test('pages::settings.lists.membership-levels', ['company' => $this->company])
        ->call('openEdit', $level->id)
        ->set('f_dues', $amount)
        ->call('save')
        ->assertHasErrors('f_dues');

    expect($level->fresh()->default_dues_cents)->toBe(123456);
})->with('unreadable amounts');

it('refuses a dues override it can\'t read', function (string $amount) {
    $member = app(SaveMember::class)->handle([
        'contact_id' => Contact::factory()->create()->id,
        'membership_level_id' => nonProfitAmountsLevel(10000)->id,
        'dues_cents' => 7500,
    ]);

    Livewire::test('pages::members.form', ['company' => $this->company, 'member' => $member])
        ->set('dues', $amount)
        ->call('save')
        ->assertHasErrors('dues');

    expect($member->fresh()->dues_cents)->toBe(7500);
})->with('unreadable amounts');

it('refuses a receipt amount or advantage it can\'t read', function (string $amount) {
    $receipt = nonProfitAmountsReceipt();
    $page = fn () => Livewire::test('pages::donation-receipts.form', ['company' => $this->company, 'donationReceipt' => $receipt]);

    $page()->set('amount', $amount)->call('save')->assertHasErrors('amount')->assertHasNoErrors('advantage');
    $page()->set('advantage', $amount)->call('save')->assertHasErrors('advantage')->assertHasNoErrors('amount');

    expect($receipt->fresh()->amount_cents)->toBe(500000)
        ->and($receipt->fresh()->advantage_cents)->toBe(123456);
})->with('unreadable amounts');

it('refuses a donation amount it can\'t read', function (string $amount) {
    $donation = nonProfitAmountsDonation();

    Livewire::test('pages::donations.form', ['company' => $this->company, 'donation' => $donation])
        ->set('amount', $amount)
        ->call('save')
        ->assertHasErrors('amount')
        ->assertSee('Enter a valid amount, e.g. 100.00.');

    expect($donation->fresh()->amount_cents)->toBe(123456);
})->with('unreadable amounts');

it('refuses a grant award it can\'t read', function (string $amount) {
    $grant = nonProfitAmountsGrant(123456);

    Livewire::test('pages::grants.form', ['company' => $this->company, 'grant' => $grant])
        ->set('award', $amount)
        ->call('save')
        ->assertHasErrors('award')
        ->assertSee('Enter a valid amount, e.g. 100.00.');

    expect($grant->fresh()->award_amount_cents)->toBe(123456);
})->with('unreadable amounts');

it('refuses to recognize an amount it can\'t read', function (string $amount) {
    $grant = nonProfitAmountsGrant();
    app(GrantPoster::class)->postAward($grant);

    Livewire::test('pages::grants.show', ['company' => $this->company, 'grant' => $grant->fresh()])
        ->set('recognizeAmount', $amount)
        ->set('recognizeDate', '2026-06-30')
        ->call('recognize')
        ->assertHasErrors('recognizeAmount')
        ->assertSee('Enter a valid amount, e.g. 100.00.');

    Livewire::test('pages::reports.statement-of-operations', ['company' => $this->company])
        ->call('openRecognizeModal')
        ->set('recAmount', $amount)
        ->set('recDate', '2026-06-30')
        ->call('recognizeDeferred')
        ->assertHasErrors('recAmount');

    expect($grant->fresh()->recognized_to_date_cents)->toBe(0);
})->with('unreadable amounts');

it('treats an amount of only spaces as left blank', function () {
    $level = nonProfitAmountsLevel();
    $receipt = nonProfitAmountsReceipt();

    Livewire::test('pages::settings.lists.membership-levels', ['company' => $this->company])
        ->call('openEdit', $level->id)->set('f_dues', ' ')->call('save')->assertHasNoErrors();
    Livewire::test('pages::donation-receipts.form', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->set('advantage', ' ')->set('advantage_description', '')->call('save')->assertHasNoErrors();

    expect($level->fresh()->default_dues_cents)->toBe(0)
        ->and($receipt->fresh()->advantage_cents)->toBe(0);
});

it('refuses negative dues and a negative advantage', function () {
    $level = nonProfitAmountsLevel();
    $member = app(SaveMember::class)->handle(['contact_id' => Contact::factory()->create()->id, 'membership_level_id' => $level->id]);
    $receipt = nonProfitAmountsReceipt();

    Livewire::test('pages::settings.lists.membership-levels', ['company' => $this->company])
        ->call('openEdit', $level->id)->set('f_dues', '-5')->call('save')->assertHasErrors('f_dues');
    Livewire::test('pages::members.form', ['company' => $this->company, 'member' => $member])
        ->set('dues', '-5')->call('save')->assertHasErrors('dues');
    Livewire::test('pages::donation-receipts.form', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->set('advantage', '-5')->call('save')->assertHasErrors('advantage');

    expect($receipt->fresh()->eligible_amount_cents)->toBe(376544);
});
