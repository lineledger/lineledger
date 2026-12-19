<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\SalesReceiptStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\PaymentMethod;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\EditLocks\EditLockManager;
use App\Support\Access\Grant;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * POST /api/v1/sales-receipts/{id}/refund: money given back for a sales
 * receipt in one call. It writes a posted credit memo for what is refunded,
 * tied to the receipt, and the card refund that pays it back at once (a
 * customer receipt with a negative amount), and returns both.
 *
 * The sale here is 2 mugs at 24.00 plus 5% GST, 50.40, into Undeposited Funds.
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->method = PaymentMethod::query()->orderBy('id')->firstOrFail();
    app()->forgetInstance('current_company');

    $this->mug = fn (string $quantity = '2'): array => [
        'description' => 'Ceramic mug', 'quantity' => $quantity, 'unit_price_cents' => 2400, 'account_id' => $this->income->id, 'tax_code_id' => $this->gst->id,
    ];

    $this->saleBody = fn (array $overrides = []): array => array_merge([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $this->uf->id,
        'payment_method_id' => $this->method->id,
        'reference' => 'ch_3QXk2eLkdIwHu7ix',
        'lines' => [($this->mug)()],
    ], $overrides);

    // A posted 50.40 sales receipt.
    $this->sale = fn (array $overrides = []): array => $this->postJson('/api/v1/sales-receipts', ($this->saleBody)($overrides), $this->h)->assertCreated()->json('data');

    $this->refund = fn (int $id, array $body = [], ?array $headers = null) => $this->postJson("/api/v1/sales-receipts/{$id}/refund", ['refund_date' => '2026-05-25', ...$body], $headers ?? $this->h);

    $this->balance = fn (Account $account): int => (int) Account::withoutGlobalScopes()->findOrFail($account->id)->balance_cents;

    $this->written = fn (): array => [
        CreditMemo::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
        CustomerReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
        JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
    ];
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

// ---- a whole refund ----------------------------------------------------------

it('refunds a whole sales receipt in one call and returns the credit memo and the refund', function () {
    $sale = ($this->sale)();

    expect($sale['refunded_cents'])->toBe(0)
        ->and($sale['refunds'])->toBe([]);

    $response = ($this->refund)($sale['id'], ['reference' => 're_3QXk2eLkdIwHu7ix']);

    $response->assertCreated()
        ->assertJsonPath('data.credit_memo.status', 'posted')
        ->assertJsonPath('data.credit_memo.sales_receipt_id', $sale['id'])
        ->assertJsonPath('data.credit_memo.contact_id', $this->customer->id)
        ->assertJsonPath('data.credit_memo.credit_memo_date', '2026-05-25')
        ->assertJsonPath('data.credit_memo.subtotal_cents', 4800)
        ->assertJsonPath('data.credit_memo.tax_cents', 240)
        ->assertJsonPath('data.credit_memo.total_cents', 5040)
        ->assertJsonPath('data.credit_memo.memo', "Refund of sales receipt {$sale['sales_receipt_no']}")
        ->assertJsonPath('data.credit_memo.lines.0.description', 'Ceramic mug')
        ->assertJsonPath('data.credit_memo.lines.0.quantity', '2.0000')
        ->assertJsonPath('data.credit_memo.lines.0.tax_code_id', $this->gst->id)
        ->assertJsonPath('data.credit_memo.lines.0.line_total_cents', 5040)
        ->assertJsonPath('data.receipt.status', 'posted')
        ->assertJsonPath('data.receipt.amount_cents', -5040)
        ->assertJsonPath('data.receipt.credit_memo_id', $response->json('data.credit_memo.id'))
        ->assertJsonPath('data.receipt.contact_id', $this->customer->id)
        ->assertJsonPath('data.receipt.receipt_date', '2026-05-25')
        // The money goes back the way it came unless the call says otherwise.
        ->assertJsonPath('data.receipt.deposit_to_account_id', $this->uf->id)
        ->assertJsonPath('data.receipt.payment_method_id', $this->method->id)
        ->assertJsonPath('data.receipt.reference', 're_3QXk2eLkdIwHu7ix')
        ->assertJsonPath('data.receipt.unapplied_cents', 0)
        ->assertJsonPath('data.receipt.applications', []);

    expect(array_keys($response->json('data')))->toBe(['credit_memo', 'receipt']);

    $creditMemoId = $response->json('data.credit_memo.id');
    $refundId = $response->json('data.receipt.id');

    // The sale stands, and reports what was given back and by which documents.
    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.total_cents', 5040)
        ->assertJsonPath('data.refunded_cents', 5040)
        ->assertJsonPath('data.refunds', [[
            'credit_memo_id' => $creditMemoId,
            'credit_memo_no' => $response->json('data.credit_memo.credit_memo_no'),
            'total_cents' => 5040,
            'receipt_id' => $refundId,
        ]]);

    // The same on a list, and on the two documents read on their own.
    $this->getJson('/api/v1/sales-receipts', $this->h)->assertOk()
        ->assertJsonPath('data.0.refunded_cents', 5040)
        ->assertJsonPath('data.0.refunds.0.credit_memo_id', $creditMemoId);
    $this->getJson("/api/v1/credit-memos/{$creditMemoId}", $this->h)->assertOk()->assertJsonPath('data.sales_receipt_id', $sale['id']);
    $this->getJson('/api/v1/credit-memos', $this->h)->assertOk()->assertJsonPath('data.0.sales_receipt_id', $sale['id']);
    $this->getJson("/api/v1/receipts/{$refundId}", $this->h)->assertOk()->assertJsonPath('data.credit_memo_id', $creditMemoId);

    // Three entries: the sale, the credit memo, the refund. Between them the
    // income, the tax, the receivable and Undeposited Funds are all back at nil.
    expect(($this->written)())->toBe([1, 1, 3])
        ->and(($this->balance)($this->uf))->toBe(0)
        ->and(($this->balance)($this->income))->toBe(0)
        ->and((int) Contact::withoutGlobalScopes()->findOrFail($this->customer->id)->ar_balance_cents)->toBe(0)
        ->and((int) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $this->company->id)->selectRaw('COALESCE(SUM(ABS(l.debit_cents - l.credit_cents)), 0) AS moved')->value('moved'))->toBe(5040 * 2 * 3)
        ->and(Artisan::call('integrity:check', ['company' => $this->company->id, '--no-alert' => true, '--no-log' => true]))->toBe(0);
});

