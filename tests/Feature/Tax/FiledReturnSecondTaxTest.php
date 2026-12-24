<?php

use App\Actions\Banking\SaveCheque;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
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
use App\Services\Tax\TaxReturnFiler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| A filed return and the second tax on a line
|--------------------------------------------------------------------------
| A line can take two taxes, GST and QST say, each filed with its own agency.
| Filing the QST return has to keep new QST out of its period whichever of the
| two a line has first. Every document that can carry a second tax is here.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->contact = Contact::create(['display_name' => 'Acme', 'is_customer' => true, 'is_vendor' => true]);
    $account = fn (AccountSubtype $subtype): int => (int) Account::query()->where('subtype', $subtype->value)->orderBy('code')->value('id');
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);
    $this->bank = $account(AccountSubtype::Bank);

    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $payable = Account::query()->findOrFail(TaxAgency::query()->findOrFail($this->gst->agency_id)->payable_account_id)->replicate();
    $payable->forceFill(['code' => '2299', 'name' => 'QST Payable', 'balance_cents' => 0])->save();
    $this->qstPayable = (int) $payable->id;
    $agency = TaxAgency::create(['name' => 'Revenu Québec', 'payable_account_id' => $payable->id]);
    $this->qst = TaxCode::create(['code' => 'QST-T', 'name' => 'QST', 'rate_basis_points' => 997.5, 'agency_id' => $agency->id, 'is_recoverable' => true, 'is_active' => true]);

    $this->fileQst = function (): TaxReturn {
        return app(TaxReturnFiler::class)->file(TaxReturn::create([
            'tax_agency_id' => $this->qst->agency_id,
            'tax_return_no' => 'TR-QST',
            'period_start' => '2026-01-01',
            'period_end' => '2026-03-31',
            'status' => TaxReturnStatus::Draft,
        ]));
    };
    $this->qstBalance = fn (): int => (int) DB::table('journal_lines')->where('account_id', $this->qstPayable)->where('is_posted', true)->sum(DB::raw('credit_cents - debit_cents'));
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * Save a document of $kind with one line, and post it or, when it is posted
 * already, post the edit.
 *
 * @param  array<string, int|null>  $taxes
 */
function secondTaxDocument(string $kind, string $date, array $taxes, ?Model $existing = null): Model
{
    $test = test();
    $sale = [['account_id' => $test->income, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 10000, ...$taxes]];
    $purchase = [['account_id' => $test->expense, 'description' => 'Supplies', 'quantity' => '1', 'unit_price_cents' => 10000, ...$taxes]];
    $paid = [['account_id' => $test->expense, 'description' => 'Supplies', 'amount_cents' => 10000, ...$taxes]];
    $contact = ['contact_id' => $test->contact->id];

    [$save, $poster, $data] = match ($kind) {
        'invoice' => [SaveInvoice::class, InvoicePoster::class, [...$contact, 'invoice_date' => $date, 'lines' => $sale]],
        'sales receipt' => [SaveSalesReceipt::class, SalesReceiptPoster::class, [...$contact, 'receipt_date' => $date, 'deposit_to_account_id' => $test->bank, 'lines' => $sale]],
        'credit memo' => [SaveCreditMemo::class, CreditMemoPoster::class, [...$contact, 'credit_memo_date' => $date, 'lines' => $sale]],
        'bill' => [SaveBill::class, BillPoster::class, [...$contact, 'bill_date' => $date, 'lines' => $purchase]],
        'vendor credit' => [SaveVendorCredit::class, VendorCreditPoster::class, [...$contact, 'vendor_credit_date' => $date, 'lines' => $purchase]],
        'cheque' => [SaveCheque::class, ChequePoster::class, ['bank_account_id' => $test->bank, 'cheque_no' => '101', 'cheque_date' => $date, 'payee_contact_id' => $test->contact->id, 'lines' => $paid]],
        'expense' => [SaveExpense::class, ExpensePoster::class, ['payment_account_id' => $test->bank, 'expense_date' => $date, 'payee_contact_id' => $test->contact->id, 'lines' => $paid]],
    };

    return DB::transaction(function () use ($save, $poster, $data, $existing): Model {
        $document = app($save)->handle($data, $existing);
        $existing === null ? app($poster)->post($document) : app($poster)->repost($document);

        return $document->fresh();
    });
}

$documents = ['invoice', 'sales receipt', 'credit memo', 'bill', 'vendor credit', 'cheque', 'expense'];

