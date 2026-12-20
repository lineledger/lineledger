<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\RunHomeCurrencyAdjustment;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRestoreStatus;
use App\Jobs\RestoreCompanyDataJob;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyRestore;
use App\Models\Contact;
use App\Models\CurrencyRevaluation;
use App\Models\DeletedTransaction;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Backup\Verification\BackupVerifier;
use App\Services\Currency\ReversalForeignMemoBackfiller;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Backup\BackupRoundTrip;

/*
 * `app:upgrade` corrects the data of the organizations it finds. A backup made
 * before one of those corrections still holds the old data, so a restore makes
 * it for the copy, once the copy is in, and for no other organization.
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** A posted invoice of $100 CAD, or of US$10,000 at 1.35 for a US customer. */
function olderDataInvoice(string $no, Contact $customer, bool $usd = false, bool $post = true): Invoice
{
    $cents = $usd ? 1_000_000 : 10_000;
    $invoice = Invoice::create([
        'contact_id' => $customer->id, 'invoice_no' => $no, 'invoice_date' => '2026-03-01', 'due_date' => '2026-04-30',
        ...($usd ? ['currency_code' => 'USD', 'fx_rate' => '1.35'] : []),
    ]);
    $invoice->lines()->create([
        'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->value('id'),
        'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => $cents, 'line_subtotal_cents' => $cents,
        'line_tax_cents' => 0, 'line_total_cents' => $cents, 'line_order' => 0,
    ]);

    if ($post) {
        app(InvoicePoster::class)->post($invoice);
    }

    return $invoice->fresh();
}

/** A voided US-dollar invoice whose reversal has no foreign amounts, as voids wrote them before 1.4.0. */
function olderDataVoidedUsdInvoice(Company $company): Invoice
{
    app(EnableCompanyCurrency::class)->handle($company, 'USD');
    $invoice = olderDataInvoice('INV-USD', Contact::create(['display_name' => 'US Co', 'is_customer' => true, 'currency_code' => 'USD']), usd: true);

    app(InvoicePoster::class)->void($invoice, CarbonImmutable::parse('2026-03-10'));
    DB::table('journal_lines')->where('journal_entry_id', $invoice->fresh()->journalEntry->reversed_by_entry_id)->update([
        'currency_code' => null, 'fx_rate' => null, 'foreign_debit_cents' => 0, 'foreign_credit_cents' => 0,
    ]);

    return $invoice->fresh();
}

/** Posted US dollars left on an organization's US receivable account. */
function olderDataUsdReceivable(Company $company): int
{
    return (int) JournalLine::query()
        ->whereIn('account_id', DB::table('company_currencies')->where('company_id', $company->id)->where('currency_code', 'USD')->pluck('ar_account_id'))
        ->where('is_posted', true)
        ->sum(DB::raw('foreign_debit_cents - foreign_credit_cents'));
}

function olderDataCopyOf(Company $original): Company
{
    return Company::query()->whereKeyNot($original->id)->where('name', $original->name)->latest('id')->firstOrFail();
}

it('leaves no foreign units behind a document voided before 1.4', function (string $madeBy) {
    olderDataVoidedUsdInvoice($this->company);
    $zip = BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), $madeBy);

    $copy = Company::query()->findOrFail(BackupRoundTrip::restore($zip, $this->owner)->companyId);

    expect(olderDataUsdReceivable($copy))->toBe(0)
        // Only the copy is corrected: the other organizations wait for app:upgrade.
        ->and(olderDataUsdReceivable($this->company))->toBe(1_000_000);

    app()->instance('current_company', $copy);
    $adjustment = app(RunHomeCurrencyAdjustment::class)->handle($copy, CarbonImmutable::parse('2026-03-31'), ['USD' => '1.40']);

    expect($adjustment)->toBeNull()
        ->and(CurrencyRevaluation::query()->count())->toBe(0);
})->with(['1.1.0', '1.3.0', '1.4.0-rc.1']);

