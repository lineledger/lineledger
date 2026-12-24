<?php

use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Location;
use App\Models\TaxCode;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * What a bill line carries besides its quantity, price, account, item and tax
 * codes: the discount and the tax amounts typed in the web app, the class and
 * the location. An update replaces the lines, so a client has to be able to send
 * them back as it read them.
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    app()->instance('current_company', $this->company);
    $owner = actAsCompanyOwner($this->company);

    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Bills', $owner->id);
    $this->key = ['Authorization' => "Bearer {$plain}"];

    $this->vendor = Contact::create(['display_name' => 'Acme Supply', 'is_vendor' => true]);
    $this->employee = Contact::create(['display_name' => 'Jane Staff', 'is_employee' => true]);
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
    $this->class = Classification::create(['name' => 'Workshop']);
    $this->location = Location::create(['name' => 'Main Street']);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** @param  array<string, mixed>  $line */
function discountTaxApiBill(array $line, array $data = []): array
{
    return [
        'contact_id' => test()->vendor->id,
        'bill_date' => '2026-05-20',
        'lines' => [['quantity' => '1', 'unit_price_cents' => 16500, 'account_id' => test()->expense->id, ...$line]],
        ...$data,
    ];
}

/** @return array<string, mixed> a bill's amounts and the legs it posted */
function discountTaxBillFigures(Bill $bill): array
{
    $bill = $bill->fresh(['lines']);

    return [
        'totals' => [$bill->subtotal_cents, $bill->tax_cents, $bill->total_cents],
        'lines' => $bill->lines->map(fn ($line): array => collect($line->getAttributes())->except(['id', 'created_at', 'updated_at'])->all())->all(),
        'legs' => $bill->journalEntry->lines()->orderBy('line_order')->orderBy('id')->get()
            ->map(fn ($leg): array => [$leg->account_id, (int) $leg->debit_cents, (int) $leg->credit_cents, $leg->class_id, $leg->location_id])->all(),
    ];
}

it('keeps a bill made in the web app when it is read and sent back unchanged', function () {
    Livewire::test('pages::bills.form', ['company' => $this->company])
        ->set('contact_id', $this->vendor->id)
        ->set('bill_date', '2026-05-20')
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.description', 'Steel')
        ->set('lines.0.quantity', '2.5')
        ->set('lines.0.unit_price', '66.01')
        ->set('lines.0.discount_pct', '35')
        ->set('lines.0.tax_code_ids', [$this->gst->id, $this->pst->id])
        ->set("lines.0.tax_overrides.{$this->gst->id}", '5.01')
        ->set("lines.0.tax_overrides.{$this->pst->id}", '2.31')
        ->set('lines.0.class_id', $this->class->id)
        ->set('lines.0.location_id', $this->location->id)
        ->call('addLine')
        // A phone used 60% for work: the taxes typed are the whole bill's.
        ->set('lines.1.account_id', $this->expense->id)
        ->set('lines.1.description', 'Phone')
        ->set('lines.1.quantity', '1')
        ->set('lines.1.unit_price', '80.00')
        ->set('lines.1.discount_pct', '10')
        ->set('lines.1.business_use_percent', '60')
        ->set('lines.1.tax_code_ids', [$this->gst->id])
        ->set("lines.1.tax_overrides.{$this->gst->id}", '3.59')
        ->call('postBill')
        ->assertHasNoErrors();

    $bill = Bill::query()->sole();
    $before = discountTaxBillFigures($bill);
    expect($before['totals'])->toBe([15047, 947, 15994]);
    // The form is still open, so it holds the edit lock.
    DB::table('edit_locks')->delete();
    app()->forgetInstance('current_company');

    $read = $this->getJson("/api/v1/bills/{$bill->id}", $this->key)->assertOk()->json('data');
    expect($read['lines'][0])->toMatchArray([
        'line_discount_pct' => '35.0000', 'line_discount_cents' => 5776,
        'tax_override_cents' => 501, 'secondary_tax_override_cents' => 231,
        'class_id' => $this->class->id, 'location_id' => $this->location->id,
    ])->and($read['lines'][1])->toMatchArray(['tax_override_cents' => 359, 'secondary_tax_override_cents' => null, 'line_tax_cents' => 215]);

    $after = $this->patchJson("/api/v1/bills/{$bill->id}", $read, $this->key)->assertOk()->json('data');
    $unchanged = fn (array $data): array => [...collect($data)->except(['lines', 'row_version', 'updated_at'])->all(), 'lines' => collect($data['lines'])->map(fn (array $line): array => collect($line)->except('id')->all())->all()];

    expect($unchanged($after))->toBe($unchanged($read))
        ->and(discountTaxBillFigures($bill))->toBe($before);
});

