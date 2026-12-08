<?php

use App\Actions\Accounting\MergeAccounts;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Lists\DeleteListRecord;
use App\Actions\MasterData\SaveTaxAgency;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Tax\SaveTaxReturn;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Services\Deletion\DeletionBlocker;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\TaxReturnFiler;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Backup\BackupRoundTrip;

/*
|--------------------------------------------------------------------------
| UK VAT Flat Rate Scheme: what else holds its records (issue #323)
|--------------------------------------------------------------------------
|
| The scheme gives a tax agency two more accounts to point at, and a tax
| return a second list of journal lines: the ones ticked as accounted for
| outside the scheme, a twin of the lines left off the return. Deleting a
| transaction, deleting or merging an account and restoring a backup each have
| to know about them.
|
*/

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::UnitedKingdom)->create([
        'name' => 'Flat Rate References Ltd',
        'address_region' => 'ENG',
    ]);
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);

    $this->customer = Contact::create(['display_name' => 'Customer Ltd', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Supplier Ltd', 'is_vendor' => true]);
    $this->income = Account::query()->where('code', '4000')->firstOrFail();
    $this->expenseAccount = Account::query()->where('code', '6040')->firstOrFail();
    $this->standard = TaxCode::where('code', 'VAT')->firstOrFail();

    // On the scheme at 16.5%, through the action the settings page and the API share.
    $agency = $this->standard->agency;
    $this->agency = app(SaveTaxAgency::class)->handle([
        'name' => $agency->name,
        'flat_rate_scheme' => ['rates' => [['from' => '2025-04-01', 'basis_points' => 1650]], 'left_on' => null],
    ], $agency)->fresh();

    $this->deleter = app(TransactionDeleter::class);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * A posted invoice of one standard-rated line.
 */
function frsRefInvoice(string $date, int $netCents): Invoice
{
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => $date,
        'lines' => [[
            'account_id' => test()->income->id,
            'description' => 'Consulting',
            'quantity' => 1,
            'unit_price_cents' => $netCents,
            'tax_code_id' => test()->standard->id,
        ]],
    ]);

    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

/**
 * A posted bill of one standard-rated line.
 */
function frsRefBill(string $date, int $netCents): Bill
{
    $bill = app(SaveBill::class)->handle([
        'contact_id' => test()->vendor->id,
        'bill_date' => $date,
        'lines' => [[
            'account_id' => test()->expenseAccount->id,
            'description' => 'Purchase',
            'quantity' => 1,
            'unit_price_cents' => $netCents,
            'tax_code_id' => test()->standard->id,
        ]],
    ]);

    app(BillPoster::class)->post($bill);

    return $bill->fresh();
}

/**
 * The line a document posted to the agency's VAT account: the one a return
 * lists, and the one a reviewer ticks.
 */
function frsRefVatLineId(Bill|Invoice $document, ?TaxAgency $agency = null): int
{
    return (int) JournalLine::query()
        ->where('journal_entry_id', $document->journal_entry_id)
        ->where('account_id', ($agency ?? test()->agency)->payable_account_id)
        ->sole()
        ->id;
}

/**
 * A draft return for January to March 2026.
 *
 * @param  int[]  $outside  lines ticked as outside the scheme
 * @param  int[]  $excluded  lines left off the return
 */
function frsRefDraft(array $outside = [], array $excluded = [], ?TaxAgency $agency = null): TaxReturn
{
    return app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => ($agency ?? test()->agency)->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'excluded_journal_line_ids' => $excluded,
        'outside_scheme_journal_line_ids' => $outside,
    ]);
}

/**
 * Why a delete was refused: each blocker, in order.
 *
 * @return list<DeletionBlocker>
 */
function frsRefBlockers(Bill|Invoice $document): array
{
    try {
        test()->deleter->delete($document, 'Entered by mistake');
    } catch (DeletionBlockedException $e) {
        return $e->blockers;
    }

    test()->fail('The delete was not refused.');
}

/*
|--------------------------------------------------------------------------
| Deleting a transaction
|--------------------------------------------------------------------------
*/

