<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\CompanyRole;
use App\Enums\NormalBalance;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\ReceiptOnDepositException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\SalesReceipt;
use App\Models\User;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\DepositedReceipts;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\SalesReceiptPoster;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->where('is_active', true)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->contact = Contact::factory()->customer()->create();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function postSalesReceiptToUf(int $cents): SalesReceipt
{
    $sr = app(SaveSalesReceipt::class)->handle([
        'contact_id' => test()->contact->id,
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => test()->uf->id,
        'lines' => [['account_id' => test()->income->id, 'quantity' => '1', 'unit_price_cents' => $cents]],
    ]);
    app(SalesReceiptPoster::class)->post($sr);

    return $sr->fresh();
}

it('lists a UF-parked sales receipt in the deposit picker and batches it into the bank', function () {
    $sr = postSalesReceiptToUf(7500);
    $total = (int) $sr->total_cents;

    $component = Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->set('bank_account_id', $this->bank->id);

    $row = collect($component->get('availableReceipts'))->firstWhere('receipt_id', $sr->id);
    expect($row)->not->toBeNull()
        ->and($row['source'])->toBe('sales')
        ->and($row['amount'])->toBe($total)
        ->and($row['included'])->toBeFalse();

    // The receipt number links to the sales-receipt editor, not the payment one.
    $component->assertSeeHtml(route('sales-receipts.edit', ['company' => $this->company->slug, 'receipt' => $sr->id]));

    $component->call('toggleAllReceipts')->call('save')->assertHasNoErrors();

    $deposit = Deposit::query()->firstOrFail();
    expect($deposit->status->value)->toBe('posted');

    $entry = $deposit->journalEntry()->with('lines')->first();
    expect($entry->lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe($total)
        ->and($entry->lines->firstWhere('account_id', $this->uf->id)->credit_cents)->toBe($total);
});

it('drops a deposited sales receipt from a later deposit picker', function () {
    $sr = postSalesReceiptToUf(5000);

    Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->set('bank_account_id', $this->bank->id)
        ->call('toggleAllReceipts')
        ->call('save')
        ->assertHasNoErrors();

    $fresh = Livewire::test('pages::deposits.form', ['company' => $this->company]);

    expect(collect($fresh->get('availableReceipts'))->firstWhere('receipt_id', $sr->id))->toBeNull();
});

/*
 * A deposit that holds a sales receipt has moved its money to the bank: the
 * receipt can't be voided, or change its total or account, until it is taken
 * off the deposit (DepositedReceipts).
 */

function depositHoldingSalesReceipt(SalesReceipt $receipt): Deposit
{
    $deposit = app(SaveDeposit::class)->handle([
        'bank_account_id' => test()->bank->id,
        'deposit_date' => '2026-06-02',
        'lines' => [['sales_receipt_id' => $receipt->id]],
    ]);
    app(DepositPoster::class)->post($deposit);

    return $deposit->fresh();
}

it('says which deposit holds a sales receipt, and does not offer Void while it does', function () {
    $free = postSalesReceiptToUf(3000);
    $held = postSalesReceiptToUf(5000);
    $deposit = depositHoldingSalesReceipt($held);

    Livewire::test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $free])
        ->assertSeeHtml('data-test="void-sales-receipt-button"')
        ->assertDontSeeHtml('data-test="sales-receipt-on-deposit"');

    $page = Livewire::test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $held])
        ->assertSeeHtml('data-test="sales-receipt-on-deposit"')
        ->assertSee('On deposit '.$deposit->deposit_no)
        ->assertSeeHtml(route('deposits.show', ['company' => $this->company->slug, 'deposit' => $deposit->id]))
        ->assertSee('To void this sales receipt or change its total, remove it from the deposit, or delete the deposit, first.')
        ->assertDontSeeHtml('data-test="void-sales-receipt-button"');

    // A void sent anyway is refused by the poster, and the books stay as they were.
    $page->call('void')->assertNoRedirect();

    expect($held->fresh()->status)->toBe(SalesReceiptStatus::Posted)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(5000)
        ->and((int) $this->uf->fresh()->balance_cents)->toBe(3000);

    expect(fn () => app(SalesReceiptPoster::class)->void($held->fresh()))
        ->toThrow(ReceiptOnDepositException::class, "This sales receipt is on deposit {$deposit->deposit_no}. Remove it from the deposit, or delete the deposit, first, then void the sales receipt.");
});

