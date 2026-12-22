<?php

use App\Actions\Companies\LockBooksThrough;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Asset;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceState;
use App\Models\User;
use App\Support\Navigation\SidebarNavCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    app()->forgetInstance('current_company');

    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->companyAs = function (CompanyRole $role): Company {
        $company = Company::factory()->create();
        $company->members()->attach($this->user, ['role' => $role->value]);
        app()->instance('current_company', $company);

        return $company;
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

$routes = [
    'opening-balances.index',
    'opening-balances.trial-balance',
    'opening-balances.receivables',
    'opening-balances.payables',
    'opening-balances.cheques',
    'opening-balances.deposits',
];

it('lets the owner reach every workspace page', function () use ($routes) {
    $company = ($this->companyAs)(CompanyRole::Owner);

    foreach ($routes as $route) {
        $this->get(route($route, ['company' => $company->slug]))->assertOk();
    }
});

it('refuses every non-owner role on every workspace page', function () use ($routes) {
    foreach ([CompanyRole::Admin, CompanyRole::Accountant, CompanyRole::Custom] as $role) {
        $company = ($this->companyAs)($role);

        foreach ($routes as $route) {
            $this->get(route($route, ['company' => $company->slug]))->assertForbidden();
        }

        $this->get(route('opening-balances.template', ['company' => $company->slug, 'step' => 'trial_balance']))
            ->assertForbidden();
    }
});

it('refuses a non-member mounting the component directly', function () {
    $victim = Company::factory()->create();

    Livewire::test('pages::opening-balances.index', ['company' => $victim])
        ->assertForbidden();
});

it('creates the workspace state with a default as-of date on first visit', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);

    expect(OpeningBalanceState::for($company))->toBeNull();

    Livewire::test('pages::opening-balances.index', ['company' => $company])->assertOk();

    $state = OpeningBalanceState::for($company);
    expect($state)->not->toBeNull();
    expect($state->as_of_date->toDateString())
        ->toBe(OpeningBalanceState::defaultAsOfDate($company)->toDateString());
});

it('saves a trial balance cell and applies it to the books immediately', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);

    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $bank = Account::query()->where('code', '1000')->firstOrFail();

    $page = Livewire::test('pages::opening-balances.trial-balance', ['company' => $company])
        ->set('newAccountId', $bank->id)
        ->set('newDebit', '1,000.00')
        ->call('addRow')
        ->assertHasNoErrors();

    $state = OpeningBalanceState::for($company)->refresh();
    expect($state->rows()->count())->toBe(1);
    expect($state->journal_entry_id)->not->toBeNull();

    $entry = JournalEntry::withoutGlobalScopes()->find($state->journal_entry_id);
    expect($entry->lines->firstWhere('account_id', $bank->id)->debit_cents)->toBe(100000);

    // Edit the cell — the same entry reposts to the new figure.
    $page->set('d.'.$bank->id, '750.00');

    expect($entry->refresh()->lines()->where('account_id', $bank->id)->first()->debit_cents)->toBe(75000);
});

it('saves a customer balance typed on the receivables grid', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    $page = Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('bal.'.$customer->id, '1,000.00');

    $invoice = Invoice::query()
        ->where('contact_id', $customer->id)
        ->where('is_opening_balance', true)
        ->first();

    expect($invoice)->not->toBeNull();
    expect((int) $invoice->total_cents)->toBe(100000);

    // Plain integers and negatives (credits) work too.
    $page->set('bal.'.$customer->id, '750');
    expect((int) $invoice->fresh()->total_cents)->toBe(75000);

    $page->set('bal.'.$customer->id, '-25.50');
    expect($invoice->fresh()->voided_at)->not->toBeNull();
    expect((int) CreditMemo::query()->where('contact_id', $customer->id)->whereNull('voided_at')->value('total_cents'))->toBe(2550);
});

it('names the opening document before the balance is typed', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        // Document number first — nothing exists to rename yet, so it is held.
        ->set('doc.'.$customer->id, 'INV 27/10020')
        ->assertSet('doc.'.$customer->id, 'INV 27/10020')
        // …then the balance, which creates the document under that number.
        ->set('bal.'.$customer->id, '1,000.00');

    $invoice = Invoice::query()->where('contact_id', $customer->id)->where('is_opening_balance', true)->firstOrFail();

    expect($invoice->invoice_no)->toBe('INV 27/10020');
    expect((int) $invoice->total_cents)->toBe(100000);
});

