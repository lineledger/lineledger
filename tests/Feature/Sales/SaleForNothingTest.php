<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Recurring\SaveRecurringDocument;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveInvoicePaymentRequests;
use App\Actions\Sales\SaveSalesReceipt;
use App\Actions\Sales\SendInvoiceReminder;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Enums\ItemType;
use App\Enums\SalesReceiptStatus;
use App\Enums\StockAdjustmentReason;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\ReminderTier;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxCode;
use App\Notifications\Sales\InvoiceSharedNotification;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\Recurring\RecurringDocumentGenerator;
use App\Services\Reminders\DueReminderResolver;
use App\Services\Reporting\CashBasisCalculator;
use App\Services\Reporting\CustomerStatementBuilder;
use App\Services\Reporting\OpenDocumentAgingBuilder;
use App\Services\Sales\PaymentRequestScheduleStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * A sale that comes to 0.00: an order a coupon paid for, a free sample, an order
 * a gift card covered. It posts like any other, so the stock, its cost, the sales,
 * the discount, the tax and the gift card are all in the books.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-06-15 12:00:00');
    $this->company = Company::factory()->create(['costing_method' => 'weighted_average', 'timezone' => 'UTC']);
    $this->user = actAsCompanyOwner($this->company);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $this->income = $account(AccountSubtype::Income);
    $this->ar = $account(AccountSubtype::AccountsReceivable);
    $this->uf = $account(AccountSubtype::UndepositedFunds);
    $this->bank = $account(AccountSubtype::Bank);
    $this->cogs = $account(AccountSubtype::CostOfGoodsSold);
    $this->inventory = $account(AccountSubtype::Inventory);
    $this->discounts = Account::query()->create(['code' => '4950', 'name' => 'Coupons', 'subtype' => AccountSubtype::Income, 'type' => AccountSubtype::Income->type(), 'normal_balance' => AccountSubtype::Income->type()->normalBalance(), 'is_active' => true]);
    $this->giftCards = Account::query()->create(['code' => '2350', 'name' => 'Gift cards', 'subtype' => AccountSubtype::CurrentLiability, 'type' => AccountSubtype::CurrentLiability->type(), 'normal_balance' => AccountSubtype::CurrentLiability->type()->normalBalance(), 'is_active' => true]);
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->customer = Contact::create(['display_name' => 'Maya Chen', 'email' => 'maya@example.test', 'is_customer' => true]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

/** @param  array<string, mixed>  $overrides */
function saleForNothingInvoice(array $lines, array $overrides = [], ?Invoice $existing = null): Invoice
{
    return app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-06-01',
        'due_date' => '2026-06-10',
        'lines' => array_map('saleForNothingLine', $lines),
        ...$overrides,
    ], $existing);
}

/** @param  array<string, mixed>  $overrides */
function saleForNothingReceipt(array $lines, array $overrides = [], ?SalesReceipt $existing = null): SalesReceipt
{
    return app(SaveSalesReceipt::class)->handle([
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => test()->uf->id,
        'lines' => array_map('saleForNothingLine', $lines),
        ...$overrides,
    ], $existing);
}

/** @param  array<string, mixed>  $line */
function saleForNothingLine(array $line): array
{
    return ['account_id' => test()->income->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 0, ...$line];
}

/** Ten of a stocked item that cost 5.00 each. */
function saleForNothingItem(): Item
{
    $item = Item::factory()->tracked()->create([
        'income_account_id' => test()->income->id,
        'inventory_asset_account_id' => test()->inventory->id,
        'cogs_account_id' => test()->cogs->id,
    ]);
    $adjustment = StockAdjustment::create(['adjustment_no' => 'ADJ-NOTHING', 'adjustment_date' => '2026-05-01', 'reason' => StockAdjustmentReason::OpeningBalance]);
    $adjustment->lines()->create(['item_id' => $item->id, 'qty_change' => '10', 'unit_cost_cents' => 500, 'line_order' => 0]);
    app(StockAdjustmentPoster::class)->post($adjustment->fresh('lines.item'));

    return $item->refresh();
}

/** @return array<string, array{int, int}> account code => [debit, credit] */
function saleForNothingLegs(JournalEntry $entry): array
{
    return $entry->lines()->with('account')->get()
        ->mapWithKeys(fn (JournalLine $line): array => [$line->account->code => [(int) $line->debit_cents, (int) $line->credit_cents]])
        ->all();
}