it('takes its own numbers, memo, account and method for the two documents', function () {
    $sale = ($this->sale)();
    $other = PaymentMethod::withoutGlobalScopes()->where('company_id', $this->company->id)->orderByDesc('id')->firstOrFail();

    ($this->refund)($sale['id'], [
        'credit_memo_no' => 'CM-WEB-1042',
        'receipt_no' => 'RF-WEB-1042',
        'memo' => 'Order #1042 returned',
        'deposit_to_account_id' => $this->bank->id,
        'payment_method_id' => $other->id,
    ])
        ->assertCreated()
        ->assertJsonPath('data.credit_memo.credit_memo_no', 'CM-WEB-1042')
        ->assertJsonPath('data.credit_memo.memo', 'Order #1042 returned')
        ->assertJsonPath('data.receipt.receipt_no', 'RF-WEB-1042')
        ->assertJsonPath('data.receipt.memo', 'Order #1042 returned')
        ->assertJsonPath('data.receipt.deposit_to_account_id', $this->bank->id)
        ->assertJsonPath('data.receipt.payment_method_id', $other->id);

    expect(($this->balance)($this->bank))->toBe(-5040)
        ->and(($this->balance)($this->uf))->toBe(5040);

    // Numbers already in use are refused before anything is written.
    $second = ($this->sale)(['reference' => 'ch_second']);

    ($this->refund)($second['id'], ['credit_memo_no' => 'CM-WEB-1042'])->assertStatus(422)->assertJsonValidationErrors('credit_memo_no');
    ($this->refund)($second['id'], ['receipt_no' => 'RF-WEB-1042'])->assertStatus(422)->assertJsonValidationErrors('receipt_no');
    // As are numbers longer than the 40 characters the columns hold.
    ($this->refund)($second['id'], ['credit_memo_no' => str_repeat('9', 41), 'receipt_no' => str_repeat('9', 41)])
        ->assertStatus(422)->assertJsonValidationErrors(['credit_memo_no', 'receipt_no']);

    expect(($this->written)())->toBe([1, 1, 4]);
});

// ---- part of a sale ----------------------------------------------------------

it('refunds part of a sale by lines, up to what the sale has left', function () {
    $sale = ($this->sale)();

    // One of the two mugs: 24.00 + 1.20.
    $first = ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]])
        ->assertCreated()
        ->assertJsonPath('data.credit_memo.total_cents', 2520)
        ->assertJsonPath('data.credit_memo.lines.0.quantity', '1.0000')
        ->assertJsonPath('data.receipt.amount_cents', -2520);

    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)
        ->assertJsonPath('data.refunded_cents', 2520)
        ->assertJsonCount(1, 'data.refunds');

    $written = ($this->written)();

    // Both mugs again would be 50.40 against the 25.20 left.
    ($this->refund)($sale['id'], ['lines' => [($this->mug)('2')]])
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::ValidationFailed))
        ->assertJsonPath('errors.lines.0', "These lines come to 50.40, but only 25.20 of sales receipt {$sale['sales_receipt_no']} is left to refund.");

    // And once part is refunded, the rest has to be named.
    ($this->refund)($sale['id'])
        ->assertStatus(422)
        ->assertJsonPath('errors.lines.0', '25.20 of this sales receipt has already been refunded, so it can\'t be refunded whole. Send the lines to refund, up to the 25.20 that is left.');

    expect(($this->written)())->toBe($written);

    $second = ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]])->assertCreated();

    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)
        ->assertJsonPath('data.refunded_cents', 5040)
        ->assertJsonPath('data.refunds.0.credit_memo_id', $first->json('data.credit_memo.id'))
        ->assertJsonPath('data.refunds.1.credit_memo_id', $second->json('data.credit_memo.id'))
        ->assertJsonPath('data.refunds.1.receipt_id', $second->json('data.receipt.id'));

    expect(($this->balance)($this->uf))->toBe(0)
        ->and(($this->balance)($this->income))->toBe(0);
});

