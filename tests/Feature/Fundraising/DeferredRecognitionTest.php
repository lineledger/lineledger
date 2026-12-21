<?php

use App\Actions\Accounting\RecognizeDeferredContribution as RecognizeFromStatement;
use App\Actions\Fundraising\EnsureFundraisingAccounts;
use App\Actions\Fundraising\SaveDonation;
use App\Actions\Fundraising\SaveGrant;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\GrantStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Grant;
use App\Models\JournalEntry;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Fundraising\DonationPoster;
use App\Services\Fundraising\GrantPoster;
use App\Services\Fundraising\RecognizeDeferredContribution;
use App\Services\Posting\JournalPoster;
use App\Services\Reporting\ReportCalculator;
use App\Support\Database\OrganizationTurn;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * A deferred contribution is recognized once, whichever page releases it and in
 * whatever order the releases are dated.
 */

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'non_profit',
        'contribution_method' => 'deferral',
        'features_fundraising' => true,
        'fiscal_year_start_month' => 1,
    ]);
    app()->instance('current_company', $this->company);
    app(EnsureFundraisingAccounts::class)->handle($this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->deferred = Account::query()->where('type', AccountType::Liability->value)->where('name', 'like', '%Deferred%')->orderBy('code')->firstOrFail();
    $this->revenue = Account::query()->where('type', AccountType::Income->value)->where('name', 'like', '%Grant%')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** Post a journal entry: DR one account, CR another. */
function deferredRecognitionEntry(string $date, Account $debit, Account $credit, int $cents): JournalEntry
{
    $entry = JournalEntry::create(['entry_no' => uniqid('JE-'), 'entry_date' => $date]);
    $entry->lines()->create(['account_id' => $debit->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $credit->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1]);

    return app(JournalPoster::class)->post($entry->fresh());
}

/** Receive a restricted gift into the deferred account. */
function deferredRecognitionGift(string $date, int $cents): void
{
    deferredRecognitionEntry($date, test()->bank, test()->deferred, $cents);
}

/** Release from the Statement of Operations dialog's action. */
function deferredRecognitionRelease(string $date, int $cents): JournalEntry
{
    return app(RecognizeFromStatement::class)->handle(
        company: test()->company,
        liabilityAccountId: test()->deferred->id,
        revenueAccountId: test()->revenue->id,
        amountCents: $cents,
        date: $date,
    );
}

function deferredRecognitionGrant(int $cents = 120000, string $start = '2026-01-01'): Grant
{
    $grant = app(SaveGrant::class)->handle([
        'name' => 'Program Grant',
        'award_amount_cents' => $cents,
        'is_restricted' => true,
        'deposit_to_account_id' => test()->bank->id,
        'revenue_account_id' => test()->revenue->id,
        'period_start' => $start,
        'period_end' => '2026-12-31',
    ]);
    app(GrantPoster::class)->postAward($grant);

    return $grant->fresh();
}

function deferredRecognitionBalance(string $date = '2026-12-31'): int
{
    return app(ReportCalculator::class)->balanceAsOf(test()->deferred->fresh(), CarbonImmutable::parse($date));
}

it('refuses a back-dated release of money a later release has already recognized', function () {
    deferredRecognitionGift('2026-01-15', 100000);
    deferredRecognitionRelease('2026-03-01', 100000);

    expect(fn () => deferredRecognitionRelease('2026-02-01', 100000))->toThrow(InvalidArgumentException::class, 'Only CA$0.00 can be recognized on 2026-02-01.')
        ->and(deferredRecognitionBalance())->toBe(0);
});

it('refuses a back-dated release that a later gift would hide at the end of the year', function () {
    deferredRecognitionGift('2026-01-15', 100000);
    deferredRecognitionRelease('2026-03-01', 70000);
    deferredRecognitionGift('2026-06-01', 100000);

    expect(fn () => deferredRecognitionRelease('2026-02-01', 30001))->toThrow(InvalidArgumentException::class, 'Only CA$300.00 can be recognized on 2026-02-01.');

    deferredRecognitionRelease('2026-02-01', 30000);

    expect(deferredRecognitionBalance('2026-05-31'))->toBe(0)
        ->and(deferredRecognitionBalance())->toBe(100000);
});

it('refuses to recognize a gift before it was received', function () {
    deferredRecognitionGift('2026-03-01', 50000);

    expect(fn () => deferredRecognitionRelease('2026-02-28', 100))->toThrow(InvalidArgumentException::class);

    deferredRecognitionRelease('2026-03-01', 50000);

    expect(deferredRecognitionBalance())->toBe(0);
});

it('sees a release that was posted while this one waited its turn', function () {
    deferredRecognitionGift('2026-01-15', 100000);

    // Another save finishes between this request starting and its transaction.
    OrganizationTurn::check(fn () => deferredRecognitionEntry('2026-03-01', test()->deferred, test()->revenue, 100000));

    expect(fn () => deferredRecognitionRelease('2026-03-01', 100000))->toThrow(InvalidArgumentException::class);
});

it('leaves no draft entry behind when a release is refused', function () {
    deferredRecognitionGift('2026-01-15', 100000);
    $this->company->update(['lock_date' => '2026-03-31']);
    $entries = JournalEntry::query()->count();

    expect(fn () => deferredRecognitionRelease('2026-03-01', 100000))->toThrow(Exception::class)
        ->and(JournalEntry::query()->count())->toBe($entries);
});

it('does not let a grant recognize money its deferred account has already released', function () {
    $grant = deferredRecognitionGrant();

    // As the Statement of Operations dialog could before it left grants alone.
    deferredRecognitionEntry('2026-06-30', $this->deferred, $this->revenue, 120000);

    foreach (['2026-07-01', '2026-03-01'] as $date) {
        expect(fn () => app(RecognizeDeferredContribution::class)->recognize($grant->fresh(), 120000, $date))
            ->toThrow(InvalidArgumentException::class, 'CA$1,200.00 held for grants');
    }

    expect($grant->fresh()->recognized_to_date_cents)->toBe(0)
        ->and(deferredRecognitionBalance())->toBe(0);
});

it('keeps the Statement of Operations dialog off money held for a grant', function () {
    $grant = deferredRecognitionGrant();
    $donation = app(SaveDonation::class)->handle([
        'donation_date' => '2026-02-01',
        'amount_cents' => 50000,
        'is_restricted' => true,
        'deposit_to_account_id' => $this->bank->id,
        'deferred_account_id' => $this->deferred->id,
    ]);
    app(DonationPoster::class)->post($donation);

    // The grant and the gift share the account; only the gift is free here.
    Livewire::test('pages::reports.statement-of-operations', ['company' => $this->company])
        ->set('recLiabilityAccountId', $this->deferred->id)
        ->set('recRevenueAccountId', $this->revenue->id)
        ->set('recAmount', '500.01')
        ->set('recDate', '2026-06-30')
        ->call('recognizeDeferred')
        ->assertHasErrors('recAmount')
        ->assertSee('Only CA$500.00 can be recognized here. The rest of this account is held for grants')
        ->set('recAmount', '500.00')
        ->call('recognizeDeferred')
        ->assertHasNoErrors();

    app(RecognizeDeferredContribution::class)->recognize($grant, 120000, '2026-06-30');

    expect($grant->fresh()->status)->toBe(GrantStatus::Completed)
        ->and(deferredRecognitionBalance())->toBe(0);
});

it('leaves a gift free to recognize before a grant arrives, and after one is voided', function () {
    deferredRecognitionGift('2026-01-15', 100000);
    $grant = deferredRecognitionGrant(start: '2026-06-01');

    deferredRecognitionRelease('2026-02-01', 40000);
    app(GrantPoster::class)->void($grant, CarbonImmutable::parse('2026-07-01'));
    deferredRecognitionRelease('2026-07-01', 60000);

    expect(deferredRecognitionBalance())->toBe(0);
});

it('does not recognize a grant before its award, even from an account that holds other money', function () {
    deferredRecognitionGift('2026-01-15', 500000);
    $grant = deferredRecognitionGrant(start: '2026-06-01');

    expect(fn () => app(RecognizeDeferredContribution::class)->recognize($grant, 10000, '2026-05-31'))
        ->toThrow(RuntimeException::class, '2026-06-01');

    app(RecognizeDeferredContribution::class)->recognize($grant, 10000, '2026-06-01');

    expect($grant->fresh()->recognized_to_date_cents)->toBe(10000);
});

it('releases a grant from the account its award went into', function () {
    $grant = deferredRecognitionGrant();

    // An account that sorts first and is named like the default, but held nothing.
    $this->company->accounts()->create([
        'code' => '1005', 'name' => 'Deferred charges', 'type' => AccountType::Asset->value,
        'subtype' => AccountSubtype::CurrentAsset->value, 'normal_balance' => AccountType::Asset->normalBalance()->value, 'is_active' => true,
    ]);

    app(RecognizeDeferredContribution::class)->recognize($grant, 20000, '2026-03-01');

    expect($grant->deferred_account_id)->toBeNull()
        ->and(deferredRecognitionBalance())->toBe(100000);
});

it('does not recognize a grant released elsewhere out of another grant’s money', function () {
    $released = deferredRecognitionGrant();
    $other = deferredRecognitionGrant(50000);
    $entry = deferredRecognitionEntry('2026-03-01', $this->deferred, $this->revenue, 30000);

    // Which grant the entry was for isn't recorded, so both wait, and so does the report's dialog.
    foreach ([$released, $other] as $grant) {
        expect(fn () => app(RecognizeDeferredContribution::class)->recognize($grant->fresh(), 10000, '2026-06-30'))
            ->toThrow(InvalidArgumentException::class, 'CA$300.00 held for grants in '.$this->deferred->code);
    }
    expect(fn () => deferredRecognitionRelease('2026-06-30', 10000))->toThrow(InvalidArgumentException::class, 'Delete or void that entry first')
        ->and(deferredRecognitionBalance())->toBe(140000);

    app(JournalPoster::class)->void($entry, CarbonImmutable::parse('2026-07-01'));
    app(RecognizeDeferredContribution::class)->recognize($released->fresh(), 120000, '2026-07-01');
    app(RecognizeDeferredContribution::class)->recognize($other->fresh(), 50000, '2026-07-01');

    expect(deferredRecognitionBalance())->toBe(0);
});

it('does not recognize a grant released elsewhere out of a gift received later', function () {
    $grant = deferredRecognitionGrant();
    $entry = deferredRecognitionEntry('2026-03-01', $this->deferred, $this->revenue, 120000);
    deferredRecognitionGift('2026-04-01', 120000);

    expect(fn () => app(RecognizeDeferredContribution::class)->recognize($grant->fresh(), 120000, '2026-06-30'))
        ->toThrow(InvalidArgumentException::class, 'CA$1,200.00 held for grants')
        ->and(fn () => deferredRecognitionRelease('2026-06-30', 120000))->toThrow(InvalidArgumentException::class, 'CA$1,200.00 held for grants');

    app(TransactionDeleter::class)->delete($entry->fresh());
    app(RecognizeDeferredContribution::class)->recognize($grant->fresh(), 120000, '2026-06-30');

    expect(deferredRecognitionBalance())->toBe(120000);
});

it('takes an entry that puts the money back for the undoing of a release', function () {
    $grant = deferredRecognitionGrant();
    deferredRecognitionEntry('2026-03-01', $this->deferred, $this->revenue, 120000);
    deferredRecognitionEntry('2026-05-01', $this->revenue, $this->deferred, 120000);

    app(RecognizeDeferredContribution::class)->recognize($grant->fresh(), 120000, '2026-06-30');

    expect(deferredRecognitionBalance())->toBe(0);
});

it('does not blame a grant’s account for a gift recognized before it arrived', function () {
    deferredRecognitionEntry('2026-01-10', $this->deferred, $this->revenue, 40000);
    deferredRecognitionGift('2026-01-20', 40000);
    $grant = deferredRecognitionGrant(start: '2026-02-01');

    app(RecognizeDeferredContribution::class)->recognize($grant, 120000, '2026-06-30');

    expect(deferredRecognitionBalance())->toBe(0);
});

it('links both pages to the entry that released the grant’s money', function () {
    $grant = deferredRecognitionGrant();
    deferredRecognitionGift('2026-04-01', 500000);
    deferredRecognitionEntry('2026-03-01', $this->deferred, $this->revenue, 30000);
    $ledger = e(route('reports.general-ledger', ['company' => $this->company->slug, 'account' => $this->deferred->id, 'start' => '2026-03-01']));

    Livewire::test('pages::grants.show', ['company' => $this->company, 'grant' => $grant])
        ->call('openRecognize')
        ->assertDontSeeHtml($ledger)
        ->set('recognizeDate', '2026-06-30')
        ->call('recognize')
        ->assertHasErrors('recognizeAmount')
        ->assertSee('CA$300.00 held for grants')
        ->assertSeeHtml($ledger);

    Livewire::test('pages::reports.statement-of-operations', ['company' => $this->company])
        ->set('recLiabilityAccountId', $this->deferred->id)
        ->set('recRevenueAccountId', $this->revenue->id)
        ->set('recAmount', '100.00')
        ->set('recDate', '2026-06-30')
        ->call('recognizeDeferred')
        ->assertHasErrors('recAmount')
        ->assertSee('CA$300.00 held for grants')
        ->assertSeeHtml($ledger);

    expect($grant->fresh()->recognized_to_date_cents)->toBe(0);
});
