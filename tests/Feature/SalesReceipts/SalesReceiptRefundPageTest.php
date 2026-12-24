<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\RecordCustomerRefund;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\RefundMethod;
use App\Enums\SalesReceiptStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Models\SalesReceipt;
use App\Models\User;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Deletion\TransactionDeleter;
use App\Services\EditLocks\EditLockManager;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Support\Access\Grant;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * The sales receipt page: the Refund button gives the whole sale back through
 * RefundSalesReceipt (a posted credit memo, paid back at once), and the page
 * then lists the refunds with links to their credit memos in place of Void.
 *
 * The sale is 100.00, untaxed, into Undeposited Funds on 2026-06-01; "today"
 * is 2026-06-10.
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);
    Carbon::setTestNow('2026-06-10 15:00:00');

    $this->company = Company::factory()->create(['currency_code' => 'CAD', 'timezone' => 'UTC']);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->owner);

    app()->instance('current_company', $this->company);

    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->customer = Contact::create(['display_name' => 'Online Shopper', 'is_customer' => true]);

    $this->line = fn (int $cents = 10000): array => ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id];

    $this->sale = function (array $header = [], bool $post = true): SalesReceipt {
        $receipt = app(SaveSalesReceipt::class)->handle([
            'contact_id' => $this->customer->id,
            'receipt_date' => '2026-06-01',
            'deposit_to_account_id' => $this->uf->id,
            'lines' => [($this->line)()],
            ...$header,
        ]);

        if ($post) {
            app(SalesReceiptPoster::class)->post($receipt);
        }

        return $receipt->fresh();
    };

    $this->page = fn (SalesReceipt $receipt, ?User $user = null) => Livewire::actingAs($user ?? $this->owner)
        ->test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $receipt->fresh()]);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
});

it('refunds the whole sale from the page, then lists the refund in place of Void', function () {
    $receipt = ($this->sale)();

    $page = ($this->page)($receipt)
        ->assertSeeHtml('data-test="refund-sales-receipt-button"')
        ->assertSeeHtml('data-test="void-sales-receipt-button"')
        ->assertDontSeeHtml('data-test="sales-receipt-refunds"')
        ->assertDontSeeHtml('data-test="sales-receipt-refunded-badge"');

    // The dialog opens on today, paying the money back out of the account it went into.
    $page->call('openRefund')
        ->assertSet('showRefundModal', true)
        ->assertSet('refundDate', '2026-06-10')
        ->assertSet('refundDepositToAccountId', $this->uf->id)
        ->assertSee("Refund sales receipt {$receipt->sales_receipt_no}")
        ->assertSee('The whole sale is refunded: a credit memo for 100.00 is posted and paid back from this account in one step.')
        // A credit memo made by hand isn't counted against the sale, so the
        // dialog no longer sends anyone to record one for a part.
        ->assertDontSee('To give back only part of a sale')
        ->assertDontSee('record a credit memo')
        // The sale has a customer, so the dialog doesn't ask for one.
        ->assertDontSeeHtml('data-test="refund-customer-select"');

    $page->set('refundDepositToAccountId', $this->bank->id)
        ->call('refund')
        ->assertHasNoErrors()
        ->assertSet('showRefundModal', false)
        ->assertDispatched('toast-show');

    $creditMemo = CreditMemo::query()->sole();
    $refund = CustomerReceipt::query()->sole();

    expect($creditMemo->sales_receipt_id)->toBe($receipt->id)
        ->and($creditMemo->contact_id)->toBe($this->customer->id)
        ->and($creditMemo->credit_memo_date->toDateString())->toBe('2026-06-10')
        ->and((int) $creditMemo->total_cents)->toBe(10000)
        ->and((int) $refund->amount_cents)->toBe(-10000)
        ->and($refund->credit_memo_id)->toBe($creditMemo->id)
        ->and($refund->deposit_to_account_id)->toBe($this->bank->id)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(-10000)
        ->and((int) $this->income->fresh()->balance_cents)->toBe(0)
        ->and((int) $this->customer->fresh()->ar_balance_cents)->toBe(0);

    // The page now says what was refunded and why Void is gone.
    $page->assertSeeHtml('data-test="sales-receipt-refunds"')
        ->assertSeeHtml('data-test="sales-receipt-refunded-badge"')
        ->assertSee('Refunded 100.00 of 100.00')
        ->assertSee("Credit memo {$creditMemo->credit_memo_no}")
        ->assertSeeHtml(route('credit-memos.show', ['company' => $this->company->slug, 'credit_memo' => $creditMemo->id]))
        ->assertSee("Card refund {$refund->receipt_no}")
        ->assertSeeHtml(route('receipts.show', ['company' => $this->company->slug, 'receipt' => $refund->id]))
        ->assertSee('To void this sales receipt, or take its total below what was refunded, void each refund and then its credit memo first.')
        ->assertDontSeeHtml('data-test="void-sales-receipt-button"')
        ->assertDontSeeHtml('data-test="refund-sales-receipt-button"');

    // A second refund, or a void, sent anyway changes nothing.
    $page->call('openRefund')->assertSet('showRefundModal', false);
    $page->set('refundDate', '2026-06-10')->set('refundDepositToAccountId', $this->uf->id)->call('refund')->assertDispatched('toast-show');
    $page->call('void')->assertNoRedirect();

    expect(CreditMemo::query()->count())->toBe(1)
        ->and($receipt->fresh()->status)->toBe(SalesReceiptStatus::Posted);
});