it('renumbers an opening document already on the receivables grid', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    $page = Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('bal.'.$customer->id, '500.00');

    $invoice = Invoice::query()->where('contact_id', $customer->id)->firstOrFail();
    $entryId = $invoice->journal_entry_id;

    $page->set('doc.'.$customer->id, 'INV 27/10020');

    expect($invoice->fresh()->invoice_no)->toBe('INV 27/10020');
    expect($invoice->fresh()->journal_entry_id)->toBe($entryId);
});

it('does not auto-generate a colliding number for a company with imported invoices', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    // The back catalogue, imported so the newest row by id is not the highest.
    foreach (['INV 27/10052', 'INV 27/10020', 'INV 27/10019'] as $number) {
        Invoice::create([
            'contact_id' => Contact::factory()->customer()->create(['company_id' => $company->id])->id,
            'invoice_no' => $number,
            'invoice_date' => '2026-06-30',
            'due_date' => '2026-06-30',
            'status' => InvoiceStatus::Draft,
        ]);
    }

    $customer = Contact::factory()->customer()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('bal.'.$customer->id, '100.00');

    $invoice = Invoice::query()
        ->where('contact_id', $customer->id)
        ->where('is_opening_balance', true)
        ->firstOrFail();

    expect($invoice->invoice_no)->toBe('INV 27/10053');
});

it('refuses a document number another document already owns', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $first = Contact::factory()->customer()->create(['company_id' => $company->id]);
    $second = Contact::factory()->customer()->create(['company_id' => $company->id]);

    $page = Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('doc.'.$first->id, 'INV 27/10020')
        ->set('bal.'.$first->id, '100.00')
        ->set('bal.'.$second->id, '200.00');

    $secondInvoice = Invoice::query()->where('contact_id', $second->id)->firstOrFail();
    $before = $secondInvoice->invoice_no;

    $page->set('doc.'.$second->id, 'INV 27/10020');

    expect($secondInvoice->fresh()->invoice_no)->toBe($before);
});

it('names the opening bill before the balance is typed', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $vendor = Contact::factory()->vendor()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.payables', ['company' => $company])
        ->set('doc.'.$vendor->id, 'BILL-88213')
        ->set('bal.'.$vendor->id, '425.00');

    expect(Bill::query()->where('contact_id', $vendor->id)->value('bill_no'))->toBe('BILL-88213');
});

it('imports opening customer balances with their document numbers', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    Contact::factory()->customer()->create(['company_id' => $company->id, 'display_name' => 'Acme Landscaping']);

    $csv = "customer_display_name,document_no,balance\nAcme Landscaping,INV 27/10020,1250.00\n";

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('ar.csv', $csv))
        ->call('previewImport')
        ->assertHasNoErrors()
        ->call('runImport');

    expect(Invoice::query()->where('is_opening_balance', true)->value('invoice_no'))->toBe('INV 27/10020');
});

it('still imports opening customer balances without the optional column', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    Contact::factory()->customer()->create(['company_id' => $company->id, 'display_name' => 'Acme Landscaping']);

    $csv = "customer_display_name,balance\nAcme Landscaping,1250.00\n";

    Livewire::test('pages::opening-balances.receivables', ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('ar.csv', $csv))
        ->call('previewImport')
        ->assertHasNoErrors()
        ->call('runImport');

    expect((int) Invoice::query()->where('is_opening_balance', true)->value('total_cents'))->toBe(125000);
});

it('saves a vendor balance typed on the payables grid', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $vendor = Contact::factory()->vendor()->create(['company_id' => $company->id]);

    Livewire::test('pages::opening-balances.payables', ['company' => $company])
        ->set('bal.'.$vendor->id, '425.00');

    expect((int) Bill::query()->where('contact_id', $vendor->id)->where('is_opening_balance', true)->value('total_cents'))->toBe(42500);
});

