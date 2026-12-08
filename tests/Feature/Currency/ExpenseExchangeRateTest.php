<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Purchasing\SaveExpense;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the expense form. An expense is in the currency
 * of the account it is paid from and converts at its own rate: filled in with
 * the rate on file for its date, open to another, and dropped when the
 * expense moves to an account in another currency. A posted expense is never
 * edited (void and re-create), so only drafts come back to the form.
 *
 * Fetched rates on file: USD 1.40 (2026-04-01) and 1.42 (2026-04-10), EUR
 * 1.60 (2026-04-01). The expense is 1,000.00, tax-free.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();

    $this->owner = actAsCompanyOwner($this->company);

    $this->homeBank = Account::query()->where('subtype', AccountSubtype::Bank->value)->whereNull('currency_code')->orderBy('code')->first();
    $this->usdCard = app(SaveAccount::class)->handle(['code' => '2105', 'name' => 'USD Visa', 'subtype' => AccountSubtype::CreditCard->value, 'currency_code' => 'USD']);
    $this->eurBank = app(SaveAccount::class)->handle(['code' => '1016', 'name' => 'EUR Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'EUR']);
    $this->expenseAccount = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();

    foreach ([['USD', '2026-04-01', '1.40'], ['USD', '2026-04-10', '1.42'], ['EUR', '2026-04-01', '1.60']] as [$code, $date, $rate]) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => $code, 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->expenseForm = fn (?Expense $expense = null) => Livewire::actingAs($this->owner)
        ->test('pages::expenses.form', array_filter(['company' => $this->company, 'expense' => $expense]));

    // The form, paid from the USD card, with a payee and one tax-free 1,000.00 line.
    $this->filledForm = fn (string $date = '2026-04-01', ?Account $from = null) => ($this->expenseForm)()
        ->set('payment_account_id', ($from ?? $this->usdCard)->id)
        ->set('expense_date', $date)
        ->set('payee_name', 'US Supplier')
        ->set('lines.0.account_id', $this->expenseAccount->id)
        ->set('lines.0.description', 'Software')
        ->set('lines.0.amount', '1000.00');

    // A draft saved through the Action.
    $this->draftExpense = fn (string $date, ?string $rate = null, ?Account $from = null): Expense => app(SaveExpense::class)->handle(array_filter([
        'payment_account_id' => ($from ?? $this->usdCard)->id,
        'expense_date' => $date,
        'payee_name' => 'US Supplier',
        'fx_rate' => $rate,
        'lines' => [['account_id' => $this->expenseAccount->id, 'description' => 'Software', 'amount_cents' => 100_000]],
    ], fn ($value) => $value !== null));
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new expense at the rate typed on it, leaving the rates on file alone', function () {
    ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSeeHtml('data-test="fx-rate"')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->set('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('postExpense')
        ->assertHasNoErrors();

    $expense = Expense::query()->sole();

    expect(Currency::normalizeRate($expense->fx_rate))->toBe('1.38')
        ->and((int) $expense->home_amount_cents)->toBe(138_000)
        ->and($expense->journalEntry->lines->firstWhere('account_id', $this->usdCard->id)->credit_cents)->toBe(138_000)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(3);

    Livewire::actingAs($this->owner)
        ->test('pages::expenses.show', ['company' => $this->company, 'expense' => $expense])
        ->assertSeeHtml('data-test="document-exchange-rate"')
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSee('1,380.00 CAD');
});

it('follows the date with a filled-in rate and keeps a typed one', function () {
    $form = ($this->filledForm)()
        ->set('expense_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('fx_rate', '1.38')
        ->set('expense_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->set('expense_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    $form->set('expense_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->call('postExpense')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(Expense::query()->count())->toBe(0);
});

it('saves the rate on a draft, which follows a new date when it was the rate on file', function () {
    ($this->filledForm)('2026-04-10')->call('saveDraft')->assertHasNoErrors();

    $draft = Expense::query()->sole();
    expect(Currency::normalizeRate($draft->fx_rate))->toBe('1.42');

    ($this->expenseForm)($draft)
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('expense_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->call('postExpense')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($draft->fresh()->fx_rate))->toBe('1.4')
        ->and((int) $draft->fresh()->home_amount_cents)->toBe(140_000);
});

it('keeps a typed rate on a draft when its date changes', function () {
    $draft = ($this->draftExpense)('2026-04-01', '1.38');

    ($this->expenseForm)($draft)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->set('expense_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        ->call('postExpense')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($draft->fresh()->fx_rate))->toBe('1.38')
        ->and((int) $draft->fresh()->home_amount_cents)->toBe(138_000);
});

it('drops a draft\'s rate when it moves to an account in another currency or the home one', function () {
    $draft = ($this->draftExpense)('2026-04-01', '1.38');

    ($this->expenseForm)($draft)
        ->set('payment_account_id', $this->eurBank->id)
        ->assertSet('fx_rate', '1.6')
        ->assertSee('1 EUR = 1.6 CAD')
        ->set('payment_account_id', $this->usdCard->id)
        ->assertSet('fx_rate', '1.38')
        ->set('payment_account_id', $this->homeBank->id)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect($draft->fresh()->fx_rate)->toBeNull();

    // A caller that sends no rate: a rate for another currency goes too.
    $other = ($this->draftExpense)('2026-04-01', '1.38');
    $moved = app(SaveExpense::class)->handle([
        'payment_account_id' => $this->eurBank->id,
        'expense_date' => '2026-04-01',
        'payee_name' => 'US Supplier',
        'lines' => [['account_id' => $this->expenseAccount->id, 'amount_cents' => 100_000]],
    ], $other);

    expect($moved->fresh()->fx_rate)->toBeNull();
});

it('shows no rate field when paid from a home-currency account, and the Action refuses a rate there', function () {
    ($this->filledForm)('2026-04-01', $this->homeBank)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('postExpense')
        ->assertHasNoErrors();

    expect(Expense::query()->sole()->fx_rate)->toBeNull();

    expect(fn () => ($this->draftExpense)('2026-04-01', '1.35', $this->homeBank))
        ->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});

it('keeps what the server worked out about an expense\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', 'held'],
])->throws(CannotUpdateLockedPropertyException::class);
