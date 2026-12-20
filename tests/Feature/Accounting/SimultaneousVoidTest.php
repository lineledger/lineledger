<?php

use App\Actions\Accounting\SaveAccount;
use App\Enums\AccountSubtype;
use App\Enums\BillType;
use App\Enums\StockAdjustmentReason;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\Transfer;
use App\Models\VendorCredit;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\Posting\TransferPoster;
use App\Services\Posting\VendorCreditPoster;
use App\Support\Api\ProblemType;
use Livewire\Livewire;

/*
| Two people void one document at the same moment: each has loaded it as posted,
| and neither sees the other's void until it commits. True parallel connections
| can't be had in-process on SQLite, so the second person is a copy loaded, with
| its entry, before the first one voids. What refuses them is the entry's row,
| locked and read as it is now in JournalPoster::void(). A sales receipt, whose own
| row is locked first (ReceiptRowLocks), is refused there already.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);
    $this->undeposited = $account(AccountSubtype::UndepositedFunds);
    $this->bank = $account(AccountSubtype::Bank);
    $this->contact = Contact::create(['display_name' => 'Acme Co', 'is_customer' => true, 'is_vendor' => true]);

    $this->line = fn (Account $account): array => [
        'account_id' => $account->id, 'description' => 'Service', 'quantity' => '1', 'unit_price_cents' => 10_000,
        'line_subtotal_cents' => 10_000, 'line_tax_cents' => 0, 'line_total_cents' => 10_000, 'line_order' => 0,
    ];
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('reverses a document once when two people void it at the same moment', function (string $model, string $poster, Closure $make) {
    $document = $make->call($this);
    app($poster)->post($document);

    $first = $model::query()->with('journalEntry.lines')->findOrFail($document->id);
    $second = $model::query()->with('journalEntry.lines')->findOrFail($document->id);

    app($poster)->void($first);

    // A reversal's number holds the time to the second, so within the same
    // second the number alone would stop the other void.
    $this->travel(2)->seconds();

    expect(fn () => app($poster)->void($second))->toThrow(RuntimeException::class, 'already')
        ->and(JournalEntry::query()->where('reverses_entry_id', $document->journal_entry_id)->count())->toBe(1)
        ->and($this->income->fresh()->balance_cents)->toBe(0)
        ->and($this->expense->fresh()->balance_cents)->toBe(0);
})->with([
    'invoice' => [Invoice::class, InvoicePoster::class, function (): Invoice {
        $invoice = Invoice::create(['contact_id' => $this->contact->id, 'invoice_no' => 'INV-1', 'invoice_date' => now()->toDateString(), 'due_date' => now()->toDateString()]);
        $invoice->lines()->create(($this->line)($this->income));

        return $invoice;
    }],
    'bill' => [Bill::class, BillPoster::class, function (): Bill {
        $bill = Bill::create(['contact_id' => $this->contact->id, 'bill_no' => 'BILL-1', 'bill_type' => BillType::Vendor, 'bill_date' => now()->toDateString(), 'due_date' => now()->toDateString()]);
        $bill->lines()->create(($this->line)($this->expense));

        return $bill;
    }],
    'sales receipt' => [SalesReceipt::class, SalesReceiptPoster::class, function (): SalesReceipt {
        $receipt = SalesReceipt::create(['contact_id' => $this->contact->id, 'sales_receipt_no' => 'SR-1', 'receipt_date' => now()->toDateString(), 'deposit_to_account_id' => $this->undeposited->id]);
        $receipt->lines()->create(($this->line)($this->income));

        return $receipt;
    }],
    'credit memo' => [CreditMemo::class, CreditMemoPoster::class, function (): CreditMemo {
        $memo = CreditMemo::create(['contact_id' => $this->contact->id, 'credit_memo_no' => 'CM-1', 'credit_memo_date' => now()->toDateString()]);
        $memo->lines()->create(($this->line)($this->income));

        return $memo;
    }],
    'vendor credit' => [VendorCredit::class, VendorCreditPoster::class, function (): VendorCredit {
        $credit = VendorCredit::create(['contact_id' => $this->contact->id, 'vendor_credit_no' => 'VC-1', 'vendor_credit_date' => now()->toDateString()]);
        $credit->lines()->create(($this->line)($this->expense));

        return $credit;
    }],
    'customer payment' => [CustomerReceipt::class, ReceiptPoster::class, fn (): CustomerReceipt => CustomerReceipt::create([
        'contact_id' => $this->contact->id, 'receipt_no' => 'REC-1', 'receipt_date' => now()->toDateString(), 'deposit_to_account_id' => $this->undeposited->id, 'amount_cents' => 10_000,
    ])],
    'bill payment' => [BillPayment::class, BillPaymentPoster::class, fn (): BillPayment => BillPayment::create([
        'contact_id' => $this->contact->id, 'payment_type' => BillType::Vendor, 'payment_no' => 'PAY-1', 'payment_date' => now()->toDateString(), 'paid_from_account_id' => $this->bank->id, 'amount_cents' => 10_000,
    ])],
    'cheque' => [Cheque::class, ChequePoster::class, function (): Cheque {
        $cheque = Cheque::create(['bank_account_id' => $this->bank->id, 'cheque_no' => '2001', 'cheque_date' => now()->toDateString(), 'payee_name' => 'Hydro']);
        $cheque->lines()->create(['account_id' => $this->expense->id, 'description' => 'Hydro', 'amount_cents' => 10_000, 'line_order' => 0]);

        return $cheque;
    }],
    'expense' => [Expense::class, ExpensePoster::class, function (): Expense {
        $expense = Expense::create(['payment_account_id' => $this->bank->id, 'expense_date' => now()->toDateString(), 'payee_name' => 'Staples']);
        $expense->lines()->create(['account_id' => $this->expense->id, 'description' => 'Chairs', 'amount_cents' => 10_000, 'line_order' => 0]);

        return $expense;
    }],
    'deposit' => [Deposit::class, DepositPoster::class, function (): Deposit {
        $deposit = Deposit::create(['bank_account_id' => $this->bank->id, 'deposit_no' => 'DEP-1', 'deposit_date' => now()->toDateString()]);
        $deposit->lines()->create(['account_id' => $this->income->id, 'description' => 'Interac', 'amount_cents' => 10_000, 'line_order' => 0]);

        return $deposit;
    }],
    'transfer' => [Transfer::class, TransferPoster::class, fn (): Transfer => Transfer::create([
        'from_account_id' => $this->bank->id, 'to_account_id' => app(SaveAccount::class)->handle(['code' => '1011', 'name' => 'Savings', 'subtype' => AccountSubtype::Bank->value])->id,
        'transfer_no' => 'XFR-1', 'transfer_date' => now()->toDateString(), 'from_amount_cents' => 10_000, 'to_amount_cents' => 10_000,
    ])],
    'stock adjustment' => [StockAdjustment::class, StockAdjustmentPoster::class, function (): StockAdjustment {
        $adjustment = StockAdjustment::create(['adjustment_no' => 'ADJ-1', 'adjustment_date' => now()->toDateString(), 'reason' => StockAdjustmentReason::OpeningBalance]);
        $adjustment->lines()->create(['item_id' => Item::factory()->tracked()->create([
            'income_account_id' => $this->income->id,
            'inventory_asset_account_id' => Account::query()->where('subtype', AccountSubtype::Inventory->value)->firstOrFail()->id,
            'cogs_account_id' => Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail()->id,
        ])->id, 'qty_change' => '10', 'unit_cost_cents' => 1_000, 'line_order' => 0]);

        return $adjustment;
    }],
]);

it('reverses a journal entry once, and tells the second person on the page', function () {
    $owner = actAsCompanyOwner($this->company);
    $entry = JournalEntry::create(['entry_no' => 'JE-1', 'entry_date' => now()->toDateString(), 'memo' => 'Rent']);
    $entry->lines()->create(['account_id' => $this->expense->id, 'debit_cents' => 5_000, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 5_000, 'line_order' => 1]);
    app(JournalPoster::class)->post($entry);

    $page = Livewire::actingAs($owner)->test('pages::journal.show', ['company' => $this->company, 'entry' => $entry->fresh()]);
    $stale = JournalEntry::query()->with('lines')->findOrFail($entry->id);

    app(JournalPoster::class)->void($entry->fresh());
    $this->travel(2)->seconds();

    expect(fn () => app(JournalPoster::class)->void($stale))->toThrow(PostingValidationException::class);
    $page->call('void')->assertOk()->assertNoRedirect()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This has already been voided.');

    expect(JournalEntry::query()->where('reverses_entry_id', $entry->id)->count())->toBe(1)
        ->and($this->expense->fresh()->balance_cents)->toBe(0);
});

it('answers an API client that lost the race as if the document had been voided before it asked', function () {
    $exception = PostingValidationException::alreadyVoided('This has already been voided.');

    expect($exception->problemType())->toBe(ProblemType::AlreadyVoided)
        ->and($exception->problemType()->status())->toBe(409);
});
