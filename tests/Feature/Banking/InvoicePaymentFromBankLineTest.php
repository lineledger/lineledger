<?php

use App\Actions\Banking\RecordStatementLine;
use App\Actions\Banking\ResolvePossibleMatch;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\BankStatementImportStatus;
use App\Enums\InvoiceStatus;
use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Services\Banking\Import\LateMatchFinder;
use App\Services\Banking\Import\StatementImportCommitter;
use App\Services\Banking\Import\StatementImportUndoer;
use App\Services\Banking\Import\StatementMatcher;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use Livewire\Livewire;

/*
 * Money in on a bank statement can pay a customer's open invoices, at import
 * and in For Review, and a payment recorded after the import is found there
 * instead of being counted twice (discussion #276).
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);

    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->bank = $account(AccountSubtype::Bank);
    $this->card = $account(AccountSubtype::CreditCard);
    $this->income = $account(AccountSubtype::Income);
    $this->customer = Contact::factory()->create(['display_name' => 'Acme Ltd', 'is_customer' => true]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function bankLineInvoice(int $cents, ?Contact $customer = null, string $due = '2026-01-20'): Invoice
{
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => ($customer ?? test()->customer)->id, 'invoice_date' => '2026-01-02', 'due_date' => $due,
        'lines' => [['account_id' => test()->income->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => $cents]],
    ]);
    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

function bankLineDeposit(int $cents, ?Contact $customer = null, ?Account $account = null, string $date = '2026-02-10'): BankStatementLine
{
    $account ??= test()->bank;
    $import = BankStatementImport::factory()->create(['account_id' => $account->id, 'status' => BankStatementImportStatus::Ready->value]);

    return BankStatementLine::factory()->create([
        'bank_statement_import_id' => $import->id, 'account_id' => $account->id, 'txn_date' => $date, 'amount_cents' => $cents,
        'description' => 'E-TRANSFER '.$cents, 'match_status' => StatementLineMatchStatus::Unmatched->value, 'suggested_contact_id' => $customer?->id,
    ]);
}

function matchBankLine(BankStatementLine $line): BankStatementLine
{
    app(StatementMatcher::class)->match($line->import()->firstOrFail());

    return $line->fresh();
}

function commitBankLine(BankStatementLine $line): BankStatementLine
{
    app(StatementImportCommitter::class)->commit($line->import()->firstOrFail(), null, true);

    return $line->fresh();
}

function receiveIntoBank(Invoice $invoice, string $date = '2026-02-10'): CustomerReceipt
{
    $receipt = app(SaveReceipt::class)->handle([
        'contact_id' => $invoice->contact_id, 'receipt_date' => $date, 'deposit_to_account_id' => test()->bank->id, 'amount_cents' => $invoice->total_cents,
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => $invoice->total_cents]],
    ]);
    app(ReceiptPoster::class)->post($receipt);

    return $receipt->fresh();
}

it('suggests the only open invoice for the amount and names the customer', function () {
    $invoice = bankLineInvoice(50000);
    bankLineInvoice(70000);

    $line = matchBankLine(bankLineDeposit(50000));

    expect($line->suggestedInvoiceAllocations())->toBe([['invoice_id' => $invoice->id, 'amount_cents' => 50000]])
        ->and((int) $line->suggested_contact_id)->toBe($this->customer->id)
        ->and($line->match_reason)->toContain($invoice->invoice_no)
        ->and($line->hasUnconfirmedSuggestion())->toBeTrue()
        ->and(CustomerReceipt::count())->toBe(0);
});

it('suggests nothing when two customers owe the amount, or the money went into a card', function () {
    bankLineInvoice(50000);
    expect(matchBankLine(bankLineDeposit(50000, account: $this->card))->suggestedInvoiceAllocations())->toBe([]);

    bankLineInvoice(50000, Contact::factory()->create(['is_customer' => true]));
    expect(matchBankLine(bankLineDeposit(50000))->suggestedInvoiceAllocations())->toBe([]);
});

it('suggests the set of a known customer’s invoices that adds up', function () {
    $a = bankLineInvoice(30000);
    $b = bankLineInvoice(20000);

    $line = matchBankLine(bankLineDeposit(50000, $this->customer));

    expect(array_column($line->suggestedInvoiceAllocations(), 'invoice_id'))->toBe([$a->id, $b->id]);
});

it('records the payment when the import is finished and ticks it on the reconciliation', function () {
    $invoice = bankLineInvoice(50000);
    $line = matchBankLine(bankLineDeposit(50000));
    $line->forceFill(['match_status' => StatementLineMatchStatus::Created->value])->save();

    $rec = app(StatementImportCommitter::class)->commit($line->import()->firstOrFail());
    $receipt = CustomerReceipt::query()->sole();
    $line->refresh();

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and((int) $receipt->deposit_to_account_id)->toBe($this->bank->id)
        ->and($receipt->receipt_date->toDateString())->toBe('2026-02-10')
        ->and((int) $line->created_journal_entry_id)->toBe((int) $receipt->journal_entry_id)
        ->and($rec->markedLineIds())->toBe([(int) $line->matched_journal_line_id]);
});

it('accepts a suggested invoice in For Review without a category', function () {
    $invoice = bankLineInvoice(50000);
    $line = commitBankLine(matchBankLine(bankLineDeposit(50000)));

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->assertSet("lineInvoice.{$line->id}", 'allocations')
        ->assertSee('Apply to invoice '.$invoice->invoice_no)
        ->call('accept', $line->id)
        ->assertDontSeeHtml('data-test="review-row"');

    expect($invoice->fresh()->balanceCents())->toBe(0)
        ->and(CustomerReceipt::count())->toBe(1);
});

it('offers the invoice once a customer is picked, and can be told not to apply it', function () {
    $invoice = bankLineInvoice(50000);
    $line = commitBankLine(bankLineDeposit(50000));

    $page = Livewire::test('pages::banking.review', ['company' => $this->company])
        ->call('selectLineContact', $line->id, $this->customer->id)
        ->assertSet("lineInvoice.{$line->id}", 'allocations');

    $page->set("lineInvoice.{$line->id}", '');
    expect($line->fresh()->suggestedInvoiceAllocations())->toBe([]);

    $page->set("lineInvoice.{$line->id}", (string) $invoice->id)->assertSet("lineInvoice.{$line->id}", 'allocations');
    expect($line->fresh()->suggestedInvoiceAllocations())->toBe([['invoice_id' => $invoice->id, 'amount_cents' => 50000]]);

    $page->call('clearLineContact', $line->id);
    expect($line->fresh()->suggestedInvoiceAllocations())->toBe([]);
});

it('applies one payment in part and keeps the rest as credit', function () {
    $a = bankLineInvoice(30000);
    $b = bankLineInvoice(40000, due: '2026-01-25');
    $line = commitBankLine(bankLineDeposit(50000, $this->customer));

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->call('openApplyInvoices', $line->id)
        ->assertSet('applyInvoicesRows.0.apply', '300.00')
        ->assertSet('applyInvoicesRows.1.apply', '200.00')
        ->set('applyInvoicesRows.1.apply', '150.00')
        ->call('saveApplyInvoices')
        ->assertHasNoErrors()
        ->call('accept', $line->id);

    $receipt = CustomerReceipt::query()->sole();

    expect($a->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($b->fresh()->balanceCents())->toBe(25000)
        ->and((int) $receipt->amount_cents)->toBe(50000)
        ->and($receipt->appliedCents())->toBe(45000);
});

it('refuses amounts over the transaction or an invoice’s balance', function () {
    bankLineInvoice(30000);
    bankLineInvoice(40000);
    $line = commitBankLine(bankLineDeposit(50000, $this->customer));

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->call('openApplyInvoices', $line->id)
        ->set('applyInvoicesRows.1.apply', '400.00')
        ->call('saveApplyInvoices')
        ->assertHasErrors('applyInvoicesRows')
        // The balance the browser sends back is not believed.
        ->set('applyInvoicesRows.0.balance', 9999999)
        ->set('applyInvoicesRows.0.apply', '450.00')
        ->set('applyInvoicesRows.1.apply', '')
        ->call('saveApplyInvoices')
        ->assertHasErrors('applyInvoicesRows');

    expect($line->fresh()->suggestedInvoiceAllocations())->toBe([]);
});

it('refuses an invoice that is another customer’s, paid since, or for money going out', function () {
    $invoice = bankLineInvoice(50000);
    $other = Contact::factory()->create(['is_customer' => true]);
    $record = fn (BankStatementLine $line, int $contactId) => fn () => app(RecordStatementLine::class)->handle(
        $line, null, $contactId, invoiceAllocations: [['invoice_id' => $invoice->id, 'amount_cents' => 50000]],
    );

    expect($record(bankLineDeposit(50000), $other->id))->toThrow(PostingValidationException::class)
        ->and($record(bankLineDeposit(-50000), $this->customer->id))->toThrow(PostingValidationException::class)
        ->and($record(bankLineDeposit(40000), $this->customer->id))->toThrow(PostingValidationException::class)
        ->and($record(bankLineDeposit(50000, account: $this->card), $this->customer->id))->toThrow(PostingValidationException::class);

    receiveIntoBank($invoice);

    expect($record(bankLineDeposit(50000), $this->customer->id))->toThrow(PostingValidationException::class)
        ->and(CustomerReceipt::count())->toBe(1);
});

it('finds a payment recorded after the import and offers it as a possible match', function () {
    $invoice = bankLineInvoice(50000);
    $line = commitBankLine(bankLineDeposit(50000));
    $receipt = receiveIntoBank($invoice, '2026-02-08');

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->assertSeeHtml('data-state="possible-match"')
        ->call('confirmMatch', $line->id);

    expect($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Matched)
        ->and((int) $line->fresh()->matchedJournalLine->journal_entry_id)->toBe((int) $receipt->journal_entry_id);
});

it('does not offer a rejected entry again, one already taken, or one too far off', function () {
    $first = commitBankLine(bankLineDeposit(50000));
    $second = commitBankLine(bankLineDeposit(50000, date: '2026-02-11'));
    receiveIntoBank(bankLineInvoice(50000));
    $finder = app(LateMatchFinder::class);

    expect($finder->run())->toBe(1)
        ->and($first->fresh()->isPossibleMatch())->toBeTrue()
        ->and($second->fresh()->isPossibleMatch())->toBeFalse();

    app(ResolvePossibleMatch::class)->reject($first->fresh());

    expect($finder->run())->toBe(1)
        ->and($first->fresh()->isPossibleMatch())->toBeFalse()
        ->and($second->fresh()->isPossibleMatch())->toBeTrue();

    $far = commitBankLine(bankLineDeposit(60000));
    receiveIntoBank(bankLineInvoice(60000), '2026-03-10');

    expect($finder->run())->toBe(0)->and($far->fresh()->isPossibleMatch())->toBeFalse();
});

it('undoing the import deletes the payment and reopens the invoice', function () {
    $invoice = bankLineInvoice(50000);
    $line = matchBankLine(bankLineDeposit(50000));
    $line->forceFill(['match_status' => StatementLineMatchStatus::Created->value])->save();
    $import = $line->import()->firstOrFail();
    app(StatementImportCommitter::class)->commit($import);

    expect(app(StatementImportUndoer::class)->undo($import->fresh(), $this->owner))->toBe(1)
        ->and(CustomerReceipt::count())->toBe(0)
        ->and($invoice->fresh()->balanceCents())->toBe(50000);
});

it('drops the offer when the invoice is deleted', function () {
    $invoice = bankLineInvoice(50000);
    $line = matchBankLine(bankLineDeposit(50000));

    app(TransactionDeleter::class)->delete($invoice, null, $this->owner);

    expect($line->fresh()->suggested_invoice_allocations)->toBeNull();
});

it('lets the import wizard choose and confirm an invoice', function () {
    $invoice = bankLineInvoice(50000);
    $line = bankLineDeposit(50000);
    $line->import()->firstOrFail()->forceFill(['created_by_user_id' => $this->owner->id])->save();

    Livewire::test('pages::banking.import', ['company' => $this->company])
        ->set('importId', $line->bank_statement_import_id)
        ->call('selectLineContact', $line->id, $this->customer->id)
        ->assertSee('Apply to invoice '.$invoice->invoice_no)
        ->call('confirmSuggestion', $line->id)
        ->call('commitImport');

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid);
});
