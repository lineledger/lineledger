<?php

use App\Actions\Tax\SaveTaxReturn;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\AuditAction;
use App\Enums\DeletableDocumentType;
use App\Enums\DeletedTransactionState;
use App\Enums\PermissionAction;
use App\Enums\TaxReturnPaymentDirection;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostedDocumentDeletionException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\DeletedTransaction;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnAdjustment;
use App\Models\TaxReturnLine;
use App\Models\TaxReturnPayment;
use App\Services\Deletion\TransactionDeleter;
use App\Services\EditLocks\EditLockManager;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\TaxCalculator;
use App\Services\Tax\TaxReturnFiler;
use App\Support\Access\Grant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A draft tax return is deleted like any other draft, and a voided one like
 * any other voided document. A filed return is a legal filing and refuses until
 * it is voided, on the page, through the API and in the upgrade's purge, whether
 * or not filing posted an adjustment entry (the engine tells a draft from a
 * posted document by its journal entries, and a return filed with nothing to
 * post has none).
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);

    $this->gst = TaxCode::where('code', 'GST')->firstOrFail();
    $this->agency = $this->gst->agency;
    $this->payable = $this->agency->payableAccount;
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->deleter = app(TransactionDeleter::class);

    /** A posted sale of 100.00 with 5.00 GST, dated in August 2026. */
    $customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->sale = function (string $number) use ($customer): void {
        $invoice = Invoice::create(['contact_id' => $customer->id, 'invoice_no' => $number, 'invoice_date' => '2026-08-10', 'due_date' => '2026-08-10']);
        $totals = app(TaxCalculator::class)->line('1', 10000, $this->gst);
        $invoice->lines()->create([
            'account_id' => $this->income->id, 'description' => 'Service', 'quantity' => '1', 'unit_price_cents' => 10000,
            'tax_code_id' => $this->gst->id, 'line_subtotal_cents' => $totals['subtotal_cents'],
            'line_tax_cents' => $totals['tax_cents'], 'line_total_cents' => $totals['total_cents'], 'line_order' => 0,
        ]);
        app(InvoicePoster::class)->post($invoice);
    };

    // One in the period, so a return has tax to report and filing has a line
    // to snapshot.
    ($this->sale)('INV-TAX-1');

    /** A draft for August 2026, numbered automatically. */
    $this->draft = fn (array $data = []): TaxReturn => app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => '2026-08-01',
        'period_end' => '2026-08-31',
        ...$data,
    ]);

    /** An adjustment already in the payable account: it changes the return, and filing posts nothing for it. */
    $this->onPayable = ['kind' => 'other', 'account_id' => $this->payable->id, 'amount_cents' => 150, 'memo' => 'Carried forward'];

    /** An adjustment coded to another account: filing posts it as the return's adjustment entry. */
    $this->posting = ['kind' => 'collected', 'account_id' => $this->income->id, 'amount_cents' => 250, 'memo' => 'Tax missed on a cash sale'];

    $this->file = fn (TaxReturn $return): TaxReturn => app(TaxReturnFiler::class)->file($return);

    /** A return for August 2026, filed and then voided. */
    $this->void = function (array $data = []): TaxReturn {
        $return = ($this->file)(($this->draft)($data));
        app(TaxReturnFiler::class)->void($return, 'Filed in error');

        return $return->fresh();
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('deletes a draft with its adjustments and keeps a record naming the agency', function () {
    $draft = ($this->draft)(['adjustments' => [$this->onPayable], 'notes' => 'Q3 working copy', 'filing_reference' => 'GOV-77']);
    $before = deletionLedgerState($this->company);

    expect($draft->tax_return_no)->toBe('TR-000001')
        ->and(TaxReturnAdjustment::query()->where('tax_return_id', $draft->id)->count())->toBe(1);

    $record = $this->deleter->delete($draft, 'Started by mistake');
    $document = $record->snapshot['document'];

    expect(TaxReturn::withTrashed()->whereKey($draft->id)->exists())->toBeFalse()
        ->and(TaxReturnAdjustment::query()->where('tax_return_id', $draft->id)->exists())->toBeFalse()
        ->and(deletionLedgerState($this->company))->toBe($before)
        ->and($record->document_type)->toBe(DeletableDocumentType::TaxReturn)
        ->and($record->state_at_deletion)->toBe(DeletedTransactionState::Draft)
        ->and($record->document_table)->toBe('tax_returns')
        ->and($record->document_number)->toBe('TR-000001')
        ->and($record->document_date->toDateString())->toBe('2026-08-31')
        ->and($record->contact_name)->toBe($this->agency->name)
        ->and($record->total_cents)->toBe(650)
        ->and($record->reason)->toBe('Started by mistake')
        ->and($record->snapshot['journal_entries'])->toBe([])
        ->and($document['status'])->toBe(TaxReturnStatus::Draft->value)
        ->and($document['tax_agency'])->toBe($this->agency->name)
        ->and($document['period_start'])->toBe('2026-08-01')
        ->and($document['period_end'])->toBe('2026-08-31')
        ->and($document['filing_reference'])->toBe('GOV-77')
        ->and($document['notes'])->toBe('Q3 working copy')
        ->and($document['collected_cents'])->toBe(500)
        ->and($document['paid_cents'])->toBe(0)
        ->and($document['other_adjustments_cents'])->toBe(150)
        ->and($document['net_cents'])->toBe(650)
        ->and($document['excluded_journal_line_ids'])->toBe([])
        ->and($document['adjustments'])->toBe([[
            'kind' => 'other',
            'account_code' => $this->payable->code,
            'account_name' => $this->payable->name,
            'amount_cents' => 150,
            'memo' => 'Carried forward',
        ]])
        ->and(AccountingAuditLog::query()->where('action', AuditAction::TaxReturnDeleted->value)->where('auditable_type', DeletedTransaction::class)->where('auditable_id', $record->id)->exists())->toBeTrue()
        ->and(Artisan::call('audit:verify', ['company' => $this->company->id, '--full' => true, '--no-alert' => true]))->toBe(0);
});

it('records the figures the draft showed when it was deleted, not the ones its last save stored', function () {
    $draft = ($this->draft)(['adjustments' => [$this->onPayable]]);

    // Posted after the draft was saved: its page works the figures out live,
    // so it now shows 10.00 collected while the row still holds 5.00.
    ($this->sale)('INV-TAX-2');

    $draft = $draft->fresh();

    expect($draft->collected_cents)->toBe(500)
        ->and($draft->net_cents)->toBe(650);

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $draft])
        ->assertSee('11.50');

    $record = $this->deleter->delete($draft);
    $document = $record->snapshot['document'];

    expect($record->total_cents)->toBe(1150)
        ->and($document['total_cents'])->toBe(1150)
        ->and($document['collected_cents'])->toBe(1000)
        ->and($document['paid_cents'])->toBe(0)
        ->and($document['other_adjustments_cents'])->toBe(150)
        ->and($document['net_cents'])->toBe(1150);
});