it('refuses a new total or account for a held sales receipt on the form, saying why, and takes a new memo', function () {
    $held = postSalesReceiptToUf(5000);
    $deposit = depositHoldingSalesReceipt($held);

    $reason = "This sales receipt is on deposit {$deposit->deposit_no}, so its total and the account it was received into can't change. Remove it from the deposit, or delete the deposit, first.";

    // The reason shows by the lines, not under an exchange-rate field this receipt doesn't have.
    Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $held->fresh()])
        ->set('lines.0.unit_price', '90.00')
        ->call('post')
        ->assertHasErrors(['lines' => $reason])
        ->assertSee($reason)
        ->assertNoRedirect();

    Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $held->fresh()])
        ->set('deposit_to_account_id', $this->bank->id)
        ->call('post')
        ->assertHasErrors(['lines' => $reason]);

    expect($held->fresh()->total_cents)->toBe(5000)
        ->and($held->fresh()->deposit_to_account_id)->toBe($this->uf->id)
        ->and($held->fresh()->lines()->value('unit_price_cents'))->toBe(5000);

    Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $held->fresh()])
        ->set('memo', 'Paid by card')
        ->call('post')
        ->assertHasNoErrors();

    expect($held->fresh()->memo)->toBe('Paid by card')
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(5000)
        ->and((int) $this->uf->fresh()->balance_cents)->toBe(0);
});

it('lets the receipt be voided once it is off the deposit, and moves its version each time', function () {
    $held = postSalesReceiptToUf(5000);
    $created = $held->row_version;

    $deposit = depositHoldingSalesReceipt($held);
    $taken = $held->fresh()->row_version;
    expect($taken)->toBeGreaterThan($created);

    app(DepositPoster::class)->void($deposit);
    expect($held->fresh()->row_version)->toBeGreaterThan($taken)
        ->and(app(DepositedReceipts::class)->holding($held->fresh()))->toBeNull();

    app(SalesReceiptPoster::class)->void($held->fresh());

    expect($held->fresh()->status)->toBe(SalesReceiptStatus::Void)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(0)
        ->and((int) $this->uf->fresh()->balance_cents)->toBe(0);
});

it('leaves foreign-currency receipts out of the deposit picker, and refuses one sent anyway', function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $home = postSalesReceiptToUf(5000);

    // USD 100.00 at 1.40 sits in Undeposited Funds as CAD 140.00; a deposit line could only clear 100.00.
    $foreign = app(SaveSalesReceipt::class)->handle([
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => $this->uf->id,
        'currency_code' => 'USD',
        'fx_rate' => '1.40',
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 10000]],
    ]);
    app(SalesReceiptPoster::class)->post($foreign);

    $picker = collect(Livewire::test('pages::deposits.form', ['company' => $this->company])->get('availableReceipts'));

    expect($picker->pluck('receipt_id')->all())->toBe([$home->id])
        ->and($picker->firstWhere('receipt_id', $foreign->id))->toBeNull();

    expect(fn () => app(SaveDeposit::class)->handle([
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-06-02',
        'lines' => [['sales_receipt_id' => $foreign->id]],
    ]))->toThrow(PostingValidationException::class, "Receipt {$foreign->sales_receipt_no} is in USD, and a deposit from Undeposited Funds only takes receipts in");

    expect(Deposit::query()->count())->toBe(0);
});

it('refuses on the form a home-currency sale received into a foreign-currency bank account', function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $usdBank = Account::create([
        'code' => '1077', 'name' => 'USD Chequing', 'type' => AccountType::Asset, 'subtype' => AccountSubtype::Bank,
        'normal_balance' => NormalBalance::Debit, 'currency_code' => 'USD', 'is_active' => true,
    ]);

    // The line this would post on the USD account carries no currency, rate or USD amount.
    $form = Livewire::test('pages::sales-receipts.form', ['company' => $this->company])
        ->set('deposit_to_account_id', $usdBank->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '50.00')
        ->call('post')
        ->assertHasErrors('deposit_to_account_id');

    $home = $this->company->currency_code;

    expect($form->errors()->first('deposit_to_account_id'))->toBe("That account is in USD, so it can only take a sale in USD. This sales receipt is in {$home}: choose an account in {$home}, or one in the home currency.")
        ->and(SalesReceipt::query()->count())->toBe(0);
});