it('asks who to refund when the sale has no customer', function () {
    $receipt = ($this->sale)(['contact_id' => null]);
    $vendor = Contact::create(['display_name' => 'A Supplier', 'is_vendor' => true]);

    $page = ($this->page)($receipt)->call('openRefund')
        ->assertSeeHtml('data-test="refund-customer-select"')
        ->assertSee('This sale has no customer. Its refund is recorded as a credit memo, which needs one.')
        ->assertSee('Online Shopper')
        ->assertDontSee('A Supplier');

    $page->call('refund')->assertHasErrors('refundContactId');
    $page->set('refundContactId', $vendor->id)->call('refund')->assertHasErrors('refundContactId');

    expect(CreditMemo::query()->count())->toBe(0);

    $page->set('refundContactId', $this->customer->id)->call('refund')->assertHasNoErrors()->assertSet('showRefundModal', false);

    expect(CreditMemo::query()->sole()->contact_id)->toBe($this->customer->id)
        ->and($receipt->fresh()->contact_id)->toBeNull();
});

it('shows what the Action refuses in the dialog, and writes nothing', function () {
    $receipt = ($this->sale)();
    $page = ($this->page)($receipt)->call('openRefund');

    // Before the sale.
    $page->set('refundDate', '2026-05-31')->call('refund')
        ->assertHasErrors('refundDate')
        ->assertSee('A refund can\'t be dated before the sale it refunds (2026-06-01).')
        ->assertSet('showRefundModal', true);

    // No date, and an account of another organization.
    $elsewhere = Account::withoutGlobalScopes()->where('company_id', Company::factory()->create()->id)->where('subtype', AccountSubtype::Bank->value)->firstOrFail();

    $page->set('refundDate', '')->call('refund')->assertHasErrors('refundDate');
    $page->set('refundDate', '2026-06-10')->set('refundDepositToAccountId', $elsewhere->id)->call('refund')->assertHasErrors('refundDepositToAccountId');
    // An income account is not one money is paid out of.
    $page->set('refundDepositToAccountId', $this->income->id)->call('refund')
        ->assertHasErrors('refundDepositToAccountId')
        ->assertSee('Select an account to refund from.');

    // The books are closed through today.
    $this->company->update(['lock_date' => '2026-06-30']);
    $page->set('refundDepositToAccountId', $this->uf->id)->call('refund')->assertDispatched('toast-show')->assertSet('showRefundModal', true);

    expect(CreditMemo::query()->count())->toBe(0)
        ->and(CustomerReceipt::query()->count())->toBe(0);
});

