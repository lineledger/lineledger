<?php

use App\Actions\Banking\RecordStatementLine;
use App\Actions\Contacts\SaveContact;
use App\Actions\Membership\BillMemberDues;
use App\Actions\Sales\CreateInvoiceFromTimeEntries;
use App\Enums\AccountSubtype;
use App\Enums\StatementLineMatchStatus;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Item;
use App\Models\Member;
use App\Models\MembershipLevel;
use App\Models\TaxCode;
use App\Models\TimeEntry;
use App\Services\Classification\CategorySuggester;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['address_country' => 'CA']);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->hst = TaxCode::query()->where('code', 'HST-ON')->firstOrFail();
    $this->qst = TaxCode::create(['code' => 'QST-QC', 'name' => 'QST (9.975%)', 'rate_basis_points' => 997.5, 'agency_id' => $this->gst->agency_id, 'applies_to' => TaxAppliesTo::Both, 'is_recoverable' => true, 'is_active' => true]);

    $this->pair = ['default_tax_code_id' => $this->gst->id, 'default_secondary_tax_code_id' => $this->qst->id];
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('fills both taxes when the customer or vendor is picked', function (string $page, string $pick, array $query) {
    $contact = Contact::factory()->vendor()->create(['is_customer' => true, ...$this->pair]);

    $form = Livewire::withQueryParams($query)->test($page, ['company' => $this->company])
        ->call('addLine')
        ->set('lines.1.tax_code_ids', [$this->hst->id])
        ->call($pick, $contact->id)
        ->assertSet('lines.0.tax_code_id', $this->gst->id)
        ->assertSet('lines.0.secondary_tax_code_id', $this->qst->id)
        ->assertSet('lines.0.tax_code_ids', [$this->gst->id, $this->qst->id]);

    expect($form->get('lines.1.tax_code_ids'))->toBe([$this->hst->id]);
})->with([
    'invoice' => ['pages::invoices.form', 'selectContact', []],
    'estimate' => ['pages::estimates.form', 'selectContact', []],
    'sales order' => ['pages::sales-orders.form', 'selectContact', []],
    'credit memo' => ['pages::credit-memos.form', 'selectContact', []],
    'sales receipt' => ['pages::sales-receipts.form', 'selectContact', []],
    'recurring invoice' => ['pages::recurring.form', 'selectContact', ['type' => 'invoice']],
    'recurring bill' => ['pages::recurring.form', 'selectContact', ['type' => 'bill']],
    'bill' => ['pages::bills.form', 'selectContact', []],
    'expense' => ['pages::expenses.form', 'selectPayee', []],
    'cheque' => ['pages::cheques.form', 'selectPayee', []],
    'purchase order' => ['pages::purchase-orders.form', 'selectContact', []],
    'vendor credit' => ['pages::vendor-credits.form', 'selectContact', []],
]);

it('moves a usable second tax up when the first no longer applies', function () {
    $this->gst->update(['is_active' => false]);
    $customer = Contact::factory()->create(['is_customer' => true, ...$this->pair]);

    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->call('selectContact', $customer->id)
        ->assertSet('lines.0.tax_code_ids', [$this->qst->id]);
});

