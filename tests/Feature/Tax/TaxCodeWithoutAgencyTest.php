<?php

use App\Actions\Banking\SaveCheque;
use App\Actions\MasterData\SaveTaxCode;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\TaxAppliesTo;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\JournalEntry;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoCompanySeeder;
use Database\Seeders\UkDemoCompanySeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * A tax code with no tax agency has no payable account, so the posters left its
 * tax out of the entry and the rounding plug added it to the largest leg: income
 * on a sale, and on a purchase whichever line was largest. Both are refused now,
 * except tax a purchase can't claim back, which is part of that line's cost.
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->income = Account::query()->where('code', '4000')->firstOrFail();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    [$this->supplies, $this->rent] = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->limit(2)->get()->all();
    $this->agency = TaxAgency::query()->where('name', 'Canada Revenue Agency')->firstOrFail();
    $this->customer = Contact::create(['display_name' => 'Walk-in', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Acme Supply', 'is_vendor' => true]);

    // As an older release let one be saved: 3%, and no agency.
    $this->levy = TaxCode::create([
        'code' => 'LEVY', 'name' => 'Local levy (3%)', 'rate_basis_points' => 300, 'agency_id' => null,
        'applies_to' => TaxAppliesTo::Both, 'is_recoverable' => true, 'is_active' => true,
    ]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * A draft sale of 100.00 with the given taxes, or an edit of $document.
 *
 * @param  array<string, mixed>  $line
 */
function agencylessSale(string $kind, array $line = [], ?Model $document = null): Model
{
    $lines = [['account_id' => test()->income->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => test()->levy->id, ...$line]];

    return match ($kind) {
        'invoice' => app(SaveInvoice::class)->handle(['contact_id' => test()->customer->id, 'invoice_date' => '2026-03-10', 'lines' => $lines], $document),
        'sales receipt' => app(SaveSalesReceipt::class)->handle(['contact_id' => test()->customer->id, 'receipt_date' => '2026-03-10', 'deposit_to_account_id' => test()->undeposited->id, 'lines' => $lines], $document),
        'credit memo' => app(SaveCreditMemo::class)->handle(['contact_id' => test()->customer->id, 'credit_memo_date' => '2026-03-10', 'lines' => $lines], $document),
    };
}

function salePosterFor(string $kind): InvoicePoster|SalesReceiptPoster|CreditMemoPoster
{
    return app(match ($kind) {
        'invoice' => InvoicePoster::class,
        'sales receipt' => SalesReceiptPoster::class,
        'credit memo' => CreditMemoPoster::class,
    });
}

/**
 * A sale as it was left by an older release: posted, with its 3.00 of tax in
 * income, on a code that has no agency. Built by pointing a stand-in agency at
 * the income account while it posts.
 */
function saleWithTaxInIncome(string $kind): Model
{
    $standIn = TaxAgency::create(['name' => 'Stand-in', 'payable_account_id' => test()->income->id]);
    test()->levy->update(['agency_id' => $standIn->id]);
    $document = agencylessSale($kind);
    salePosterFor($kind)->post($document);
    test()->levy->update(['agency_id' => null]);

    return $document->fresh();
}

/**
 * @return array{string, string, string} the document's form, the method its Post button calls and its route parameter
 */
function saleFormFor(string $kind): array
{
    return match ($kind) {
        'invoice' => ['pages::invoices.form', 'postInvoice', 'invoice'],
        'sales receipt' => ['pages::sales-receipts.form', 'post', 'receipt'],
        'credit memo' => ['pages::credit-memos.form', 'postCreditMemo', 'credit_memo'],
    };
}

/**
 * Debits less credits per account code on a document's entry.
 *
 * @return array<string, int>
 */
function ledgerOf(Model $document): array
{
    return JournalEntry::query()->findOrFail($document->fresh()->journal_entry_id)
        ->lines()->with('account')->get()
        ->groupBy(fn ($leg): string => $leg->account->code)
        ->map(fn ($legs): int => (int) $legs->sum('debit_cents') - (int) $legs->sum('credit_cents'))
        ->sortKeys()
        ->all();
}

const LEVY_ON_SALE = 'Tax code LEVY has no tax agency, so the tax on this document has nowhere to post. Choose its agency in Settings → Lists → Tax codes, then try again.';

const LEVY_ON_PURCHASE = 'Tax code LEVY is recoverable but has no tax agency, so there is nowhere to post the tax you claim back. In Settings → Lists → Tax codes, choose its agency, or turn off Recoverable if you can\'t claim this tax back, then try again.';

dataset('sales documents', ['invoice', 'sales receipt', 'credit memo']);

dataset('purchases', ['bill', 'expense', 'cheque', 'vendor credit']);

// ---- sales ------------------------------------------------------------------

it('refuses to post a sale whose tax has no agency to go to', function (string $kind) {
    $document = agencylessSale($kind);

    expect(fn () => salePosterFor($kind)->post($document))->toThrow(PostingValidationException::class, LEVY_ON_SALE)
        ->and($document->fresh()->journal_entry_id)->toBeNull()
        ->and($document->fresh()->status->value)->toBe('draft')
        ->and(JournalEntry::query()->count())->toBe(0);

    // The second tax code is held to the same rule.
    $second = agencylessSale($kind, ['tax_code_id' => TaxCode::query()->where('code', 'GST')->value('id'), 'secondary_tax_code_id' => $this->levy->id]);

    expect(fn () => salePosterFor($kind)->post($second))->toThrow(PostingValidationException::class, LEVY_ON_SALE);
})->with('sales documents');

it('still posts a sale on a code that comes to no tax, agency or not', function (string $kind) {
    $this->levy->update(['rate_basis_points' => 0]);

    $document = agencylessSale($kind);
    salePosterFor($kind)->post($document);

    expect(array_map('abs', ledgerOf($document)))->toHaveKey('4000', 10000)
        ->and((int) $document->fresh()->total_cents)->toBe(10000);
})->with('sales documents');

it('moves the tax of a sale already posted to the agency once it has one and is saved again', function (string $kind) {
    $document = saleWithTaxInIncome($kind);
    $sign = $kind === 'credit memo' ? 1 : -1;
    expect(ledgerOf($document)['4000'])->toBe($sign * 10300);

    // Until then a save is refused before anything is written, the lines included.
    expect(fn () => agencylessSale($kind, ['unit_price_cents' => 20000], $document))->toThrow(PostingValidationException::class, LEVY_ON_SALE)
        ->and(fn () => salePosterFor($kind)->repost($document->fresh()))->toThrow(PostingValidationException::class, LEVY_ON_SALE)
        ->and((int) $document->fresh()->total_cents)->toBe(10300)
        ->and((int) $document->fresh()->lines->first()->unit_price_cents)->toBe(10000)
        ->and(ledgerOf($document)['4000'])->toBe($sign * 10300);

    $this->levy->update(['agency_id' => $this->agency->id]);
    salePosterFor($kind)->repost(agencylessSale($kind, document: $document->fresh()));

    $payable = $this->agency->payableAccount->code;
    $collected = app(ReportCalculator::class)->salesTaxForAgency($this->agency, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'))['collected'];

    expect(ledgerOf($document)['4000'])->toBe($sign * 10000)
        ->and(ledgerOf($document)[$payable])->toBe($sign * 300)
        ->and($collected)->toBe(-$sign * 300);
})->with('sales documents');

it('will not move tax into a period whose return is filed', function (string $kind) {
    $document = saleWithTaxInIncome($kind);
    $before = ledgerOf($document);
    $this->levy->update(['agency_id' => $this->agency->id]);
    TaxReturn::create(['tax_agency_id' => $this->agency->id, 'tax_return_no' => 'TR-1', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Filed]);

    expect(fn () => salePosterFor($kind)->repost($document->fresh()))->toThrow(TaxPeriodFiledException::class);

    [$page, $method, $param] = saleFormFor($kind);
    Livewire::test($page, ['company' => $this->company, $param => $document->fresh()])
        ->call($method)
        ->assertHasErrors('lines')
        ->assertSee('covering 2026-01-01 to 2026-03-31 has been filed');

    expect(ledgerOf($document->fresh()))->toBe($before)
        ->and((int) $document->fresh()->total_cents)->toBe(10300);
})->with('sales documents');

it('refuses to refund a sale whose tax has no agency, and voids one as it was posted', function () {
    $sale = saleWithTaxInIncome('sales receipt');

    expect(fn () => app(RefundSalesReceipt::class)->handle($sale, ['paid_from_account_id' => $this->undeposited->id, 'refund_date' => '2026-03-12']))
        ->toThrow(PostingValidationException::class, LEVY_ON_SALE)
        ->and(CreditMemo::query()->count())->toBe(0);

    app(SalesReceiptPoster::class)->void($sale->fresh());

    expect((int) $this->income->fresh()->balance_cents)->toBe(0);
});

it('says so on the form, and leaves a posted document as it was', function (string $kind) {
    [$page, $method, $param] = saleFormFor($kind);

    $draft = agencylessSale($kind);
    Livewire::test($page, ['company' => $this->company, $param => $draft])
        ->call($method)
        ->assertHasErrors('lines')
        ->assertSee('Tax code LEVY has no tax agency');

    $posted = saleWithTaxInIncome($kind);
    Livewire::test($page, ['company' => $this->company, $param => $posted])
        ->set('lines.0.unit_price', '200.00')
        ->call($method)
        ->assertHasErrors('lines')
        ->assertSee('Tax code LEVY has no tax agency');

    expect((int) $posted->fresh()->total_cents)->toBe(10300);
})->with('sales documents');

// ---- purchases --------------------------------------------------------------

/**
 * 100.00 of supplies with the levy, and 500.00 of rent with no tax. The rent is
 * the largest leg, so a tax left out of the entry would land on it.
 */
function agencylessPurchase(string $kind): Model
{
    $lines = [
        ['account_id' => test()->supplies->id, 'description' => 'Supplies', 'quantity' => '1', 'unit_price_cents' => 10000, 'amount_cents' => 10000, 'tax_code_id' => test()->levy->id],
        ['account_id' => test()->rent->id, 'description' => 'Rent', 'quantity' => '1', 'unit_price_cents' => 50000, 'amount_cents' => 50000],
    ];

    return match ($kind) {
        'bill' => app(SaveBill::class)->handle(['contact_id' => test()->vendor->id, 'bill_date' => '2026-03-10', 'lines' => $lines]),
        'expense' => app(SaveExpense::class)->handle(['payment_account_id' => test()->bank->id, 'expense_date' => '2026-03-10', 'payee_contact_id' => test()->vendor->id, 'lines' => $lines]),
        'cheque' => app(SaveCheque::class)->handle(['bank_account_id' => test()->bank->id, 'cheque_no' => '1001', 'cheque_date' => '2026-03-10', 'payee_contact_id' => test()->vendor->id, 'lines' => $lines]),
        'vendor credit' => app(SaveVendorCredit::class)->handle(['contact_id' => test()->vendor->id, 'vendor_credit_date' => '2026-03-10', 'lines' => $lines]),
    };
}

function purchasePosterFor(string $kind): BillPoster|ExpensePoster|ChequePoster|VendorCreditPoster
{
    return app(match ($kind) {
        'bill' => BillPoster::class,
        'expense' => ExpensePoster::class,
        'cheque' => ChequePoster::class,
        'vendor credit' => VendorCreditPoster::class,
    });
}

it('adds tax that can\'t be claimed back to the cost of its own line, agency or not', function (string $kind) {
    $this->levy->update(['is_recoverable' => false]);

    $document = agencylessPurchase($kind);
    purchasePosterFor($kind)->post($document);
    $sign = $kind === 'vendor credit' ? -1 : 1;

    expect(ledgerOf($document)[$this->supplies->code])->toBe($sign * 10300)
        ->and(ledgerOf($document)[$this->rent->code])->toBe($sign * 50000);
})->with('purchases');

it('refuses a purchase whose recoverable tax has no agency to claim it from', function (string $kind) {
    $document = agencylessPurchase($kind);

    expect(fn () => purchasePosterFor($kind)->post($document))->toThrow(PostingValidationException::class, LEVY_ON_PURCHASE)
        ->and($document->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()->count())->toBe(0);

    // With an agency it is claimed from that agency, and neither expense moves.
    $this->levy->update(['agency_id' => $this->agency->id]);
    purchasePosterFor($kind)->post($document->fresh());
    $sign = $kind === 'vendor credit' ? -1 : 1;

    expect(ledgerOf($document)[$this->supplies->code])->toBe($sign * 10000)
        ->and(ledgerOf($document)[$this->rent->code])->toBe($sign * 50000)
        ->and(ledgerOf($document)[$this->agency->payableAccount->code])->toBe($sign * 300);
})->with('purchases');

it('refuses an edit of a posted bill or vendor credit before anything is written', function (string $kind) {
    $this->levy->update(['agency_id' => $this->agency->id]);
    $document = agencylessPurchase($kind);
    purchasePosterFor($kind)->post($document);
    $this->levy->update(['agency_id' => null]);

    $edit = ['contact_id' => $this->vendor->id, 'lines' => [['account_id' => $this->supplies->id, 'quantity' => '1', 'unit_price_cents' => 99900, 'tax_code_id' => $this->levy->id]]];

    expect(fn () => $kind === 'bill'
        ? app(SaveBill::class)->handle([...$edit, 'bill_date' => '2026-03-10'], $document->fresh())
        : app(SaveVendorCredit::class)->handle([...$edit, 'vendor_credit_date' => '2026-03-10'], $document->fresh()))
        ->toThrow(PostingValidationException::class, LEVY_ON_PURCHASE)
        ->and((int) $document->fresh()->total_cents)->toBe(60300)
        ->and($document->fresh()->lines)->toHaveCount(2);
})->with(['bill', 'vendor credit']);

// ---- the tax code itself ----------------------------------------------------

it('asks for an agency when a code charges tax that has to post to one', function (array $code, ?string $error) {
    $save = fn () => app(SaveTaxCode::class)->handle([
        'code' => 'NEW', 'name' => 'New', 'rate_basis_points' => 700, 'applies_to' => 'both', 'is_recoverable' => false, ...$code,
    ]);

    if ($error === null) {
        expect($save()->exists)->toBeTrue();

        return;
    }

    expect($save)->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('agency_id')->and($e->errors()['agency_id'][0])->toStartWith($error))
        ->and(TaxCode::query()->where('code', 'NEW')->exists())->toBeFalse();
})->with([
    'sales and purchases' => [[], 'This code charges tax on sales, so it needs a tax agency'],
    'sales only' => [['applies_to' => 'sale_only'], 'This code charges tax on sales, so it needs a tax agency'],
    'recoverable on purchases' => [['applies_to' => 'purchase_only', 'is_recoverable' => true], 'Tax on this code is recoverable, so it needs a tax agency'],
    'not recoverable on purchases' => [['applies_to' => 'purchase_only'], null],
    'a rate of zero' => [['rate_basis_points' => 0], null],
    'inactive' => [['is_active' => false], null],
]);

it('lets an older code without an agency be given one or deactivated, and nothing else', function () {
    $form = fn () => Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])->call('openEdit', $this->levy->id);

    $form()->set('f_name', 'Renamed')->call('save')->assertHasErrors('f_agency_id');
    expect($this->levy->fresh()->name)->toBe('Local levy (3%)');

    $form()->set('f_is_active', false)->call('save')->assertHasNoErrors();
    expect($this->levy->fresh()->is_active)->toBeFalse();

    $form()->set('f_is_active', true)->call('save')->assertHasErrors('f_agency_id');
    expect($this->levy->fresh()->is_active)->toBeFalse();

    $form()->set('f_is_active', true)->set('f_agency_id', $this->agency->id)->call('save')->assertHasNoErrors();
    expect($this->levy->fresh())->agency_id->toBe($this->agency->id)->is_active->toBeTrue();
});

it('marks the codes that need an agency on the Tax codes page', function () {
    $page = fn () => Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company]);

    expect(substr_count($page()->html(), 'data-test="tax-code-needs-agency"'))->toBe(1);

    // An inactive one may still have posted documents to correct.
    $this->levy->update(['is_active' => false]);
    expect(substr_count($page()->html(), 'data-test="tax-code-needs-agency"'))->toBe(1);

    $this->levy->update(['agency_id' => $this->agency->id]);
    expect($page()->html())->not->toContain('data-test="tax-code-needs-agency"');
});

it('seeds the demo organizations with no code that lacks its agency', function () {
    app()->forgetInstance('current_company');
    $this->levy->delete();

    $this->seed(DemoCompanySeeder::class);
    $this->seed(UkDemoCompanySeeder::class);
    app()->forgetInstance('current_company');

    $codes = TaxCode::withoutGlobalScopes()->get();

    expect($codes->pluck('company_id')->unique()->count())->toBeGreaterThanOrEqual(5)
        ->and($codes->filter(fn (TaxCode $code): bool => $code->lacksAgency())->pluck('code')->all())->toBe([]);
});

it('seeds no organization with a code that lacks its agency', function (Country $country, ?string $region) {
    $company = Company::factory()->forCountry($country, $region)->create();

    $lacking = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->get()
        ->filter(fn (TaxCode $code): bool => $code->lacksAgency());

    expect($lacking->pluck('code')->all())->toBe([]);
})->with(function () {
    foreach (Country::cases() as $country) {
        yield $country->value => [$country, null];
    }

    foreach (['ON', 'BC', 'SK', 'MB', 'QC'] as $province) {
        yield "Canada, {$province}" => [Country::Canada, $province];
    }
});