function saleForNothingBooksHold(): void
{
    test()->artisan('integrity:check', ['company' => test()->company->id, '--no-alert' => true])->assertSuccessful();
}

// ---- what is posted ----------------------------------------------------------

it('posts an invoice a coupon took to 0.00: the sale and the discount, nothing owed', function () {
    $invoice = saleForNothingInvoice([
        ['unit_price_cents' => 10000],
        ['description' => 'Coupon', 'unit_price_cents' => -10000, 'account_id' => $this->discounts->id],
    ]);

    $entry = app(InvoicePoster::class)->post($invoice);

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->balanceCents())->toBe(0)
        ->and($invoice->posted_at)->not->toBeNull()
        ->and($entry->isPosted())->toBeTrue()
        ->and(saleForNothingLegs($entry))->toBe([$this->income->code => [0, 10000], $this->discounts->code => [10000, 0]])
        ->and($this->customer->refresh()->ar_balance_cents ?? 0)->toBe(0);

    saleForNothingBooksHold();
});

it('posts an invoice whose whole-document discount is 100%', function () {
    $invoice = saleForNothingInvoice([['unit_price_cents' => 10000]], ['document_discount_pct' => '100']);

    $entry = app(InvoicePoster::class)->post($invoice);

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and((int) $entry->lines->sum('debit_cents'))->toBe(10000)
        ->and($entry->lines->pluck('account_id'))->not->toContain($this->ar->id);
});

it('posts an order a gift card covered: the sale, its tax and the card coming off what is owed on cards', function (string $kind) {
    $lines = [
        ['unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id],
        ['description' => 'Gift card', 'unit_price_cents' => -10500, 'account_id' => $this->giftCards->id],
    ];

    $entry = $kind === 'invoice'
        ? app(InvoicePoster::class)->post(saleForNothingInvoice($lines))
        : app(SalesReceiptPoster::class)->post(saleForNothingReceipt($lines));

    $legs = saleForNothingLegs($entry);

    expect($legs)->toHaveCount(3)
        ->and($legs[$this->income->code])->toBe([0, 10000])
        ->and($legs[$this->giftCards->code])->toBe([10500, 0])
        ->and((int) $entry->lines->sum('credit_cents'))->toBe(10500);

    saleForNothingBooksHold();
})->with(['invoice', 'sales receipt']);

it('takes a free sample off the shelf and books what it cost, and a void puts both back', function (string $kind) {
    $item = saleForNothingItem();
    $line = [['item_id' => $item->id, 'quantity' => '2', 'unit_price_cents' => 0]];

    [$poster, $sale] = $kind === 'invoice'
        ? [app(InvoicePoster::class), saleForNothingInvoice($line)]
        : [app(SalesReceiptPoster::class), saleForNothingReceipt($line)];

    $entry = $poster->post($sale);

    expect((float) $item->refresh()->qty_on_hand_cached)->toBe(8.0)
        ->and(saleForNothingLegs($entry))->toBe([$this->cogs->code => [1000, 0], $this->inventory->code => [0, 1000]]);

    $poster->void($sale->refresh());

    expect((float) $item->refresh()->qty_on_hand_cached)->toBe(10.0)
        ->and((int) $this->cogs->refresh()->balance_cents)->toBe(0)
        ->and($sale->refresh()->status->value)->toBe('void');

    saleForNothingBooksHold();
})->with(['invoice', 'sales receipt']);

it('gives a free service an entry of its own, which voids, reposts and deletes', function (string $kind) {
    $isInvoice = $kind === 'invoice';
    $poster = app($isInvoice ? InvoicePoster::class : SalesReceiptPoster::class);
    $save = fn (array $lines, $existing = null) => $isInvoice ? saleForNothingInvoice($lines, [], $existing) : saleForNothingReceipt($lines, [], $existing);
    $free = [['description' => 'First visit, free', 'unit_price_cents' => 0]];

    $sale = $save($free);
    $entry = $poster->post($sale);

    // Posted, with the entry that tells it from a draft: the income, at 0.00.
    expect($sale->refresh()->status->value)->toBe($isInvoice ? 'paid' : 'posted')
        ->and((int) $sale->journal_entry_id)->toBe((int) $entry->id)
        ->and($entry->isPosted())->toBeTrue()
        ->and(saleForNothingLegs($entry))->toBe([$this->income->code => [0, 0]]);

    $this->get(route('journal.show', ['company' => $this->company->slug, 'entry' => $entry->id]))->assertOk()->assertSee($entry->entry_no);
    $this->get(route('journal.index', ['company' => $this->company->slug]))->assertOk();
    $this->get(route($isInvoice ? 'invoices.show' : 'sales-receipts.show', ['company' => $this->company->slug, $isInvoice ? 'invoice' : 'receipt' => $sale->id]))->assertOk();

    // Charged for after all, then given away again, in place.
    $poster->repost($save([['description' => 'First visit', 'unit_price_cents' => 4000]], $sale->refresh()));
    expect($sale->refresh()->status->value)->toBe('posted')
        ->and((int) $this->income->refresh()->balance_cents)->toBe(4000);

    $poster->repost($save($free, $sale->refresh()));
    expect($sale->refresh()->status->value)->toBe($isInvoice ? 'paid' : 'posted')
        ->and((int) $this->income->refresh()->balance_cents)->toBe(0)
        ->and(saleForNothingLegs($entry->refresh()))->toBe([$this->income->code => [0, 0]]);

    $poster->void($sale->refresh());
    $reversal = JournalEntry::query()->where('reverses_entry_id', $entry->id)->sole();
    expect($reversal->isPosted())->toBeTrue()
        ->and($sale->refresh()->status->value)->toBe('void');
    saleForNothingBooksHold();

    app(TransactionDeleter::class)->delete($sale->refresh(), 'Test');
    expect(JournalEntry::query()->whereKey([$entry->id, $reversal->id])->count())->toBe(0);
    saleForNothingBooksHold();

    // And straight from posted, without the void.
    $second = $save($free);
    $poster->post($second);
    app(TransactionDeleter::class)->delete($second->refresh(), 'Test');
    expect($second->fresh())->toBeNull();
    saleForNothingBooksHold();
})->with(['invoice', 'sales receipt']);

it('posts a foreign-currency invoice for 0.00', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->customer->update(['currency_code' => 'USD']);

    $invoice = saleForNothingInvoice([
        ['unit_price_cents' => 3333, 'tax_code_id' => $this->gst->id],
        ['description' => 'Gift card', 'unit_price_cents' => -3500, 'account_id' => $this->giftCards->id],
    ], ['fx_rate' => '1.3777']);
    expect((int) $invoice->total_cents)->toBe(0);

    $entry = app(InvoicePoster::class)->post($invoice);

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and((int) $invoice->home_total_cents)->toBe(0)
        ->and($entry->isBalanced())->toBeTrue()
        ->and($entry->lines)->toHaveCount(3);
});