it('refuses a second whole refund', function () {
    $sale = ($this->sale)();
    ($this->refund)($sale['id'])->assertCreated();

    ($this->refund)($sale['id'])
        ->assertStatus(422)
        ->assertJsonPath('errors.lines.0', 'This sales receipt has already been refunded in full.');

    expect(($this->written)())->toBe([1, 1, 3]);
});

it('checks the lines of a part refund as it checks a sales receipt\'s', function () {
    $sale = ($this->sale)();

    ($this->refund)($sale['id'], ['lines' => [['description' => 'No price or account', 'quantity' => '1']]])
        ->assertStatus(422)->assertJsonValidationErrors(['lines.0.unit_price_cents', 'lines.0.account_id']);
    ($this->refund)($sale['id'], ['lines' => [['description' => 'Returned', 'quantity' => '0', 'unit_price_cents' => 2400, 'account_id' => $this->income->id]]])
        ->assertStatus(422)->assertJsonValidationErrors('lines.0.quantity');
    ($this->refund)($sale['id'], ['lines' => [['description' => 'Nothing', 'quantity' => '1', 'unit_price_cents' => 0, 'account_id' => $this->income->id]]])
        ->assertStatus(422)->assertJsonPath('errors.lines.0', 'The lines to refund must come to more than zero.');

    // A stated tax follows the rules a sale's does: it needs a tax code whose
    // agency it can post to, and a 0 beside no tax code states nothing.
    app()->instance('current_company', $this->company);
    $noAgency = TaxCode::create(['code' => 'ODD', 'name' => 'No agency', 'rate_basis_points' => 500, 'agency_id' => null]);
    app()->forgetInstance('current_company');
    $mug = ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 2400, 'account_id' => $this->income->id];

    foreach ([['tax_override_cents' => 120], ['tax_code_id' => $noAgency->id, 'tax_override_cents' => 120]] as $tax) {
        ($this->refund)($sale['id'], ['lines' => [$mug + $tax]])->assertStatus(422)->assertJsonValidationErrors('lines.0.tax_override_cents');
        $this->postJson('/api/v1/sales-receipts', ($this->saleBody)(['lines' => [$mug + $tax]]), $this->h)->assertStatus(422)->assertJsonValidationErrors('lines.0.tax_override_cents');
    }

    // Another organization's account is not this one's to credit.
    $elsewhere = Company::factory()->create();
    $theirs = Account::withoutGlobalScopes()->where('company_id', $elsewhere->id)->where('subtype', AccountSubtype::Income->value)->firstOrFail();

    ($this->refund)($sale['id'], ['lines' => [['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 2400, 'account_id' => $theirs->id]]])
        ->assertStatus(422)->assertJsonValidationErrors('lines.0.account_id');

    expect(($this->written)())->toBe([0, 0, 1]);
});

it('takes only a missing lines for the whole sale', function (mixed $lines) {
    $sale = ($this->sale)();

    // null and an empty string used to refund the whole sale.
    ($this->refund)($sale['id'], ['lines' => $lines])
        ->assertStatus(422)
        ->assertJsonPath('errors.lines.0', 'Send at least one line to refund, or leave the lines out to refund the whole sales receipt.');

    expect(($this->written)())->toBe([0, 0, 1]);

    ($this->refund)($sale['id'])->assertCreated()->assertJsonPath('data.credit_memo.total_cents', 5040);
})->with([
    'null' => [null],
    'an empty string' => [''],
    'an empty list' => [[]],
    'an empty object' => [new stdClass],
]);

it('refuses lines that are no list at all', function (mixed $lines) {
    $sale = ($this->sale)();

    ($this->refund)($sale['id'], ['lines' => $lines])->assertStatus(422)->assertJsonValidationErrors('lines');

    expect(($this->written)())->toBe([0, 0, 1]);
})->with(['text' => ['all'], 'zero' => [0], 'false' => [false]]);

// ---- the customer, the date and the receipt's state --------------------------------

it('needs a customer for a guest checkout, and refuses another customer for a sale that has one', function () {
    $guest = ($this->sale)(['contact_id' => null]);

    ($this->refund)($guest['id'])
        ->assertStatus(422)
        ->assertJsonPath('errors.contact_id.0', 'This sales receipt has no customer, and its refund is recorded as a credit memo, which needs one. Choose the customer the money goes back to.');

    app()->instance('current_company', $this->company);
    $vendor = Contact::create(['display_name' => 'A Supplier', 'is_vendor' => true]);
    $other = Contact::create(['display_name' => 'Someone Else', 'is_customer' => true]);
    app()->forgetInstance('current_company');

    ($this->refund)($guest['id'], ['contact_id' => $vendor->id])->assertStatus(422)->assertJsonValidationErrors('contact_id');
    ($this->refund)($guest['id'], ['contact_id' => 999_999])->assertStatus(422)->assertJsonValidationErrors('contact_id');

    ($this->refund)($guest['id'], ['contact_id' => $other->id])
        ->assertCreated()
        ->assertJsonPath('data.credit_memo.contact_id', $other->id)
        ->assertJsonPath('data.receipt.contact_id', $other->id);

    // The sale itself still has no customer.
    $this->getJson("/api/v1/sales-receipts/{$guest['id']}", $this->h)->assertJsonPath('data.contact_id', null)->assertJsonPath('data.refunded_cents', 5040);

    $theirs = ($this->sale)(['reference' => 'ch_theirs']);

    ($this->refund)($theirs['id'], ['contact_id' => $other->id])
        ->assertStatus(422)
        ->assertJsonPath('errors.contact_id.0', 'The refund goes to the customer on the sales receipt. Leave the customer out, or send that one.')
        // The sales receipt gives the customer's id only, and this key may not
        // be allowed to read customers: it doesn't learn the name here either.
        ->assertDontSee('Acme');
    ($this->refund)($theirs['id'], ['contact_id' => $this->customer->id])->assertCreated();
});

it('refuses a body it can\'t use, naming the field', function () {
    $sale = ($this->sale)();

    $this->postJson("/api/v1/sales-receipts/{$sale['id']}/refund", [], $this->h)->assertStatus(422)->assertJsonValidationErrors('refund_date');
    ($this->refund)($sale['id'], ['refund_date' => 'yesterday-ish'])->assertStatus(422)->assertJsonValidationErrors('refund_date');
    ($this->refund)($sale['id'], ['refund_date' => '2026-05-19'])
        ->assertStatus(422)->assertJsonPath('errors.refund_date.0', 'A refund can\'t be dated before the sale it refunds (2026-05-20).');
    // Income is not an account money is paid out of.
    ($this->refund)($sale['id'], ['deposit_to_account_id' => $this->income->id])->assertStatus(422)->assertJsonValidationErrors('deposit_to_account_id');
    ($this->refund)($sale['id'], ['payment_method_id' => 999_999])->assertStatus(422)->assertJsonValidationErrors('payment_method_id');

    expect(($this->written)())->toBe([0, 0, 1]);
});

it('refunds only a posted sales receipt, and not yet one in a foreign currency', function () {
    $draft = ($this->sale)(['post' => false]);

    assertApiProblem(($this->refund)($draft['id']), ProblemType::InvalidState, 409, 'Only a posted sales receipt can be refunded.');

    $voided = ($this->sale)(['reference' => 'ch_voided']);
    $this->postJson("/api/v1/sales-receipts/{$voided['id']}/void", [], $this->h)->assertOk();

    assertApiProblem(($this->refund)($voided['id']), ProblemType::InvalidState, 409, 'Only a posted sales receipt can be refunded.');

    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    ExchangeRate::create(['company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD', 'rate' => '1.40', 'rate_date' => '2026-05-20', 'source' => ExchangeRate::SOURCE_API]);
    app()->forgetInstance('current_company');

    $foreign = ($this->sale)(['currency_code' => 'USD', 'deposit_to_account_id' => $this->bank->id, 'reference' => 'ch_usd']);
    $written = ($this->written)();

    assertApiProblem(($this->refund)($foreign['id']), ProblemType::PostingRejected, 422, 'Refunding a foreign-currency sales receipt isn\'t supported yet.');

    expect(($this->written)())->toBe($written);

});

it('never refunds another organization\'s sales receipt', function () {
    $other = Company::factory()->create();
    ['plaintext' => $otherPlain] = CompanyApiKey::mint($other, 'Other');

    $sale = ($this->sale)();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    ($this->refund)($sale['id'], [], ['Authorization' => "Bearer {$otherPlain}"])->assertNotFound();

    expect(($this->written)())->toBe([0, 0, 1]);
});

it('rolls everything back when the refund can\'t be posted', function () {
    $sale = ($this->sale)();
    Company::query()->whereKey($this->company->id)->update(['lock_date' => '2026-05-31']);

    ($this->refund)($sale['id'])
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::PeriodLocked));

    expect(($this->written)())->toBe([0, 0, 1]);

    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertJsonPath('data.refunded_cents', 0)->assertJsonPath('data.refunds', []);
});

// ---- what a refund protects ----------------------------------------------------

it('refuses to void, delete or shrink a refunded sales receipt, naming the credit memo, until the refund is undone', function () {
    $sale = ($this->sale)();
    $refund = ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]])->assertCreated()->json('data');
    $creditMemoNo = $refund['credit_memo']['credit_memo_no'];
    $path = "/api/v1/sales-receipts/{$sale['id']}";

    $refunded = "This sales receipt has been refunded by credit memo {$creditMemoNo}. Void that credit memo and its refund first, then void the sales receipt.";

    assertApiProblem($this->postJson("{$path}/void", [], $this->h), ProblemType::PostingRejected, 422, $refunded);
    assertApiProblem($this->deleteJson($path, [], $this->h), ProblemType::PostingRejected, 422, $refunded);

    // Down to 12.60, below the 25.20 refunded.
    assertApiProblem(
        $this->patchJson($path, ($this->saleBody)(['lines' => [['description' => 'Ceramic mug', 'quantity' => '1', 'unit_price_cents' => 1200, 'account_id' => $this->income->id, 'tax_code_id' => $this->gst->id]]]), $this->h),
        ProblemType::PostingRejected, 422,
        "25.20 of this sales receipt has been refunded (credit memo {$creditMemoNo}), so its total can't go below that. Void that credit memo and its refund first if the sale needs to be smaller.",
    );

    $blocker = "Credit memo {$creditMemoNo} refunds this sales receipt. Delete its refund and then the credit memo first.";

    assertApiProblem($this->deleteJson("{$path}?permanent=true", [], $this->h), ProblemType::DeletionBlocked, 409, $blocker, ['blockers' => [['message' => $blocker]]]);

    // Nothing above changed the sale. An edit that keeps it above the refund goes through.
    $this->getJson($path, $this->h)->assertJsonPath('data.status', 'posted')->assertJsonPath('data.total_cents', 5040);
    $this->patchJson($path, ($this->saleBody)(['memo' => 'One mug came back']), $this->h)->assertOk()->assertJsonPath('data.refunded_cents', 2520);

    // Undo the refund: void its receipt, then its credit memo.
    $this->postJson("/api/v1/receipts/{$refund['receipt']['id']}/void", [], $this->h)->assertOk();

    // The credit memo still stands, as credit on the customer's account; the refund receipt is gone from the list.
    $this->getJson($path, $this->h)
        ->assertJsonPath('data.refunded_cents', 2520)
        ->assertJsonPath('data.refunds.0.credit_memo_id', $refund['credit_memo']['id'])
        ->assertJsonPath('data.refunds.0.receipt_id', null);
    $this->postJson("{$path}/void", [], $this->h)->assertStatus(422);

    $this->postJson("/api/v1/credit-memos/{$refund['credit_memo']['id']}/void", [], $this->h)->assertOk();

    $this->getJson($path, $this->h)->assertJsonPath('data.refunded_cents', 0)->assertJsonPath('data.refunds', []);

    // A voided credit memo still names the receipt, so deleting the receipt for good waits for it.
    $this->deleteJson("{$path}?permanent=true", [], $this->h)->assertStatus(409);

    $this->postJson("{$path}/void", [], $this->h)->assertOk()->assertJsonPath('data.status', 'void');

    expect(($this->balance)($this->uf))->toBe(0)
        ->and(($this->balance)($this->income))->toBe(0);

    $this->deleteJson("/api/v1/receipts/{$refund['receipt']['id']}?permanent=true", [], $this->h)->assertNoContent();
    $this->deleteJson("/api/v1/credit-memos/{$refund['credit_memo']['id']}?permanent=true", [], $this->h)->assertNoContent();
    $this->deleteJson("{$path}?permanent=true", [], $this->h)->assertNoContent();

    expect(Artisan::call('integrity:check', ['company' => $this->company->id, '--no-alert' => true, '--no-log' => true]))->toBe(0);
});

