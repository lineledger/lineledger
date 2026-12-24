<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveFormStyle;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\InvoiceLayout;
use App\Enums\InvoiceStatus;
use App\Mcp\Tools\GetInvoiceTool;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\TaxCode;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\VatReturnCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Livewire\Livewire;

/*
 * An invoice's discount on the whole document lowers the price the customer
 * pays, so its sales tax is worked out on what is left: CRA guide RC4022
 * (Volume discounts, at the time of sale) and HMRC VAT Notice 700, 7.3.2(a).
 *
 * An invoice saved before 1.6.0 charged its tax on the price before the
 * discount. It may have been sent, paid and filed, so it keeps that until its
 * discount is changed or somebody asks for the new calculation.
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);
    discountTaxCompany(Country::Canada, 'ON');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function discountTaxCompany(Country $country, string $region): Company
{
    $t = test();
    $t->company = Company::factory()->forCountry($country, $country === Country::Canada ? $region : null)->create(['address_region' => $region]);
    $t->owner = actAsCompanyOwner($t->company);
    app()->instance('current_company', $t->company);
    $t->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $t->customer = Contact::create(['display_name' => 'Discount Customer', 'is_customer' => true]);

    return $t->company;
}

function discountTaxRate(string $code): TaxCode
{
    return TaxCode::query()->where('code', $code)->firstOrFail();
}

/**
 * @param  list<array<string, mixed>>  $lines  each [unit price, tax codes…] as SaveInvoice takes it; account and quantity filled in
 * @param  array<string, mixed>  $data
 */
function discountTaxInvoice(array $lines, array $data = [], ?Invoice $invoice = null): Invoice
{
    return app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-05-15',
        'due_date' => '2026-06-14',
        'document_discount_pct' => '10',
        'lines' => array_map(fn (array $line): array => ['account_id' => test()->income->id, 'quantity' => '1', ...$line], $lines),
        ...$data,
    ], $invoice)->refresh();
}

/**
 * The invoice as versions before 1.6.0 saved and posted it: taxed before its
 * discount, with the column's default.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function discountTaxOldInvoice(array $lines, string $pct = '10', bool $post = true): Invoice
{
    $invoice = discountTaxInvoice($lines, ['document_discount_pct' => null]);

    DB::table('invoices')->where('id', $invoice->id)->update([
        'document_discount_pct' => $pct,
        'document_discount_cents' => (int) round($invoice->subtotal_cents * (float) $pct / 100),
        'document_discount_reduces_tax' => false,
    ]);

    $invoice->refresh()->recalculateTotals();

    if ($post) {
        app(InvoicePoster::class)->post($invoice->fresh());
    }

    return $invoice->fresh(['lines']);
}

/** @return array{0: int, 1: int, 2: int, 3: int} subtotal, discount, tax and total */
function discountTaxTotals(Invoice $invoice): array
{
    $invoice->refresh();

    return [$invoice->subtotal_cents, $invoice->document_discount_cents, $invoice->tax_cents, $invoice->total_cents];
}

/** @return list<array{0: string, 1: int, 2: int}> each leg's account code, debit and credit */
function discountTaxJournal(Invoice $invoice): array
{
    return $invoice->fresh()->journalEntry->lines()->with('account')->orderBy('line_order')->orderBy('id')->get()
        ->map(fn ($leg): array => [$leg->account->code, (int) $leg->debit_cents, (int) $leg->credit_cents])->all();
}

/** @return array{Authorization: string} */
function discountTaxApiKey(): array
{
    ['plaintext' => $plain] = CompanyApiKey::mint(test()->company, 'Discounts', test()->owner->id);

    return ['Authorization' => "Bearer {$plain}"];
}

// ---- a new invoice -------------------------------------------------------------

it('charges tax on the discounted price, and posts it', function () {
    $hst = discountTaxRate('HST-ON');
    $invoice = discountTaxInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $hst->id]]);
    app(InvoicePoster::class)->post($invoice);

    expect(discountTaxTotals($invoice))->toBe([100000, 10000, 11700, 101700])
        ->and($invoice->document_discount_reduces_tax)->toBeTrue()
        ->and(discountTaxJournal($invoice))->toBe([
            ['1100', 101700, 0],
            ['4990', 10000, 0],
            ['4000', 0, 100000],
            ['2200', 0, 11700],
        ]);

    $return = app(TaxReturnCalculator::class)->calculate($hst->agency, CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'));
    expect($return->collectedCents)->toBe(11700);
});