it('saves and reopens both defaults on the customer, vendor and membership level forms', function () {
    $this->company->forceFill(['features_membership' => true])->save();
    $customer = Contact::factory()->create(['display_name' => 'Client', 'is_customer' => true]);
    $vendor = Contact::factory()->vendor()->create(['display_name' => 'Supplier']);
    $level = MembershipLevel::create(['name' => 'Individual', 'default_dues_cents' => 5000, 'billing_frequency' => 'annual']);

    foreach ([['pages::customers.index', $customer], ['pages::vendors.index', $vendor], ['pages::settings.lists.membership-levels', $level]] as [$page, $record]) {
        Livewire::test($page, ['company' => $this->company])
            ->call('openEdit', $record->id)
            ->set('f_default_tax_code_ids', [$this->gst->id, $this->gst->id])
            ->call('save')
            ->assertHasErrors('f_default_tax_code_ids.0')
            ->set('f_default_tax_code_ids', [$this->gst->id, $this->qst->id, $this->hst->id])
            ->call('save')
            ->assertHasErrors('f_default_tax_code_ids')
            ->set('f_default_tax_code_ids', [$this->gst->id, $this->qst->id])
            ->call('save')
            ->assertHasNoErrors();

        expect($record->fresh()->only(array_keys($this->pair)))->toBe($this->pair);

        Livewire::test($page, ['company' => $this->company])
            ->call('openEdit', $record->id)
            ->assertSet('f_default_tax_code_ids', [$this->gst->id, $this->qst->id]);
    }
});

it('keeps the second default only while the first is unchanged, when a client leaves it out', function () {
    $contact = Contact::factory()->create(['is_customer' => true, ...$this->pair]);
    $save = fn (array $data) => app(SaveContact::class)->handle(['display_name' => 'Client', ...$data], 'is_customer', $contact->fresh())
        ->only(array_keys($this->pair));

    expect($save(['default_tax_code_id' => $this->gst->id]))->toBe($this->pair)
        ->and($save(['default_tax_code_id' => $this->hst->id]))->toBe(['default_tax_code_id' => $this->hst->id, 'default_secondary_tax_code_id' => null]);

    $contact->update($this->pair);
    expect($save([]))->toBe(['default_tax_code_id' => null, 'default_secondary_tax_code_id' => null])
        ->and($save(['default_secondary_tax_code_id' => $this->qst->id]))->toBe(['default_tax_code_id' => $this->qst->id, 'default_secondary_tax_code_id' => null]);
});

it('reads and writes the second default over the API', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $headers = ['Authorization' => "Bearer {$plain}"];

    $this->postJson('/api/v1/customers', ['display_name' => 'Client QC', ...$this->pair], $headers)
        ->assertCreated()
        ->assertJsonPath('data.default_tax_code_id', $this->gst->id)
        ->assertJsonPath('data.default_secondary_tax_code_id', $this->qst->id);

    $this->postJson('/api/v1/customers', ['display_name' => 'Twice', 'default_tax_code_id' => $this->gst->id, 'default_secondary_tax_code_id' => $this->gst->id], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['default_secondary_tax_code_id']);
});

it('puts both taxes on a dues invoice', function () {
    $level = MembershipLevel::create([
        'name' => 'Individual', 'default_dues_cents' => 10000, 'billing_frequency' => 'annual', ...$this->pair,
        'revenue_account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->value('id'),
    ]);
    $member = Member::factory()->create([
        'company_id' => $this->company->id,
        'contact_id' => Contact::factory()->create(['is_customer' => true])->id,
        'membership_level_id' => $level->id,
    ]);

    $invoice = app(BillMemberDues::class)->handle($member);

    expect($invoice->lines->first()->secondary_tax_code_id)->toBe($this->qst->id)
        ->and($invoice->tax_cents)->toBe(500 + 998);
});

it('bills time with the customer pair, or the item pair when it has one', function () {
    $customer = Contact::factory()->create(['is_customer' => true, ...$this->pair]);
    $employee = Contact::factory()->create(['is_employee' => true]);
    $item = Item::create(['name' => 'Consulting', 'type' => 'service', 'default_tax_code_id' => $this->hst->id]);
    $entry = fn (array $extra) => TimeEntry::create(['contact_id' => $employee->id, 'date_worked' => '2026-06-02', 'hours' => 1, 'billable' => true, 'customer_id' => $customer->id, 'status' => 'approved', ...$extra]);

    $lines = app(CreateInvoiceFromTimeEntries::class)
        ->handle($customer, collect([$entry([]), $entry(['item_id' => $item->id])]))
        ->lines()->orderBy('line_order')->get();

    expect([$lines[0]->tax_code_id, $lines[0]->secondary_tax_code_id])->toBe([$this->gst->id, $this->qst->id])
        ->and([$lines[1]->tax_code_id, $lines[1]->secondary_tax_code_id])->toBe([$this->hst->id, null]);
});

