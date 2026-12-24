<?php

use App\Actions\MasterData\SaveItem;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\DocumentLineType;
use App\Enums\ItemType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxCode;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'AB')->create();
    app()->instance('current_company', $this->company);
    $this->user = actAsCompanyOwner($this->company);

    $this->customer = Contact::factory()->customer()->create();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::where('code', 'GST')->firstOrFail();
    $this->discountAccount = Account::create([
        'code' => '4950',
        'name' => 'Customer Discounts',
        'subtype' => AccountSubtype::Income->value,
        'type' => AccountSubtype::Income->type()->value,
        'normal_balance' => AccountSubtype::Income->type()->normalBalance()->value,
    ]);

    $this->subtotalItem = Item::factory()->create([
        'name' => 'Subtotal', 'type' => ItemType::Subtotal, 'income_account_id' => null, 'default_price_cents' => 0,
    ]);
    $this->tenPercent = Item::factory()->create([
        'name' => '10% off', 'type' => ItemType::Discount, 'income_account_id' => $this->discountAccount->id,
        'default_price_cents' => 0, 'default_rate_pct' => '10', 'default_tax_code_id' => $this->gst->id,
    ]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * Two GST lines (100.00 + 50.00), a subtotal, then 10% off with GST.
 *
 * @return list<array<string, mixed>>
 */
function subtotalDiscountLines(): array
{
    return [
        ['account_id' => test()->income->id, 'description' => 'Design', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => test()->gst->id],
        ['account_id' => test()->income->id, 'description' => 'Print', 'quantity' => '2', 'unit_price_cents' => 2500, 'tax_code_id' => test()->gst->id],
        ['item_id' => test()->subtotalItem->id, 'description' => 'Subtotal'],
        ['item_id' => test()->tenPercent->id, 'description' => '10% off', 'tax_code_id' => test()->gst->id],
    ];
}

it('saves an invoice with a subtotal and a percentage discount of it, taking the tax down too', function () {
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => subtotalDiscountLines(),
    ]);

    $lines = $invoice->lines()->orderBy('line_order')->get();

    expect($lines->pluck('line_type')->all())->toBe([
        DocumentLineType::Standard, DocumentLineType::Standard, DocumentLineType::Subtotal, DocumentLineType::Discount,
    ]);

    expect($lines[2])->account_id->toBeNull()->line_subtotal_cents->toBe(0)->line_total_cents->toBe(0);
    expect($lines[3])
        ->account_id->toBe($this->discountAccount->id)
        ->rate_pct->toBe('10.0000')
        ->unit_price_cents->toBe(-1500)
        ->line_subtotal_cents->toBe(-1500)
        ->line_tax_cents->toBe(-75);

    expect($invoice)
        ->subtotal_cents->toBe(13500)
        ->tax_cents->toBe(675)
        ->total_cents->toBe(14175);
});

it('posts the discount as a debit to its own account and GST net of the discount', function () {
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => subtotalDiscountLines(),
    ]);

    $entry = app(InvoicePoster::class)->post($invoice)->load('lines');

    expect($entry->lines->sum('debit_cents'))->toBe($entry->lines->sum('credit_cents'));
    expect($entry->lines->firstWhere('account_id', $this->discountAccount->id))
        ->debit_cents->toBe(1500)->credit_cents->toBe(0);
    expect($entry->lines->firstWhere('account_id', $this->income->id))
        ->credit_cents->toBe(15000);
    expect((int) $entry->lines->where('account_id', $this->gst->agency->payable_account_id)->sum('credit_cents'))
        ->toBe(675);
    // A subtotal never reaches the ledger.
    expect($entry->lines->whereNull('account_id'))->toBeEmpty();
});

it('posts a discount on a sales receipt as a debit, not a negative credit', function () {
    $uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();

    $receipt = app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => $uf->id,
        'lines' => subtotalDiscountLines(),
    ]);

    expect($receipt->total_cents)->toBe(14175);

    $entry = app(SalesReceiptPoster::class)->post($receipt)->load('lines');

    expect($entry->lines->where('credit_cents', '<', 0))->toBeEmpty()
        ->and($entry->lines->where('debit_cents', '<', 0))->toBeEmpty()
        ->and($entry->lines->sum('debit_cents'))->toBe($entry->lines->sum('credit_cents'))
        ->and($entry->lines->firstWhere('account_id', $this->discountAccount->id)->debit_cents)->toBe(1500)
        ->and($entry->lines->firstWhere('account_id', $uf->id)->debit_cents)->toBe(14175);
});