it('un-ticks a deleted document on a draft return and leaves the rest of both lists alone', function () {
    frsRefInvoice('2026-02-10', 1000000);
    $capital = frsRefBill('2026-02-03', 500000);
    $van = frsRefBill('2026-02-17', 300000);
    $leftOff = frsRefBill('2026-03-02', 10000);

    $capitalLine = frsRefVatLineId($capital);
    $vanLine = frsRefVatLineId($van);
    $leftOffLine = frsRefVatLineId($leftOff);

    $draft = frsRefDraft(outside: [$capitalLine, $vanLine], excluded: [$leftOffLine]);

    // £1,000 + £600 of input VAT reclaimed outside the scheme.
    expect(app(TaxReturnCalculator::class)->forReturn($draft)->flatRate->outsideInputVatCents())->toBe(160000);

    $this->deleter->delete($capital, 'Entered twice');

    $draft->refresh();

    expect(Bill::withTrashed()->whereKey($capital->id)->exists())->toBeFalse()
        ->and(JournalLine::query()->whereKey($capitalLine)->exists())->toBeFalse()
        ->and($draft->outside_scheme_journal_line_ids)->toBe([$vanLine])
        ->and($draft->excluded_journal_line_ids)->toBe([$leftOffLine])
        ->and(app(TaxReturnCalculator::class)->forReturn($draft)->flatRate->outsideInputVatCents())->toBe(60000);

    // The other list is cleaned the same way, and the tick that is left stays.
    $this->deleter->delete($leftOff, 'Entered twice');

    $draft->refresh();

    expect($draft->excluded_journal_line_ids)->toBe([])
        ->and($draft->outside_scheme_journal_line_ids)->toBe([$vanLine]);

    // What is left files as the reviewer set it up: the van is reclaimed in Box 4.
    $filed = app(TaxReturnFiler::class)->file($draft);

    expect($filed->status)->toBe(TaxReturnStatus::Filed)
        ->and($filed->vat_boxes['box4'])->toBe(60000)
        ->and($filed->flat_rate['outside_input_vat_cents'])->toBe(60000)
        ->and($filed->flat_rate['input_vat_not_reclaimed_cents'])->toBe(0);
});

it('refuses to delete a document a filed return ticked outside the scheme until the return is voided', function () {
    frsRefInvoice('2026-02-10', 1000000);
    $capital = frsRefBill('2026-02-03', 500000);
    $capitalLine = frsRefVatLineId($capital);

    $filed = app(TaxReturnFiler::class)->file(frsRefDraft(outside: [$capitalLine]));

    $messages = array_map(fn (DeletionBlocker $blocker): string => $blocker->message, frsRefBlockers($capital));

    expect(implode(' ', $messages))->toContain("Filed tax return {$filed->tax_return_no} includes this transaction.")
        ->and(Bill::query()->whereKey($capital->id)->exists())->toBeTrue()
        ->and(JournalLine::query()->whereKey($capitalLine)->exists())->toBeTrue()
        ->and($filed->fresh()->outside_scheme_journal_line_ids)->toBe([$capitalLine]);

    app(TaxReturnFiler::class)->void($filed->fresh(), 'Filed too early');
    $this->deleter->delete($capital->fresh(), 'Entered by mistake');

    expect(Bill::withTrashed()->whereKey($capital->id)->exists())->toBeFalse();
});

it('refuses on the tick alone, for a line the filed return did not take into its snapshot', function () {
    frsRefInvoice('2026-02-10', 1000000);

    // Dated after the period: the return neither lists nor locks it, but its
    // list of ticks names the line (the API saves whatever ids it is given).
    $later = frsRefBill('2026-04-10', 500000);
    $laterLine = frsRefVatLineId($later);

    $filed = app(TaxReturnFiler::class)->file(frsRefDraft(outside: [$laterLine]));

    expect($filed->lines()->where('journal_line_id', $laterLine)->exists())->toBeFalse();

    $blockers = frsRefBlockers($later);

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0]->message)->toContain("Filed tax return {$filed->tax_return_no} includes this transaction.")
        ->and($blockers[0]->url)->toBe(route('tax-returns.show', ['company' => $this->company->slug, 'tax_return' => $filed->id]))
        ->and(Bill::query()->whereKey($later->id)->exists())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Deleting or merging one of the scheme's accounts
|--------------------------------------------------------------------------
*/

it('will not delete an account the scheme posts to', function (string $column) {
    $account = Account::query()->findOrFail($this->agency->getAttribute($column));
    $account->forceFill(['is_active' => false])->save();

    $action = app(DeleteListRecord::class);
    $messages = array_map(fn (DeletionBlocker $blocker): string => $blocker->message, $action->blockers($account));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('It is still used (tax agencies).');

    expect(fn () => $action->handle($account, $this->owner))->toThrow(DeletionBlockedException::class);

    expect(Account::query()->whereKey($account->id)->exists())->toBeTrue()
        ->and($this->agency->fresh()->getAttribute($column))->toBe($account->id);
})->with(['flat_rate_income_account_id', 'flat_rate_expense_account_id']);

