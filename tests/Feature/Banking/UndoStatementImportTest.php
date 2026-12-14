<?php

use App\Actions\Purchasing\SaveBill;
use App\Enums\AccountSubtype;
use App\Enums\BankStatementFormat;
use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DeletedTransaction;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Services\Banking\Import\StatementImportCommitter;
use App\Services\Banking\Import\StatementImportProcessor;
use App\Services\Banking\Import\StatementImportUndoer;
use App\Services\Posting\BillPoster;
use App\Services\Posting\JournalPoster;
use App\Services\Reconciliation\BankReconciliationService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->revenue = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('code', '6010')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** A parsed, matched import of $csv on $account, ready to review. */
function undoTestImport(Account $account, string $csv): BankStatementImport
{
    $import = BankStatementImport::create([
        'account_id' => $account->id,
        'source_format' => BankStatementFormat::Csv->value,
        'original_filename' => 'statement.csv',
        'status' => BankStatementImportStatus::Uploaded->value,
    ]);

    $path = 'attachments/'.$account->company_id.'/bank_statement_imports/'.$import->id.'/'.Str::ulid().'.csv';
    Storage::disk('local')->put($path, $csv);

    $attachment = Attachment::create([
        'attachable_type' => $import->getMorphClass(), 'attachable_id' => $import->id, 'disk' => 'local',
        'path' => $path, 'original_filename' => 'statement.csv', 'mime_type' => 'text/csv', 'size_bytes' => strlen($csv),
    ]);
    $import->update(['attachment_id' => $attachment->id]);

    app(StatementImportProcessor::class)->process($import->fresh());

    return $import->fresh();
}

/** Positive cents = a deposit to the bank. */
function undoTestPostedDeposit(Account $bank, Account $income, int $cents, string $date): JournalEntry
{
    $entry = JournalEntry::create(['entry_no' => 'JE-'.random_int(100000, 999999), 'entry_date' => $date, 'memo' => 'existing']);
    $entry->lines()->create(['account_id' => $bank->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1]);
    app(JournalPoster::class)->post($entry->fresh('lines'));

    return $entry->fresh('lines');
}

it('deletes every transaction an import added, unticks its matches and removes the import', function () {
    $deposit = undoTestPostedDeposit($this->bank, $this->revenue, 200000, '2026-01-05');
    $vendor = Contact::factory()->vendor()->create();
    $bill = app(SaveBill::class)->handle([
        'contact_id' => $vendor->id, 'bill_no' => 'BILL-77', 'bill_date' => '2026-01-02', 'due_date' => '2026-01-20',
        'lines' => [['account_id' => $this->expense->id, 'quantity' => '1', 'unit_price_cents' => 25000]],
    ]);
    app(BillPoster::class)->post($bill);

    $import = undoTestImport($this->bank, "Date,Description,Amount\n2026-01-05,PAYROLL,2000.00\n2026-01-08,BANK FEE,-5.00\n2026-01-10,SUPPLIES,-120.00\n2026-01-12,BILL PAYMENT,-250.00\n");
    $lines = $import->lines()->orderBy('txn_date')->get();
    expect($lines[0]->match_status)->toBe(StatementLineMatchStatus::Matched);
    $lines[1]->forceFill(['suggested_account_id' => $this->expense->id, 'match_status' => StatementLineMatchStatus::Created->value])->save();
    $lines[2]->forceFill(['suggested_account_id' => $this->expense->id, 'suggested_contact_id' => $vendor->id, 'match_status' => StatementLineMatchStatus::Created->value])->save();
    $lines[3]->forceFill(['suggested_contact_id' => $vendor->id, 'suggested_bill_id' => $bill->id, 'match_status' => StatementLineMatchStatus::Created->value])->save();

    $rec = app(StatementImportCommitter::class)->commit($import->fresh());
    expect($rec->markedLineIds())->toHaveCount(4)
        ->and(Expense::query()->count())->toBe(1)
        ->and(BillPayment::query()->count())->toBe(1);

    $undoer = app(StatementImportUndoer::class);
    expect($undoer->blockers($import->fresh()))->toBe([])
        ->and($undoer->createdDocuments($import->fresh()))->toHaveCount(3);

    expect($undoer->undo($import->fresh(), $this->owner))->toBe(3);

    expect(Expense::query()->count())->toBe(0)
        ->and(BillPayment::query()->count())->toBe(0)
        ->and(JournalEntry::query()->where('source_type', BankStatementImport::class)->count())->toBe(0)
        ->and($bill->fresh()->balanceCents())->toBe(25000)
        ->and(JournalEntry::query()->whereKey($deposit->id)->exists())->toBeTrue()
        ->and(DeletedTransaction::query()->count())->toBe(3)
        ->and(BankStatementImport::query()->count())->toBe(0)
        ->and(BankStatementLine::query()->count())->toBe(0)
        // The reconciliation the commit filled in is now empty, so it goes too, file and all.
        ->and(BankReconciliation::query()->count())->toBe(0)
        ->and(Attachment::query()->count())->toBe(0);
});

