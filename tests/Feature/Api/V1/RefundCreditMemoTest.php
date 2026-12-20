<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\JournalLine;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->plain = $plain;

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function makeCreditMemo(int $amountCents, bool $post = true): int
{
    return test()->postJson('/api/v1/credit-memos', [
        'contact_id' => test()->customer->id,
        'credit_memo_date' => '2026-06-12',
        'post' => $post,
        'lines' => [[
            'description' => 'refund excess flight cost',
            'quantity' => '1',
            'unit_price_cents' => $amountCents,
            'account_id' => test()->income->id,
        ]],
    ], ['Authorization' => 'Bearer '.test()->plain])->assertStatus(201)->json('data.id');
}

it('refunds a credit memo as a posted negative receipt', function () {
    $memoId = makeCreditMemo(13442);

    $response = $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
        'refund_date' => '2026-07-02',
        'amount_cents' => 13442,
        'deposit_to_account_id' => $this->undeposited->id,
    ], ['Authorization' => "Bearer {$this->plain}"]);

    $response->assertStatus(201);

    $receipt = CustomerReceipt::query()->withoutGlobalScopes()->firstOrFail();
    expect($receipt->amount_cents)->toBe(-13442);
    expect((int) $receipt->credit_memo_id)->toBe($memoId);
    expect($receipt->journal_entry_id)->not->toBeNull();
    expect($receipt->receipt_no)->toStartWith('REC-');
});

it('rejects a refund exceeding the remaining refundable amount', function () {
    $memoId = makeCreditMemo(5000);

    $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
        'refund_date' => '2026-07-02',
        'amount_cents' => 9999,
        'deposit_to_account_id' => $this->undeposited->id,
    ], ['Authorization' => "Bearer {$this->plain}"])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['amount_cents']);
});

it('rejects a deposit account that is not bank or undeposited funds', function () {
    $memoId = makeCreditMemo(5000);

    $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
        'refund_date' => '2026-07-02',
        'amount_cents' => 1000,
        'deposit_to_account_id' => $this->income->id,
    ], ['Authorization' => "Bearer {$this->plain}"])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['deposit_to_account_id']);
});

it('rejects refunding a draft (unposted) credit memo', function () {
    $memoId = makeCreditMemo(5000, post: false);

    $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
        'refund_date' => '2026-07-02',
        'amount_cents' => 5000,
        'deposit_to_account_id' => $this->undeposited->id,
    ], ['Authorization' => "Bearer {$this->plain}"])
        ->assertStatus(409);

    expect(CustomerReceipt::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('rejects refunding a voided credit memo', function () {
    $memoId = makeCreditMemo(5000);

    // Voiding a posted credit memo reverses it but leaves total_cents intact.
    $this->deleteJson("/api/v1/credit-memos/{$memoId}", [], ['Authorization' => "Bearer {$this->plain}"])
        ->assertStatus(200);

    $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
        'refund_date' => '2026-07-02',
        'amount_cents' => 5000,
        'deposit_to_account_id' => $this->undeposited->id,
    ], ['Authorization' => "Bearer {$this->plain}"])
        ->assertStatus(409);

    expect(CustomerReceipt::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('rejects an update that takes a refunded credit memo below its refunds, and voiding it', function () {
    $memoId = makeCreditMemo(10000);
    $auth = ['Authorization' => "Bearer {$this->plain}"];

    $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
        'refund_date' => '2026-07-02',
        'amount_cents' => 6000,
        'deposit_to_account_id' => $this->undeposited->id,
    ], $auth)->assertStatus(201);

    $lines = fn (int $cents) => [[
        'description' => 'refund excess flight cost',
        'quantity' => '1',
        'unit_price_cents' => $cents,
        'account_id' => $this->income->id,
    ]];

    $this->patchJson("/api/v1/credit-memos/{$memoId}", [
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-06-12',
        'lines' => $lines(5000),
    ], $auth)
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, '60.00 of this credit memo has already been refunded'));

    $this->deleteJson("/api/v1/credit-memos/{$memoId}", [], $auth)
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'This credit memo has been refunded.'));

    expect((int) CreditMemo::query()->withoutGlobalScopes()->findOrFail($memoId)->total_cents)->toBe(10000);

    // Down to exactly the refunded amount is fine.
    $this->patchJson("/api/v1/credit-memos/{$memoId}", [
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-06-12',
        'lines' => $lines(6000),
    ], $auth)
        ->assertStatus(200)
        ->assertJsonPath('data.total_cents', 6000);
});