it('never hands out a deleted draft\'s number again', function () {
    $first = ($this->draft)();

    expect($first->tax_return_no)->toBe('TR-000001');

    $this->deleter->delete($first);

    expect(($this->draft)()->tax_return_no)->toBe('TR-000002');
});

it('refuses a filed return, whether or not filing posted an adjustment entry', function (bool $withEntry) {
    $filed = ($this->file)(($this->draft)(['adjustments' => $withEntry ? [$this->posting] : []]));

    expect($filed->status)->toBe(TaxReturnStatus::Filed)
        ->and($filed->adjustment_journal_entry_id !== null)->toBe($withEntry);

    $before = deletionLedgerState($this->company);
    $messages = array_map(fn ($blocker) => $blocker->message, $this->deleter->preview($filed)->blockers);

    expect($messages)->toContain(__('A filed return is a legal filing: void it first, then it can be deleted.'))
        ->and(fn () => $this->deleter->delete($filed))->toThrow(DeletionBlockedException::class)
        ->and($filed->fresh()->status)->toBe(TaxReturnStatus::Filed)
        ->and(TaxReturnLine::query()->where('tax_return_id', $filed->id)->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', TaxReturn::class)->count())->toBe($withEntry ? 1 : 0)
        ->and(deletionLedgerState($this->company))->toBe($before)
        ->and(DeletedTransaction::query()->exists())->toBeFalse();
})->with([
    'no adjustment entry, which the engine alone would take for a draft' => [false],
    'an adjustment entry' => [true],
]);

it('refuses a return that holds an adjustment entry even if its status reads Draft', function () {
    // Only filing posts that entry. A status that disagrees with it must not
    // let the delete take a posted entry off the books.
    $filed = ($this->file)(($this->draft)(['adjustments' => [$this->posting]]));
    DB::table('tax_returns')->where('id', $filed->id)->update(['status' => TaxReturnStatus::Draft->value]);
    $inconsistent = TaxReturn::query()->findOrFail($filed->id);
    $before = deletionLedgerState($this->company);

    $messages = array_map(fn ($blocker) => $blocker->message, $this->deleter->preview($inconsistent)->blockers);

    expect($messages)->toContain(__('A filed return is a legal filing: void it first, then it can be deleted.'))
        ->and(fn () => $this->deleter->delete($inconsistent))->toThrow(DeletionBlockedException::class)
        ->and(JournalEntry::query()->whereKey($filed->adjustment_journal_entry_id)->exists())->toBeTrue()
        ->and(deletionLedgerState($this->company))->toBe($before);
});

it('deletes a voided return with everything filing left, and keeps a record of the filing', function (bool $withEntry) {
    $before = deletionLedgerState($this->company);
    $voided = ($this->void)(['adjustments' => $withEntry ? [$this->posting] : []]);

    expect(JournalEntry::query()->where('source_type', TaxReturn::class)->exists())->toBe($withEntry);

    $preview = $this->deleter->preview($voided);

    expect($preview->state)->toBe(DeletedTransactionState::Voided)
        ->and($preview->blockers)->toBe([]);

    $record = $this->deleter->delete($voided, 'Only a test');
    $document = $record->snapshot['document'];

    expect(TaxReturn::withTrashed()->whereKey($voided->id)->exists())->toBeFalse()
        ->and(TaxReturnLine::query()->where('tax_return_id', $voided->id)->exists())->toBeFalse()
        ->and(TaxReturnAdjustment::query()->where('tax_return_id', $voided->id)->exists())->toBeFalse()
        ->and(deletionLedgerState($this->company))->toBe($before)
        ->and($record->state_at_deletion)->toBe(DeletedTransactionState::Voided)
        ->and($record->snapshot['journal_entries'])->toHaveCount($withEntry ? 2 : 0)
        ->and($document['status'])->toBe(TaxReturnStatus::Void->value)
        ->and($document['net_cents'])->toBe($withEntry ? 750 : 500)
        ->and($document['filed_at'])->not->toBeNull()
        ->and($document['filed_by'])->toBe($this->owner->name)
        ->and($document['voided_by'])->toBe($this->owner->name)
        ->and($document['void_reason'])->toBe('Filed in error')
        ->and($document['lines'])->toHaveCount(1)
        ->and($document['lines'][0]['line_total_cents'])->toBe(500)
        ->and($document['lines'][0]['entry_date'])->toBe('2026-08-10')
        ->and(($this->draft)()->tax_return_no)->toBe('TR-000002')
        ->and(Artisan::call('audit:verify', ['company' => $this->company->id, '--full' => true, '--no-alert' => true]))->toBe(0)
        ->and(Artisan::call('integrity:check', ['company' => $this->company->id, '--no-alert' => true, '--no-log' => true]))->toBe(0);

    $this->get(route('deleted-transactions.show', ['company' => $this->company->slug, 'deletedTransaction' => $record->id]))
        ->assertOk()
        ->assertSee('INV-TAX-1');
})->with([
    'no adjustment entry' => [false],
    'an adjustment entry and its reversal' => [true],
]);

it('leaves the new filing alone when the voided one it replaced is deleted', function () {
    $voided = ($this->void)(['adjustments' => [$this->posting]]);
    $refiled = ($this->file)(($this->draft)(['adjustments' => [$this->posting]]));
    $before = $refiled->fresh(['lines'])->toArray();
    $balance = $this->payable->fresh()->current_balance_cents;

    $this->deleter->delete($voided);

    expect($refiled->fresh(['lines'])->toArray())->toBe($before)
        ->and($this->payable->fresh()->current_balance_cents)->toBe($balance)
        ->and(JournalEntry::query()->whereKey($refiled->adjustment_journal_entry_id)->exists())->toBeTrue()
        ->and(Artisan::call('integrity:check', ['company' => $this->company->id, '--no-alert' => true, '--no-log' => true]))->toBe(0);
});

it('keeps a voided return while the organization only allows deleting drafts', function (bool $withEntry) {
    $voided = ($this->void)(['adjustments' => $withEntry ? [$this->posting] : []]);
    $this->company->forceFill(['settings' => array_replace_recursive($this->company->settings ?? [], ['transactions' => ['allow_delete' => false]])])->save();

    expect($this->company->fresh()->allowsTransactionDeletion())->toBeFalse()
        ->and(fn () => $this->deleter->delete($voided))->toThrow(DeletionBlockedException::class);

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company->fresh(), 'tax_return' => $voided])
        ->assertDontSeeHtml('data-test="delete-transaction-button"');
})->with(['no adjustment entry' => [false], 'an adjustment entry' => [true]]);