it('shares the discount over every line, so an exempt line takes its part of it', function () {
    discountTaxCompany(Country::Canada, 'BC');
    $gst = discountTaxRate('GST');
    $pst = discountTaxRate('PST-BC');

    $invoice = discountTaxInvoice([
        ['unit_price_cents' => 10000, 'tax_code_id' => $gst->id, 'secondary_tax_code_id' => $pst->id],
        ['unit_price_cents' => 5000, 'tax_code_id' => TaxCode::query()->where('rate_basis_points', 0)->firstOrFail()->id],
        ['unit_price_cents' => 3333],
        ['unit_price_cents' => -2000, 'tax_code_id' => $gst->id],
    ], ['document_discount_pct' => '15']);

    // 15% of 163.33 is 24.50: shares of 15.00, 7.50, 5.00 and -3.00.
    expect($invoice->lines->map(fn ($line): array => [$line->line_subtotal_cents, $line->line_tax_cents, $line->secondary_tax_cents, $line->line_total_cents])->all())->toBe([
        [10000, 425, 595, 11020],
        [5000, 0, 0, 5000],
        [3333, 0, 0, 3333],
        [-2000, -85, 0, -2085],
    ])
        ->and($invoice->documentDiscountShares())->toBe([1500, 750, 500, -300])
        ->and($invoice->taxedAmounts())->toBe([8500, 4250, 2833, -1700])
        ->and(discountTaxTotals($invoice))->toBe([16333, 2450, 935, 14818]);
});

it('leaves tax stated as charged alone', function () {
    $hst = discountTaxRate('HST-ON');
    $invoice = discountTaxInvoice([
        ['unit_price_cents' => 10000, 'tax_code_id' => $hst->id, 'tax_override_cents' => 1299],
        ['unit_price_cents' => 10000, 'tax_code_id' => $hst->id],
    ]);

    expect($invoice->lines->pluck('line_tax_cents')->all())->toBe([1299, 1170])
        ->and(discountTaxTotals($invoice))->toBe([20000, 2000, 2469, 20469]);
});

it('takes the discount off prices that include tax, and the tax out of what is left', function () {
    $hst = discountTaxRate('HST-ON');
    $invoice = discountTaxInvoice([['unit_price_cents' => 11300, 'tax_code_id' => $hst->id]], ['prices_include_tax' => true]);
    app(InvoicePoster::class)->post($invoice);

    // 113.00 less 10% is 101.70, which is 90.00 and 13% HST.
    expect(discountTaxTotals($invoice))->toBe([10000, 1000, 1170, 10170])
        ->and($invoice->taxedAmounts())->toBe([9000])
        ->and(discountTaxJournal($invoice))->toBe([
            ['1100', 10170, 0],
            ['4990', 1000, 0],
            ['4000', 0, 10000],
            ['2200', 0, 1170],
        ]);
});

it('works it out in the invoice\'s own currency, and converts at its rate', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->customer->update(['currency_code' => 'USD']);

    $invoice = discountTaxInvoice([['unit_price_cents' => 33333, 'tax_code_id' => discountTaxRate('HST-ON')->id]], ['fx_rate' => '1.3567']);
    app(InvoicePoster::class)->post($invoice);

    // 333.33 less 33.33 is 300.00, and 13% of that 39.00.
    expect(discountTaxTotals($invoice))->toBe([33333, 3333, 3900, 33900])
        ->and($invoice->home_total_cents)->toBe(45992)
        ->and($invoice->journalEntry->isBalanced())->toBeTrue()
        ->and(collect(discountTaxJournal($invoice))->firstWhere(0, '2200'))->toBe(['2200', 0, 5291]);
});

it('charges no tax on an invoice discounted to nothing', function () {
    $invoice = discountTaxInvoice([['unit_price_cents' => 10000, 'tax_code_id' => discountTaxRate('HST-ON')->id]], ['document_discount_pct' => '100']);

    expect(discountTaxTotals($invoice))->toBe([10000, 10000, 0, 0]);
});