it('offers Refund only for a posted home-currency sale with nothing refunded yet', function () {
    $draft = ($this->sale)(post: false);
    ($this->page)($draft)->assertDontSeeHtml('data-test="refund-sales-receipt-button"')
        ->call('openRefund')->assertSet('showRefundModal', false);

    $voided = ($this->sale)();
    app(SalesReceiptPoster::class)->void($voided);
    ($this->page)($voided)->assertDontSeeHtml('data-test="refund-sales-receipt-button"');

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    ExchangeRate::create(['company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD', 'rate' => '1.40', 'rate_date' => '2026-06-01', 'source' => ExchangeRate::SOURCE_API]);
    $foreign = ($this->sale)(['currency_code' => 'USD', 'deposit_to_account_id' => $this->bank->id]);
    ($this->page)($foreign)->assertDontSeeHtml('data-test="refund-sales-receipt-button"');

    // Part of it refunded (through the API, which takes lines): the page says
    // so, lists the credit memo, and offers neither Refund nor Void.
    $partly = ($this->sale)();
    ['credit_memo' => $creditMemo, 'receipt' => $refund] = app(RefundSalesReceipt::class)->handle($partly, ['refund_date' => '2026-06-05', 'lines' => [($this->line)(2500)]]);

    $page = ($this->page)($partly)
        ->assertSee('Partly refunded')
        ->assertSee('Refunded 25.00 of 100.00')
        ->assertSee("Credit memo {$creditMemo->credit_memo_no}")
        ->assertDontSeeHtml('data-test="refund-sales-receipt-button"')
        ->assertDontSeeHtml('data-test="void-sales-receipt-button"');

    // Its refund voided, the credit memo is still there, marked as not paid back.
    app(ReceiptPoster::class)->void($refund->fresh());
    ($this->page)($partly)->assertSeeHtml('data-test="sales-receipt-refund-unpaid"')->assertDontSeeHtml('data-test="void-sales-receipt-button"');

    // Paid back again from the credit memo's own page, by cheque this time: the
    // page names the cheque (a draft until it is reviewed and posted).
    $cheque = app(RecordCustomerRefund::class)->handle($creditMemo->fresh(), ['method' => RefundMethod::Cheque, 'amount_cents' => 2500, 'refund_date' => '2026-06-06', 'bank_account_id' => $this->bank->id]);

    ($this->page)($partly)
        ->assertDontSeeHtml('data-test="sales-receipt-refund-unpaid"')
        ->assertSee("Cheque {$cheque->cheque_no}")
        ->assertSeeHtml(route('cheques.edit', ['company' => $this->company->slug, 'cheque' => $cheque->id]));

    app(TransactionDeleter::class)->delete($cheque);

    // And with the credit memo voided too, the sale is as it was: Refund and Void are back.
    app(CreditMemoPoster::class)->void($creditMemo->fresh());
    ($this->page)($partly)
        ->assertDontSeeHtml('data-test="sales-receipt-refunds"')
        ->assertSeeHtml('data-test="refund-sales-receipt-button"')
        ->assertSeeHtml('data-test="void-sales-receipt-button"');
});

it('needs Modify on sales receipts and Create on credit memos and on receipts to refund', function () {
    $receipt = ($this->sale)();
    $all = [PermissionAction::View, PermissionAction::Create, PermissionAction::Modify, PermissionAction::Delete];

    $member = fn (array $grants): User => grantedMember($this->company, $grants);

    // Everything on sales receipts, nothing on the documents a refund writes.
    $salesOnly = $member([Activity::SalesReceipts->value => Grant::partial(...$all)]);

    ($this->page)($receipt, $salesOnly)
        ->assertDontSeeHtml('data-test="refund-sales-receipt-button"')
        ->set('refundDate', '2026-06-10')->set('refundDepositToAccountId', $this->uf->id)
        ->call('refund')->assertForbidden();

    // Credit memos but not receipts.
    $noReceipts = $member([
        Activity::SalesReceipts->value => Grant::partial(...$all),
        Activity::CreditMemos->value => Grant::partial(PermissionAction::View, PermissionAction::Create),
    ]);

    ($this->page)($receipt, $noReceipts)->assertDontSeeHtml('data-test="refund-sales-receipt-button"')->call('refund')->assertForbidden();

    // May create both, but only look at sales receipts.
    $viewer = $member([
        Activity::SalesReceipts->value => Grant::partial(PermissionAction::View),
        Activity::CreditMemos->value => Grant::partial(PermissionAction::View, PermissionAction::Create),
        Activity::Receipts->value => Grant::partial(PermissionAction::View, PermissionAction::Create),
    ]);

    ($this->page)($receipt, $viewer)->assertDontSeeHtml('data-test="refund-sales-receipt-button"')->call('refund')->assertForbidden();

    expect(CreditMemo::query()->count())->toBe(0);

    // Nor can they open the dialog to read what it lists: the customers to
    // choose from for a sale that has none, and the bank accounts.
    ($this->page)(($this->sale)(['contact_id' => null]), $viewer)
        ->call('openRefund')
        ->set('showRefundModal', true)
        ->assertDontSeeHtml('data-test="refund-customer-select"')
        ->assertDontSeeHtml('data-test="refund-account-select"')
        ->assertDontSee('Online Shopper');

    // All three.
    $refunder = $member([
        Activity::SalesReceipts->value => Grant::partial(PermissionAction::View, PermissionAction::Modify),
        Activity::CreditMemos->value => Grant::partial(PermissionAction::View, PermissionAction::Create),
        Activity::Receipts->value => Grant::partial(PermissionAction::View, PermissionAction::Create),
    ]);

    ($this->page)($receipt, $refunder)
        ->assertSeeHtml('data-test="refund-sales-receipt-button"')
        ->call('openRefund')
        ->call('refund')->assertHasNoErrors();

    expect(CreditMemo::query()->sole()->sales_receipt_id)->toBe($receipt->id);
});