it('still refuses an invoice with a total that its exchange rate rounds away to nothing', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->customer->update(['currency_code' => 'USD']);

    expect(fn () => app(InvoicePoster::class)->post(saleForNothingInvoice([['unit_price_cents' => 100]], ['fx_rate' => '0.00000001'])))
        ->toThrow(UnbalancedJournalException::class);
});

// ---- what is still refused -----------------------------------------------------

it('refuses a sale with nothing on it', function (array $lines) {
    expect(fn () => app(InvoicePoster::class)->post(saleForNothingInvoice($lines)))
        ->toThrow(PostingValidationException::class, 'There is nothing to post')
        ->and(fn () => app(SalesReceiptPoster::class)->post(saleForNothingReceipt($lines)))
        ->toThrow(PostingValidationException::class, 'There is nothing to post')
        ->and(JournalEntry::query()->count())->toBe(0);
})->with([
    'no lines' => [[]],
    'the blank line a form starts with' => [[['description' => '']]],
]);

it('posts a priced line with its whole price discounted, without a description', function (string $kind) {
    $line = ['description' => null, 'unit_price_cents' => 5000, 'line_discount_pct' => '100'];

    if ($kind === 'invoice') {
        app(InvoicePoster::class)->post($sale = saleForNothingInvoice([$line]));
    } else {
        app(SalesReceiptPoster::class)->post($sale = saleForNothingReceipt([$line]));
    }

    expect($sale->refresh()->status->value)->toBe($kind === 'invoice' ? 'paid' : 'posted')
        ->and((int) $sale->total_cents)->toBe(0);
})->with(['invoice', 'sales receipt']);

it('refuses a sale that is only a subtotal', function () {
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $invoice = saleForNothingInvoice([['item_id' => $subtotal->id, 'account_id' => null, 'description' => 'Subtotal']]);

    expect(fn () => app(InvoicePoster::class)->post($invoice))->toThrow(PostingValidationException::class, 'There is nothing to post');
});