it('refuses a voided return whose adjustment entry is in a closed period', function () {
    $voided = ($this->void)(['adjustments' => [$this->posting]]);
    $this->company->forceFill(['lock_date' => '2026-08-31'])->save();

    expect(fn () => $this->deleter->delete($voided))->toThrow(PeriodLockedException::class)
        ->and(TaxReturn::query()->whereKey($voided->id)->exists())->toBeTrue();
});

it('refuses a voided return while a payment is recorded against it', function () {
    $voided = ($this->void)();
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $payment = TaxReturnPayment::create([
        'tax_return_id' => $voided->id, 'payment_no' => 'TRP-9', 'payment_date' => '2026-09-15',
        'direction' => TaxReturnPaymentDirection::Outgoing->value, 'bank_account_id' => $bank->id, 'net_amount_cents' => 500,
    ]);

    expect(fn () => $this->deleter->delete($voided))->toThrow(DeletionBlockedException::class)
        ->and(TaxReturnPayment::query()->whereKey($payment->id)->exists())->toBeTrue();

    $this->deleter->delete($payment);
    $this->deleter->delete($voided->fresh());

    expect(TaxReturn::query()->whereKey($voided->id)->exists())->toBeFalse();
});

it('refuses a draft that a tax payment points at, rather than let the foreign key take the payment with it', function () {
    $draft = ($this->draft)();
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $payment = TaxReturnPayment::create([
        'tax_return_id' => $draft->id, 'payment_no' => 'TRP-9', 'payment_date' => '2026-09-15',
        'direction' => TaxReturnPaymentDirection::Outgoing->value, 'bank_account_id' => $bank->id, 'net_amount_cents' => 500,
    ]);

    expect($this->deleter->preview($draft)->blockers[0]->url)
        ->toBe(route('tax-returns.payments.show', ['company' => $this->company->slug, 'tax_return' => $draft->id, 'payment' => $payment->id]));

    $payment->delete(); // hidden, as releases before 1.5 deleted a draft payment

    $blockers = $this->deleter->preview($draft)->blockers;

    // Still counted, with no link: a hidden payment has no page to open.
    expect($blockers)->toHaveCount(1)
        ->and($blockers[0]->message)->toBe(__('Tax payment :no is recorded against this return. Delete the payment first.', ['no' => 'TRP-9']))
        ->and($blockers[0]->url)->toBeNull()
        ->and(fn () => $this->deleter->delete($draft))->toThrow(DeletionBlockedException::class)
        ->and(TaxReturn::query()->whereKey($draft->id)->exists())->toBeTrue()
        ->and(TaxReturnPayment::withTrashed()->whereKey($payment->id)->exists())->toBeTrue();
});

