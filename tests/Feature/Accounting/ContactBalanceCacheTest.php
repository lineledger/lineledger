<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Banking\SaveCheque;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\ContactBalances;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\VendorCreditPoster;

/*
 * contacts.ar_balance_cents and ap_balance_cents are what the customer and
 * vendor lists, the contact list reports and the MCP tools show. They follow
 * the ledger whatever kind of entry moves it, for everyone the entry names now
 * and everyone it named before an edit.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $first = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $this->income = $first(AccountSubtype::Income);
    $this->expense = $first(AccountSubtype::Expense);
    $this->bank = $first(AccountSubtype::Bank);
    $this->ar = $first(AccountSubtype::AccountsReceivable);
    $this->ap = $first(AccountSubtype::AccountsPayable);

    $this->alice = Contact::create(['display_name' => 'Alice Ltd', 'is_customer' => true, 'is_vendor' => true]);
    $this->bob = Contact::create(['display_name' => 'Bob Inc', 'is_customer' => true, 'is_vendor' => true]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** @return array{int, int} what the two contacts' cached balances are, receivable or payable */
function contactBalanceCaches(string $side): array
{
    return [(int) test()->alice->fresh()->{$side.'_balance_cents'}, (int) test()->bob->fresh()->{$side.'_balance_cents'}];
}

/** @param  list<array{Account, Contact, int}>  $legs  control account, contact, signed cents (a debit is positive) */
function contactBalanceEntry(array $legs, ?JournalEntry $entry = null): JournalEntry
{
    $net = array_sum(array_column($legs, 2));
    $line = fn (int $accountId, int $cents, ?int $contactId): array => ['account_id' => $accountId, 'debit_cents' => max($cents, 0), 'credit_cents' => max(-$cents, 0), 'contact_id' => $contactId];

    return app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-03-10', 'memo' => 'Correction',
        'lines' => [...array_map(fn (array $leg): array => $line($leg[0]->id, $leg[2], $leg[1]->id), $legs), $line(test()->expense->id, -$net, null)],
    ], $entry);
}

it('follows a manual entry on Accounts Receivable when it is posted, edited, voided and deleted', function () {
    $entry = contactBalanceEntry([[$this->ar, $this->alice, 10000]]);
    expect(contactBalanceCaches('ar'))->toBe([0, 0]);

    app(JournalPoster::class)->post($entry);
    expect(contactBalanceCaches('ar'))->toBe([10000, 0]);

    contactBalanceEntry([[$this->ar, $this->bob, 4000]], $entry->fresh());
    expect(contactBalanceCaches('ar'))->toBe([0, 4000]);

    app(JournalPoster::class)->void($entry->fresh());
    expect(contactBalanceCaches('ar'))->toBe([0, 0]);

    $other = contactBalanceEntry([[$this->ar, $this->alice, 700]]);
    app(JournalPoster::class)->post($other);
    app(TransactionDeleter::class)->delete($other->fresh());
    expect(contactBalanceCaches('ar'))->toBe([0, 0]);
});

it('follows every customer and vendor one entry names', function () {
    app(JournalPoster::class)->post(contactBalanceEntry([
        [$this->ar, $this->alice, 10000], [$this->ar, $this->bob, 2500], [$this->ap, $this->alice, -3000], [$this->ap, $this->bob, -1000],
    ]));

    expect(contactBalanceCaches('ar'))->toBe([10000, 2500])
        ->and(contactBalanceCaches('ap'))->toBe([3000, 1000]);
});

it('moves the balance when a posted invoice or credit memo changes customer', function () {
    $lines = [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 50000]];
    $invoice = fn (Contact $c): array => ['contact_id' => $c->id, 'invoice_date' => '2026-03-01', 'due_date' => '2026-03-31', 'lines' => $lines];
    $memo = fn (Contact $c): array => ['contact_id' => $c->id, 'credit_memo_date' => '2026-03-01', 'lines' => $lines];

    $saved = app(SaveInvoice::class)->handle($invoice($this->alice));
    app(InvoicePoster::class)->post($saved);
    app(InvoicePoster::class)->repost(app(SaveInvoice::class)->handle($invoice($this->bob), $saved->fresh()));
    expect(contactBalanceCaches('ar'))->toBe([0, 50000]);

    $saved = app(SaveCreditMemo::class)->handle($memo($this->alice));
    app(CreditMemoPoster::class)->post($saved);
    app(CreditMemoPoster::class)->repost(app(SaveCreditMemo::class)->handle($memo($this->bob), $saved->fresh()));
    expect(contactBalanceCaches('ar'))->toBe([0, 0]);
});

