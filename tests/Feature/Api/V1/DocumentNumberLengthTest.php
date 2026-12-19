<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;

/*
 * A document number the client supplies fits its column (40 characters), so one
 * that doesn't is refused by name. The rules used to allow 50: MySQL then
 * refused the insert, and the answer was "This document could not be posted."
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->headers = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Patel Family', 'is_customer' => true]);
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->first();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $this->invoice = overpaymentInvoice($this->customer, 20000);
    overpaymentReceipt($this->customer, 20000, $this->invoice);
    $this->overpayment = overpaymentReceipt($this->customer, 20000);
    app()->forgetInstance('current_company');

    $this->line = ['description' => 'Service', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('takes a document number of 40 characters and refuses 41 by name', function (string $field, Closure $request) {
    [$path, $body] = $request();

    $this->postJson($path, [...$body, $field => str_repeat('7', 41)], $this->headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);

    $this->postJson($path, [...$body, $field => str_repeat('7', 40)], $this->headers)
        ->assertCreated()
        ->assertJsonPath("data.{$field}", str_repeat('7', 40));
})->with([
    'invoice' => ['invoice_no', fn () => ['/api/v1/invoices', [
        'contact_id' => test()->customer->id, 'invoice_date' => '2026-06-01', 'due_date' => '2026-07-01', 'lines' => [test()->line],
    ]]],
    'credit memo' => ['credit_memo_no', fn () => ['/api/v1/credit-memos', [
        'contact_id' => test()->customer->id, 'credit_memo_date' => '2026-06-01', 'lines' => [test()->line],
    ]]],
    'receipt' => ['receipt_no', fn () => ['/api/v1/receipts', [
        'contact_id' => test()->customer->id, 'receipt_date' => '2026-06-01', 'deposit_to_account_id' => test()->undeposited->id, 'amount_cents' => 5000,
    ]]],
    'credit memo refund' => ['receipt_no', function () {
        $memoId = test()->postJson('/api/v1/credit-memos', [
            'contact_id' => test()->customer->id, 'credit_memo_date' => '2026-06-01', 'lines' => [test()->line],
        ], test()->headers)->assertCreated()->json('data.id');

        return ["/api/v1/credit-memos/{$memoId}/refund", [
            'refund_date' => '2026-06-02', 'amount_cents' => 5000, 'deposit_to_account_id' => test()->undeposited->id,
        ]];
    }],
    'invoice refund' => ['receipt_no', fn () => ['/api/v1/invoices/'.test()->invoice->id.'/refund', [
        'refunded_receipt_id' => test()->overpayment->id, 'refund_date' => now()->toDateString(), 'amount_cents' => 20000, 'deposit_to_account_id' => test()->undeposited->id,
    ]]],
]);