it('keeps a reconciliation that has other ticks, unticking only the import’s matches', function () {
    $deposit = undoTestPostedDeposit($this->bank, $this->revenue, 200000, '2026-01-05');
    $other = undoTestPostedDeposit($this->bank, $this->revenue, 5000, '2026-01-06');

    $import = undoTestImport($this->bank, "Date,Description,Amount\n2026-01-05,PAYROLL,2000.00\n");
    $rec = app(StatementImportCommitter::class)->commit($import->fresh());
    $otherLine = $other->lines->firstWhere('account_id', $this->bank->id)->id;
    app(BankReconciliationService::class)->toggleMark($rec, $otherLine);

    app(StatementImportUndoer::class)->undo($import->fresh(), $this->owner);

    expect(BankReconciliation::query()->find($rec->id)?->markedLineIds())->toBe([$otherLine]);
});

it('refuses while a match sits on a completed reconciliation or an added entry is in a closed period', function () {
    undoTestPostedDeposit($this->bank, $this->revenue, 200000, '2026-01-05');
    $import = undoTestImport($this->bank, "Date,Description,Amount\n2026-01-05,PAYROLL,2000.00\n2026-01-08,BANK FEE,-5.00\n");
    $import->lines()->where('description', 'BANK FEE')->firstOrFail()
        ->forceFill(['suggested_account_id' => $this->expense->id, 'match_status' => StatementLineMatchStatus::Created->value])->save();
    $rec = app(StatementImportCommitter::class)->commit($import->fresh());

    $this->company->update(['lock_date' => '2026-01-31']);
    $undoer = app(StatementImportUndoer::class);

    expect($undoer->blockers($import->fresh()))->toContain('Journal entry '.JournalEntry::query()->where('source_type', BankStatementImport::class)->value('entry_no').' is dated in a closed period. Move the closing date back first.');

    $this->company->update(['lock_date' => null]);
    $rec->forceFill(['ending_balance_cents' => app(BankReconciliationService::class)->clearedBalanceCents($rec)])->save();
    app(BankReconciliationService::class)->complete($rec->fresh());

    expect($undoer->blockers($import->fresh()))->toContain('Some of its transactions are on a completed reconciliation. Undo that reconciliation first.');
    expect(fn () => $undoer->undo($import->fresh()))->toThrow(RuntimeException::class);
    expect(BankStatementImport::query()->count())->toBe(1);
});

it('undoes an import from the import page, after which the same file imports again', function () {
    $csv = "Date,Description,Amount\n2026-01-08,BANK FEE,-5.00\n";
    $import = undoTestImport($this->bank, $csv);
    $import->lines()->firstOrFail()->forceFill(['suggested_account_id' => $this->expense->id, 'match_status' => StatementLineMatchStatus::Created->value])->save();
    app(StatementImportCommitter::class)->commit($import->fresh());

    Livewire::actingAs($this->owner)->test('pages::banking.import', ['company' => $this->company])
        ->set('account_id', $this->bank->id)
        ->assertSeeHtml('data-test="past-imports"')
        ->call('prepareUndo', $import->id)
        ->assertSet('undoTransactionCount', 1)
        ->assertSet('undoBlockers', [])
        ->call('undoImport')
        ->assertDontSeeHtml('data-test="past-imports"');

    expect(JournalEntry::query()->count())->toBe(0);

    $again = undoTestImport($this->bank, $csv);
    expect($again->lines()->value('match_status'))->not->toBe(StatementLineMatchStatus::Duplicate);
});