it('refuses to move a refunded credit memo to another customer, naming contact_id, until the refund is voided', function () {
    $memoId = makeCreditMemo(10000);
    $auth = ['Authorization' => "Bearer {$this->plain}"];
    $other = $this->postJson('/api/v1/customers', ['display_name' => 'Other Co'], $auth)->assertCreated()->json('data.id');

    $refundId = $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
        'refund_date' => '2026-07-02',
        'amount_cents' => 4000,
        'deposit_to_account_id' => $this->undeposited->id,
    ], $auth)->assertCreated()->json('data.id');

    $body = ['contact_id' => $other] + $this->getJson("/api/v1/credit-memos/{$memoId}", $auth)->json('data');

    $this->putJson("/api/v1/credit-memos/{$memoId}", $body, $auth)
        ->assertStatus(422)
        ->assertJsonPath('errors.contact_id.0', 'This credit memo has been refunded, so it can\'t move to another customer. Remove its refunds first.');

    expect((int) CreditMemo::query()->withoutGlobalScopes()->findOrFail($memoId)->contact_id)->toBe($this->customer->id);

    $this->postJson("/api/v1/receipts/{$refundId}/void", [], $auth)->assertOk();
    $this->putJson("/api/v1/credit-memos/{$memoId}", $body, $auth)->assertOk()->assertJsonPath('data.contact_id', $other);
});

describe('a credit memo in a foreign currency', function () {
    beforeEach(function () {
        app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);
        app()->instance('current_company', $this->company);

        app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
        $this->customer->update(['currency_code' => 'USD']);
        $this->homeBank = Account::query()->where('subtype', AccountSubtype::Bank->value)->whereNull('currency_code')->orderBy('code')->first();
        $this->usdBank = app(SaveAccount::class)->handle(['code' => '1015', 'name' => 'USD Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']);

        app()->forgetInstance('current_company');

        $this->usdMemo = fn (): int => $this->postJson('/api/v1/credit-memos', [
            'contact_id' => $this->customer->id,
            'credit_memo_date' => '2026-06-12',
            'fx_rate' => '1.35',
            'post' => true,
            'lines' => [['description' => 'returned goods', 'quantity' => '1', 'unit_price_cents' => 100000, 'account_id' => $this->income->id]],
        ], ['Authorization' => "Bearer {$this->plain}"])->assertCreated()->json('data.id');

        $this->refund = fn (int $memoId, array $data) => $this->postJson("/api/v1/credit-memos/{$memoId}/refund", [
            'refund_date' => '2026-07-02', 'amount_cents' => 100000, ...$data,
        ], ['Authorization' => "Bearer {$this->plain}"]);
    });

    it('refunds it in its own currency, at the rate the bank used', function (string $from, bool $inUsd) {
        $memoId = ($this->usdMemo)();

        $data = ($this->refund)($memoId, ['deposit_to_account_id' => $this->{$from}->id, 'fx_rate' => '1.40'])->assertCreated()->json('data');

        expect($data)->toMatchArray([
            'credit_memo_id' => $memoId, 'amount_cents' => -100000, 'currency_code' => 'USD', 'fx_rate' => '1.4', 'home_amount_cents' => -140000, 'status' => 'posted',
        ]);

        // Entries carry no organization of their own; this is the only refund.
        $lines = JournalLine::query()->where('journal_entry_id', $data['journal_entry_id'])->with('account')->get()->keyBy('account.name');

        expect($lines[$this->{$from}->name]->credit_cents)->toBe(140000)
            ->and($lines[$this->{$from}->name]->foreign_credit_cents)->toBe($inUsd ? 100000 : 0)
            ->and($lines['Accounts Receivable (USD)']->debit_cents)->toBe(135000)
            ->and($lines['Accounts Receivable (USD)']->foreign_debit_cents)->toBe(100000)
            ->and($lines['Exchange Gain or Loss']->debit_cents)->toBe(5000)
            ->and($lines)->toHaveCount(3);
    })->with([['usdBank', true], ['homeBank', false]]);

    it('refuses Undeposited Funds, and a date with no rate on file, each on its field', function () {
        $memoId = ($this->usdMemo)();

        ($this->refund)($memoId, ['deposit_to_account_id' => $this->undeposited->id, 'fx_rate' => '1.40'])->assertStatus(422)->assertJsonValidationErrors(['deposit_to_account_id']);
        ($this->refund)($memoId, ['deposit_to_account_id' => $this->usdBank->id])->assertStatus(422)->assertJsonValidationErrors(['fx_rate']);

        expect(CustomerReceipt::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('takes no rate on a home-currency credit memo', function () {
        $this->customer->update(['currency_code' => null]);
        $memoId = makeCreditMemo(5000);

        ($this->refund)($memoId, ['amount_cents' => 5000, 'deposit_to_account_id' => $this->undeposited->id, 'fx_rate' => '1.40'])->assertStatus(422);
        ($this->refund)($memoId, ['amount_cents' => 5000, 'deposit_to_account_id' => $this->undeposited->id])->assertCreated()
            ->assertJsonPath('data.currency_code', null)->assertJsonPath('data.fx_rate', null);
    });
});
