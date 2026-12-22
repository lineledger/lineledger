<?php

/**
 * A page that points at a document or an entry shows the number people know it
 * by, not the row's id. A record with no number goes by its account or date.
 */

use App\Actions\Charity\SaveDonationReceipt;
use App\Actions\Fundraising\EnsureFundraisingAccounts;
use App\Actions\Fundraising\SaveDonation;
use App\Actions\Fundraising\SaveGrant;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\Activity;
use App\Enums\AssetStatus;
use App\Enums\AuditAction;
use App\Enums\BankStatementFormat;
use App\Enums\BankStatementImportStatus;
use App\Enums\StockAdjustmentReason;
use App\Enums\TaxReturnPaymentDirection;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PostedDocumentDeletionException;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Attachment;
use App\Models\BankStatementImport;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxAgency;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Fundraising\DonationPoster;
use App\Services\Fundraising\GrantPoster;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\Reconciliation\BankReconciliationService;
use App\Support\Access\Grant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'charity_registration_number' => '123456789RR0001',
        'contribution_method' => 'deferral',
        'features_fundraising' => true,
    ]);
    app()->instance('current_company', $this->company);
    app(EnsureFundraisingAccounts::class)->handle($this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->revenue = Account::query()->where('type', AccountType::Income->value)->orderBy('code')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function documentNumbersBill(string $no = 'BILL-77'): Bill
{
    return Bill::create([
        'contact_id' => Contact::factory()->vendor()->create()->id,
        'bill_no' => $no,
        'bill_date' => '2026-03-10',
        'due_date' => '2026-04-10',
    ]);
}

function documentNumbersCheque(?string $no = '1042'): Cheque
{
    return Cheque::create([
        'cheque_no' => $no,
        'cheque_date' => '2026-03-10',
        'bank_account_id' => test()->bank->id,
        'payee_name' => 'Best Supplies',
        'amount_cents' => 1000,
    ]);
}

function documentNumbersAsset(Model $source): Asset
{
    return Asset::create([
        'asset_no' => 'AST-9',
        'name' => 'Laptop',
        'acquired_date' => '2026-03-10',
        'cost_cents' => 100000,
        'asset_account_id' => Account::query()->where('subtype', AccountSubtype::FixedAsset->value)->orderBy('code')->firstOrFail()->id,
        'status' => AssetStatus::InService,
        'source_type' => $source::class,
        'source_id' => $source->getKey(),
    ]);
}

function documentNumbersAttach(Model $record): void
{
    Attachment::create([
        'attachable_type' => $record->getMorphClass(),
        'attachable_id' => $record->getKey(),
        'disk' => 'local',
        'path' => 'attachments/'.uniqid().'.pdf',
        'original_filename' => 'scan.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1,
    ]);
}

it('links a donation, a grant and a donation receipt to their entry by its number', function () {
    $donation = app(SaveDonation::class)->handle([
        'donation_date' => '2026-02-01',
        'amount_cents' => 50000,
        'deposit_to_account_id' => $this->bank->id,
        'revenue_account_id' => $this->revenue->id,
    ]);
    app(DonationPoster::class)->post($donation);
    $entry = $donation->fresh()->journalEntry;

    $grant = app(SaveGrant::class)->handle([
        'name' => 'Program Grant',
        'award_amount_cents' => 120000,
        'is_restricted' => true,
        'deposit_to_account_id' => $this->bank->id,
        'revenue_account_id' => $this->revenue->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
    ]);
    app(GrantPoster::class)->postAward($grant);
    $award = $grant->fresh()->awardJournalEntry;

    $receipt = app(SaveDonationReceipt::class)->handle([
        'donor_name' => 'Jane Donor', 'gift_type' => 'cash', 'gift_date' => '2026-03-01', 'amount_cents' => 10000, 'advantage_cents' => 0,
    ]);
    $receipt->forceFill(['journal_entry_id' => $entry->id])->save();

    Livewire::test('pages::donations.show', ['company' => $this->company, 'donation' => $donation->fresh()])
        ->assertSee('View journal entry '.$entry->entry_no)
        ->assertDontSee('View journal entry #');
    Livewire::test('pages::grants.show', ['company' => $this->company, 'grant' => $grant->fresh()])
        ->assertSee('View award journal entry '.$award->entry_no)
        ->assertDontSee('View award journal entry #');
    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt->fresh()])
        ->assertSee('View journal entry '.$entry->entry_no)
        ->assertDontSee('View journal entry #');
});