it('moves the balance when a posted bill or vendor credit changes vendor', function () {
    $lines = [['account_id' => $this->expense->id, 'quantity' => '1', 'unit_price_cents' => 30000]];
    $bill = fn (Contact $c): array => ['contact_id' => $c->id, 'bill_date' => '2026-03-01', 'lines' => $lines];
    $credit = fn (Contact $c): array => ['contact_id' => $c->id, 'vendor_credit_date' => '2026-03-01', 'lines' => $lines];

    $saved = app(SaveBill::class)->handle($bill($this->alice));
    app(BillPoster::class)->post($saved);
    app(BillPoster::class)->repost(app(SaveBill::class)->handle($bill($this->bob), $saved->fresh()));
    expect(contactBalanceCaches('ap'))->toBe([0, 30000]);

    $saved = app(SaveVendorCredit::class)->handle($credit($this->alice));
    app(VendorCreditPoster::class)->post($saved);
    app(VendorCreditPoster::class)->repost(app(SaveVendorCredit::class)->handle($credit($this->bob), $saved->fresh()));
    expect(contactBalanceCaches('ap'))->toBe([0, 0]);
});

it('follows an expense line coded to Accounts Payable', function () {
    $expense = app(SaveExpense::class)->handle([
        'payment_account_id' => $this->bank->id, 'expense_date' => '2026-03-05',
        'payee_contact_id' => $this->alice->id, 'payee_name' => $this->alice->display_name,
        'lines' => [['account_id' => $this->ap->id, 'description' => 'On account', 'amount_cents' => 10000]],
    ]);

    app(ExpensePoster::class)->post($expense->fresh());
    expect(contactBalanceCaches('ap'))->toBe([-10000, 0]);

    app(ExpensePoster::class)->void($expense->fresh());
    expect(contactBalanceCaches('ap'))->toBe([0, 0]);
});

it('follows a cheque line coded to Accounts Payable when it changes vendor', function () {
    $data = fn (Contact $c): array => [
        'bank_account_id' => $this->bank->id, 'cheque_no' => '501', 'cheque_date' => '2026-03-05',
        'payee_contact_id' => $this->alice->id, 'payee_name' => $this->alice->display_name,
        'lines' => [['account_id' => $this->ap->id, 'contact_id' => $c->id, 'description' => 'On account', 'amount_cents' => 10000]],
    ];
    $cheque = app(SaveCheque::class)->handle($data($this->alice));
    app(ChequePoster::class)->post($cheque->fresh());
    expect(contactBalanceCaches('ap'))->toBe([-10000, 0]);

    app(ChequePoster::class)->repost(app(SaveCheque::class)->handle($data($this->bob), $cheque->fresh()));
    expect(contactBalanceCaches('ap'))->toBe([0, -10000]);
});

it('does not touch the contact\'s version or updated_at', function () {
    $before = $this->alice->fresh();
    $this->travel(1)->hours();

    app(JournalPoster::class)->post(contactBalanceEntry([[$this->ar, $this->alice, 10000]]));

    $after = $this->alice->fresh();
    expect($after->ar_balance_cents)->toBe(10000)
        ->and($after->row_version)->toBe($before->row_version)
        ->and($after->updated_at->eq($before->updated_at))->toBeTrue();
});

it('rebuilds a posted entry\'s lines only through the journal poster', function () {
    // JournalPoster::clearLines() notes who the old lines named. A rewrite that
    // deletes them itself would leave their balances as they were.
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (preg_match('/\$(entry|journalEntry)->lines\(\)->delete\(\)/', (string) file_get_contents($file->getPathname())) === 1) {
            $offenders[] = $file->getFilename();
        }
    }

    expect($offenders)->toBe(['JournalPoster.php']);
});

it('never writes an old balance over one a save has just brought up to date', function () {
    app(JournalPoster::class)->post(contactBalanceEntry([[$this->ar, $this->alice, 10000]]));
    $late = contactBalanceEntry([[$this->ar, $this->alice, 5000]]);

    // Another save posts between the two reads the recompute makes, whichever comes first.
    $posted = false;
    DB::listen(function ($query) use (&$posted, $late): void {
        if ($posted || preg_match('/^select .*(ar_balance_cents.* from .?contacts|from .?journal_lines.* group by .?contact_id)/i', $query->sql) !== 1) {
            return;
        }

        $posted = true;
        app(JournalPoster::class)->post($late->fresh());
    });

    app(ContactBalances::class)->refresh($this->company->id);

    expect($posted)->toBeTrue()
        ->and(contactBalanceCaches('ar'))->toBe([15000, 0]);
});