it('reduces a credit memo by its discount line', function () {
    $memo = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-06-01',
        'lines' => subtotalDiscountLines(),
    ]);

    expect($memo->total_cents)->toBe(14175);

    $entry = app(CreditMemoPoster::class)->post($memo)->load('lines');

    expect($entry->lines->sum('debit_cents'))->toBe($entry->lines->sum('credit_cents'))
        ->and($entry->lines->firstWhere('account_id', $this->discountAccount->id)->credit_cents)->toBe(1500);
});

it('applies a fixed-amount discount item to the line above', function () {
    $fiveOff = Item::factory()->create([
        'name' => '$5 off', 'type' => ItemType::Discount, 'income_account_id' => $this->discountAccount->id,
        'default_price_cents' => 500,
    ]);

    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id,
        'estimate_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 2000],
            ['item_id' => $fiveOff->id],
        ],
    ]);

    expect($estimate->lines()->orderBy('line_order')->get()->pluck('line_subtotal_cents')->all())->toBe([2000, -500]);
});

it('refuses a payment item anywhere but an invoice', function () {
    $uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $payment = Item::factory()->create([
        'name' => 'Deposit', 'type' => ItemType::Payment, 'income_account_id' => null, 'deposit_account_id' => $uf->id,
    ]);

    app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id,
        'estimate_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 2000],
            ['item_id' => $payment->id, 'unit_price_cents' => 500],
        ],
    ]);
})->throws(ValidationException::class);

it('builds subtotal and discount lines on the invoice form and saves them', function () {
    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('contact_id', $this->customer->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.tax_code_ids', [$this->gst->id])
        ->set('lines.0.unit_price', '100.00')
        ->call('addLine')
        ->set('lines.1.item_id', $this->subtotalItem->id)
        ->assertSet('lines.1.line_type', 'subtotal')
        ->assertSet('lines.1.amount', 10500)
        ->call('addLine')
        ->set('lines.2.item_id', $this->tenPercent->id)
        ->assertSet('lines.2.line_type', 'discount')
        ->assertSet('lines.2.rate', '10%')
        ->assertSet('lines.2.amount', -1050)
        ->set('lines.2.rate', '20.00')
        ->assertSet('lines.2.rate_pct', '')
        ->assertSet('lines.2.amount', -2100)
        ->set('lines.2.rate', '20%')
        ->assertSet('lines.2.amount', -2100)
        ->call('saveDraft')
        ->assertHasNoErrors();

    $invoice = Invoice::firstOrFail();

    expect($invoice->total_cents)->toBe(8400)
        ->and($invoice->lines()->where('line_type', 'discount')->first()->rate_pct)->toBe('20.0000');
});

it('keeps an item’s type when an update leaves it out', function () {
    $bundle = Item::factory()->create(['type' => ItemType::Bundle, 'income_account_id' => $this->income->id]);

    $saved = app(SaveItem::class)->handle([
        'name' => $bundle->name,
        'income_account_id' => $this->income->id,
        'track_inventory' => false,
    ], $bundle);

    expect($saved->type)->toBe(ItemType::Bundle);
});

it('refuses to turn a used item into a discount', function () {
    $service = Item::factory()->create(['type' => ItemType::Service, 'income_account_id' => $this->income->id]);

    app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [['item_id' => $service->id, 'account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 1000]],
    ]);

    app(SaveItem::class)->handle([
        'name' => $service->name,
        'type' => ItemType::Discount->value,
        'income_account_id' => $this->discountAccount->id,
    ], $service);
})->throws(ValidationException::class);

it('creates subtotal, discount and payment items from the items page', function () {
    $uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();

    Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->call('openCreate')
        ->set('f_name', 'Running total')
        ->set('f_type', 'subtotal')
        ->call('save')
        ->assertHasNoErrors()
        ->call('openCreate')
        ->set('f_name', 'Loyalty 15%')
        ->set('f_type', 'discount')
        ->set('f_income_account_id', $this->discountAccount->id)
        ->set('f_discount_mode', 'percent')
        ->set('f_rate_pct', '15')
        ->call('save')
        ->assertHasNoErrors()
        ->call('openCreate')
        ->set('f_name', 'Deposit received')
        ->set('f_type', 'payment')
        ->call('save')
        ->assertHasErrors(['f_deposit_account_id'])
        ->set('f_deposit_account_id', $uf->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Item::where('name', 'Running total')->first())->type->toBe(ItemType::Subtotal)->income_account_id->toBeNull();
    expect(Item::where('name', 'Loyalty 15%')->first())->default_rate_pct->toBe('15.0000')->default_price_cents->toBe(0);
    expect(Item::where('name', 'Deposit received')->first())->deposit_account_id->toBe($uf->id);
});

it('keeps the special items off purchase forms', function () {
    expect(Item::query()->purchasable()->pluck('id')->all())
        ->not->toContain($this->subtotalItem->id)
        ->not->toContain($this->tenPercent->id);
});

it('gives no account to an estimate\'s subtotal line when the Account column is hidden', function () {
    Livewire::test('pages::estimates.form', ['company' => $this->company])
        ->set('contact_id', $this->customer->id)
        ->set('fieldVisibility.account_column', false)
        ->set('lines.0.description', 'Design')
        ->set('lines.0.unit_price', '100.00')
        ->call('addLine')
        ->set('lines.1.item_id', $this->subtotalItem->id)
        ->call('addLine')
        ->set('lines.2.item_id', $this->tenPercent->id)
        ->call('save')
        ->assertHasNoErrors();

    $lines = Estimate::query()->latest('id')->firstOrFail()->lines()->orderBy('line_order')->get();

    expect($lines->pluck('line_type')->all())->toBe([DocumentLineType::Standard, DocumentLineType::Subtotal, DocumentLineType::Discount])
        ->and($lines[0]->account_id)->not->toBeNull()
        ->and($lines[1]->account_id)->toBeNull()
        ->and($lines[2]->account_id)->toBe($this->discountAccount->id);
});

it('shows an estimate\'s subtotal and discount on its page and on the customer\'s', function () {
    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id,
        'estimate_no' => 'EST-SPECIAL',
        'estimate_date' => $this->company->currentDateTime()->toDateString(),
        'expires_on' => $this->company->currentDateTime()->addDays(30)->toDateString(),
        'lines' => subtotalDiscountLines(),
    ]);
    $token = str_repeat('b', 48);
    EstimateEmail::create([
        'company_id' => $this->company->id, 'estimate_id' => $estimate->id, 'sent_to' => 'buyer@acme.test',
        'subject' => 'Estimate', 'token_hash' => EstimateEmail::hashToken($token),
    ]);

    Livewire::test('pages::estimates.show', ['company' => $this->company, 'estimate' => $estimate])
        ->assertSeeInOrder(['Print', '50.00', 'Subtotal', '150.00', '10% off', '-10%', '-15.00']);

    Livewire::test('pages::portal.estimate', ['company' => $this->company, 'token' => $token])
        ->assertSeeInOrder(['Print', '50.00', 'Subtotal', '150.00', '10% off', '-10%', '-15.00']);
});