it('keeps the credit memo of a refund from growing past the sale', function () {
    $sale = ($this->sale)();
    $refund = ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]])->assertCreated()->json('data');

    $edit = fn (string $quantity) => $this->patchJson("/api/v1/credit-memos/{$refund['credit_memo']['id']}", [
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-05-25',
        'lines' => [($this->mug)($quantity)],
    ], $this->h);

    assertApiProblem($edit('3'), ProblemType::PostingRejected, 422, "This credit memo refunds sales receipt {$sale['sales_receipt_no']}, and 50.40 of that sale is left to refund, so its total can't be more than that.");

    $this->getJson("/api/v1/credit-memos/{$refund['credit_memo']['id']}", $this->h)->assertJsonPath('data.total_cents', 2520)->assertJsonPath('data.sales_receipt_id', $sale['id']);

    // Up to the whole sale is fine, and the link is kept.
    $edit('2')->assertOk()->assertJsonPath('data.total_cents', 5040)->assertJsonPath('data.sales_receipt_id', $sale['id']);

    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertJsonPath('data.refunded_cents', 5040);
});

it('takes the credit memo of a sale with a coupon line back as it was read', function () {
    $coupon = ['description' => 'Coupon WELCOME10', 'quantity' => '1', 'unit_price_cents' => -1000, 'account_id' => $this->income->id, 'tax_code_id' => $this->gst->id];
    $sale = ($this->sale)(['lines' => [($this->mug)(), $coupon]]);
    $id = ($this->refund)($sale['id'])->assertCreated()->json('data.credit_memo.id');

    $read = $this->getJson("/api/v1/credit-memos/{$id}", $this->h)->assertOk()->json('data');

    expect($read['lines'][1]['unit_price_cents'])->toBe(-1000)
        ->and($read['total_cents'])->toBe(3990);

    $saved = $this->putJson("/api/v1/credit-memos/{$id}", ['memo' => 'Returned unopened'] + $read, $this->h)->assertOk()->json('data');

    expect($saved['memo'])->toBe('Returned unopened');

    foreach (['subtotal_cents', 'tax_cents', 'total_cents', 'sales_receipt_id', 'contact_id', 'credit_memo_date'] as $field) {
        expect($saved[$field])->toBe($read[$field]);
    }

    $amounts = fn (array $lines): array => array_map(fn (array $line): array => [$line['description'], $line['quantity'], $line['unit_price_cents'], $line['line_tax_cents'], $line['line_total_cents']], $lines);

    expect($amounts($saved['lines']))->toBe($amounts($read['lines']));

    // A credit memo that refunds no sale still takes no negative price.
    $plain = $this->postJson('/api/v1/credit-memos', ['contact_id' => $this->customer->id, 'credit_memo_date' => '2026-05-25', 'lines' => [($this->mug)()]], $this->h)->assertCreated()->json('data.id');

    $this->putJson("/api/v1/credit-memos/{$plain}", ['contact_id' => $this->customer->id, 'credit_memo_date' => '2026-05-25', 'lines' => [($this->mug)(), $coupon]], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('lines.1.unit_price_cents');
});

it('refuses to date the credit memo before the sale, or the sale after the credit memo, naming the field', function () {
    $sale = ($this->sale)();
    $memo = ($this->refund)($sale['id'])->assertCreated()->json('data.credit_memo');

    $this->putJson("/api/v1/credit-memos/{$memo['id']}", ['credit_memo_date' => '2026-05-19'] + $memo, $this->h)
        ->assertStatus(422)
        ->assertJsonPath('errors.credit_memo_date.0', "This credit memo refunds sales receipt {$sale['sales_receipt_no']}, dated 2026-05-20, so it can't be dated before that.");

    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(['receipt_date' => '2026-05-26']), $this->h)
        ->assertStatus(422)
        ->assertJsonPath('errors.receipt_date.0', "Credit memo {$memo['credit_memo_no']}, dated 2026-05-25, refunds this sales receipt, so the sale can't be dated after that.");

    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(['receipt_date' => '2026-05-25']), $this->h)->assertOk();
    $this->putJson("/api/v1/credit-memos/{$memo['id']}", ['credit_memo_date' => '2026-05-25'] + $memo, $this->h)->assertOk();
});