it('refuses a sale with a total below zero', function () {
    $lines = [['unit_price_cents' => 1000], ['description' => 'Coupon', 'unit_price_cents' => -1500]];

    expect(fn () => app(InvoicePoster::class)->post(saleForNothingInvoice($lines)))
        ->toThrow(PostingValidationException::class, 'below zero')
        ->and(fn () => app(SalesReceiptPoster::class)->post(saleForNothingReceipt($lines)))
        ->toThrow(PostingValidationException::class, 'below zero');
});

it('refuses to edit an invoice down to 0.00 while payments or credits settle it', function () {
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-06-01');
    overpaymentReceipt($this->customer, 4000, $invoice, '2026-06-02');

    expect(fn () => saleForNothingInvoice([['unit_price_cents' => 0]], [], $invoice->refresh()))
        ->toThrow(PostingValidationException::class, 'Receipts have already applied 40.00')
        ->and((int) $invoice->refresh()->total_cents)->toBe(10000);

    $credited = overpaymentInvoice($this->customer, 5000, '2026-06-01');
    $credited->forceFill(['reconciled_cents' => 5000, 'status' => InvoiceStatus::Paid])->save();

    expect(fn () => saleForNothingInvoice([['unit_price_cents' => 0]], [], $credited->refresh()))
        ->toThrow(PostingValidationException::class, 'already settled 50.00')
        ->and((int) $credited->refresh()->total_cents)->toBe(5000);
});

it('edits a posted, unpaid invoice down to 0.00', function () {
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-06-01');
    expect((int) $this->ar->refresh()->balance_cents)->toBe(10000);

    app(InvoicePoster::class)->repost(saleForNothingInvoice([
        ['unit_price_cents' => 10000],
        ['description' => 'Coupon', 'unit_price_cents' => -10000, 'account_id' => $this->discounts->id],
    ], [], $invoice->refresh()));

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and((int) $this->ar->refresh()->balance_cents)->toBe(0)
        ->and((int) $this->customer->refresh()->recomputeArBalance())->toBe(0);

    saleForNothingBooksHold();
});

// ---- nothing is owed ---------------------------------------------------------------

it('never asks for payment of an invoice for 0.00', function () {
    $invoice = saleForNothingInvoice([['description' => 'Free sample', 'unit_price_cents' => 0]]);
    app(InvoicePoster::class)->post($invoice);
    $invoice->refresh();

    $statement = app(CustomerStatementBuilder::class)->openInvoices($this->company, $this->customer, CarbonImmutable::parse('2026-12-31'));

    expect(Invoice::query()->openWithBalance()->count())->toBe(0)
        ->and($statement['rows'])->toBe([])
        ->and(app(OpenDocumentAgingBuilder::class)->summaryRowForContact($this->company, 'ar', CarbonImmutable::parse('2026-12-31'), $this->customer)['total'])->toBe(0);

    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])
        ->assertOk()
        ->assertDontSeeHtml('data-test="receive-payment-button"')
        ->assertSet('sendMessage', 'Please find your invoice attached. You can view it online using the button below.');

    Livewire::test('pages::reports.open-invoices', ['company' => $this->company])->assertOk()->assertDontSee($invoice->invoice_no);
});