it('opens an invoice whose customer was deleted before 1.5, and finishes the other deletes', function (string $madeBy) {
    $customer = Contact::create(['display_name' => 'Gone But Billed', 'is_customer' => true]);
    $posted = olderDataInvoice('INV-100', $customer);
    $draft = olderDataInvoice('INV-101', $customer, post: false);
    $unused = Contact::create(['display_name' => 'Never Used', 'is_customer' => true]);

    foreach (['contacts' => [$customer->id, $unused->id], 'invoices' => [$draft->id]] as $table => $ids) {
        DB::table($table)->whereIn('id', $ids)->update(['deleted_at' => '2026-03-05 10:00:00']);
    }

    $zip = BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), $madeBy);
    $copy = Company::query()->findOrFail(BackupRoundTrip::restore($zip, $this->owner)->companyId);

    $contacts = DB::table('contacts')->where('company_id', $copy->id)->get()->keyBy('display_name');
    $copied = DB::table('invoices')->where('company_id', $copy->id)->get()->keyBy('invoice_no');

    expect($contacts->keys()->all())->toBe(['Gone But Billed'])
        ->and($contacts['Gone But Billed']->deleted_at)->toBeNull()
        ->and((bool) $contacts['Gone But Billed']->is_active)->toBeFalse()
        ->and($copied->keys()->all())->toBe(['INV-100'])
        ->and(DeletedTransaction::query()->withoutGlobalScopes()->where('company_id', $copy->id)->pluck('document_number')->all())->toBe(['INV-101'])
        ->and(Artisan::call('audit:verify', ['company' => $copy->id, '--full' => true, '--no-alert' => true]))->toBe(0)
        // The organization it was made from is not touched.
        ->and(DB::table('contacts')->where('company_id', $this->company->id)->whereNotNull('deleted_at')->count())->toBe(2)
        ->and(DB::table('invoices')->where('id', $posted->id)->exists())->toBeTrue();

    app()->forgetInstance('current_company');
    $this->actingAs($this->owner)
        ->get(route('invoices.show', ['company' => $copy->slug, 'invoice' => $copied['INV-100']->id]))
        ->assertOk()
        ->assertSee('Gone But Billed');
})->with(['1.3.0', '1.4.0']);

it('gives a deposit from before 1.1 its own memo in the bank register', function () {
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $deposit = Deposit::create(['deposit_no' => 'DEP-1', 'bank_account_id' => $bank->id, 'deposit_date' => '2026-03-02', 'memo' => 'March rent', 'total_cents' => 5_000]);
    $deposit->lines()->create([
        'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->value('id'),
        'description' => 'Rent', 'amount_cents' => 5_000, 'line_order' => 0,
    ]);
    app(DepositPoster::class)->post($deposit->fresh());
    DB::table('journal_lines')->where('journal_entry_id', $deposit->fresh()->journal_entry_id)->where('account_id', $bank->id)->update(['memo' => 'Deposit']);

    $memos = fn (string $madeBy): array => JournalLine::query()
        ->whereIn('journal_entry_id', JournalEntry::query()->withoutGlobalScopes()
            ->where('company_id', BackupRoundTrip::restore(BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), $madeBy), $this->owner)->companyId)
            ->select('id'))
        ->where('debit_cents', '>', 0)->pluck('memo')->all();

    expect($memos('1.0.0'))->toBe(['Deposit: March rent'])
        ->and($memos('1.1.0'))->toBe(['Deposit']);
});

it('runs only the corrections the backup predates', function (string $madeBy, array $runs, array $leaves) {
    $zip = BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), $madeBy);
    BackupRoundTrip::restore($zip, $this->owner);

    $restore = CompanyRestore::query()->latest('id')->firstOrFail();
    $commands = array_column($restore->step_results['_corrections'], 'command');

    expect(array_values(array_intersect($commands, [...$runs, ...$leaves])))->toBe($runs)
        ->and($restore->failedCorrections())->toBe([]);
})->with(function (): Generator {
    $bank = ['banking:backfill-line-memos', 'banking:backfill-reconciliation-stamps'];
    $memos = ['currency:backfill-reversal-memos'];
    $deletes = ['deletions:purge-soft-deleted'];
    // The import itself encrypts and gives roles, whatever the version.
    $never = ['backup:repair-encrypted-columns', 'access:sync-roles'];

    yield 'before all of them' => ['1.0.0', [...$bank, ...$memos, ...$deletes], $never];
    yield '1.1.0' => ['1.1.0', [...$memos, ...$deletes], [...$bank, ...$never]];
    yield '1.4.0' => ['1.4.0', $deletes, [...$bank, ...$memos, ...$never]];
    yield '1.5.8' => ['1.5.8', [], [...$bank, ...$memos, ...$deletes, ...$never]];
    yield 'a version nobody can read' => ['unknown', [...$bank, ...$memos, ...$deletes], $never];
});