it('keeps a second tax out of a filed period', function (string $kind) {
    $both = ['tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->qst->id];
    expect(secondTaxDocument($kind, '2026-02-01', $both)->journal_entry_id)->not->toBeNull();
    ($this->fileQst)();
    $filed = ($this->qstBalance)();
    expect(abs($filed))->toBe(998);

    expect(fn () => secondTaxDocument($kind, '2026-02-20', $both))->toThrow(TaxPeriodFiledException::class, 'Revenu Québec')
        // As it always did for the first.
        ->and(fn () => secondTaxDocument($kind, '2026-02-20', ['tax_code_id' => $this->qst->id]))->toThrow(TaxPeriodFiledException::class)
        ->and(($this->qstBalance)())->toBe($filed);

    // The other agency's return isn't filed, and neither is the next quarter.
    expect(secondTaxDocument($kind, '2026-04-01', $both)->journal_entry_id)->not->toBeNull();
})->with($documents);

it('still takes a document without that tax in the period', function (string $kind) {
    ($this->fileQst)();

    expect(secondTaxDocument($kind, '2026-02-20', ['tax_code_id' => $this->gst->id])->journal_entry_id)->not->toBeNull()
        ->and(($this->qstBalance)())->toBe(0);
})->with($documents);

it('refuses to add a second tax to a posted document in a filed period, or to move one into it', function (string $kind) {
    $both = ['tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->qst->id];
    $inside = secondTaxDocument($kind, '2026-02-20', ['tax_code_id' => $this->gst->id]);
    ($this->fileQst)();

    expect(fn () => secondTaxDocument($kind, '2026-02-20', $both, $inside))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => secondTaxDocument($kind, '2026-04-02', $both, $inside->fresh()))->toThrow(TaxPeriodFiledException::class)
        ->and(($this->qstBalance)())->toBe(0);

    // Without that tax it can still be edited.
    expect(secondTaxDocument($kind, '2026-02-21', ['tax_code_id' => $this->gst->id], $inside->fresh())->journal_entry_id)->toBe($inside->journal_entry_id);
})->with(array_values(array_diff($documents, ['expense'])));   // A posted expense can't be edited.

it('refuses an edit that takes a tax off a posted document in a filed period', function (string $kind, string $slot) {
    $both = $slot === 'the only tax'
        ? ['tax_code_id' => $this->qst->id]
        : ['tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->qst->id];
    $without = $slot === 'the only tax' ? [] : ['tax_code_id' => $this->gst->id];

    $document = secondTaxDocument($kind, '2026-02-01', $both);
    ($this->fileQst)();
    $filed = ($this->qstBalance)();
    expect(abs($filed))->toBe(998);

    expect(fn () => secondTaxDocument($kind, '2026-02-01', $without, $document->fresh()))->toThrow(TaxPeriodFiledException::class, 'Revenu Québec')
        // Nor taken off while it moves out of the period.
        ->and(fn () => secondTaxDocument($kind, '2026-04-02', $without, $document->fresh()))->toThrow(TaxPeriodFiledException::class)
        ->and(($this->qstBalance)())->toBe($filed)
        ->and($document->fresh('lines')->lines->first()->only(['tax_code_id', 'secondary_tax_code_id']))->toBe([...['tax_code_id' => null, 'secondary_tax_code_id' => null], ...$both]);
})->with(array_values(array_diff($documents, ['expense'])))->with(['the only tax', 'the second tax']);

it('sees the tax an edit took off from the ledger when the edit was saved earlier', function () {
    $bill = secondTaxDocument('bill', '2026-02-01', ['tax_code_id' => $this->qst->id]);
    ($this->fileQst)();

    // Saved without its tax, and only then posted, from a fresh copy that
    // knows nothing of the edit.
    $bill->lines()->update(['tax_code_id' => null, 'line_tax_cents' => 0]);

    expect(fn () => app(BillPoster::class)->repost($bill->fresh()))->toThrow(TaxPeriodFiledException::class)
        ->and(($this->qstBalance)())->toBe(-998);
});

it('refuses an edit that takes off a code that charges nothing but is on the filed return', function (string $kind) {
    $zeroRated = TaxCode::create(['code' => 'QST-0', 'name' => 'QST zero-rated', 'rate_basis_points' => 0, 'agency_id' => $this->qst->agency_id, 'is_recoverable' => true, 'is_active' => true]);
    $document = secondTaxDocument($kind, '2026-02-01', ['tax_code_id' => $zeroRated->id]);
    ($this->fileQst)();

    expect(fn () => secondTaxDocument($kind, '2026-02-01', [], $document->fresh()))->toThrow(TaxPeriodFiledException::class)
        ->and((int) $document->fresh('lines')->lines->first()->tax_code_id)->toBe($zeroRated->id);
})->with(array_values(array_diff($documents, ['expense'])));

it('leaves an agency that shares the payable account alone when only the other one has filed', function () {
    // Both agencies collect into one account, so a line on it can't say which
    // agency it is for. The document's tax codes can.
    TaxAgency::query()->whereKey($this->gst->agency_id)->update(['payable_account_id' => $this->qstPayable]);
    $bill = secondTaxDocument('bill', '2026-02-01', ['tax_code_id' => $this->gst->id]);
    app(TaxReturnFiler::class)->file(TaxReturn::create([
        'tax_agency_id' => $this->qst->agency_id, 'tax_return_no' => 'TR-QST', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Draft,
    ]));

    expect(secondTaxDocument('invoice', '2026-02-20', ['tax_code_id' => $this->gst->id])->journal_entry_id)->not->toBeNull()
        ->and(fn () => secondTaxDocument('invoice', '2026-02-20', ['tax_code_id' => $this->qst->id]))->toThrow(TaxPeriodFiledException::class)
        // The bill was there when the return was filed, and the return lists it.
        ->and(fn () => secondTaxDocument('bill', '2026-02-02', ['tax_code_id' => $this->gst->id], $bill->fresh()))->toThrow(TaxPeriodFiledException::class);
});

it('has every poster that rewrites a posted document look at the tax it had first', function () {
    // These two move money between a bank and receivables or payables; no line
    // of theirs carries tax.
    $withoutTax = ['BillPaymentPoster', 'ReceiptPoster'];

    $posters = collect(glob(app_path('Services/Posting/*Poster.php')))
        ->filter(fn (string $file): bool => str_contains((string) file_get_contents($file), 'public function repost('));

    expect($posters)->not->toBeEmpty();

    $missing = $posters
        ->reject(fn (string $file): bool => in_array(basename($file, '.php'), $withoutTax, true))
        ->reject(fn (string $file): bool => str_contains((string) file_get_contents($file), '->ensureTaxNotFiled($entry'))
        ->map(fn (string $file): string => basename($file, '.php'))
        ->values()
        ->all();

    expect($missing)->toBe([]);
});
