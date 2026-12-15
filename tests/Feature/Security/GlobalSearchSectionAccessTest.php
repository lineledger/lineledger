<?php

use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\GlobalSearch;
use App\Support\SiteSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;

/**
 * Global search returns only the result groups whose pages the searcher can
 * open — the sections EnsureSectionAccess checks for those pages (R07, audit
 * D7Security-06: it used to return every section's records to any member).
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    URL::defaults(['company' => $this->company->slug]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('returns every group to an owner', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);

    expect(array_keys(app(GlobalSearch::class)->search('zz', $owner)))->toEqualCanonicalizing([
        'invoices', 'sales_receipts', 'credit_memos', 'receipts', 'estimates', 'sales_orders',
        'bills', 'bill_payments', 'expenses', 'cheques', 'payroll_cheques', 'vendor_credits',
        'purchase_orders', 'deposits', 'transfers', 'journal_entries', 'contacts', 'accounts',
        'items', 'tax_returns',
    ]);
});

it('returns only the groups a one-section member can open', function (Section $section, array $groups) {
    $member = customSectionsMember($this->company, [$section]);

    expect(array_keys(app(GlobalSearch::class)->search('zz', $member)))->toEqualCanonicalizing($groups);
})->with([
    'customers' => [Section::Customers, ['invoices', 'sales_receipts', 'credit_memos', 'receipts', 'estimates', 'sales_orders', 'contacts']],
    'vendors' => [Section::Vendors, ['bills', 'bill_payments', 'expenses', 'vendor_credits', 'purchase_orders', 'contacts']],
    'employees' => [Section::Employees, ['bills', 'contacts']],
    'banking' => [Section::Banking, ['cheques', 'deposits', 'transfers']],
    'accounting' => [Section::Accounting, ['journal_entries', 'accounts']],
    'reports' => [Section::Reports, ['accounts', 'tax_returns']],
    'lists' => [Section::Lists, ['items', 'contacts']],
    'payroll' => [Section::Payroll, ['payroll_cheques']],
    'inventory' => [Section::Inventory, []],
    'inbox' => [Section::Inbox, []],
    'fundraising' => [Section::Fundraising, []],
    'documents' => [Section::Documents, []],
    'settings' => [Section::Settings, []],
]);

it('lists only the contacts whose role the searcher can open, linking to a page they can reach', function () {
    Contact::create(['display_name' => 'Zephyr Customer', 'is_customer' => true]);
    Contact::create(['display_name' => 'Zephyr Vendor', 'is_vendor' => true]);
    Contact::create(['display_name' => 'Zephyr Employee', 'is_employee' => true]);

    $member = customSectionsMember($this->company, [Section::Customers]);
    $contacts = app(GlobalSearch::class)->search('Zephyr', $member)['contacts'];

    // The customer's AR statement is a Reports page this member can't open,
    // so the result falls back to the customer list.
    expect($contacts->pluck('label')->all())->toBe(['Zephyr Customer'])
        ->and($contacts->first()->url)->toBe(route('customers.index'));
});

it('shows vendor bills to Vendors members and reimbursements to Employees members', function () {
    $contact = Contact::create(['display_name' => 'Payee', 'is_vendor' => true, 'is_employee' => true]);

    foreach ([['ZB-1', BillType::Vendor], ['ZR-1', BillType::Reimbursement]] as [$no, $type]) {
        Bill::create([
            'contact_id' => $contact->id,
            'bill_type' => $type,
            'bill_no' => $no,
            'bill_date' => CarbonImmutable::create(2026, 5, 1),
            'due_date' => CarbonImmutable::create(2026, 5, 31),
        ]);
    }

    $vendors = customSectionsMember($this->company, [Section::Vendors]);
    $employees = customSectionsMember($this->company, [Section::Employees]);

    $search = app(GlobalSearch::class);

    expect($search->search('ZB', $vendors)['bills']->pluck('label')->all())->toBe(['ZB-1'])
        ->and($search->search('ZR', $vendors)['bills'])->toBeEmpty()
        ->and($search->search('ZR', $employees)['bills']->pluck('label')->all())->toBe(['ZR-1'])
        ->and($search->search('ZB', $employees)['bills'])->toBeEmpty();
});

it('hides a group when the site admin has switched its section off, even from an owner', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);

    SiteSettings::set('disabled_sections', [Section::Banking->value]);

    $groups = array_keys(app(GlobalSearch::class)->search('zz', $owner));

    expect($groups)->not->toContain('cheques')
        ->and($groups)->not->toContain('deposits')
        ->and($groups)->toContain('invoices');
});

it('matches a document-posted journal entry on its text only for a member who cannot open that document', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);

    $cheque = Cheque::create([
        'bank_account_id' => Account::query()->where('code', '1000')->firstOrFail()->id,
        'cheque_no' => 'DD',
        'cheque_date' => '2026-10-27',
        'payee_name' => 'Fortis BC',
        'amount_cents' => 440544,
    ]);

    JournalEntry::create([
        'entry_no' => 'JE-001324',
        'entry_date' => '2026-10-27',
        'memo' => 'Cheque DD — Fortis BC',
        'source_type' => Cheque::class,
        'source_id' => $cheque->id,
    ]);

    $accountant = customSectionsMember($this->company, [Section::Accounting]);
    $search = app(GlobalSearch::class);

    // The owner gets the cheque itself; its entry would only repeat it.
    expect($search->search('fortis', $owner)['journal_entries'])->toBeEmpty()
        ->and($search->search('fortis', $owner)['cheques'])->toHaveCount(1)
        // No cheque row stands for it here, so the entry is the way in.
        ->and($search->search('fortis', $accountant)['journal_entries']->pluck('label')->all())->toBe(['JE-001324']);
});