it('reports the same sale in VAT boxes 1 and 6', function () {
    discountTaxCompany(Country::UnitedKingdom, 'ENG');
    $vat = discountTaxRate('VAT');

    foreach ([false, true] as $inclusive) {
        $invoice = discountTaxInvoice([
            ['unit_price_cents' => $inclusive ? 120000 : 100000, 'tax_code_id' => $vat->id],
            // Outside VAT's scope: no part of either box.
            ['unit_price_cents' => 50000],
        ], ['prices_include_tax' => $inclusive]);
        app(InvoicePoster::class)->post($invoice);
    }

    $boxes = app(VatReturnCalculator::class)->forPeriod($vat->agency, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-06-30'));

    expect([$boxes->box1, $boxes->box6])->toBe([36000, 180000]);
});

it('takes off the whole percentage where a line without VAT outweighs the net of the others', function (array $prices, array $totals, array $discountLeg, int $box6) {
    discountTaxCompany(Country::UnitedKingdom, 'ENG');
    $vat = discountTaxRate('VAT');
    $invoice = discountTaxInvoice([
        ['unit_price_cents' => $prices[0], 'tax_code_id' => $vat->id],
        ['unit_price_cents' => $prices[1]],
    ], ['prices_include_tax' => true]);
    app(InvoicePoster::class)->post($invoice);

    $legs = $invoice->fresh()->journalEntry->lines()->where('memo', 'Sales discount')->get()->map(fn ($leg): array => [(int) $leg->debit_cents, (int) $leg->credit_cents])->all();

    expect(discountTaxTotals($invoice))->toBe($totals)
        ->and($invoice->journalEntry->isBalanced())->toBeTrue()
        ->and($legs)->toBe($discountLeg)
        ->and(array_sum($invoice->fresh(['lines'])->taxedAmounts()))->toBe($totals[3] - $totals[2]);

    $boxes = app(VatReturnCalculator::class)->forPeriod($vat->agency, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-06-30'));
    expect([$boxes->box1, $boxes->box6])->toBe([$totals[2], $box6]);

    // Read and sent back over the API, or opened and saved again, it stays what it was.
    $key = discountTaxApiKey();
    app()->forgetInstance('current_company');
    $read = $this->getJson("/api/v1/invoices/{$invoice->id}", $key)->assertOk()->assertJsonPath('data.document_discount_cents', $totals[1])->json('data');
    $this->patchJson("/api/v1/invoices/{$invoice->id}", $read, $key)->assertOk();
    app()->instance('current_company', $this->company);
    expect(discountTaxTotals($invoice))->toBe($totals);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->set('memo', 'Thank you')->call('postInvoice')->assertHasNoErrors();
    expect(discountTaxTotals($invoice))->toBe($totals);
})->with([
    // 100.00 less 10% is 90.00. The VAT falls by 16.67, so what is not VAT goes up by 6.67.
    'the part that is not VAT is negative' => [[100000, -90000], [-6667, -667, 15000, 9000], [[0, 667]], 75000],
    // 166.70 less 10% is 150.03, all of it VAT.
    'the part that is not VAT is nothing' => [[100000, -83330], [3, 0, 15000, 15003], [], 75000],
]);

it('shows a discount that raises the amount before VAT without a minus sign', function () {
    discountTaxCompany(Country::UnitedKingdom, 'ENG');
    $invoice = discountTaxInvoice([
        ['unit_price_cents' => 100000, 'tax_code_id' => discountTaxRate('VAT')->id],
        ['unit_price_cents' => -90000],
    ], ['prices_include_tax' => true]);
    app(InvoicePoster::class)->post($invoice);
    $invoice = $invoice->fresh(['lines']);
    bindMcpTenant($this->company);

    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice]);
    expect($form->get('totals'))->toMatchArray(['subtotal' => -6667, 'discount' => -667, 'tax' => 15000, 'total' => 9000]);

    $rows = [
        'form' => $form->html(),
        'page' => $this->get(route('invoices.show', ['company' => $this->company, 'invoice' => $invoice]))->assertOk()->getContent(),
        'portal' => Livewire::actingAs($this->customer, 'customer')->test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice])->html(),
        'print' => app(InvoicePdfRenderer::class)->html($this->company, $invoice),
        'assistant' => (string) (new GetInvoiceTool)->handle(new Request(['invoice' => (string) $invoice->id]))->content(),
    ];
    app(SaveFormStyle::class)->handle(['name' => 'Airy', 'layout' => InvoiceLayout::Airy, 'is_default' => true, 'is_active' => true]);
    $rows['airy print'] = app(InvoicePdfRenderer::class)->html($this->company, $invoice->fresh(['lines']));

    foreach ($rows as $where => $html) {
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));
        expect(preg_match('/Discount:? ?(?:%|\$|£)* ?6\.67/i', $text))->toBe(1, "{$where}: ".(preg_match('/.{30}6\.67.{10}/', $text, $found) ? $found[0] : 'no 6.67'));
    }
});