it('refuses to refund while someone else is editing the sales receipt', function () {
    $receipt = ($this->sale)();
    $jane = editLockMember($this->company, CompanyRole::Accountant);
    $locks = app(EditLockManager::class);
    $held = $locks->acquire($receipt, $jane);

    ($this->page)($receipt)
        ->assertSee($jane->name)
        ->call('openRefund')
        ->call('refund')
        ->assertDispatched('toast-show');

    expect(CreditMemo::query()->count())->toBe(0);

    // Nobody editing: the refund goes through and replaces the lock's version,
    // so an edit page opened before it can't save over the refunded sale.
    $locks->release($held->token, $jane);
    $before = $locks->currentVersion($receipt);

    ($this->page)($receipt)->call('openRefund')->call('refund')->assertHasNoErrors();

    expect(CreditMemo::query()->count())->toBe(1)
        ->and($locks->currentVersion($receipt))->not->toBe($before);
});

it('refuses on the edit form a total below what was refunded, saying why, and takes one that covers it', function () {
    // The edit forms compare times to tell whether a record changed under
    // them, so this test runs on the real clock.
    Carbon::setTestNow();

    $receipt = ($this->sale)();
    ['credit_memo' => $creditMemo] = app(RefundSalesReceipt::class)->handle($receipt, ['refund_date' => '2026-06-05', 'lines' => [($this->line)(2500)]]);

    $reason = "25.00 of this sales receipt has been refunded (credit memo {$creditMemo->credit_memo_no}), so its total can't go below that. Void that credit memo and its refund first if the sale needs to be smaller.";

    // The reason shows by the lines, not under an exchange-rate field this receipt doesn't have.
    Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $receipt->fresh()])
        ->set('lines.0.unit_price', '20.00')
        ->call('post')
        ->assertHasErrors(['lines' => $reason])
        ->assertSee($reason)
        ->assertNoRedirect();

    expect((int) $receipt->fresh()->total_cents)->toBe(10000);

    Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $receipt->fresh()])
        ->set('lines.0.unit_price', '60.00')
        ->call('post')
        ->assertHasNoErrors()
        ->assertRedirect(route('sales-receipts.show', ['company' => $this->company->slug, 'receipt' => $receipt->id]));

    expect((int) $receipt->fresh()->total_cents)->toBe(6000)
        ->and($receipt->fresh()->refundedCents())->toBe(2500);

    // The credit memo's own form holds it to the sale the same way.
    Livewire::test('pages::credit-memos.form', ['company' => $this->company, 'credit_memo' => $creditMemo->fresh()])
        ->set('lines.0.unit_price', '60.01')
        ->call('postCreditMemo')
        ->assertHasErrors(['lines' => "This credit memo refunds sales receipt {$receipt->sales_receipt_no}, and 60.00 of that sale is left to refund, so its total can't be more than that."])
        ->assertNoRedirect();

    expect((int) $creditMemo->fresh()->total_cents)->toBe(2500);
});

it('shows on either edit form that a refund can\'t be dated before its sale', function () {
    Carbon::setTestNow();

    $receipt = ($this->sale)();
    ['credit_memo' => $creditMemo] = app(RefundSalesReceipt::class)->handle($receipt, ['refund_date' => '2026-06-05']);

    Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $receipt->fresh()])
        ->set('receipt_date', '2026-06-06')
        ->call('post')
        ->assertHasErrors(['receipt_date' => $reason = "Credit memo {$creditMemo->credit_memo_no}, dated 2026-06-05, refunds this sales receipt, so the sale can't be dated after that."])
        ->assertSee($reason)
        ->assertNoRedirect();

    Livewire::test('pages::credit-memos.form', ['company' => $this->company, 'credit_memo' => $creditMemo->fresh()])
        ->set('credit_memo_date', '2026-05-31')
        ->call('postCreditMemo')
        ->assertHasErrors(['credit_memo_date' => $reason = "This credit memo refunds sales receipt {$receipt->sales_receipt_no}, dated 2026-06-01, so it can't be dated before that."])
        ->assertSee($reason)
        ->assertNoRedirect();

    expect($receipt->fresh()->receipt_date->toDateString())->toBe('2026-06-01')
        ->and($creditMemo->fresh()->credit_memo_date->toDateString())->toBe('2026-06-05');
});

it('says in the documentation what the button covers and that a credit memo made by hand isn\'t counted', function () {
    $this->get(route('docs.sales-receipts'))
        ->assertOk()
        ->assertSee('The button refunds the whole sale, in the home currency.')
        ->assertSee('Part of a sale can be refunded through the REST API, and is then counted')
        ->assertSee('A credit memo you record by hand is not counted against the sale')
        ->assertDontSee('record a credit memo for that part');
});