it('drops the payment schedule of an invoice edited to 0.00, and its reminders', function () {
    InvoiceSetting::create(['company_id' => $this->company->id, ...InvoiceSetting::defaults(), 'show_payment_schedule' => true]);
    $this->customer->update(['reminder_emails_enabled' => true]);
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-06-01');
    app(SaveInvoicePaymentRequests::class)->handle($invoice, [['label' => 'Deposit on order', 'type' => 'percent', 'percent' => 50, 'due_date' => '2026-06-05']]);
    $schedule = app(PaymentRequestScheduleStatus::class);
    $pages = function () use ($invoice): array {
        $fresh = Invoice::query()->findOrFail($invoice->id);
        $this->actingAs($this->customer, 'customer');
        $portal = Livewire::test('pages::portal.invoice', ['company' => $this->company->refresh(), 'invoice' => $fresh])->html();
        $this->actingAs($this->user);

        return [
            $portal,
            view('pdf.invoices.partials.payment-schedule', ['invoice' => $fresh, 'settings' => $this->company->invoiceSettingsOrNew()])->render(),
            // What the page shows: its state still holds the stored milestones.
            (string) preg_replace('/ wire:snapshot="[^"]*"/', '', Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $fresh])->html()),
        ];
    };

    expect($schedule->nextDueAmountCents($invoice->refresh()))->toBe(5000)
        ->and($pages())->each->toContain('Deposit on order');

    app(InvoicePoster::class)->repost(saleForNothingInvoice([['description' => 'On the house']], [], $invoice->refresh()));
    $invoice = $invoice->fresh(['contact', 'company']);

    $tier = ReminderTier::create(['company_id' => $this->company->id, 'name' => 'First', 'offset_days' => 1, 'tier_order' => 1, 'subject' => 'Reminder', 'body' => 'Please pay.', 'is_active' => true]);
    Notification::fake();

    expect($schedule->nextDueAmountCents($invoice))->toBeNull()
        ->and($pages())->each->not->toContain('Deposit on order')
        ->and(app(DueReminderResolver::class)->due($this->company, CarbonImmutable::parse('2026-07-15')))->toBeEmpty()
        ->and(app(SendInvoiceReminder::class)->handle($this->company, $invoice, $tier, bypassOptIn: true))->toBeFalse();
    Notification::assertNothingSent();

    // Charged for after all: the schedule was kept, and asks again.
    app(InvoicePoster::class)->repost(saleForNothingInvoice([['unit_price_cents' => 10000]], [], $invoice->refresh()));
    expect($pages())->each->toContain('Deposit on order');
});

it('shows the customer an invoice for 0.00 with nothing to pay', function () {
    $this->company->forceFill(['stripe_account_id' => 'acct_1', 'stripe_connected_at' => now()])->save();
    InvoiceSetting::create(['company_id' => $this->company->id, ...InvoiceSetting::defaults(), 'payment_instructions' => 'Send an e-transfer']);
    $invoice = saleForNothingInvoice([['description' => 'Free sample', 'unit_price_cents' => 0]]);
    app(InvoicePoster::class)->post($invoice);

    $this->actingAs($this->customer, 'customer');
    Livewire::test('pages::portal.invoice', ['company' => $this->company->refresh(), 'invoice' => $invoice->refresh()])
        ->assertSee('Free sample')
        ->assertDontSeeHtml('data-test="portal-invoice-pay"')
        ->assertDontSee('Send an e-transfer');

    $mail = (new InvoiceSharedNotification($invoice, $this->company->refresh(), 'https://example.test/pay', 'Here it is.'))->toMail(new stdClass);

    expect($mail->viewData['detailLine'])->toBe("Invoice {$invoice->invoice_no} — 0.00 CAD. There is nothing to pay.")
        ->and($mail->viewData['actionLabel'])->toBe('View invoice');
});

it('counts a sale for 0.00 in a cash-basis income statement on its own date', function () {
    $invoice = saleForNothingInvoice([
        ['unit_price_cents' => 10000],
        ['description' => 'Gift card', 'unit_price_cents' => -10000, 'account_id' => $this->giftCards->id],
    ]);
    app(InvoicePoster::class)->post($invoice);
    $cash = fn (): int => app(CashBasisCalculator::class)
        ->periodChangesByAccount($this->company, CarbonImmutable::parse('2026-05-31'), CarbonImmutable::parse('2026-06-30'))[$this->income->id] ?? 0;

    expect($cash())->toBe(10000);

    app(InvoicePoster::class)->void($invoice->refresh(), CarbonImmutable::parse('2026-06-20'));
    expect($cash())->toBe(0);
});

it('doesn\'t take an invoice saved at 0.00 beside its old entry for cash income', function () {
    // An older version saved the edit and then refused the repost: the invoice
    // says 0.00 and is still owed, and its entry still has the 100.00.
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-06-01');
    $invoice->forceFill(['total_cents' => 0, 'subtotal_cents' => 0])->save();
    $cash = fn (): int => app(CashBasisCalculator::class)
        ->periodChangesByAccount($this->company, CarbonImmutable::parse('2026-05-31'), CarbonImmutable::parse('2026-06-19'))[$this->income->id] ?? 0;

    expect($cash())->toBe(0);

    // Nor when its void falls in a later period.
    app(InvoicePoster::class)->void($invoice->refresh(), CarbonImmutable::parse('2026-06-20'));
    expect($cash())->toBe(0);
});

