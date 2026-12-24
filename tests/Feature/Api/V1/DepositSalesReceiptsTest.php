<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Location;
use App\Models\SalesReceipt;
use App\Support\Api\ProblemType;

/*
 * Deposit lines take sales receipts (sales_receipt_id) as they take customer
 * payments (customer_receipt_id): each moves out of Undeposited Funds into the
 * bank. A card payout is the sales receipts it covers plus a negative line
 * for the processor's fee.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->fees = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    // A posted (or draft) sales receipt for $cents, into Undeposited Funds unless told otherwise.
    $this->sale = fn (int $cents, array $overrides = []): array => $this->postJson('/api/v1/sales-receipts', array_merge([
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['description' => 'Online order', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id]],
    ], $overrides), $this->h)->assertCreated()->json('data');

    $this->deposit = fn (array $lines, array $overrides = []): array => array_merge([
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-05-22',
        'lines' => $lines,
    ], $overrides);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('records a card payout: the sales receipts it covers, less the processor\'s fee', function () {
    $first = ($this->sale)(5000);
    $second = ($this->sale)(8400);

    $response = $this->postJson('/api/v1/deposits', ($this->deposit)([
        ['sales_receipt_id' => $first['id']],
        ['sales_receipt_id' => $second['id'], 'amount_cents' => 8400],
        ['account_id' => $this->fees->id, 'amount_cents' => -419, 'description' => 'Card processing fee'],
    ], ['memo' => 'Payout po_1042']), $this->h);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.amount_cents', 12981)
        ->assertJsonPath('data.lines.0.sales_receipt_id', $first['id'])
        ->assertJsonPath('data.lines.0.customer_receipt_id', null)
        ->assertJsonPath('data.lines.0.account_id', null)
        ->assertJsonPath('data.lines.0.amount_cents', 5000)
        ->assertJsonPath('data.lines.0.description', 'Sales receipt '.$first['sales_receipt_no'])
        ->assertJsonPath('data.lines.1.sales_receipt_id', $second['id'])
        ->assertJsonPath('data.lines.1.amount_cents', 8400)
        ->assertJsonPath('data.lines.2.sales_receipt_id', null)
        ->assertJsonPath('data.lines.2.account_id', $this->fees->id)
        ->assertJsonPath('data.lines.2.amount_cents', -419);

    $lines = Deposit::withoutGlobalScopes()->findOrFail($response->json('data.id'))->journalEntry->lines;

    expect((int) $lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe(12981)
        ->and((int) $lines->where('account_id', $this->uf->id)->sum('credit_cents'))->toBe(13400)
        ->and((int) $lines->firstWhere('account_id', $this->fees->id)->debit_cents)->toBe(419)
        // Undeposited Funds is cleared: everything received has reached the bank.
        ->and($this->uf->fresh()->balance_cents)->toBe(0)
        ->and($this->bank->fresh()->balance_cents)->toBe(12981);
});

it('deposits a sales receipt and a customer payment together', function () {
    $sale = ($this->sale)(5000);

    $invoice = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-19',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 3000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data');
    $payment = $this->postJson('/api/v1/receipts', [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $this->uf->id,
        'amount_cents' => 3000,
        'applications' => [['invoice_id' => $invoice['id'], 'amount_cents' => 3000]],
    ], $this->h)->assertCreated()->json('data');

    $this->postJson('/api/v1/deposits', ($this->deposit)([
        ['sales_receipt_id' => $sale['id']],
        ['customer_receipt_id' => $payment['id']],
    ]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.amount_cents', 8000)
        ->assertJsonPath('data.lines.0.sales_receipt_id', $sale['id'])
        ->assertJsonPath('data.lines.1.customer_receipt_id', $payment['id'])
        ->assertJsonPath('data.lines.1.sales_receipt_id', null);
});

it('keeps every line when a deposit is read and sent back as it came', function () {
    app()->instance('current_company', $this->company);
    $class = Classification::create(['name' => 'Online store']);
    $location = Location::create(['name' => 'Warehouse']);
    app()->forgetInstance('current_company');

    $sale = ($this->sale)(5000);

    $created = $this->postJson('/api/v1/deposits', ($this->deposit)([
        ['sales_receipt_id' => $sale['id']],
        ['account_id' => $this->fees->id, 'amount_cents' => -150, 'description' => 'Card processing fee', 'class_id' => $class->id, 'location_id' => $location->id],
    ]), $this->h)->assertCreated();

    $created
        ->assertJsonPath('data.lines.1.class_id', $class->id)
        ->assertJsonPath('data.lines.1.location_id', $location->id)
        ->assertJsonPath('data.lines.0.class_id', null);

    $read = $this->getJson('/api/v1/deposits/'.$created->json('data.id'), $this->h)->assertOk()->json('data');
    $sentBack = $this->putJson("/api/v1/deposits/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    $withoutIds = fn (array $deposit): array => [
        ...collect($deposit)->except(['lines', 'row_version', 'updated_at'])->all(),
        'lines' => array_map(fn (array $line): array => collect($line)->except('id')->all(), $deposit['lines']),
    ];

    expect($withoutIds($sentBack))->toBe($withoutIds($read))
        ->and($sentBack['lines'][0]['sales_receipt_id'])->toBe($sale['id'])
        ->and($this->uf->fresh()->balance_cents)->toBe(0);
});

it('refuses a sales receipt that Undeposited Funds is not holding', function (Closure $receipt, string $message) {
    [$id, $no] = $receipt($this);

    assertApiProblem(
        $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $id]]), $this->h),
        ProblemType::PostingRejected, 422, str_replace(':no', $no, $message),
    );

    expect(Deposit::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
})->with([
    'a draft' => [
        function ($test) {
            $draft = ($test->sale)(5000, ['post' => false]);

            return [$draft['id'], $draft['sales_receipt_no']];
        },
        'Receipt :no is not posted, so it can\'t be deposited.',
    ],
    'one received straight into the bank' => [
        function ($test) {
            $banked = ($test->sale)(5000, ['deposit_to_account_id' => $test->bank->id]);

            return [$banked['id'], $banked['sales_receipt_no']];
        },
        'Receipt :no was not received into Undeposited Funds, so it can\'t be deposited from there.',
    ],
    'a voided one' => [
        function ($test) {
            $voided = ($test->sale)(5000);
            $test->postJson("/api/v1/sales-receipts/{$voided['id']}/void", [], $test->h)->assertOk();

            return [$voided['id'], $voided['sales_receipt_no']];
        },
        'Receipt :no is not posted, so it can\'t be deposited.',
    ],
]);

it('refuses a sales receipt already on another deposit, or for another amount, or twice', function () {
    $sale = ($this->sale)(5000);

    assertApiProblem(
        $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $sale['id'], 'amount_cents' => 4000]]), $this->h),
        ProblemType::PostingRejected, 422, "Receipt {$sale['sales_receipt_no']} is for 50.00, so it must be deposited for that amount.",
    );
    assertApiProblem(
        $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $sale['id']], ['sales_receipt_id' => $sale['id']]]), $this->h),
        ProblemType::PostingRejected, 422, "Receipt {$sale['sales_receipt_no']} appears on this deposit more than once.",
    );

    $deposit = $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $sale['id']]]), $this->h)->assertCreated()->json('data');

    assertApiProblem(
        $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $sale['id']]]), $this->h),
        ProblemType::PostingRejected, 422, "Receipt {$sale['sales_receipt_no']} is already on deposit {$deposit['deposit_no']}.",
    );
});

it('refuses a sales receipt of another organization, a line naming two receipts, and a line naming nothing', function () {
    $other = Company::factory()->create();
    ['plaintext' => $otherPlain] = CompanyApiKey::mint($other, 'Other');
    app()->instance('current_company', $other);
    $theirUf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $theirIncome = Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail();
    app()->forgetInstance('current_company');

    $theirs = $this->postJson('/api/v1/sales-receipts', [
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $theirUf->id,
        'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $theirIncome->id]],
    ], ['Authorization' => "Bearer {$otherPlain}"])->assertCreated()->json('data');
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $theirs['id']]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.sales_receipt_id');

    $sale = ($this->sale)(5000);

    $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $sale['id'], 'customer_receipt_id' => 999999]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.customer_receipt_id');

    $this->postJson('/api/v1/deposits', ($this->deposit)([['description' => 'Nothing to deposit', 'amount_cents' => 100]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0' => 'Each deposit line needs a customer_receipt_id, a sales_receipt_id or an account_id.']);

    expect(SalesReceipt::withoutGlobalScopes()->findOrFail($theirs['id'])->company_id)->toBe($other->id);
});

it('refuses a line that names both a customer payment and a sales receipt', function () {
    $sale = ($this->sale)(5000);
    $invoice = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-19',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 3000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data');
    $payment = $this->postJson('/api/v1/receipts', [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $this->uf->id,
        'amount_cents' => 3000,
        'applications' => [['invoice_id' => $invoice['id'], 'amount_cents' => 3000]],
    ], $this->h)->assertCreated()->json('data');

    $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $sale['id'], 'customer_receipt_id' => $payment['id']]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0' => 'A deposit line takes one receipt: a customer_receipt_id or a sales_receipt_id, not both.']);
});

it('keeps deposit lines in the order they were sent', function () {
    $sale = ($this->sale)(5000);

    // The fee line names no receipt and the receipt line no account: before
    // KeepsLineOrder, the receipt line jumped ahead of the fee.
    $this->postJson('/api/v1/deposits', ($this->deposit)([
        ['account_id' => $this->fees->id, 'amount_cents' => -150, 'description' => 'Card processing fee'],
        ['sales_receipt_id' => $sale['id']],
    ]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.account_id', $this->fees->id)
        ->assertJsonPath('data.lines.1.sales_receipt_id', $sale['id']);
});

it('takes a sales receipt off a deposit when an update leaves it out', function () {
    $kept = ($this->sale)(5000);
    $dropped = ($this->sale)(2000);

    $deposit = $this->postJson('/api/v1/deposits', ($this->deposit)([
        ['sales_receipt_id' => $kept['id']],
        ['sales_receipt_id' => $dropped['id']],
    ]), $this->h)->assertCreated()->json('data');

    $this->putJson("/api/v1/deposits/{$deposit['id']}", ($this->deposit)([['sales_receipt_id' => $kept['id']]]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.amount_cents', 5000)
        ->assertJsonCount(1, 'data.lines');

    // Back in Undeposited Funds, and free to go on another deposit.
    expect($this->uf->fresh()->balance_cents)->toBe(2000);

    $this->postJson('/api/v1/deposits', ($this->deposit)([['sales_receipt_id' => $dropped['id']]]), $this->h)->assertCreated();
});