it('refuses through the model to delete a filed or voided return outside the deleter', function (bool $withEntry, bool $voided) {
    $return = ($this->file)(($this->draft)(['adjustments' => $withEntry ? [$this->posting] : []]));

    if ($voided) {
        app(TaxReturnFiler::class)->void($return, 'Filed in error');
        $return = $return->fresh();
    }

    expect($return->adjustment_journal_entry_id !== null)->toBe($withEntry)
        ->and(fn () => $return->delete())->toThrow(PostedDocumentDeletionException::class)
        ->and(fn () => $return->forceDelete())->toThrow(PostedDocumentDeletionException::class)
        ->and(TaxReturn::query()->whereKey($return->id)->exists())->toBeTrue()
        ->and(TaxReturnLine::query()->where('tax_return_id', $return->id)->count())->toBe(1);
})->with([
    'filed with no adjustment entry, which has no entry for the guard to find' => [false, false],
    'filed with an adjustment entry' => [true, false],
    'voided, with no adjustment entry' => [false, true],
    'voided, with an adjustment entry' => [true, true],
]);

it('still lets the model delete a draft, which holds nothing to keep', function () {
    $draft = ($this->draft)();

    $draft->delete();

    expect(TaxReturn::query()->whereKey($draft->id)->exists())->toBeFalse();
});