// ---- scopes and roles ----------------------------------------------------------

it('needs sales-receipts:write, and no scope for the documents it writes', function (array $abilities, int $status) {
    $sale = ($this->sale)();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Scoped', null, $abilities);

    ($this->refund)($sale['id'], [], ['Authorization' => "Bearer {$plain}"])->assertStatus($status);

    expect(($this->written)())->toBe($status === 201 ? [1, 1, 3] : [0, 0, 1]);
})->with([
    'sales-receipts:write' => [['sales-receipts:write'], 201],
    'sales:write, the whole domain' => [['sales:write'], 201],
    'sales-receipts:read' => [['sales-receipts:read'], 403],
    'credit-memos:write and receipts:write, without the sales receipt' => [['credit-memos:write', 'receipts:write'], 403],
    'banking:write, another domain' => [['banking:write'], 403],
]);

it('names the scope a key is missing', function () {
    $sale = ($this->sale)();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Credit memos only', null, ['credit-memos:write']);

    assertApiProblem(
        ($this->refund)($sale['id'], [], ['Authorization' => "Bearer {$plain}"]),
        ProblemType::InsufficientScope, 403, 'This API key is not permitted to perform the "sales-receipts:write" action.',
    );
});

it('caps a key at its creator: Modify on sales receipts and Create on both credit memos and receipts', function (array $grants, int $status) {
    $sale = ($this->sale)();

    $member = grantedMember($this->company, collect($grants)->mapWithKeys(fn (array $actions, string $activity): array => [$activity => Grant::partial(...$actions)])->all());
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Member key', $member->id);

    $response = ($this->refund)($sale['id'], [], ['Authorization' => "Bearer {$plain}"])->assertStatus($status);

    if ($status === 403) {
        $response->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::InsufficientPermission));
    }

    expect(($this->written)())->toBe($status === 201 ? [1, 1, 3] : [0, 0, 1]);
})->with([
    'all three' => [[
        Activity::SalesReceipts->value => [PermissionAction::View, PermissionAction::Modify],
        Activity::CreditMemos->value => [PermissionAction::View, PermissionAction::Create],
        Activity::Receipts->value => [PermissionAction::View, PermissionAction::Create],
    ], 201],
    'sales receipts only' => [[
        Activity::SalesReceipts->value => [PermissionAction::View, PermissionAction::Create, PermissionAction::Modify, PermissionAction::Delete],
    ], 403],
    'no Create on receipts' => [[
        Activity::SalesReceipts->value => [PermissionAction::View, PermissionAction::Modify],
        Activity::CreditMemos->value => [PermissionAction::View, PermissionAction::Create],
        Activity::Receipts->value => [PermissionAction::View],
    ], 403],
    'no Create on credit memos' => [[
        Activity::SalesReceipts->value => [PermissionAction::View, PermissionAction::Modify],
        Activity::CreditMemos->value => [PermissionAction::View, PermissionAction::Modify],
        Activity::Receipts->value => [PermissionAction::View, PermissionAction::Create],
    ], 403],
    'Create but not Modify on sales receipts' => [[
        Activity::SalesReceipts->value => [PermissionAction::View, PermissionAction::Create],
        Activity::CreditMemos->value => [PermissionAction::View, PermissionAction::Create],
        Activity::Receipts->value => [PermissionAction::View, PermissionAction::Create],
    ], 403],
]);