it('imports a trial balance CSV through the page and applies it', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    $csv = "account_code,debit,credit\n1000,1250.00,\n1300,180.00,\n2700,,1430.00\n";

    Livewire::test('pages::opening-balances.trial-balance', ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('tb.csv', $csv))
        ->call('previewImport')
        ->assertHasNoErrors()
        ->call('runImport');

    $state = OpeningBalanceState::for($company)->refresh();
    expect($state->rows()->count())->toBe(3);
    expect($state->journal_entry_id)->not->toBeNull();

    $entry = JournalEntry::withoutGlobalScopes()->find($state->journal_entry_id);
    expect($entry->totalDebitsCents())->toBe(143000);
    expect($entry->isBalanced())->toBeTrue();
});

it('imports a fixed-asset CSV that Excel saved with a byte-order mark', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    $csv = "\u{FEFF}asset_no,name,asset_account_code,acquired_date,in_service_date,cost\nFA-1,Laptop,1500,2023-11-15,2023-11-15,350.00\n";

    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('openExtraImport', 'fixed_assets')
        ->set('importFile', UploadedFile::fake()->createWithContent('assets.csv', $csv))
        ->call('previewImport')
        ->assertSet('importErrors', [])
        ->call('runImport')
        ->assertSet('importErrors', []);

    expect(Asset::query()->where('asset_no', 'FA-1')->value('cost_cents'))->toBe(35000);
});

it('imports opening inventory quantities through the workspace dialog', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    Item::factory()->tracked()->create(['company_id' => $company->id, 'sku' => 'WIDGET-1', 'name' => 'Widget']);

    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('openExtraImport', 'inventory')
        ->set('importFile', UploadedFile::fake()->createWithContent('stock.csv', "sku,qty_on_hand,unit_cost\nWIDGET-1,4,2.50\n"))
        ->call('previewImport')
        ->assertSet('importErrors', [])
        ->assertSee('WIDGET-1 — Widget')
        ->call('runImport')
        ->assertSet('importErrors', [])
        ->assertSet('importPreviewRows', null);
});

it('shows a CSV missing a required column as an error, not a server error', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    $csv = "Asset Number,name,asset_account_code,acquired_date,cost\nFA-1,Laptop,1500,2023-11-15,350.00\n";

    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('openExtraImport', 'fixed_assets')
        ->set('importFile', UploadedFile::fake()->createWithContent('assets.csv', $csv))
        ->call('previewImport')
        ->assertSet('importErrors', [['row' => 0, 'message' => 'CSV is missing required column(s): asset_no']])
        ->call('runImport')
        ->assertSet('importErrors', [['row' => 0, 'message' => 'CSV is missing required column(s): asset_no']]);

    expect(Asset::query()->count())->toBe(0);
});

it('shows a file it cannot read as an error on every other import dialog', function (string $page) {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    $errors = Livewire::test("pages::{$page}", ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('wrong.csv', "Something,Else\n1,2\n"))
        ->call('previewImport')
        ->get('importErrors');

    expect($errors)->toHaveCount(1)
        ->and($errors[0]['row'])->toBe(0)
        ->and($errors[0]['message'])->toContain('CSV is missing required column(s)');
})->with([
    'opening-balances.trial-balance', 'opening-balances.receivables', 'opening-balances.payables',
    'opening-balances.cheques', 'opening-balances.deposits',
    'settings.lists.items', 'settings.lists.item-categories',
]);

it('warns in the dialog when the dates in a file could be read another way', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    Livewire::test('pages::opening-balances.cheques', ['company' => $company])
        ->set('importFile', UploadedFile::fake()->createWithContent('cheques.csv', "bank_account_code,cheque_no,cheque_date,payee_name,amount\n1000,4021,05/06/2026,Acme Roofing,200.00\n"))
        ->call('previewImport')
        ->assertSee('Dates such as 05/06/2026 can be read two ways')
        ->assertSee('#4021 — Acme Roofing — May 6, 2026')
        ->call('runImport')
        ->assertSet('importErrors', []);

    expect(Cheque::query()->sole()->cheque_date->toDateString())->toBe('2026-05-06');
});