it('still finds an older restore exact with --verify, and corrects it afterwards', function () {
    olderDataVoidedUsdInvoice($this->company);
    $customer = Contact::create(['display_name' => 'Gone But Billed', 'is_customer' => true]);
    olderDataInvoice('INV-100', $customer);
    DB::table('contacts')->where('id', $customer->id)->update(['deleted_at' => '2026-03-05 10:00:00']);

    $zip = BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), '1.3.0');
    app()->forgetInstance('current_company');

    // Nothing the trial restore does stays, the corrections included.
    $report = app(BackupVerifier::class)->verify($zip);
    expect($report->passed())->toBeTrue('Verification failed:'.BackupRoundTrip::failures($report))
        ->and(Company::query()->where('name', $this->company->name)->count())->toBe(1);

    $this->artisan('backup:import', ['file' => $zip, '--owner' => $this->owner->id, '--verify' => true])
        ->expectsOutputToContain('verified.')
        ->doesntExpectOutputToContain('FAILED')
        ->assertSuccessful();

    $copy = olderDataCopyOf($this->company);

    expect(olderDataUsdReceivable($copy))->toBe(0)
        ->and(DB::table('contacts')->where('company_id', $copy->id)->whereNotNull('deleted_at')->count())->toBe(0);
});

it('keeps the restore, makes the other corrections and says so when one fails', function () {
    Exceptions::fake();
    olderDataVoidedUsdInvoice($this->company);
    DB::table('contacts')->insert(['company_id' => $this->company->id, 'display_name' => 'Never Used', 'is_customer' => true, 'deleted_at' => '2026-03-05 10:00:00', 'created_at' => now(), 'updated_at' => now()]);
    $zip = BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), '1.3.0');

    $this->mock(ReversalForeignMemoBackfiller::class)->shouldReceive('backfill')->andThrow(new RuntimeException('Lock wait timeout'));

    $this->artisan('backup:import', ['file' => $zip, '--owner' => $this->owner->id, '--sync' => true])
        ->expectsOutputToContain('currency:backfill-reversal-memos')
        ->expectsOutputToContain('app:upgrade')
        ->assertSuccessful();

    $restore = CompanyRestore::query()->latest('id')->firstOrFail();

    expect($restore->status)->toBe(CompanyRestoreStatus::Completed)
        ->and($restore->company_id)->not->toBeNull()
        ->and($restore->failedCorrections())->toBe(['currency:backfill-reversal-memos'])
        ->and(DB::table('contacts')->where('company_id', $restore->company_id)->where('display_name', 'Never Used')->exists())->toBeFalse();

    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'Lock wait timeout'));

    Livewire::actingAs($this->owner)->test('pages::companies.restore')
        ->set('mode', 'status')
        ->assertOk();
});

it('calls a restore complete when its worker is stopped during the corrections', function () {
    $company = Company::factory()->create();
    $restore = CompanyRestore::factory()->create([
        'requested_by_user_id' => $this->owner->id,
        'company_id' => $company->id,
        'status' => CompanyRestoreStatus::Running,
        'step_results' => ['_corrections' => [
            ['command' => 'banking:backfill-line-memos', 'ok' => true],
            ['command' => 'deletions:purge-soft-deleted', 'ok' => false],
        ]],
    ]);

    (new RestoreCompanyDataJob($restore))->failed(new RuntimeException('The job has timed out.'));

    expect($restore->fresh()->status)->toBe(CompanyRestoreStatus::Completed)
        ->and($restore->fresh()->failedCorrections())->toBe(['deletions:purge-soft-deleted']);

    // Nothing came in: that one did fail.
    $empty = CompanyRestore::factory()->create(['company_id' => null, 'status' => CompanyRestoreStatus::Running]);
    (new RestoreCompanyDataJob($empty))->failed(new RuntimeException('The job has timed out.'));

    expect($empty->fresh()->status)->toBe(CompanyRestoreStatus::Failed);
});