it('keeps the tax typed on a reimbursement the same way', function () {
    $id = $this->postJson('/api/v1/bills', discountTaxApiBill(
        ['tax_code_id' => $this->gst->id, 'tax_override_cents' => 826],
        ['bill_type' => 'reimbursement', 'contact_id' => $this->employee->id],
    ), $this->key)->assertCreated()->assertJsonPath('data.total_cents', 17326)->json('data.id');

    $read = $this->getJson("/api/v1/bills/{$id}", $this->key)->json('data');
    $this->patchJson("/api/v1/bills/{$id}", $read, $this->key)->assertOk()
        ->assertJsonPath('data.lines.0.tax_override_cents', 826)
        ->assertJsonPath('data.total_cents', 17326);
});

it('takes a line\'s discount and its tax on create and update, as the web form works them out', function () {
    $created = $this->postJson('/api/v1/bills', discountTaxApiBill([
        'line_discount_pct' => '35', 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501,
        'class_id' => $this->class->id, 'location_id' => $this->location->id,
    ]), $this->key)->assertCreated()->json('data');

    // 165.00 less 35% is 107.25, with 5.01 of GST as typed and 7% PST worked out.
    expect($created['lines'][0])->toMatchArray([
        'line_discount_cents' => 5775, 'line_subtotal_cents' => 10725, 'line_tax_cents' => 501, 'secondary_tax_cents' => 751,
        'tax_override_cents' => 501, 'secondary_tax_override_cents' => null,
        'class_id' => $this->class->id, 'location_id' => $this->location->id,
    ])->and($created['total_cents'])->toBe(11977);

    // An update replaces the lines, so what it leaves out is gone.
    $this->patchJson("/api/v1/bills/{$created['id']}", discountTaxApiBill(['tax_code_id' => $this->gst->id]), $this->key)->assertOk()
        ->assertJsonPath('data.lines.0.line_discount_pct', null)
        ->assertJsonPath('data.lines.0.tax_override_cents', null)
        ->assertJsonPath('data.lines.0.class_id', null)
        ->assertJsonPath('data.total_cents', 17325);
});

it('takes a line of tax only, as a customs broker bills', function () {
    $this->postJson('/api/v1/bills', discountTaxApiBill(['unit_price_cents' => 0, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 4250]), $this->key)
        ->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.total_cents', 4250);
});

it('refuses what it could not keep or post, naming the field', function (array $line, string $field, string $message) {
    // A tax code of this organization: ids are not reset between tests on MySQL.
    $line = array_map(fn ($value) => $value === 'gst' ? $this->gst->id : $value, $line);
    $response = $this->postJson('/api/v1/bills', discountTaxApiBill($line), $this->key)->assertStatus(422);

    expect($response->json('errors'))->toHaveKey("lines.0.{$field}")
        ->and($response->json('errors')["lines.0.{$field}"][0])->toContain($message)
        ->and(Bill::query()->count())->toBe(0);
})->with([
    'an amount off with no percentage' => [['line_discount_cents' => 1000], 'line_discount_cents', 'send line_discount_pct'],
    'a percentage above 100' => [['line_discount_pct' => '101'], 'line_discount_pct', 'between 0 and 100'],
    'a discount too large to store' => [['quantity' => '100', 'unit_price_cents' => 999999999, 'line_discount_pct' => '50'], 'line_discount_pct', 'the most a line\'s discount can be'],
    'tax with no tax code' => [['tax_override_cents' => 500], 'tax_override_cents', 'needs its tax code'],
    'a second tax with no second tax code' => [['tax_code_id' => 'gst', 'secondary_tax_override_cents' => 500], 'secondary_tax_override_cents', 'needs its tax code'],
    'negative tax' => [['tax_override_cents' => -1], 'tax_override_cents', 'at least 0'],
]);

it('reads no tax at all on a line with no tax code as nothing stated', function () {
    $this->postJson('/api/v1/bills', discountTaxApiBill(['tax_override_cents' => 0]), $this->key)->assertCreated()
        ->assertJsonPath('data.lines.0.tax_override_cents', null)
        ->assertJsonPath('data.total_cents', 16500);
});

it('refuses another organization\'s class and location', function () {
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $class = Classification::create(['name' => 'Theirs']);
    $location = Location::create(['name' => 'Theirs']);
    app()->forgetInstance('current_company');

    $response = $this->postJson('/api/v1/bills', discountTaxApiBill(['class_id' => $class->id, 'location_id' => $location->id]), $this->key)->assertStatus(422);

    expect($response->json('errors'))->toHaveKeys(['lines.0.class_id', 'lines.0.location_id']);
});