// ---- the form ------------------------------------------------------------------

it('shows on the form, while it is typed, exactly what is saved, printed and returned by the API', function (bool $inclusive) {
    $hst = discountTaxRate('HST-ON');

    $form = Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('contact_id', $this->customer->id)
        ->set('prices_include_tax', $inclusive)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.quantity', '2.5')
        ->set('lines.0.unit_price', '33.33')
        ->set('lines.0.tax_code_ids', [$hst->id])
        ->call('addLine')
        ->set('lines.1.account_id', $this->income->id)
        ->set('lines.1.quantity', '1')
        ->set('lines.1.unit_price', '49.99')
        ->set('document_discount_pct', '12.5');

    $shown = $form->get('totals');
    $amounts = array_column($form->get('lines'), 'amount');

    $form->assertSeeHtmlInOrder(array_map(fn (string $row): string => "data-test=\"invoice-{$row}\"", ['subtotal', 'document-discount', 'tax-row', 'total']))
        ->call('postInvoice')
        ->assertHasNoErrors();

    $invoice = Invoice::query()->with('lines')->sole();

    expect([$shown['subtotal'], $shown['discount'], $shown['tax'], $shown['total']])->toBe(discountTaxTotals($invoice))
        // 83.33 + 49.99 less 12.5%: 13% of 72.91 (83.33 less 10.42), added or taken out.
        ->and($invoice->total_cents)->toBe($inclusive ? 11665 : 12613)
        ->and($amounts)->toBe($invoice->lines->pluck('line_total_cents')->all());

    $printed = strip_tags(app(InvoicePdfRenderer::class)->html($this->company, $invoice));
    expect($printed)->toContain(number_format($invoice->tax_cents / 100, 2))->toContain('-'.number_format($invoice->document_discount_cents / 100, 2));

    $this->get(route('invoices.show', ['company' => $this->company, 'invoice' => $invoice]))->assertOk()
        ->assertSeeInOrder([__('Subtotal'), __('Discount'), '('.number_format($invoice->document_discount_cents / 100, 2).')', number_format($invoice->tax_cents / 100, 2), __('Total')]);

    $key = discountTaxApiKey();
    app()->forgetInstance('current_company');
    $read = $this->getJson("/api/v1/invoices/{$invoice->id}", $key)->assertOk()->json('data');

    expect([$read['subtotal_cents'], $read['document_discount_cents'], $read['tax_cents'], $read['total_cents']])->toBe(discountTaxTotals($invoice))
        ->and($read['document_discount_reduces_tax'])->toBeTrue();
})->with(['tax added on top' => false, 'prices that include tax' => true]);

it('shows the customer the discount on the portal, between the subtotal and the tax', function () {
    $invoice = discountTaxInvoice([['unit_price_cents' => 100000, 'tax_code_id' => discountTaxRate('HST-ON')->id]]);
    app(InvoicePoster::class)->post($invoice);
    $this->actingAs($this->customer, 'customer');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->assertSeeInOrder(['1,000.00', __('Discount'), '(100.00)', __('Tax'), '117.00', __('Total'), '1,017.00']);
});

it('works the tax out again when a line is removed', function () {
    $hst = discountTaxRate('HST-ON');
    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => discountTaxInvoice([
        ['unit_price_cents' => 10000, 'tax_code_id' => $hst->id],
        ['unit_price_cents' => 10001],
        ['unit_price_cents' => 9999],
    ])]);

    $form->call('removeLine', 1)->call('removeLine', 1);

    expect($form->get('totals'))->toMatchArray(['subtotal' => 10000, 'discount' => 1000, 'tax' => 1170, 'total' => 10170]);
});

