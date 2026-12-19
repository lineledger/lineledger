<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;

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