it('shows a subtotal line with the tax of the lines it adds up, so its row adds up', function (string $page) {
    $date = $this->company->currentDateTime()->toDateString();
    // 100.00 with GST and a second 5% code, 50.00 with GST, a subtotal, then 10% off with GST.
    $lines = subtotalDiscountLines();
    $levy = $this->gst->replicate()->fill(['code' => 'LEVY', 'name' => 'Levy']);
    $levy->save();
    $lines[0]['secondary_tax_code_id'] = $levy->id;
    $common = ['contact_id' => $this->customer->id, 'lines' => $lines];

    [$param, $document] = match ($page) {
        'invoices' => ['invoice', app(SaveInvoice::class)->handle([...$common, 'invoice_date' => $date, 'due_date' => $date])],
        'estimates' => ['estimate', app(SaveEstimate::class)->handle([...$common, 'estimate_no' => 'EST-TAX', 'estimate_date' => $date, 'expires_on' => $date])],
        'credit-memos' => ['credit_memo', app(SaveCreditMemo::class)->handle([...$common, 'credit_memo_date' => $date])],
    };

    $html = Livewire::test("pages::{$page}.show", ['company' => $this->company, $param => $document])->html();
    preg_match_all('/data-test="line-tax-amount">(.*?)<\/td>/s', $html, $cells);
    $taxes = array_map(fn (string $cell): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($cell))), $cells[1]);

    expect($taxes)->toBe(['5.00 5.00', '2.50', '12.50', '-0.75']);
    expect($html)->toMatch('/150\.00\s*<\/td>\s*<td[^>]*data-test="line-tax-amount">.*?12\.50\s.*?<\/td>\s*<td[^>]*>\s*162\.50/s');

    // Only the page works it out: the stored line still has no money of its own.
    $subtotal = $document->lines()->get()[2];
    expect($subtotal->line_type)->toBe(DocumentLineType::Subtotal)
        ->and($subtotal->line_tax_cents)->toBe(0)
        ->and($subtotal->line_total_cents)->toBe(0);
})->with(['invoices', 'estimates', 'credit-memos']);