it('keeps a fixed amount off through the form, which has no box for one', function () {
    $invoice = discountTaxInvoice([['unit_price_cents' => 100000, 'tax_code_id' => discountTaxRate('HST-ON')->id]], ['document_discount_pct' => null, 'document_discount_cents' => 10000]);
    expect(discountTaxTotals($invoice))->toBe([100000, 10000, 11700, 101700]);

    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice]);
    expect($form->get('totals')['total'])->toBe(101700);

    $form->set('memo', 'Thank you')->call('saveDraft')->assertHasNoErrors();

    expect(discountTaxTotals($invoice))->toBe([100000, 10000, 11700, 101700]);
});

// ---- an invoice saved before 1.6.0 -----------------------------------------------

it('keeps an older invoice\'s tax and total when it is opened, edited, reposted and voided', function () {
    $hst = discountTaxRate('HST-ON');
    $invoice = discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $hst->id]]);
    $old = [100000, 10000, 13000, 103000];
    $journal = discountTaxJournal($invoice);

    expect(discountTaxTotals($invoice))->toBe($old);

    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])
        ->assertSee(__('Work out tax after the discount'));
    expect($form->get('totals'))->toMatchArray(['subtotal' => 100000, 'discount' => 10000, 'tax' => 13000, 'total' => 103000]);

    $form->set('lines.0.description', 'Consulting, May')->set('memo', 'Second copy')->call('postInvoice')->assertHasNoErrors();

    expect(discountTaxTotals($invoice))->toBe($old)
        ->and($invoice->fresh()->document_discount_reduces_tax)->toBeFalse()
        ->and(discountTaxJournal($invoice))->toBe($journal);

    app(InvoicePoster::class)->repost($invoice->fresh());
    expect(discountTaxTotals($invoice))->toBe($old)->and(discountTaxJournal($invoice))->toBe($journal);

    app(InvoicePoster::class)->void($invoice->fresh());
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Void)->and($invoice->fresh()->total_cents)->toBe(103000);
});

it('keeps it through a read and an update over the API, until that asks for the tax after the discount', function () {
    $invoice = discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => discountTaxRate('HST-ON')->id]]);
    $key = discountTaxApiKey();
    app()->forgetInstance('current_company');

    $read = $this->getJson("/api/v1/invoices/{$invoice->id}", $key)->assertOk()->json('data');
    expect($read['document_discount_reduces_tax'])->toBeFalse();

    $body = [
        ...collect($read)->only(['contact_id', 'invoice_date', 'due_date', 'document_discount_pct'])->all(),
        'lines' => array_map(fn (array $line): array => collect($line)->only(['description', 'quantity', 'unit_price_cents', 'account_id', 'tax_code_id'])->all(), $read['lines']),
    ];

    // A client that doesn't know the field, then one that sends back what it read.
    foreach ([$body, [...$body, 'document_discount_reduces_tax' => false]] as $sent) {
        expect($this->patchJson("/api/v1/invoices/{$invoice->id}", $sent, $key)->assertOk()->json('data.total_cents'))->toBe(103000);
    }

    $moved = $this->patchJson("/api/v1/invoices/{$invoice->id}", [...$body, 'document_discount_reduces_tax' => true], $key)->assertOk()->json('data');
    expect([$moved['tax_cents'], $moved['total_cents'], $moved['document_discount_reduces_tax']])->toBe([11700, 101700, true]);

    // It never goes back.
    $again = $this->patchJson("/api/v1/invoices/{$invoice->id}", [...$body, 'document_discount_reduces_tax' => false], $key)->assertOk()->json('data');
    expect([$again['total_cents'], $again['document_discount_reduces_tax']])->toBe([101700, true]);
});