// ---- retries, versions, edit locks ---------------------------------------------

it('refunds once and replays the same two documents to a retry with the same Idempotency-Key', function () {
    $sale = ($this->sale)();
    $headers = $this->h + ['Idempotency-Key' => 'woo-refund-88'];

    $first = ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]], $headers)->assertCreated();
    $retry = ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]], $headers)->assertCreated();

    expect($retry->getContent())->toBe($first->getContent())
        ->and($retry->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($first->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($retry->json('data.credit_memo.id'))->toBe($first->json('data.credit_memo.id'))
        ->and($retry->json('data.receipt.id'))->toBe($first->json('data.receipt.id'))
        ->and(($this->written)())->toBe([1, 1, 3]);

    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertJsonPath('data.refunded_cents', 2520);

    // The same key with another refund is a mistake, not a second refund.
    ($this->refund)($sale['id'], ['lines' => [($this->mug)('2')]], $headers)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::IdempotencyKeyReused));

    expect(($this->written)())->toBe([1, 1, 3]);
});

it('takes a stated 0 on a line with no tax code as nothing stated', function () {
    $sale = ($this->sale)(['lines' => [['tax_override_cents' => 0, 'tax_code_id' => null] + ($this->mug)()]]);
    expect($sale['lines'][0]['tax_override_cents'])->toBeNull();

    ($this->refund)($sale['id'], ['lines' => [['tax_override_cents' => 0, 'tax_code_id' => null] + ($this->mug)('1')]])
        ->assertCreated()
        ->assertJsonPath('data.credit_memo.lines.0.tax_override_cents', null)
        ->assertJsonPath('data.credit_memo.total_cents', 2400);
});