it('streams a CSV template for every workspace step', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);

    foreach (['trial_balance', 'customer_balances', 'vendor_balances', 'outstanding_cheques', 'deposits_in_transit', 'inventory', 'fixed_assets'] as $step) {
        $this->get(route('opening-balances.template', ['company' => $company->slug, 'step' => $step]))
            ->assertOk();
    }

    $this->get(route('opening-balances.template', ['company' => $company->slug, 'step' => 'nope']))
        ->assertNotFound();
});

it('shows the sidebar item to owners only', function () {
    $owned = ($this->companyAs)(CompanyRole::Owner);
    $keys = array_keys(SidebarNavCatalog::flattenKeys($owned, $this->user));
    expect($keys)->toContain('accounting.opening_balances');

    $accountantCompany = ($this->companyAs)(CompanyRole::Accountant);
    $keys = array_keys(SidebarNavCatalog::flattenKeys($accountantCompany, $this->user));
    expect($keys)->not->toContain('accounting.opening_balances');
});

it('blocks edits once finalized and reopens after un-finalize', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);
    $bank = Account::query()->where('code', '1000')->firstOrFail();

    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('finalize');

    $state = OpeningBalanceState::for($company)->refresh();
    expect($state->isFinalized())->toBeTrue();
    expect($company->refresh()->lock_date->toDateString())->toBe('2026-06-30');

    // A grid save is refused while finalized (no row lands).
    Livewire::test('pages::opening-balances.trial-balance', ['company' => $company])
        ->set('newAccountId', $bank->id)
        ->set('newDebit', '10.00')
        ->call('addRow');

    expect($state->rows()->count())->toBe(0);

    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('unfinalize');

    expect($state->refresh()->isFinalized())->toBeFalse();
    expect($company->refresh()->lock_date)->toBeNull();
});

it('keeps a later closing date when finalizing, and does not release it when un-finalizing', function (string $lock) {
    $company = ($this->companyAs)(CompanyRole::Owner);
    $company->update(['lock_date' => $lock]);
    $state = OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('finalize')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($params['slots']['text'], $lock));

    expect($state->refresh()->isFinalized())->toBeTrue()
        ->and($company->refresh()->lock_date->toDateString())->toBe($lock);

    $row = AccountingAuditLog::query()->where('action', AuditAction::PeriodLockChanged->value)->orderByDesc('sequence')->firstOrFail();
    expect($row->payload['from'])->toBe($lock)
        ->and($row->payload['to'])->toBe($lock);

    // The banner on the workspace states the same lock.
    $this->get(route('opening-balances.trial-balance', ['company' => $company->slug]))
        ->assertSee('locked through '.CarbonImmutable::parse($lock)->isoFormat('LL'));

    Livewire::test('pages::opening-balances.index', ['company' => $company])
        ->call('unfinalize')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($params['slots']['text'], $lock));

    expect($state->refresh()->isFinalized())->toBeFalse()
        ->and($company->refresh()->lock_date->toDateString())->toBe($lock);
})->with(['a later date' => '2026-09-30', 'the opening date itself' => '2026-06-30']);

it('puts back the earlier lock that finalizing replaced', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    $company->update(['lock_date' => '2025-12-31']);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    Livewire::test('pages::opening-balances.index', ['company' => $company])->call('finalize');
    expect($company->refresh()->lock_date->toDateString())->toBe('2026-06-30');

    Livewire::test('pages::opening-balances.index', ['company' => $company])->call('unfinalize');
    expect($company->refresh()->lock_date->toDateString())->toBe('2025-12-31');
});

it('leaves a lock someone moved after finalizing', function () {
    $company = ($this->companyAs)(CompanyRole::Owner);
    OpeningBalanceState::create(['company_id' => $company->id, 'as_of_date' => '2026-06-30']);

    Livewire::test('pages::opening-balances.index', ['company' => $company])->call('finalize');
    app(LockBooksThrough::class)->handle($company, CarbonImmutable::parse('2026-12-31'), 'test');
    Livewire::test('pages::opening-balances.index', ['company' => $company])->call('unfinalize');

    expect($company->refresh()->lock_date->toDateString())->toBe('2026-12-31');
});