it('moves the agency onto the surviving account when a scheme account is merged away', function () {
    $incomeId = $this->agency->flat_rate_income_account_id;
    $loser = $this->agency->flatRateExpenseAccount;
    $survivor = app(SaveAccount::class)->handle([
        'code' => '6195',
        'name' => 'VAT not recoverable',
        'subtype' => AccountSubtype::Expense->value,
        'is_active' => true,
    ]);

    app(MergeAccounts::class)->handle($loser, $survivor);

    $agency = $this->agency->fresh();

    expect($agency->flat_rate_expense_account_id)->toBe($survivor->id)
        ->and($agency->flat_rate_income_account_id)->toBe($incomeId)
        ->and($loser->fresh()->trashed())->toBeTrue();

    // The next return posts the input VAT it does not reclaim to the survivor.
    frsRefInvoice('2026-02-10', 1000000);
    frsRefBill('2026-02-03', 100000);

    $filed = app(TaxReturnFiler::class)->file(frsRefDraft(agency: $agency));
    $entry = JournalEntry::query()->with('lines')->findOrFail($filed->adjustment_journal_entry_id);

    expect((int) $entry->lines->where('account_id', $survivor->id)->sum('debit_cents'))->toBe(20000)
        ->and($entry->lines->where('account_id', $loser->id))->toBeEmpty();
});

/*
|--------------------------------------------------------------------------
| Backing up and restoring
|--------------------------------------------------------------------------
*/

it('restores a scheme agency and its filed return onto the copy\'s own accounts and lines', function () {
    Storage::fake('local');
    Storage::fake('public');

    frsRefInvoice('2026-02-10', 1000000);
    $capital = frsRefBill('2026-02-03', 500000);
    frsRefBill('2026-02-17', 100000);

    $filed = app(TaxReturnFiler::class)->file(frsRefDraft(outside: [frsRefVatLineId($capital)]));

    $trace = BackupRoundTrip::restore(BackupRoundTrip::bundle($this->company), $this->owner);
    $copy = Company::query()->withoutGlobalScopes()->findOrFail($trace->companyId);

    // Read and act on the copy as its owner would: every lookup below is scoped to it.
    app()->instance('current_company', $copy);

    $agency = TaxAgency::query()->whereNotNull('flat_rate_scheme')->sole();
    $return = TaxReturn::query()->where('tax_return_no', $filed->tax_return_no)->sole();
    $copyCapital = Bill::query()->where('bill_no', $capital->bill_no)->sole();

    expect($copy->id)->not->toBe($this->company->id)
        ->and($agency->flat_rate_scheme)->toEqual($this->agency->flat_rate_scheme)
        ->and($agency->flat_rate_income_account_id)->not->toBe($this->agency->flat_rate_income_account_id)
        ->and($agency->flat_rate_expense_account_id)->not->toBe($this->agency->flat_rate_expense_account_id)
        ->and($agency->flatRateIncomeAccount?->name)->toBe(SaveTaxAgency::FLAT_RATE_INCOME_ACCOUNT_NAME)
        ->and($agency->flatRateExpenseAccount?->name)->toBe(SaveTaxAgency::FLAT_RATE_EXPENSE_ACCOUNT_NAME)
        ->and($return->outside_scheme_journal_line_ids)->toBe([frsRefVatLineId($copyCapital, $agency)])
        ->and($return->flat_rate)->toEqual($filed->flat_rate)
        ->and($return->vat_boxes)->toEqual($filed->vat_boxes);

    // The copy works: the period re-files to the same figures, which takes the
    // tick landing on the copy's own bill, and the entry posting to the copy's
    // own accounts (a line on another organization's account is refused).
    app(TaxReturnFiler::class)->void($return, 'Filing again');

    $again = app(TaxReturnFiler::class)->file(frsRefDraft(outside: $return->outside_scheme_journal_line_ids, agency: $agency));
    $entry = JournalEntry::query()->with('lines')->findOrFail($again->adjustment_journal_entry_id);

    expect($again->flat_rate)->toEqual($filed->flat_rate)
        ->and($again->vat_boxes)->toEqual($filed->vat_boxes)
        ->and($again->vat_boxes['box4'])->toBe(100000)
        ->and((int) $entry->lines->where('account_id', $agency->flat_rate_expense_account_id)->sum('debit_cents'))->toBe(20000)
        ->and((int) $entry->lines->where('account_id', $agency->flat_rate_income_account_id)->sum('credit_cents'))->toBe(2000);
});

it('backs up and restores an organization on the scheme completely', function () {
    Storage::fake('local');
    Storage::fake('public');

    frsRefInvoice('2026-02-10', 1000000);
    $capital = frsRefBill('2026-02-03', 500000);
    frsRefBill('2026-02-17', 100000);

    app(TaxReturnFiler::class)->file(frsRefDraft(outside: [frsRefVatLineId($capital)]));

    // A draft for the next quarter, ticks and all.
    $later = frsRefBill('2026-04-10', 400000);
    app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => '2026-04-01',
        'period_end' => '2026-06-30',
        'outside_scheme_journal_line_ids' => [frsRefVatLineId($later)],
    ]);

    app()->forgetInstance('current_company');

    BackupRoundTrip::assertCompleteRoundTrip($this->company);
});