it('creates a sale and refunds it in one batch, and replays both to a retry, alone or in another batch', function () {
    // The sale's id isn't known until it is made; here it is the one after this.
    $id = ($this->sale)()['id'] + 1;
    $before = ($this->written)();
    $written = fn (): array => array_map(fn (int $now, int $then): int => $now - $then, ($this->written)(), $before);

    $batch = ['operations' => [
        ['method' => 'POST', 'path' => '/sales-receipts', 'body' => ($this->saleBody)(), 'idempotency_key' => 'order-1042'],
        ['method' => 'POST', 'path' => "/sales-receipts/{$id}/refund", 'body' => ['refund_date' => '2026-05-25'], 'idempotency_key' => 'refund-88'],
        ['method' => 'GET', 'path' => "/sales-receipts/{$id}"],
    ]];

    $first = $this->postJson('/api/v1/batch', $batch, $this->h)->assertOk()->assertJsonPath('data.*.status', [201, 201, 200]);
    $refund = $first->json('data.1.body');

    expect($first->json('data.0.body.data.id'))->toBe($id)
        ->and($refund['data']['credit_memo']['sales_receipt_id'])->toBe($id)
        ->and($refund['data']['credit_memo']['total_cents'])->toBe(5040)
        ->and($refund['data']['receipt']['amount_cents'])->toBe(-5040)
        ->and($first->json('data.2.body.data.refunded_cents'))->toBe(5040)
        ->and($written())->toBe([1, 1, 3]);

    $again = $this->postJson('/api/v1/batch', $batch, $this->h)->assertOk()->assertJsonPath('data.*.status', [201, 201, 200]);
    $alone = ($this->refund)($id, [], $this->h + ['Idempotency-Key' => 'refund-88'])->assertCreated();

    expect($again->json('data.1.body'))->toBe($refund)
        ->and($again->json('data.1.headers.Idempotent-Replayed'))->toBe('true')
        ->and($alone->json())->toBe($refund)
        ->and($alone->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($written())->toBe([1, 1, 3]);
});

it('lists sales receipts and their refunds in as many queries for many as for a few, alone and in a batch', function () {
    // A key's last use is written once a second: a tick would add a query.
    $this->freezeSecond();

    $queries = function (Closure $read): int {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $read();

        return $count;
    };
    $refundedSale = function (): void {
        $sale = ($this->sale)();
        ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]])->assertCreated();
        ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]])->assertCreated();
    };
    $alone = fn () => $this->getJson('/api/v1/sales-receipts', $this->h)->assertOk()->assertJsonPath('data.0.refunded_cents', 5040);
    $inBatch = fn () => $this->postJson('/api/v1/batch', ['operations' => [['method' => 'GET', 'path' => '/sales-receipts']]], $this->h)
        ->assertOk()->assertJsonPath('data.0.body.data.0.refunded_cents', 5040);

    $refundedSale();
    $alone();
    $few = [$queries($alone), $queries($inBatch)];

    foreach (range(1, 4) as $more) {
        $refundedSale();
    }

    expect([$queries($alone), $queries($inBatch)])->toBe($few);
});

