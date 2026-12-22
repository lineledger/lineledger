<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\GridPreference;
use App\Models\Invoice;
use App\Models\User;
use App\Services\GlobalSearch;
use App\Support\Access\Grant;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
 * A customer's account number: the organization's own reference for them,
 * such as their ID in an online store (contacts.account_no, the column a
 * vendor's account number already uses). Entered on the customer form, shown
 * in an optional list column, and found by the list's search and global search.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);

    app()->instance('current_company', $this->company);
    URL::defaults(['company' => $this->company->slug]);

    $this->page = fn (?User $user = null) => Livewire::actingAs($user ?? $this->owner)
        ->test('pages::customers.index', ['company' => $this->company]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

// ---- the form -----------------------------------------------------------------

it('saves the account number on a new customer and shows it when the customer is edited', function () {
    ($this->page)()
        ->call('openCreate')
        ->assertSee(__('Your own reference for this customer, such as their ID in your online store.'))
        ->set('f_display_name', 'Acme Studios')
        ->set('f_account_no', ' WC-1042 ')
        ->call('save')
        ->assertHasNoErrors();

    $customer = Contact::query()->where('display_name', 'Acme Studios')->firstOrFail();
    expect($customer->account_no)->toBe('WC-1042')
        ->and($customer->is_customer)->toBeTrue();

    ($this->page)()
        ->call('openEdit', $customer->id)
        ->assertSet('f_account_no', 'WC-1042')
        ->set('f_account_no', 'WC-2077')
        ->call('save')
        ->assertHasNoErrors();

    expect($customer->fresh()->account_no)->toBe('WC-2077');
});

it('clears the account number when the field is emptied, and keeps a plain 0', function () {
    $customer = Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042']);

    ($this->page)()->call('openEdit', $customer->id)->set('f_account_no', '0')->call('save')->assertHasNoErrors();
    expect($customer->fresh()->account_no)->toBe('0');

    ($this->page)()->call('openEdit', $customer->id)->assertSet('f_account_no', '0')->set('f_account_no', '   ')->call('save')->assertHasNoErrors();
    expect($customer->fresh()->account_no)->toBeNull();
});

it('keeps the account number when another field is edited, and starts the next new customer blank', function () {
    $customer = Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042']);

    ($this->page)()
        ->call('openEdit', $customer->id)
        ->set('f_phone', '604-555-0142')
        ->call('save')
        ->assertHasNoErrors()
        ->call('openCreate')
        ->assertSet('f_account_no', '');

    expect($customer->fresh()->account_no)->toBe('WC-1042')
        ->and($customer->fresh()->phone)->toBe('604-555-0142');
});

it('opens each customer with their own number when several are edited in one visit', function () {
    [$acme, $blank, $cascade] = collect([['Acme Studios', null], ['Borealis Outfitters', null], ['Cascade Cycles', 'WC-3']])
        ->map(fn (array $row) => Contact::create(['display_name' => $row[0], 'is_customer' => true, 'account_no' => $row[1]]))->all();

    ($this->page)()
        ->call('openEdit', $acme->id)
        ->set('f_account_no', 'WC-1042')
        ->call('save')
        ->assertHasNoErrors()
        ->call('openEdit', $blank->id)
        ->assertSet('f_account_no', '')
        ->call('save')
        ->assertHasNoErrors()
        ->call('openEdit', $cascade->id)
        ->assertSet('f_account_no', 'WC-3')
        // Closed without saving: what was typed goes no further.
        ->set('f_account_no', 'TYPED')
        ->call('openEdit', $blank->id)
        ->assertSet('f_account_no', '');

    expect($acme->fresh()->account_no)->toBe('WC-1042')
        ->and($blank->fresh()->account_no)->toBeNull()
        ->and($cascade->fresh()->account_no)->toBe('WC-3');
});

it('asks browsers and password managers not to fill the account number', function (string $page, string $field) {
    $html = Livewire::actingAs($this->owner)->test($page, ['company' => $this->company])->call('openCreate')->html();

    preg_match('/<input[^>]*data-test="'.$field.'"[^>]*>/', $html, $input);

    expect($input[0] ?? '')->toContain('autocomplete="off"')
        ->toContain('data-1p-ignore')
        ->toContain('data-lpignore="true"')
        ->toContain('data-bwignore');
})->with([
    'customers' => ['pages::customers.index', 'customer-account-no'],
    'vendors' => ['pages::vendors.index', 'vendor-account-no'],
]);

it('refuses an account number longer than the column', function () {
    ($this->page)()
        ->call('openCreate')
        ->set('f_display_name', 'Acme Studios')
        ->set('f_account_no', str_repeat('9', 101))
        ->call('save')
        ->assertHasErrors(['f_account_no' => 'max']);

    expect(Contact::query()->count())->toBe(0);
});

it('says the number is shared when the customer is also a vendor, and changes the one number', function () {
    $both = Contact::create(['display_name' => 'Both Ways Ltd', 'is_customer' => true, 'is_vendor' => true, 'account_no' => 'SUP-88']);
    $customerOnly = Contact::create(['display_name' => 'Customer Only', 'is_customer' => true]);
    $shared = __('This customer is also a vendor. The two share one account number, which prefills the memo on payments to them.');

    ($this->page)()->call('openEdit', $customerOnly->id)->assertDontSee($shared);

    ($this->page)()
        ->call('openEdit', $both->id)
        ->assertSet('f_account_no', 'SUP-88')
        ->assertSee($shared)
        ->set('f_account_no', 'WC-9')
        ->call('save')
        ->assertHasNoErrors()
        // Back to a blank form: the note belongs to the record that was open.
        ->call('openCreate')
        ->assertDontSee($shared);

    // One contact, one number: the vendor page shows the new value.
    Livewire::actingAs($this->owner)->test('pages::vendors.index', ['company' => $this->company])
        ->call('openEdit', $both->id)
        ->assertSet('f_account_no', 'WC-9');
});

it('says so on the vendor form too when the vendor is also a customer', function () {
    $both = Contact::create(['display_name' => 'Both Ways Ltd', 'is_customer' => true, 'is_vendor' => true, 'account_no' => 'WC-9']);
    $vendorOnly = Contact::create(['display_name' => 'Vendor Only', 'is_vendor' => true, 'account_no' => 'SUP-1']);
    $shared = __('This vendor is also a customer. The two share one account number, so a change here also changes their customer number.');

    $vendors = fn () => Livewire::actingAs($this->owner)->test('pages::vendors.index', ['company' => $this->company]);

    $vendors()->call('openEdit', $vendorOnly->id)->assertDontSee($shared);

    $vendors()
        ->call('openEdit', $both->id)
        ->assertSee($shared)
        ->call('save')
        ->assertHasNoErrors()
        ->call('openCreate')
        ->assertDontSee($shared);

    expect($both->fresh()->account_no)->toBe('WC-9');
});

it('keeps a customer numbered 0 when the same contact is saved from the vendor form', function () {
    $both = Contact::create(['display_name' => 'Both Ways Ltd', 'is_customer' => true, 'is_vendor' => true]);

    ($this->page)()->call('openEdit', $both->id)->set('f_account_no', '0')->call('save')->assertHasNoErrors();
    expect($both->fresh()->account_no)->toBe('0');

    $vendors = fn () => Livewire::actingAs($this->owner)->test('pages::vendors.index', ['company' => $this->company]);

    // Saved from the Vendors page with nothing changed: the number stays.
    $vendors()->call('openEdit', $both->id)->assertSet('f_account_no', '0')->call('save')->assertHasNoErrors();
    expect($both->fresh()->account_no)->toBe('0');

    // The vendor form trims and clears like the customer form.
    $vendors()->call('openEdit', $both->id)->set('f_account_no', ' SUP-7 ')->call('save')->assertHasNoErrors();
    expect($both->fresh()->account_no)->toBe('SUP-7');

    $vendors()->call('openEdit', $both->id)->set('f_account_no', '  ')->call('save')->assertHasNoErrors();
    expect($both->fresh()->account_no)->toBeNull();
});

// ---- payments -----------------------------------------------------------------

/*
 * A vendor's account number prefills the memo of a payment to them, and the
 * memo prints on the cheque. A customer's number is the organization's own
 * reference for them and must never get there: the payee pickers on cheques
 * and expenses offer customers too.
 */
it('never puts a customer\'s number in the memo of a payment to them', function (string $form, Closure $choose) {
    $customer = Contact::create(['display_name' => 'Woo Shopper', 'is_customer' => true, 'account_no' => '1042']);
    $vendor = Contact::create(['display_name' => 'Acme Supply', 'is_vendor' => true, 'account_no' => 'ACCT-7788']);
    $both = Contact::create(['display_name' => 'Both Ways Ltd', 'is_customer' => true, 'is_vendor' => true, 'account_no' => 'SUP-88']);
    $employee = Contact::create(['display_name' => 'Erin Staff', 'is_customer' => true, 'is_employee' => true, 'account_no' => '2077']);

    $memo = fn (Contact $payee): string => $choose(Livewire::actingAs($this->owner)->test($form, ['company' => $this->company]), $payee)->get('memo');

    expect($memo($customer))->toBe('')
        // An employee who also shops: still a customer number.
        ->and($memo($employee))->toBe('')
        // A vendor's number prefills as it always has, and a contact who is
        // both has one number, which is offered.
        ->and($memo($vendor))->toBe('ACCT-7788')
        ->and($memo($both))->toBe('SUP-88');

    // A memo already typed is left alone.
    $typed = Livewire::actingAs($this->owner)->test($form, ['company' => $this->company])->set('memo', 'Office chairs');
    expect($choose($typed, $vendor)->get('memo'))->toBe('Office chairs');
})->with([
    'cheque' => ['pages::cheques.form', fn ($page, Contact $payee) => $page->call('selectPayee', $payee->id)],
    'expense' => ['pages::expenses.form', fn ($page, Contact $payee) => $page->call('selectPayee', $payee->id)],
    'bill payment' => ['pages::bill-payments.form', fn ($page, Contact $payee) => $page->set('contact_id', $payee->id)],
]);

// ---- the list -------------------------------------------------------------------

it('shows the account number in a column the Columns menu switches on, and remembers the choice', function () {
    Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042', 'email' => 'billing@acme.example']);

    // Off until asked for; Email and Phone show as they always have.
    ($this->page)()
        ->assertSet('visibleColumns', ['email', 'phone'])
        ->assertDontSeeHtml('data-test="customers-account-no-header"')
        ->assertDontSee('WC-1042')
        ->assertSee('billing@acme.example')
        ->set('visibleColumns', ['account_no', 'email', 'phone'])
        ->assertSeeHtml('data-test="customers-account-no-header"')
        ->assertSeeHtml('data-test="customer-account-no-cell"')
        ->assertSee('WC-1042');

    expect(GridPreference::query()->where('user_id', $this->owner->id)->where('grid_key', 'customers')->value('visible_columns'))
        ->toBe(['account_no', 'email', 'phone']);

    // The next visit starts from the saved choice, and Email can be switched off.
    ($this->page)()
        ->assertSet('visibleColumns', ['account_no', 'email', 'phone'])
        ->assertSee('WC-1042')
        ->set('visibleColumns', ['account_no'])
        ->assertSee('WC-1042')
        ->assertDontSee('billing@acme.example');

    // A column the page doesn't offer is dropped rather than saved.
    ($this->page)()->set('visibleColumns', ['account_no', 'tax_number'])->assertSet('visibleColumns', ['account_no']);
});

it('ignores column choices that aren\'t text, on every page with a Columns menu', function (string $component, string $column) {
    Livewire::actingAs($this->owner)->test($component, ['company' => $this->company])
        ->set('visibleColumns', [[$column], $column, ['nested' => [1, 2]], 7, null])
        ->assertOk()
        ->assertSet('visibleColumns', [$column]);
})->with([
    'customers' => ['pages::customers.index', 'account_no'],
    'accounts' => ['pages::accounts.index', 'description'],
    'journal' => ['pages::journal.index', 'memo'],
]);

it('finds a customer by account number in the list\'s search, column shown or not', function () {
    Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042']);
    Contact::create(['display_name' => 'Borealis Outfitters', 'is_customer' => true, 'account_no' => 'WC-2077']);
    Contact::create(['display_name' => 'Supplier 1042', 'is_vendor' => true, 'account_no' => 'WC-1042']);

    ($this->page)()
        ->set('search', 'WC-1042')
        ->assertSee('Acme Studios')
        ->assertDontSee('Borealis Outfitters')
        // A vendor with the same number is not a customer.
        ->assertDontSee('Supplier 1042')
        ->set('search', '2077')
        ->assertSee('Borealis Outfitters')
        ->assertDontSee('Acme Studios')
        ->set('search', 'wc-')
        ->assertSee('Acme Studios')
        ->assertSee('Borealis Outfitters');
});

// ---- global search ------------------------------------------------------------------

it('finds a customer by account number in global search, and lifts an exact number to Best match', function () {
    $acme = Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042']);
    Contact::create(['display_name' => 'Borealis Outfitters', 'is_customer' => true, 'account_no' => 'WC-10421']);
    Contact::create(['display_name' => 'Nameless', 'is_customer' => true]);

    $contacts = app(GlobalSearch::class)->search('WC-104', $this->owner)['contacts'];

    expect($contacts->pluck('label')->all())->toBe(['Acme Studios', 'Borealis Outfitters'])
        ->and($contacts->first()->context)->toBe(__('Account no. :number', ['number' => 'WC-1042']))
        ->and($contacts->first()->url)->toBe(route('reports.contact-statement', ['contact' => $acme->id, 'kind' => 'ar']));

    // The whole number, in any letter case, is the one best match.
    $lookup = app(GlobalSearch::class)->lookup('wc-1042', $this->owner);

    expect($lookup->bestMatches->pluck('label')->all())->toBe(['Acme Studios'])
        ->and($lookup->groups['contacts']->pluck('label')->all())->toBe(['Borealis Outfitters']);
});

it('puts the customer whose number is exactly the search first, however many numbers contain it', function () {
    // Shop customer ids are short integers: 12 is inside 120 … 129.
    foreach (range(0, 9) as $i) {
        Contact::create(['display_name' => "Alpha {$i}", 'is_customer' => true, 'account_no' => "12{$i}"]);
    }
    $zed = Contact::create(['display_name' => 'Zed Co', 'is_customer' => true, 'account_no' => '12']);

    $search = app(GlobalSearch::class);

    expect($search->search('12', $this->owner)['contacts']->pluck('label')->all())
        ->toBe(['Zed Co', 'Alpha 0', 'Alpha 1', 'Alpha 2', 'Alpha 3']);

    $lookup = $search->lookup('12', $this->owner);

    expect($lookup->bestMatches->pluck('label')->all())->toBe(['Zed Co'])
        ->and($lookup->groups['contacts']->pluck('label')->all())->toBe(['Alpha 0', 'Alpha 1', 'Alpha 2', 'Alpha 3', 'Alpha 4'])
        ->and($lookup->bestMatches->first()->url)->toBe(route('reports.contact-statement', ['contact' => $zed->id, 'kind' => 'ar']));

    // Not twice when the name matches as well, and a vendor with the number counts too.
    Contact::create(['display_name' => 'Twelve 12 Supply', 'is_vendor' => true, 'account_no' => '12']);

    expect($search->search('12', $this->owner)['contacts']->pluck('label')->all())
        ->toBe(['Twelve 12 Supply', 'Zed Co', 'Alpha 0', 'Alpha 1', 'Alpha 2']);
});

it('lifts a customer beside the document with the same number, never instead of it', function () {
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $payee = Contact::create(['display_name' => 'Fortis BC', 'is_vendor' => true]);
    $best = fn (string $term): array => app(GlobalSearch::class)->lookup($term, $this->owner)->bestMatches->map(fn ($row) => "{$row->type}:{$row->label}")->all();

    Invoice::create(['contact_id' => $payee->id, 'invoice_no' => 'INV-000001', 'invoice_date' => '2026-05-01', 'due_date' => '2026-05-31']);
    $cheque = fn (string $no, int $cents) => Cheque::create([
        'bank_account_id' => $bank->id, 'cheque_no' => $no, 'cheque_date' => '2026-05-02', 'payee_contact_id' => $payee->id,
        'payee_name' => 'Fortis BC', 'amount_cents' => $cents, 'status' => 'posted',
    ]);
    $cheque('1042', 440544);

    // What was a best match before a customer carried the number…
    expect($best('INV-000001'))->toBe(['invoice:INV-000001'])
        ->and($best('1042'))->toBe(['cheque:1042'])
        ->and($best('4405.44'))->toBe(['cheque:1042']);

    Contact::create(['display_name' => 'Woo Shopper', 'is_customer' => true, 'account_no' => 'INV-000001']);
    Contact::create(['display_name' => 'Store Customer', 'is_customer' => true, 'account_no' => '1042']);
    Contact::create(['display_name' => 'Odd Number', 'is_customer' => true, 'account_no' => '4405.44']);

    // …still is one, with the customer beside it.
    expect($best('inv-000001'))->toBe(['invoice:INV-000001', 'contact:Woo Shopper'])
        ->and($best('1042'))->toBe(['cheque:1042', 'contact:Store Customer'])
        ->and($best('4405.44'))->toBe(['cheque:1042', 'contact:Odd Number']);

    // A number several documents share still lifts none of them; a customer
    // with that number is lifted on its own.
    $cheque('DD', 8737);
    $cheque('DD', 9911);
    expect($best('DD'))->toBe([]);

    Contact::create(['display_name' => 'Direct Debit Ltd', 'is_customer' => true, 'account_no' => 'DD']);
    expect($best('DD'))->toBe(['contact:Direct Debit Ltd']);

    // More customers with the number than there are places: the document
    // keeps its place and the customers lead their group instead.
    Contact::create(['display_name' => 'Second 1042', 'is_customer' => true, 'account_no' => '1042']);
    Contact::create(['display_name' => 'Third 1042', 'is_customer' => true, 'account_no' => '1042']);

    $lookup = app(GlobalSearch::class)->lookup('1042', $this->owner);

    expect($lookup->bestMatches->map(fn ($row) => "{$row->type}:{$row->label}")->all())->toBe(['cheque:1042'])
        ->and($lookup->groups['contacts']->pluck('label')->all())->toBe(['Second 1042', 'Store Customer', 'Third 1042']);
});

it('keeps the other customers in their group when one is lifted and they all link to the same page', function () {
    // A member who can open Customers but not the statement report: every
    // customer row links to the Customers list.
    $clerk = grantedMember($this->company, [Activity::Customers->value => Grant::partial(PermissionAction::View)]);

    Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-104']);
    Contact::create(['display_name' => 'Borealis Outfitters', 'is_customer' => true, 'account_no' => 'WC-1042']);
    Contact::create(['display_name' => 'Cascade Cycles', 'is_customer' => true, 'account_no' => 'WC-1043']);

    $lookup = app(GlobalSearch::class)->lookup('WC-104', $clerk);

    expect($lookup->bestMatches->pluck('label')->all())->toBe(['Acme Studios'])
        ->and($lookup->bestMatches->first()->url)->toBe(route('customers.index'))
        ->and($lookup->groups['contacts']->pluck('label')->all())->toBe(['Borealis Outfitters', 'Cascade Cycles']);
});

it('shows the account number in the search box\'s results', function () {
    Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042', 'phone' => '604-555-0142']);

    Livewire::actingAs($this->owner)->test('global-search')
        ->set('query', '1042')
        ->assertSee('Acme Studios')
        ->assertSee(__('Account no. :number', ['number' => 'WC-1042']));
});

// ---- access -------------------------------------------------------------------------

it('still keeps customers, and their numbers, from a member whose role can\'t open Customers', function () {
    Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042']);

    $banker = customSectionsMember($this->company, [Section::Banking]);

    $this->actingAs($banker)
        ->get(route('customers.index', ['company' => $this->company->slug, 'q' => 'WC-1042']))
        ->assertForbidden();

    expect(app(GlobalSearch::class)->search('WC-1042', $banker))->not->toHaveKey('contacts');

    // A vendors-only member finds vendors by number, never the customer.
    Contact::create(['display_name' => 'Supplier 1042', 'is_vendor' => true, 'account_no' => 'WC-1042']);
    $buyer = customSectionsMember($this->company, [Section::Vendors]);

    expect(app(GlobalSearch::class)->search('WC-1042', $buyer)['contacts']->pluck('label')->all())->toBe(['Supplier 1042']);
});

it('keeps the number from a member who can search contacts but can\'t open the Customers or Vendors list', function () {
    Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042', 'email' => 'billing@acme.example', 'phone' => '604-555-0142']);
    Contact::create(['display_name' => 'Acme Supply', 'is_vendor' => true, 'account_no' => 'WC-1042-V']);
    Contact::create(['display_name' => 'Both Ways Ltd', 'is_customer' => true, 'is_vendor' => true, 'account_no' => 'WC-1042-B']);

    $search = app(GlobalSearch::class);
    $rows = fn ($viewer, string $term): array => ($search->search($term, $viewer)['contacts'] ?? collect())
        ->map(fn ($row) => trim("{$row->label} / {$row->context}"))->all();

    // Invoices → View only: in the Customers section, so contacts are listed
    // by name as before, but the Customers list itself is closed.
    $invoicing = grantedMember($this->company, [Activity::Invoices->value => Grant::partial(PermissionAction::View)]);

    $this->actingAs($invoicing)->get(route('customers.index', ['company' => $this->company->slug]))->assertForbidden();

    expect($rows($invoicing, 'WC-1042'))->toBe([])
        ->and($rows($invoicing, 'Acme Studios'))->toBe(['Acme Studios / 604-555-0142'])
        ->and($rows($invoicing, 'billing@acme'))->toBe(['Acme Studios / 604-555-0142'])
        ->and($search->lookup('WC-1042', $invoicing)->bestMatches)->toBeEmpty();

    // Customers → View: the customer's number, and the number of the contact
    // who is also a vendor, but never the vendor-only contact's.
    $customers = grantedMember($this->company, [Activity::Customers->value => Grant::partial(PermissionAction::View)]);

    expect($rows($customers, 'WC-1042'))->toBe([
        'Acme Studios / '.__('Account no. :number', ['number' => 'WC-1042']).' · 604-555-0142',
        'Both Ways Ltd / '.__('Account no. :number', ['number' => 'WC-1042-B']),
    ]);

    // Vendors only, the other way round.
    $buyer = customSectionsMember($this->company, [Section::Vendors]);

    expect($rows($buyer, 'WC-1042'))->toBe([
        'Acme Supply / '.__('Account no. :number', ['number' => 'WC-1042-V']),
        'Both Ways Ltd / '.__('Account no. :number', ['number' => 'WC-1042-B']),
    ]);

    // An employee's or an other name's number is on neither list: never matched.
    Contact::create(['display_name' => 'Erin Staff', 'is_employee' => true, 'account_no' => 'EMP-WC-1042']);

    expect($rows($this->owner, 'EMP-WC'))->toBe([])
        ->and($rows($this->owner, 'Erin'))->toBe(['Erin Staff /']);
});

it('lets a view-only member see the number but not change it', function () {
    $customer = Contact::create(['display_name' => 'Acme Studios', 'is_customer' => true, 'account_no' => 'WC-1042']);
    $viewer = predefinedRoleMember($this->company, PredefinedRole::ViewOnly);

    ($this->page)($viewer)
        ->set('search', 'WC-1042')
        ->assertSee('Acme Studios')
        ->set('editingId', $customer->id)
        ->set('f_display_name', 'Acme Studios')
        ->set('f_account_no', 'HACKED')
        ->call('save')
        ->assertForbidden();

    ($this->page)($viewer)
        ->set('f_display_name', 'Sneaked In')
        ->set('f_account_no', 'WC-9999')
        ->call('save')
        ->assertForbidden();

    expect($customer->fresh()->account_no)->toBe('WC-1042')
        ->and(Contact::query()->where('account_no', 'WC-9999')->exists())->toBeFalse();
});