it('counts a sales receipt in cash income by its entry, whatever its total says', function () {
    $receipt = saleForNothingReceipt([['unit_price_cents' => 10000]]);
    app(SalesReceiptPoster::class)->post($receipt);
    $receipt->refresh()->forceFill(['total_cents' => 0, 'subtotal_cents' => 0])->save();

    // The money is in Undeposited Funds, so the income beside it stays.
    expect((int) $this->uf->refresh()->balance_cents)->toBe(10000)
        ->and(app(CashBasisCalculator::class)->periodChangesByAccount($this->company, CarbonImmutable::parse('2026-05-31'), CarbonImmutable::parse('2026-06-30'))[$this->income->id])->toBe(10000);
});

it('leaves a customer\'s credit alone when their invoice comes to 0.00', function () {
    $this->company->forceFill(['auto_apply_customer_credits' => true])->save();
    $credit = overpaymentReceipt($this->customer, 4000, null, '2026-05-20');
    $invoice = saleForNothingInvoice([['description' => 'Free sample', 'unit_price_cents' => 0]]);

    app(InvoicePoster::class)->post($invoice->load('company'));

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($credit->applications()->count())->toBe(0);
});

it('posts a recurring invoice for 0.00', function () {
    $schedule = app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice', 'contact_id' => $this->customer->id, 'terms_id' => null, 'memo' => null, 'name' => 'Sponsored plan',
        'frequency' => 'monthly', 'start_date' => '2026-06-15', 'day_of_month' => 15, 'end_type' => 'never', 'automation_mode' => 'post',
        'lines' => [['item_id' => null, 'account_id' => $this->income->id, 'description' => 'Sponsored plan', 'quantity' => '1', 'unit_price_cents' => 0, 'tax_code_id' => null]],
    ]);

    app(RecurringDocumentGenerator::class)->generateDue($schedule, CarbonImmutable::parse('2026-06-15'));

    expect(Invoice::query()->where('recurring_document_id', $schedule->id)->sole()->status)->toBe(InvoiceStatus::Paid);
});

// ---- sales receipts: nothing came in --------------------------------------------------

it('puts nothing in Undeposited Funds, and offers nothing to deposit', function () {
    $receipt = saleForNothingReceipt([['description' => 'Free sample', 'unit_price_cents' => 0]]);
    app(SalesReceiptPoster::class)->post($receipt);

    expect($receipt->refresh()->status)->toBe(SalesReceiptStatus::Posted)
        ->and($receipt->payment_method_id)->toBeNull()
        ->and(JournalLine::query()->where('account_id', $this->uf->id)->count())->toBe(0);

    $rows = Livewire::test('pages::deposits.form', ['company' => $this->company])->get('availableReceipts');
    expect(collect($rows)->where('source', 'sales'))->toBeEmpty();

    expect(fn () => app(SaveDeposit::class)->handle([
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-06-02',
        'lines' => [['sales_receipt_id' => $receipt->id]],
    ]))->toThrow(PostingValidationException::class, 'there is nothing to deposit');
});

it('leaves no 0.00 line on the bank account a free sale names', function () {
    app(SalesReceiptPoster::class)->post(saleForNothingReceipt([['unit_price_cents' => 0]], ['deposit_to_account_id' => $this->bank->id]));

    expect(JournalLine::query()->where('account_id', $this->bank->id)->count())->toBe(0);
});

it('doesn\'t refund a sales receipt for 0.00, and says what to do instead', function () {
    $receipt = saleForNothingReceipt([['unit_price_cents' => 0]], ['contact_id' => $this->customer->id]);
    app(SalesReceiptPoster::class)->post($receipt);

    expect(fn () => app(RefundSalesReceipt::class)->handle($receipt->refresh(), ['refund_date' => '2026-06-05']))
        ->toThrow(PostingValidationException::class, 'no money to refund');

    Livewire::test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $receipt])
        ->assertOk()
        ->assertDontSeeHtml('data-test="refund-sales-receipt-button"')
        ->assertSeeHtml('data-test="void-sales-receipt-button"');
});

// ---- the forms ----------------------------------------------------------------------

it('posts a free invoice from the form, and refuses one left blank', function () {
    $form = Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('contact_id', $this->customer->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.unit_price', '0.00')
        ->call('postInvoice')
        ->assertHasErrors('lines')
        ->assertSee('There is nothing to post: add at least one line with an item, a description or an amount.');

    $form->set('lines.0.description', 'Free sample')->call('postInvoice')->assertHasNoErrors();

    expect(Invoice::query()->sole()->status)->toBe(InvoiceStatus::Paid);
});