it('offers Delete on a draft and a voided return, not a filed one, and deletes them from their page', function () {
    $draft = ($this->draft)(['adjustments' => [$this->onPayable]]);

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $draft])
        ->assertSeeHtml('data-test="delete-transaction-button"')
        ->call('prepareDelete')
        ->assertSet('deletionPreview.state', DeletedTransactionState::Draft->value)
        ->assertSet('deletionPreview.blockers', [])
        ->assertSeeHtml('data-test="delete-transaction-confirm"')
        ->set('deleteReason', 'Wrong period')
        ->call('confirmDelete')
        ->assertRedirect(route('tax-returns.index', ['company' => $this->company->slug]));

    expect(TaxReturn::withTrashed()->whereKey($draft->id)->exists())->toBeFalse()
        ->and(DeletedTransaction::query()->sole()->reason)->toBe('Wrong period');

    $filed = ($this->file)(($this->draft)());

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $filed])
        ->assertSeeHtml('data-test="void-tax-return-button"')
        ->assertDontSeeHtml('data-test="delete-transaction-button"');

    app(TaxReturnFiler::class)->void($filed, 'Filed in error');

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $filed->fresh()])
        ->assertSeeHtml('data-test="delete-transaction-button"')
        ->call('prepareDelete')
        ->assertSet('deletionPreview.state', DeletedTransactionState::Voided->value)
        ->call('confirmDelete')
        ->assertRedirect(route('tax-returns.index', ['company' => $this->company->slug]));

    expect(TaxReturn::withTrashed()->whereKey($filed->id)->exists())->toBeFalse();
});

it('waits while someone else is editing the draft, and leaves no edit lock behind once deleted', function () {
    $draft = ($this->draft)();
    $jane = editLockMember($this->company);
    $locks = app(EditLockManager::class);
    $held = $locks->acquire($draft, $jane);

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $draft])
        ->call('confirmDelete')
        ->assertDispatched('toast-show')
        ->assertNoRedirect();

    expect(TaxReturn::query()->whereKey($draft->id)->exists())->toBeTrue();

    $locks->release($held->token, $jane);

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $draft->fresh()])
        ->call('confirmDelete')
        ->assertRedirect(route('tax-returns.index', ['company' => $this->company->slug]));

    expect(TaxReturn::withTrashed()->whereKey($draft->id)->exists())->toBeFalse()
        ->and(DB::table('edit_locks')->where('lockable_type', TaxReturn::class)->where('lockable_id', $draft->id)->exists())->toBeFalse();
});

it('changes nothing when a crafted request confirms a delete on a filed return', function (bool $withEntry) {
    $filed = ($this->file)(($this->draft)(['adjustments' => $withEntry ? [$this->posting] : []]));
    $before = deletionLedgerState($this->company);

    Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $filed])
        ->call('confirmDelete')
        ->assertNoRedirect()
        ->assertSet('deletionPreview.blockers.0.message', __('A filed return is a legal filing: void it first, then it can be deleted.'))
        ->assertSeeHtml('data-test="delete-transaction-blockers"')
        ->assertDontSeeHtml('data-test="delete-transaction-confirm"');

    $kept = TaxReturn::query()->findOrFail($filed->id);

    expect($kept->status)->toBe(TaxReturnStatus::Filed)
        ->and($kept->adjustment_journal_entry_id)->toBe($filed->adjustment_journal_entry_id)
        ->and(TaxReturnLine::query()->where('tax_return_id', $filed->id)->count())->toBe(1)
        ->and(TaxReturnAdjustment::query()->where('tax_return_id', $filed->id)->count())->toBe($withEntry ? 1 : 0)
        ->and(deletionLedgerState($this->company))->toBe($before)
        ->and(DeletedTransaction::query()->exists())->toBeFalse();
})->with([
    'no adjustment entry' => [false],
    'an adjustment entry' => [true],
]);

