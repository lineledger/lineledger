<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Enums\ReceiptStatus;
use App\Enums\SalesReceiptStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\ExchangeRate;
use App\Models\SalesReceipt;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

/*
 * A deposit that holds a receipt has moved its money from Undeposited Funds to
 * the bank. From then on the receipt can't be voided, and its amount and the
 * account it was received into can't change, until it is taken off the
 * deposit (DepositedReceipts). Before, each of these left the bank holding
 * money for a sale that was gone or another size, and integrity:check passed.
 *
 * Every deposit here is made through the API, as a client would.
 * Home currency CAD, USD turned on, 1 USD = 1.40 CAD on file for 2026-04-01.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->american = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.40', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);
    app()->forgetInstance('current_company');

    $this->usdBank = $this->postJson('/api/v1/accounts', ['code' => '1077', 'name' => 'USD Chequing', 'subtype' => 'bank', 'currency_code' => 'USD'], $this->h)
        ->assertCreated()->json('data.id');

    $this->saleBody = fn (int $cents = 5000, array $overrides = []): array => array_merge([
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['description' => 'Online order', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id]],
    ], $overrides);

    // A posted sales receipt, into Undeposited Funds unless told otherwise.
    $this->sale = fn (int $cents = 5000, array $overrides = []): array => $this->postJson('/api/v1/sales-receipts', ($this->saleBody)($cents, $overrides), $this->h)
        ->assertCreated()->json('data');

    // A posted customer payment of $cents against a fresh invoice, into Undeposited Funds.
    $this->paymentBody = fn (int $invoiceId, int $cents = 5000, array $overrides = []): array => array_merge([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'amount_cents' => $cents,
        'applications' => [['invoice_id' => $invoiceId, 'amount_cents' => $cents]],
    ], $overrides);

    $this->payment = function (int $cents = 5000): array {
        $invoice = $this->postJson('/api/v1/invoices', [
            'contact_id' => $this->customer->id,
            'invoice_date' => '2026-03-31',
            'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id]],
        ], $this->h)->assertCreated()->json('data');

        return [
            $this->postJson('/api/v1/receipts', ($this->paymentBody)($invoice['id'], $cents), $this->h)->assertCreated()->json('data'),
            $invoice,
        ];
    };

    $this->deposit = fn (array $lines, array $overrides = []) => $this->postJson('/api/v1/deposits', array_merge([
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-04-02',
        'lines' => $lines,
    ], $overrides), $this->h);

    $this->balance = fn (Account $account): int => (int) Account::withoutGlobalScopes()->findOrFail($account->id)->balance_cents;
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

// ---- sales receipts ------------------------------------------------------------

it('refuses to void a sales receipt a deposit holds, and leaves the books as they were', function () {
    $sale = ($this->sale)();
    $deposit = ($this->deposit)([['sales_receipt_id' => $sale['id']]])->assertCreated()->json('data');

    $reason = "This sales receipt is on deposit {$deposit['deposit_no']}. Remove it from the deposit, or delete the deposit, first, then void the sales receipt.";

    assertApiProblem($this->postJson("/api/v1/sales-receipts/{$sale['id']}/void", [], $this->h), ProblemType::PostingRejected, 422, $reason);
    // The deprecated DELETE voids a posted receipt too, and is refused the same way.
    assertApiProblem($this->deleteJson("/api/v1/sales-receipts/{$sale['id']}", [], $this->h), ProblemType::PostingRejected, 422, $reason);

    expect(SalesReceipt::withoutGlobalScopes()->findOrFail($sale['id'])->status)->toBe(SalesReceiptStatus::Posted)
        ->and(($this->balance)($this->bank))->toBe(5000)
        ->and(($this->balance)($this->uf))->toBe(0)
        ->and(Artisan::call('integrity:check', ['company' => $this->company->id, '--no-alert' => true, '--no-log' => true]))->toBe(0);
});

it('refuses a new total or another account for a sales receipt a deposit holds, and takes any other edit', function () {
    $sale = ($this->sale)(5000, ['memo' => 'Order #1']);
    $deposit = ($this->deposit)([['sales_receipt_id' => $sale['id']]])->assertCreated()->json('data');

    $reason = "This sales receipt is on deposit {$deposit['deposit_no']}, so its total and the account it was received into can't change. Remove it from the deposit, or delete the deposit, first.";

    // A new price: the deposit banked 50.00, not 90.00.
    assertApiProblem($this->putJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(9000), $this->h), ProblemType::PostingRejected, 422, $reason);
    // Another account: the deposit took it out of Undeposited Funds.
    assertApiProblem($this->putJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(5000, ['deposit_to_account_id' => $this->bank->id]), $this->h), ProblemType::PostingRejected, 422, $reason);

    // The same money split another way, a new date, memo and customer: all fine.
    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(5000, [
        'receipt_date' => '2026-04-01',
        'contact_id' => $this->customer->id,
        'memo' => 'Order #1, corrected',
        'reference' => 'ch_corrected',
        'lines' => [
            ['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 2000, 'account_id' => $this->income->id],
            ['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 1000, 'account_id' => $this->income->id],
        ],
    ]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.total_cents', 5000)
        ->assertJsonPath('data.memo', 'Order #1, corrected')
        ->assertJsonPath('data.contact_id', $this->customer->id)
        ->assertJsonPath('data.deposit_id', $deposit['id'])
        ->assertJsonCount(2, 'data.lines');

    $stored = SalesReceipt::withoutGlobalScopes()->findOrFail($sale['id']);

    expect($stored->total_cents)->toBe(5000)
        ->and($stored->deposit_to_account_id)->toBe($this->uf->id)
        ->and(($this->balance)($this->bank))->toBe(5000)
        ->and(($this->balance)($this->uf))->toBe(0);
});

it('says which deposit holds a sales receipt, and moves its version when one takes or releases it', function () {
    Carbon::setTestNow('2026-04-01 09:00:00');
    $sale = ($this->sale)();
    expect($sale['deposit_id'])->toBeNull();

    Carbon::setTestNow('2026-04-02 10:00:00');
    $deposit = ($this->deposit)([['sales_receipt_id' => $sale['id']]])->assertCreated()->json('data');
    $held = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertOk()->json('data');

    expect($held['deposit_id'])->toBe($deposit['id'])
        ->and($held['row_version'])->toBeGreaterThan($sale['row_version'])
        ->and($held['updated_at'])->toBe('2026-04-02T10:00:00+00:00');

    // A client that read the receipt before the deposit can't void it on that reading,
    // and a sync that ran before the deposit sees the receipt again.
    $this->postJson("/api/v1/sales-receipts/{$sale['id']}/void", [], $this->h + ['If-Match' => "\"{$sale['row_version']}\""])->assertStatus(412);
    expect(array_column($this->getJson('/api/v1/sales-receipts?updated_since=2026-04-02T00:00:00Z', $this->h)->assertOk()->json('data'), 'id'))->toBe([$sale['id']]);
    expect($this->getJson('/api/v1/sales-receipts', $this->h)->assertOk()->json('data.0.deposit_id'))->toBe($deposit['id']);

    // Taken off the deposit by an update that leaves it out: free again, and changed again.
    Carbon::setTestNow('2026-04-03 11:00:00');
    $other = ($this->sale)(2000);
    $this->putJson("/api/v1/deposits/{$deposit['id']}", ['bank_account_id' => $this->bank->id, 'deposit_date' => '2026-04-02', 'lines' => [['sales_receipt_id' => $other['id']]]], $this->h)->assertOk();

    $released = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertOk()->json('data');

    expect($released['deposit_id'])->toBeNull()
        ->and($released['row_version'])->toBeGreaterThan($held['row_version'])
        ->and($released['updated_at'])->toBe('2026-04-03T11:00:00+00:00')
        ->and($this->getJson("/api/v1/sales-receipts/{$other['id']}", $this->h)->json('data.deposit_id'))->toBe($deposit['id']);

    $this->postJson("/api/v1/sales-receipts/{$sale['id']}/void", [], $this->h + ['If-Match' => "\"{$released['row_version']}\""])
        ->assertOk()
        ->assertJsonPath('data.status', 'void');
});

it('frees a sales receipt when its deposit is voided or deleted', function (Closure $release) {
    $sale = ($this->sale)();
    $deposit = ($this->deposit)([['sales_receipt_id' => $sale['id']]])->assertCreated()->json('data');
    $held = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->json('data');

    $release($this, $deposit['id']);

    $freed = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertOk()->json('data');

    expect($freed['deposit_id'])->toBeNull()
        ->and($freed['row_version'])->toBeGreaterThan($held['row_version'])
        ->and(($this->balance)($this->uf))->toBe(5000);

    // Free to change its total, and to be voided.
    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(9000), $this->h)->assertOk()->assertJsonPath('data.total_cents', 9000);
    $this->postJson("/api/v1/sales-receipts/{$sale['id']}/void", [], $this->h)->assertOk();

    expect(($this->balance)($this->uf))->toBe(0)
        ->and(($this->balance)($this->bank))->toBe(0);
})->with([
    'voided' => [fn ($test, int $depositId) => $test->postJson("/api/v1/deposits/{$depositId}/void", [], $test->h)->assertOk()],
    'deleted' => [fn ($test, int $depositId) => $test->deleteJson("/api/v1/deposits/{$depositId}?permanent=true", [], $test->h)->assertNoContent()],
]);

it('holds a sales receipt on a draft deposit too', function () {
    $sale = ($this->sale)();
    $draft = ($this->deposit)([['sales_receipt_id' => $sale['id']]], ['post' => false])->assertCreated()->json('data');

    expect($this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->json('data.deposit_id'))->toBe($draft['id']);

    $this->postJson("/api/v1/sales-receipts/{$sale['id']}/void", [], $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::PostingRejected));

    // Deleting the draft lets it go.
    $this->deleteJson("/api/v1/deposits/{$draft['id']}", [], $this->h)->assertNoContent();
    $this->postJson("/api/v1/sales-receipts/{$sale['id']}/void", [], $this->h)->assertOk();
});

// ---- customer payments -----------------------------------------------------------

it('refuses to void a customer payment a deposit holds', function () {
    [$payment, $invoice] = ($this->payment)();
    $deposit = ($this->deposit)([['customer_receipt_id' => $payment['id']]])->assertCreated()->json('data');

    $reason = "This payment is on deposit {$deposit['deposit_no']}. Remove it from the deposit, or delete the deposit, first, then void the payment.";

    assertApiProblem($this->postJson("/api/v1/receipts/{$payment['id']}/void", [], $this->h), ProblemType::PostingRejected, 422, $reason);
    assertApiProblem($this->deleteJson("/api/v1/receipts/{$payment['id']}", [], $this->h), ProblemType::PostingRejected, 422, $reason);

    expect(CustomerReceipt::withoutGlobalScopes()->findOrFail($payment['id'])->status)->toBe(ReceiptStatus::Posted)
        ->and($this->getJson("/api/v1/invoices/{$invoice['id']}", $this->h)->json('data.status'))->toBe('paid')
        ->and(($this->balance)($this->bank))->toBe(5000)
        ->and(($this->balance)($this->uf))->toBe(0);
});

it('refuses a new amount or another account for a customer payment a deposit holds, and takes any other edit', function () {
    [$payment, $invoice] = ($this->payment)();
    $deposit = ($this->deposit)([['customer_receipt_id' => $payment['id']]])->assertCreated()->json('data');

    $reason = "This payment is on deposit {$deposit['deposit_no']}, so its amount and the account it was received into can't change. Remove it from the deposit, or delete the deposit, first.";

    assertApiProblem($this->putJson("/api/v1/receipts/{$payment['id']}", ($this->paymentBody)($invoice['id'], 4000), $this->h), ProblemType::PostingRejected, 422, $reason);
    assertApiProblem($this->putJson("/api/v1/receipts/{$payment['id']}", ($this->paymentBody)($invoice['id'], 5000, ['deposit_to_account_id' => $this->bank->id]), $this->h), ProblemType::PostingRejected, 422, $reason);

    // Its memo, reference and what it pays can still change: here it is taken off the invoice.
    $this->putJson("/api/v1/receipts/{$payment['id']}", ($this->paymentBody)($invoice['id'], 5000, ['memo' => 'Cheque 1042', 'reference' => '1042', 'applications' => []]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.amount_cents', 5000)
        ->assertJsonPath('data.memo', 'Cheque 1042')
        ->assertJsonPath('data.unapplied_cents', 5000)
        ->assertJsonPath('data.deposit_id', $deposit['id']);

    expect(($this->balance)($this->bank))->toBe(5000)
        ->and(($this->balance)($this->uf))->toBe(0);
});

it('says which deposit holds a customer payment, moves its version, and frees it with the deposit', function () {
    [$payment] = ($this->payment)();
    expect($payment['deposit_id'])->toBeNull();

    $deposit = ($this->deposit)([['customer_receipt_id' => $payment['id']]])->assertCreated()->json('data');
    $held = $this->getJson("/api/v1/receipts/{$payment['id']}", $this->h)->assertOk()->json('data');

    expect($held['deposit_id'])->toBe($deposit['id'])
        ->and($held['row_version'])->toBeGreaterThan($payment['row_version'])
        ->and($this->getJson('/api/v1/receipts', $this->h)->json('data.0.deposit_id'))->toBe($deposit['id']);

    $this->postJson("/api/v1/receipts/{$payment['id']}/void", [], $this->h + ['If-Match' => "\"{$payment['row_version']}\""])->assertStatus(412);

    $this->postJson("/api/v1/deposits/{$deposit['id']}/void", [], $this->h)->assertOk();
    $freed = $this->getJson("/api/v1/receipts/{$payment['id']}", $this->h)->assertOk()->json('data');

    expect($freed['deposit_id'])->toBeNull()
        ->and($freed['row_version'])->toBeGreaterThan($held['row_version']);

    $this->postJson("/api/v1/receipts/{$payment['id']}/void", [], $this->h)->assertOk()->assertJsonPath('data.status', 'void');
});

// ---- foreign currency ------------------------------------------------------------

it('refuses to deposit a foreign-currency sales receipt out of Undeposited Funds', function () {
    // USD 100.00 at 1.40: Undeposited Funds holds CAD 140.00, and a deposit line could only clear 100.00.
    $sale = ($this->sale)(10000, ['currency_code' => 'USD', 'fx_rate' => '1.40']);
    expect(($this->balance)($this->uf))->toBe(14000);

    $reason = "Receipt {$sale['sales_receipt_no']} is in USD, and a deposit from Undeposited Funds only takes receipts in CAD. Receive a foreign-currency sale or payment straight into the bank account instead.";

    assertApiProblem(($this->deposit)([['sales_receipt_id' => $sale['id']]]), ProblemType::PostingRejected, 422, $reason);
    assertApiProblem(($this->deposit)([['sales_receipt_id' => $sale['id']]], ['bank_account_id' => $this->usdBank]), ProblemType::PostingRejected, 422, $reason);
    assertApiProblem(($this->deposit)([['sales_receipt_id' => $sale['id']]], ['post' => false]), ProblemType::PostingRejected, 422, $reason);

    expect(Deposit::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0)
        ->and(($this->balance)($this->uf))->toBe(14000)
        ->and(($this->balance)($this->bank))->toBe(0);

    // Received straight into the bank, as the message says, it is all there.
    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(10000, ['deposit_to_account_id' => $this->bank->id]), $this->h)->assertOk();

    expect(($this->balance)($this->uf))->toBe(0)
        ->and(($this->balance)($this->bank))->toBe(14000);
});

it('refuses to deposit a foreign-currency customer payment out of Undeposited Funds', function () {
    $invoice = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->american->id,
        'invoice_date' => '2026-04-01',
        'fx_rate' => '1.40',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data');
    $payment = $this->postJson('/api/v1/receipts', ($this->paymentBody)($invoice['id'], 10000, ['contact_id' => $this->american->id]), $this->h)->assertCreated()->json('data');

    expect($payment['currency_code'])->toBe('USD')
        ->and(($this->balance)($this->uf))->toBe(14000);

    assertApiProblem(
        ($this->deposit)([['customer_receipt_id' => $payment['id']]]),
        ProblemType::PostingRejected, 422,
        "Receipt {$payment['receipt_no']} is in USD, and a deposit from Undeposited Funds only takes receipts in CAD. Receive a foreign-currency sale or payment straight into the bank account instead.",
    );

    expect(($this->balance)($this->uf))->toBe(14000)
        ->and(($this->balance)($this->bank))->toBe(0);
});

it('only receives a sale into a foreign-currency bank account in that account\'s currency', function () {
    // A home-currency sale into the USD account would post a line there with no currency, rate or USD amount.
    $this->postJson('/api/v1/sales-receipts', ($this->saleBody)(10000, ['deposit_to_account_id' => $this->usdBank]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['deposit_to_account_id' => 'That account is in USD, so it can only take a sale in USD. This sales receipt is in CAD: choose an account in CAD, or one in the home currency.']);

    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);

    // A USD sale into the USD account carries its currency, rate and USD amount on that line.
    $usd = ($this->sale)(10000, ['deposit_to_account_id' => $this->usdBank, 'currency_code' => 'USD', 'fx_rate' => '1.40']);
    $line = SalesReceipt::withoutGlobalScopes()->findOrFail($usd['id'])->journalEntry->lines->firstWhere('account_id', $this->usdBank);

    expect((int) $line->debit_cents)->toBe(14000)
        ->and($line->currency_code)->toBe('USD')
        ->and((int) $line->foreign_debit_cents)->toBe(10000);

    // A USD sale into a home-currency account is fine too: it lands at its home value.
    ($this->sale)(10000, ['deposit_to_account_id' => $this->bank->id, 'currency_code' => 'USD', 'fx_rate' => '1.40']);
    expect(($this->balance)($this->bank))->toBe(14000);

    // And a posted home-currency receipt can't be moved into the USD account afterwards.
    $home = ($this->sale)(5000, ['deposit_to_account_id' => $this->bank->id]);
    $this->putJson("/api/v1/sales-receipts/{$home['id']}", ($this->saleBody)(5000, ['deposit_to_account_id' => $this->usdBank]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('deposit_to_account_id');

    expect(SalesReceipt::withoutGlobalScopes()->findOrFail($home['id'])->deposit_to_account_id)->toBe($this->bank->id);
});