it('runs under If-Match on the sales receipt, whose version every refund moves', function () {
    $sale = ($this->sale)();
    $read = "\"{$sale['row_version']}\"";

    // A stale version: nothing is refunded.
    $this->patchJson("/api/v1/sales-receipts/{$sale['id']}", ($this->saleBody)(['memo' => 'Edited since']), $this->h)->assertOk();

    ($this->refund)($sale['id'], [], $this->h + ['If-Match' => $read])
        ->assertStatus(412)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::PreconditionFailed));

    expect(($this->written)())->toBe([0, 0, 1]);

    $current = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->json('data.row_version');

    ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]], $this->h + ['If-Match' => "\"{$current}\""])->assertCreated();

    $refunded = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h);
    $after = $refunded->json('data.row_version');

    expect($after)->toBeGreaterThan($current)
        ->and($refunded->headers->get('ETag'))->toBe("\"{$after}\"");

    // So a client that read the receipt before the refund can't act on it as it was.
    ($this->refund)($sale['id'], ['lines' => [($this->mug)('1')]], $this->h + ['If-Match' => "\"{$current}\""])->assertStatus(412);
    $this->postJson("/api/v1/sales-receipts/{$sale['id']}/void", [], $this->h + ['If-Match' => "\"{$current}\""])->assertStatus(412);

    expect(($this->written)())->toBe([1, 1, 3]);
});

it('shows a refunded sales receipt again to a client syncing with updated_since', function () {
    Carbon::setTestNow('2026-05-20 09:00:00');
    $sale = ($this->sale)();

    Carbon::setTestNow('2026-05-25 15:00:00');
    $this->getJson('/api/v1/sales-receipts?updated_since=2026-05-21T00:00:00Z', $this->h)->assertOk()->assertJsonCount(0, 'data');

    ($this->refund)($sale['id'])->assertCreated();

    $this->getJson('/api/v1/sales-receipts?updated_since=2026-05-21T00:00:00Z', $this->h)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $sale['id'])
        ->assertJsonPath('data.0.refunded_cents', 5040);
});

it('answers 423 while someone is editing the sales receipt in the web app, and refunds nothing', function () {
    $sale = ($this->sale)();
    $jane = editLockMember($this->company, CompanyRole::Accountant);

    app(EditLockManager::class)->acquire(SalesReceipt::withoutGlobalScopes()->findOrFail($sale['id']), $jane);

    $response = ($this->refund)($sale['id']);

    assertApiProblem($response, ProblemType::RecordBeingEdited, 423, 'This sales receipt is being edited by someone else in LineLedger. Try again shortly.');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1)
        ->and(($this->written)())->toBe([0, 0, 1])
        ->and(SalesReceipt::withoutGlobalScopes()->findOrFail($sale['id'])->status)->toBe(SalesReceiptStatus::Posted);
});

// ---- the contract ------------------------------------------------------------

it('documents the refund, what it writes and what the two resources gained', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json();
    $schemas = $spec['components']['schemas'];
    $operation = $spec['paths']['/sales-receipts/{salesReceipt}/refund']['post'];
    $paths = array_keys($spec['paths']);

    expect($operation['operationId'])->toBe('refundSalesReceipt')
        ->and($operation['tags'])->toBe(['Sales'])
        ->and($operation['requestBody']['$ref'])->toBe('#/components/requestBodies/SalesReceiptRefund')
        ->and($operation['responses']['201']['$ref'])->toBe('#/components/responses/SalesReceiptRefund')
        ->and($operation['responses'])->toHaveKeys(['401', '403', '404', '409', '412', '422', '423', '429', '500'])
        ->and($operation['description'])->toContain('credit memo', 'Create on credit memos', 'stock adjustment')
        // Beside the other sales receipt paths, not at the end of the section.
        ->and(array_search('/sales-receipts/{salesReceipt}/refund', $paths, true))->toBe(array_search('/sales-receipts/{salesReceipt}/void', $paths, true) + 1)
        ->and($schemas['SalesReceiptRefundInput']['required'])->toBe(['refund_date'])
        ->and(array_keys($schemas['SalesReceiptRefundInput']['properties']))->toBe(['refund_date', 'lines', 'contact_id', 'deposit_to_account_id', 'payment_method_id', 'reference', 'memo', 'credit_memo_no', 'receipt_no', 'metadata'])
        ->and($schemas['SalesReceiptRefundInput']['properties']['lines']['items']['$ref'])->toBe('#/components/schemas/SalesReceiptLineInput')
        // Not nullable: only a missing lines is the whole sale.
        ->and($schemas['SalesReceiptRefundInput']['properties']['lines']['type'])->toBe('array')
        ->and($schemas['SalesReceiptRefundInput']['properties']['lines']['minItems'])->toBe(1)
        ->and(array_keys($schemas['SalesReceiptRefund']['properties']))->toBe(['credit_memo', 'receipt'])
        ->and($schemas['SalesReceipt']['properties'])->toHaveKeys(['refunded_cents', 'refunds'])
        ->and($schemas['SalesReceipt']['properties']['refunds']['items']['$ref'])->toBe('#/components/schemas/SalesReceiptRefundSummary')
        ->and(array_keys($schemas['SalesReceiptRefundSummary']['properties']))->toBe(['credit_memo_id', 'credit_memo_no', 'total_cents', 'receipt_id'])
        ->and($schemas['SalesReceiptRefundSummary']['properties']['receipt_id']['type'])->toBe(['integer', 'null'])
        ->and($schemas['CreditMemo']['properties']['sales_receipt_id']['type'])->toBe(['integer', 'null'])
        // Neither is something a client sends.
        ->and($schemas['SalesReceiptInput']['properties'])->not->toHaveKeys(['refunded_cents', 'refunds'])
        ->and($schemas['CreditMemoInput']['properties'])->not->toHaveKey('sales_receipt_id');
});