it('refuses Delete to a member whose role lacks Delete on tax returns', function () {
    $draft = ($this->draft)();
    $preparer = grantedMember($this->company, [
        Activity::TaxReturns->value => Grant::partial(PermissionAction::View, PermissionAction::Create, PermissionAction::Modify),
    ]);

    Livewire::actingAs($preparer)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $draft])
        ->assertSeeHtml('data-test="edit-tax-return-button"')
        ->assertDontSeeHtml('data-test="delete-transaction-button"')
        ->call('prepareDelete')
        ->assertForbidden();

    Livewire::actingAs($preparer)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $draft])
        ->call('confirmDelete')
        ->assertForbidden();

    expect(TaxReturn::query()->whereKey($draft->id)->exists())->toBeTrue()
        ->and(DeletedTransaction::query()->exists())->toBeFalse();
});

it('sends an old link to the record kept of the deleted draft, and shows it on the report and in the audit log', function () {
    $draft = ($this->draft)(['notes' => 'Q3 working copy']);
    $record = $this->deleter->delete($draft, 'Duplicate');

    $this->get(route('tax-returns.show', ['company' => $this->company->slug, 'tax_return' => $draft->id]))
        ->assertRedirect(route('deleted-transactions.show', ['company' => $this->company->slug, 'deletedTransaction' => $record->id]));

    $this->get(route('deleted-transactions.show', ['company' => $this->company->slug, 'deletedTransaction' => $record->id]))
        ->assertOk()
        ->assertSee(__('Tax return').' TR-000001')
        ->assertSee($this->agency->name)
        ->assertSee('Duplicate')
        ->assertSee('Q3 working copy')
        ->assertSee(AuditAction::TaxReturnDeleted->value);

    $this->get(route('reports.voided-deleted', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('TR-000001');

    $this->get(route('reports.audit-log', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee(__(':document :no (deleted)', ['document' => __('Tax return'), 'no' => 'TR-000001']));

    // A return that never existed is still a plain 404.
    $this->get(route('tax-returns.show', ['company' => $this->company->slug, 'tax_return' => $draft->id + 1000]))
        ->assertNotFound();
});

it('deletes a draft for good through the API, and takes a voided return only with permanent, and answers 409 for a filed one', function () {
    $draft = ($this->draft)(['adjustments' => [$this->onPayable]]);
    $filed = ($this->file)(($this->draft)(['period_start' => '2026-07-01', 'period_end' => '2026-07-31']));
    ['plaintext' => $key] = CompanyApiKey::mint($this->company, 'Test');
    $headers = ['Authorization' => 'Bearer '.$key];

    $this->deleteJson("/api/v1/tax-returns/{$draft->id}", ['reason' => 'Created twice'], $headers)->assertStatus(204);

    $record = DeletedTransaction::query()->sole();

    expect(DB::table('tax_returns')->where('id', $draft->id)->exists())->toBeFalse()
        ->and(DB::table('tax_return_adjustments')->where('tax_return_id', $draft->id)->exists())->toBeFalse()
        ->and($record->document_type)->toBe(DeletableDocumentType::TaxReturn)
        ->and($record->state_at_deletion)->toBe(DeletedTransactionState::Draft)
        ->and($record->document_number)->toBe($draft->tax_return_no)
        ->and($record->deleted_via)->toBe('api')
        ->and($record->reason)->toBe('Created twice');

    $this->getJson("/api/v1/tax-returns/{$draft->id}", $headers)->assertStatus(404);

    $this->deleteJson("/api/v1/tax-returns/{$filed->id}", [], $headers)
        ->assertStatus(409)
        ->assertJsonPath('message', 'A filed tax return can\'t be deleted; void it first.');

    // `permanent` deletes posted documents of other types; a filing still refuses.
    $this->deleteJson("/api/v1/tax-returns/{$filed->id}?permanent=true", [], $headers)->assertStatus(409);

    expect(DB::table('tax_returns')->where('id', $filed->id)->whereNull('deleted_at')->value('status'))->toBe(TaxReturnStatus::Filed->value)
        ->and(DeletedTransaction::query()->count())->toBe(1);

    app(TaxReturnFiler::class)->void($filed, 'Only a test');

    $this->deleteJson("/api/v1/tax-returns/{$filed->id}", [], $headers)->assertStatus(409);
    $this->deleteJson("/api/v1/tax-returns/{$filed->id}?permanent=true", [], $headers)->assertStatus(204);

    expect(DB::table('tax_returns')->where('id', $filed->id)->exists())->toBeFalse()
        ->and(DeletedTransaction::query()->count())->toBe(2);
});

it('has the upgrade purge a draft an earlier release only hid, and leave a hidden filing alone', function () {
    // As DELETE /tax-returns/{id} did before: adjustments removed, the row soft-deleted.
    $hidden = ($this->draft)(['adjustments' => [$this->onPayable]]);
    $hidden->adjustments()->delete();
    $hidden->delete();

    // Never produced by the app, but a hidden filing must survive the purge
    // whether or not it holds an adjustment entry.
    $withEntry = ($this->file)(($this->draft)(['adjustments' => [$this->posting]]));
    app(TaxReturnFiler::class)->void($withEntry, 'Refiled');
    $withoutEntry = ($this->file)(($this->draft)());
    $voidedWithoutEntry = ($this->void)(['period_start' => '2026-07-01', 'period_end' => '2026-07-31']);
    DB::table('tax_returns')->whereIn('id', [$withEntry->id, $withoutEntry->id, $voidedWithoutEntry->id])->update(['deleted_at' => now()]);

    $this->artisan('deletions:purge-soft-deleted', ['--dry-run' => true])->assertSuccessful();

    expect(TaxReturn::withTrashed()->whereKey($hidden->id)->exists())->toBeTrue();

    $this->artisan('deletions:purge-soft-deleted')
        ->expectsOutputToContain('it holds a journal entry')
        ->expectsOutputToContain('A filed return is a legal filing: void it first, then it can be deleted.')
        ->expectsOutputToContain('A hidden return that was filed is kept as the record of the filing.')
        ->expectsOutputToContain('purged 1 soft-deleted transaction(s), kept 3')
        ->assertSuccessful();

    $record = DeletedTransaction::query()->sole();

    expect(TaxReturn::withTrashed()->whereKey($hidden->id)->exists())->toBeFalse()
        ->and(TaxReturn::withTrashed()->whereKey([$withEntry->id, $withoutEntry->id, $voidedWithoutEntry->id])->count())->toBe(3)
        ->and($record->document_type)->toBe(DeletableDocumentType::TaxReturn)
        ->and($record->state_at_deletion)->toBe(DeletedTransactionState::Legacy)
        ->and($record->deleted_via)->toBe('upgrade')
        ->and($record->document_number)->toBe('TR-000001')
        ->and($record->contact_name)->toBe($this->agency->name)
        ->and(AccountingAuditLog::query()->where('action', AuditAction::TaxReturnDeleted->value)->exists())->toBeTrue()
        ->and(app(DocumentNumberGenerator::class)->next($this->company, TaxReturn::class, 'tax_return_no', 'TR'))->toBe('TR-000005')
        ->and(Artisan::call('audit:verify', ['company' => $this->company->id, '--full' => true, '--no-alert' => true]))->toBe(0);

    // Idempotent.
    $this->artisan('deletions:purge-soft-deleted')->expectsOutputToContain('purged 0 soft-deleted transaction(s), kept 3')->assertSuccessful();
});

it('leaves integrity:check clean with a filed return that posted no entry on the books', function () {
    ($this->file)(($this->draft)());

    // tax_returns has no journal_entry_id for the document-and-entry check to read.
    expect(Artisan::call('integrity:check', ['company' => $this->company->id, '--no-alert' => true, '--no-log' => true]))->toBe(0);
});