it('moves an older invoice to the new tax when the form asks for it', function () {
    $invoice = discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => discountTaxRate('HST-ON')->id]]);

    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])->set('document_discount_reduces_tax', true);
    expect($form->get('totals'))->toMatchArray(['tax' => 11700, 'total' => 101700]);

    $form->set('document_discount_reduces_tax', false);
    expect($form->get('totals'))->toMatchArray(['tax' => 13000, 'total' => 103000]);

    $form->set('document_discount_reduces_tax', true)->call('postInvoice')->assertHasNoErrors();

    expect(discountTaxTotals($invoice))->toBe([100000, 10000, 11700, 101700])
        ->and(collect(discountTaxJournal($invoice))->firstWhere(0, '2200'))->toBe(['2200', 0, 11700]);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->assertDontSee(__('Work out tax after the discount'));
});

it('gives the tax on the discount back with a credit memo where a paid invoice can\'t move', function () {
    $hst = discountTaxRate('HST-ON');
    $invoice = discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $hst->id]]);
    $receipt = app(SaveReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail()->id,
        'amount_cents' => 103000,
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 103000]],
    ]);
    app(ReceiptPoster::class)->post($receipt);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->set('document_discount_reduces_tax', true)
        ->call('postInvoice')
        ->assertHasErrors();
    expect(discountTaxTotals($invoice))->toBe([100000, 10000, 13000, 103000]);

    // As the customers page of the docs says: the discount with the tax, less the discount without it.
    Livewire::test('pages::credit-memos.form', ['company' => $this->company])
        ->set('contact_id', $this->customer->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '100.00')
        ->set('lines.0.tax_code_ids', [$hst->id])
        ->call('addLine')
        ->set('lines.1.account_id', $this->income->id)
        ->set('lines.1.quantity', '-1')
        ->set('lines.1.unit_price', '100.00')
        ->set('lines.1.tax_code_ids', [])
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo = CreditMemo::query()->sole();
    $hstOwed = (int) DB::table('journal_lines')->where('account_id', $hst->agency->payable_account_id)->sum(DB::raw('credit_cents - debit_cents'));

    expect([$memo->subtotal_cents, $memo->tax_cents, $memo->total_cents])->toBe([0, 1300, 1300])
        ->and($hstOwed)->toBe(11700);
});

it('moves an older invoice by itself when its discount changes', function (string $pct, array $totals) {
    $invoice = discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => discountTaxRate('HST-ON')->id]]);

    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])->set('document_discount_pct', $pct);
    expect($form->get('totals'))->toMatchArray(array_combine(['subtotal', 'discount', 'tax', 'total'], $totals));

    $form->call('postInvoice')->assertHasNoErrors();
    expect(discountTaxTotals($invoice))->toBe($totals);
})->with([
    'another percentage' => ['20', [100000, 20000, 10400, 90400]],
    'the same one, written differently' => ['10.00', [100000, 10000, 13000, 103000]],
    'none' => ['', [100000, 0, 13000, 113000]],
]);

it('keeps the calculation of an older invoice whose lines change', function () {
    $hst = discountTaxRate('HST-ON');
    $invoice = discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $hst->id]]);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])
        ->set('lines.0.quantity', '2')
        ->assertSee(__('Work out tax after the discount'))
        ->call('postInvoice')->assertHasNoErrors();

    expect(discountTaxTotals($invoice))->toBe([200000, 20000, 26000, 206000]);
});

it('reports an older invoice in the VAT boxes as it always has', function () {
    discountTaxCompany(Country::UnitedKingdom, 'ENG');
    $vat = discountTaxRate('VAT');
    discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $vat->id]]);

    $boxes = app(VatReturnCalculator::class)->forPeriod($vat->agency, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-06-30'));

    expect([$boxes->box1, $boxes->box6])->toBe([20000, 90000]);
});

// ---- what an assistant reads ----------------------------------------------------

it('gives an assistant the amount the tax was charged on', function () {
    $hst = discountTaxRate('HST-ON');
    $new = discountTaxInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $hst->id]]);
    $old = discountTaxOldInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $hst->id]]);
    bindMcpTenant($this->company);

    $taxes = fn (Invoice $invoice): array => json_decode((string) (new GetInvoiceTool)->handle(new Request(['invoice' => (string) $invoice->id, 'format' => 'json']))->content(), true)['tax'][0];

    expect($taxes($new))->toMatchArray(['base' => '900.00', 'amount' => '117.00'])
        ->and($taxes($old))->toMatchArray(['base' => '1000.00', 'amount' => '130.00']);
});