it('suggests both vendor taxes on an imported bank line, and remembers both', function () {
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $vendor = Contact::factory()->vendor()->create([...$this->pair, 'default_expense_account_id' => $expense->id]);
    $suggester = app(CategorySuggester::class);

    $suggestion = $suggester->fromContact($this->company->id, $vendor->id);
    expect([$suggestion->taxCodeId, $suggestion->secondaryTaxCodeId])->toBe([$this->gst->id, $this->qst->id])
        ->and($suggester->defaultTaxCodesFor($this->company->id, $vendor->id))->toBe([$this->gst->id, $this->qst->id])
        ->and($suggester->defaultTaxCodesFor($this->company->id, null))->toBe([null, null]);

    $fresh = Contact::factory()->vendor()->create();
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $import = BankStatementImport::factory()->create(['company_id' => $this->company->id, 'account_id' => $bank->id]);
    $line = BankStatementLine::factory()->create(['company_id' => $this->company->id, 'bank_statement_import_id' => $import->id, 'account_id' => $bank->id, 'amount_cents' => -11498, 'txn_date' => now()->toDateString(), 'match_status' => StatementLineMatchStatus::Unmatched->value]);

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->call('selectLineContact', $line->id, $vendor->id)
        ->assertSet("lineTax.{$line->id}", [$this->gst->id, $this->qst->id]);
    expect($line->fresh()->suggested_secondary_tax_code_id)->toBe($this->qst->id);

    app(RecordStatementLine::class)->handle($line->fresh(), $expense->id, $fresh->id, taxCodeId: $this->gst->id, secondaryTaxCodeId: $this->qst->id);
    expect($fresh->fresh()->only(array_keys($this->pair)))->toBe($this->pair);

    // Learned from what was posted, once the vendor has no defaults of its own.
    $fresh->update(['default_expense_account_id' => null, 'default_tax_code_id' => null, 'default_secondary_tax_code_id' => null]);
    $learned = app(CategorySuggester::class)->fromContact($this->company->id, $fresh->id);
    expect([$learned->taxCodeId, $learned->secondaryTaxCodeId])->toBe([$this->gst->id, $this->qst->id]);
});

it('says a second tax can be picked', function () {
    $render = fn (array $selected) => Blade::render(
        '<x-tax-picker model="x" :options="$options" :selected="$selected" test="pick" />',
        ['options' => TaxCode::query()->orderBy('code')->get(), 'selected' => $selected],
    );

    expect($render([]))->toContain('Pick up to two taxes')->not->toContain('Add a second tax')
        ->and($render([$this->gst->id]))->toContain('1 of 2 selected')->toContain('data-test="pick-add-second"')
        ->and($render([$this->gst->id, $this->qst->id]))->toContain('2 of 2 selected')->not->toContain('Add a second tax');

    $uk = Company::factory()->create(['address_country' => 'GB']);
    app()->instance('current_company', $uk);
    expect(Blade::render('<x-tax-picker model="x" :options="$options" :selected="$selected" />', ['options' => TaxCode::query()->get(), 'selected' => [TaxCode::query()->value('id')]]))
        ->not->toContain('Pick up to two taxes')
        ->not->toContain('Add a second tax');
});

it('is the only tax picker: no page builds its own', function () {
    $own = collect(File::allFiles(resource_path('views')))
        ->reject(fn ($file) => str_ends_with($file->getPathname(), 'components/tax-picker.blade.php'))
        ->filter(fn ($file) => preg_match('/checkbox\.group[^>]*(tax_code_ids|lineTax)/', $file->getContents()) === 1)
        ->map(fn ($file) => $file->getRelativePathname());

    expect($own->all())->toBe([]);
});
