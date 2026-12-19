<?php

use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\FundType;
use App\Enums\SalesReceiptStatus;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Fund;
use App\Models\Location;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Posting\SalesReceiptPoster;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->contact = Contact::factory()->customer()->create();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('creates and posts a sales receipt from the form', function () {
    Livewire::test('pages::sales-receipts.form', ['company' => $this->company])
        ->set('contact_id', $this->contact->id)
        ->set('deposit_to_account_id', $this->uf->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.description', 'Consulting')
        ->set('lines.0.quantity', '2')
        ->set('lines.0.unit_price', '50.00')
        ->set('lines.0.tax_code_id', $this->gst->id)
        ->call('post')
        ->assertHasNoErrors();

    $receipt = SalesReceipt::query()->firstOrFail();

    expect($receipt->status)->toBe(SalesReceiptStatus::Posted)
        ->and($receipt->subtotal_cents)->toBe(10000)
        ->and($receipt->journal_entry_id)->not->toBeNull();
});

it('saves a draft without posting', function () {
    Livewire::test('pages::sales-receipts.form', ['company' => $this->company])
        ->set('contact_id', $this->contact->id)
        ->set('deposit_to_account_id', $this->uf->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '40.00')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $receipt = SalesReceipt::query()->firstOrFail();

    expect($receipt->status)->toBe(SalesReceiptStatus::Draft)
        ->and($receipt->journal_entry_id)->toBeNull();
});

it('lists sales receipts on the index', function () {
    $receipt = app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->contact->id,
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 5000]],
    ]);

    Livewire::test('pages::sales-receipts.index', ['company' => $this->company])
        ->assertSee($receipt->sales_receipt_no);
});

it('voids a posted sales receipt from the show page', function () {
    $receipt = app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->contact->id,
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 5000]],
    ]);
    app(SalesReceiptPoster::class)->post($receipt);

    Livewire::test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $receipt->fresh()])
        ->call('void');

    expect($receipt->fresh()->status)->toBe(SalesReceiptStatus::Void);
});

it('keeps the service date, class, location and fund a line was given over the API when the receipt is edited here', function () {
    // The form has no inputs for these; the API sets them (SalesReceiptController).
    $class = Classification::create(['name' => 'Online store']);
    $location = Location::create(['name' => 'Warehouse']);
    $fund = Fund::create(['name' => 'Building Fund', 'fund_type' => FundType::Restricted, 'is_default' => false, 'is_active' => true]);

    $receipt = app(SaveSalesReceipt::class)->handle([
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [
            ['account_id' => $this->income->id, 'description' => 'Mug', 'service_date' => '2026-05-30', 'quantity' => '1', 'unit_price_cents' => 5000, 'class_id' => $class->id, 'location_id' => $location->id, 'fund_id' => $fund->id],
            ['account_id' => $this->income->id, 'description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000],
        ],
    ]);

    Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $receipt])
        ->set('memo', 'Edited in the web app')
        ->set('lines.0.unit_price', '55.00')
        ->call('addLine')
        ->set('lines.2.account_id', $this->income->id)
        ->set('lines.2.description', 'Shipping')
        ->set('lines.2.unit_price', '12.00')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $lines = $receipt->fresh()->lines;

    expect($receipt->fresh()->memo)->toBe('Edited in the web app')
        ->and($lines)->toHaveCount(3)
        ->and($lines[0]->unit_price_cents)->toBe(5500)
        ->and($lines[0]->service_date->toDateString())->toBe('2026-05-30')
        ->and($lines[0]->class_id)->toBe($class->id)
        ->and($lines[0]->location_id)->toBe($location->id)
        ->and($lines[0]->fund_id)->toBe($fund->id)
        ->and($lines[1]->class_id)->toBeNull()
        ->and($lines[1]->service_date)->toBeNull()
        ->and($lines[2]->fund_id)->toBeNull();
});

it('refuses a class, location or fund of another organization slipped into a line', function () {
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $theirs = [
        'class_id' => Classification::create(['name' => 'Theirs'])->id,
        'location_id' => Location::create(['name' => 'Theirs'])->id,
        'fund_id' => Fund::create(['name' => 'Theirs', 'fund_type' => FundType::Restricted, 'is_default' => false, 'is_active' => true])->id,
    ];
    app()->instance('current_company', $this->company);

    Livewire::test('pages::sales-receipts.form', ['company' => $this->company])
        ->set('deposit_to_account_id', $this->uf->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.unit_price', '40.00')
        ->set('lines.0.class_id', $theirs['class_id'])
        ->set('lines.0.location_id', $theirs['location_id'])
        ->set('lines.0.fund_id', $theirs['fund_id'])
        ->call('saveDraft')
        ->assertHasErrors(['lines.0.class_id', 'lines.0.location_id', 'lines.0.fund_id']);

    expect(SalesReceipt::query()->count())->toBe(0);
});