it('names the document an asset came from by its number', function (Closure $source, string $label) {
    $asset = documentNumbersAsset($source());

    Livewire::test('pages::assets.show', ['company' => $this->company, 'asset' => $asset])->assertSeeHtml('class="underline">'.$label.'</a>');
    Livewire::test('pages::assets.form', ['company' => $this->company, 'asset' => $asset])->assertSeeHtml('class="underline">'.$label.'</a>');
})->with([
    'bill' => [fn () => documentNumbersBill(), 'Bill BILL-77'],
    'cheque' => [fn () => documentNumbersCheque(), 'Cheque 1042'],
    'cheque with no number' => [fn () => documentNumbersCheque(''), 'Cheque 2026-03-10'],
    'journal entry' => [fn () => JournalEntry::create(['entry_no' => 'GJ-88', 'entry_date' => '2026-03-10']), 'Journal entry GJ-88'],
]);

it('names the document behind a stock movement by its number, with one query for them all', function () {
    $item = Item::factory()->create(['name' => 'Branded Mug', 'track_inventory' => true]);

    foreach (['ADJ-501', 'ADJ-502', 'ADJ-503'] as $no) {
        $adjustment = StockAdjustment::create(['adjustment_no' => $no, 'adjustment_date' => '2026-03-03', 'reason' => StockAdjustmentReason::OpeningBalance]);
        $adjustment->lines()->create(['item_id' => $item->id, 'qty_change' => '5', 'unit_cost_cents' => 900, 'line_order' => 0]);
        app(StockAdjustmentPoster::class)->post($adjustment->fresh('lines.item'));
    }

    DB::enableQueryLog();
    Livewire::test('pages::inventory.item-history', ['company' => $this->company, 'item' => $item->fresh()])
        ->assertSee('Stock adjustment ADJ-501')
        ->assertSee('Stock adjustment ADJ-503')
        ->assertDontSee('StockAdjustment #');

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/from [`"]stock_adjustments[`"]/', $q['query']) === 1))->toHaveCount(1);
});

it('names the record an attachment is on by its number, account or date', function () {
    $agency = TaxAgency::query()->firstOrFail();
    $rec = app(BankReconciliationService::class)->begin($this->bank, Carbon::parse('2026-03-31'), 0);

    documentNumbersAttach(documentNumbersCheque());
    documentNumbersAttach(Expense::create(['payee_name' => 'Corner Store', 'expense_date' => '2026-03-15', 'payment_account_id' => $this->bank->id, 'reference' => null]));
    documentNumbersAttach($rec);
    documentNumbersAttach(TaxReturn::create(['tax_agency_id' => $agency->id, 'tax_return_no' => 'TR-000077', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Draft]));

    $page = Livewire::test('pages::documents.attached-index', ['company' => $this->company])
        ->assertSee('1042')
        ->assertSee('2026-03-15')
        ->assertSee('Bank reconciliation')
        ->assertSee($this->bank->code.' — '.$this->bank->name.', 2026-03-31')
        ->assertSee('TR-000077');

    expect(strip_tags($page->html()))->not->toMatch('/#\d/');
});

it('names and links every kind of record on the attachment index, and never prints a class name', function () {
    $contact = Contact::factory()->customer()->create(['display_name' => 'Maple Ltd.']);
    $return = TaxReturn::create(['tax_agency_id' => TaxAgency::query()->firstOrFail()->id, 'tax_return_no' => 'TR-000077', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Draft]);
    $payment = TaxReturnPayment::create(['tax_return_id' => $return->id, 'payment_no' => 'TRP-000009', 'payment_date' => '2026-04-02', 'direction' => TaxReturnPaymentDirection::Outgoing, 'bank_account_id' => $this->bank->id, 'total_cents' => 100]);
    $receipt = SalesReceipt::create(['sales_receipt_no' => 'SR-000005', 'receipt_date' => '2026-03-03', 'deposit_to_account_id' => $this->bank->id]);
    $import = BankStatementImport::create(['account_id' => $this->bank->id, 'original_filename' => 'march.csv', 'source_format' => BankStatementFormat::Csv, 'status' => BankStatementImportStatus::Uploaded, 'statement_end_date' => '2026-03-31']);
    $rec = app(BankReconciliationService::class)->begin($this->bank, Carbon::parse('2026-04-30'), 0);
    $cheque = documentNumbersCheque();
    $slug = $this->company->slug;
    $bank = $this->bank->code.' — '.$this->bank->name;

    $source = function (Model|string $record): array {
        $attachment = new Attachment(['attachable_type' => is_string($record) ? $record : $record::class, 'attachable_id' => is_string($record) ? 987654 : $record->getKey()]);

        return Livewire::test('pages::documents.attached-index', ['company' => $this->company])->instance()->source($attachment);
    };

    expect($source($contact))->toMatchArray(['type' => 'Contact', 'label' => 'Maple Ltd.'])
        ->and($source($contact)['url'])->toContain('/reports/')
        ->and($source($payment))->toBe(['type' => 'Tax payment', 'label' => 'TRP-000009', 'url' => route('tax-returns.payments.show', [$slug, $return->id, $payment->id])])
        ->and($source($receipt))->toBe(['type' => 'Sales receipt', 'label' => 'SR-000005', 'url' => route('sales-receipts.show', [$slug, $receipt->id])])
        ->and($source($cheque))->toBe(['type' => 'Cheque', 'label' => '1042', 'url' => route('cheques.show', [$slug, $cheque->id])])
        ->and($source($import))->toBe(['type' => 'Bank statement import', 'label' => $bank.', 2026-03-31', 'url' => null])
        ->and($source($rec))->toBe(['type' => 'Bank reconciliation', 'label' => $bank.', 2026-04-30', 'url' => route('banking.reconcile', ['company' => $slug, 'account' => $this->bank->id])]);

    app(BankReconciliationService::class)->complete($rec);
    expect($source($rec)['url'])->toBe(route('banking.reconciliations.show', [$slug, $rec->id]))
        // A record that is gone, and a type the page doesn't know.
        ->and($source(Bill::class))->toBe(['type' => 'Bill', 'label' => '—', 'url' => null])
        ->and($source(Item::class))->toBe(['type' => 'Other', 'label' => '—', 'url' => null]);

    app()->setLocale('fr');
    expect($source($import)['type'])->toBe('Importation de relevé bancaire');
});

it('leaves out a link on the attachment index that the viewer could not open', function () {
    $cheque = documentNumbersCheque();
    documentNumbersAttach($cheque);
    $this->actingAs(grantedMember($this->company, [Activity::Documents->value => Grant::full()]));

    Livewire::test('pages::documents.attached-index', ['company' => $this->company])
        ->assertSee('1042')
        ->assertDontSeeHtml(route('cheques.show', [$this->company->slug, $cheque->id]));
});

it('names a transaction in the audit log by its number', function () {
    app(AccountingAuditRecorder::class)->record($this->company->id, AuditAction::BillPosted, documentNumbersBill(), []);
    $entry = JournalEntry::create(['entry_no' => 'GJ-88', 'entry_date' => '2026-03-10']);
    app(AccountingAuditRecorder::class)->record($this->company->id, AuditAction::JournalEntryPosted, $entry, []);

    Livewire::test('pages::reports.audit-log', ['company' => $this->company])
        ->assertSee('Bill BILL-77')
        ->assertSee('Journal entry GJ-88')
        // The words the column shows still find the row.
        ->set('search', 'Journal entry')
        ->assertSee('Journal entry GJ-88')
        ->assertDontSee('Bill BILL-77');
});

it('names a reconciliation by its account and statement date', function () {
    $service = app(BankReconciliationService::class);
    $name = $this->bank->code.' — '.$this->bank->name.', 2026-04-30';
    $charge = ['cents' => 500, 'date' => Carbon::parse('2026-04-30'), 'account_id' => Account::query()->where('code', '6010')->firstOrFail()->id];

    $rec = $service->begin($this->bank, Carbon::parse('2026-04-30'), -500, $charge);
    $entry = $rec->serviceChargeEntry;

    expect($entry->memo)->toBe("Bank service charge — {$this->bank->name} reconciliation")
        ->and(fn () => $service->undo($rec))->toThrow(RuntimeException::class, "This reconciliation is not completed: {$name}")
        ->and(fn () => $service->begin($this->bank, Carbon::parse('2026-05-31'), 0))
        ->toThrow(RuntimeException::class, "Account {$this->bank->code} already has a reconciliation in progress, for the statement dated 2026-04-30.");

    $service->complete($rec);
    expect(fn () => $service->complete($rec))->toThrow(RuntimeException::class, "This reconciliation is not in progress: {$name}");

    $service->undo($rec);
    expect($entry->fresh()->reversedBy->memo)->toBe('Undo reconciliation of 2026-04-30 — service charge reversal');
});

it('names the entry or document in a refusal by its number', function () {
    $entry = JournalEntry::create(['entry_no' => 'GJ-88', 'entry_date' => '2026-03-10']);

    expect(AlreadyPostedException::for($entry->id)->getMessage())->toStartWith('Journal entry GJ-88 is already posted;')
        ->and(PostedDocumentDeletionException::for($entry)->getMessage())->toStartWith('Journal entry GJ-88 is posted to the general ledger')
        ->and(PostedDocumentDeletionException::for(documentNumbersBill())->getMessage())->toStartWith('Bill BILL-77 is posted to the general ledger');
});
