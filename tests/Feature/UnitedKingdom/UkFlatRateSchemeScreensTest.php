<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\MasterData\SaveTaxAgency;
use App\Actions\Tax\SaveTaxReturn;
use App\Enums\Activity;
use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\PermissionAction;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\User;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\TaxCalculator;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\TaxReturnFiler;
use App\Support\Access\Grant;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| UK VAT Flat Rate Scheme — the screens (issue #323)
|--------------------------------------------------------------------------
|
| The agency dialog that turns the scheme on, the tax return form and show
| page, and the VAT Return and Sales Tax reports. The sums themselves are
| pinned in UkFlatRateSchemeTest; here the issue's example runs through each
| page:
|
|   £10,000.00 + £2,000.00 VAT = £12,000.00 gross
|   at 16.5% the VAT owed is £1,980.00, and the £20.00 kept is income.
|
*/

beforeEach(function () {
    // The agency list shows the flat rate in force today.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));

    $this->company = Company::factory()->forCountry(Country::UnitedKingdom)->create([
        'name' => 'Flat Rate Screens Ltd',
        'address_region' => 'ENG',
    ]);
    app()->instance('current_company', $this->company);

    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->owner);

    $this->customer = Contact::create(['display_name' => 'Customer Ltd', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Supplier Ltd', 'is_vendor' => true]);

    $this->income = Account::query()->where('code', '4000')->firstOrFail();
    $this->expenseAccount = Account::query()->where('code', '6040')->firstOrFail();

    $this->standard = TaxCode::where('code', 'VAT')->firstOrFail();
    $this->agency = $this->standard->agency;

    $this->start = CarbonImmutable::parse('2026-01-01');
    $this->end = CarbonImmutable::parse('2026-03-31');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * Put the agency on the scheme through the shared action.
 *
 * @param  list<array{from: string, basis_points: int}>  $rates
 */
function frsUiJoinScheme(array $rates = [['from' => '2025-04-01', 'basis_points' => 1650]], ?string $leftOn = null): TaxAgency
{
    $agency = app(SaveTaxAgency::class)->handle([
        'name' => test()->agency->name,
        'flat_rate_scheme' => ['rates' => $rates, 'left_on' => $leftOn],
    ], test()->agency);

    test()->agency = $agency->fresh();

    return test()->agency;
}

/**
 * One standard-rated document line of $net pence.
 *
 * @return array<string, mixed>
 */
function frsUiLine(int $net, Account $account): array
{
    $totals = app(TaxCalculator::class)->line('1', $net, test()->standard);

    return [
        'account_id' => $account->id,
        'description' => 'Line',
        'quantity' => '1',
        'unit_price_cents' => $net,
        'tax_code_id' => test()->standard->id,
        'line_subtotal_cents' => $totals['subtotal_cents'],
        'line_tax_cents' => $totals['tax_cents'],
        'line_total_cents' => $totals['total_cents'],
        'line_order' => 0,
    ];
}

function frsUiInvoice(string $date, int $net): Invoice
{
    $invoice = Invoice::create([
        'contact_id' => test()->customer->id,
        'invoice_no' => 'INV-'.uniqid(),
        'invoice_date' => $date,
        'due_date' => $date,
    ]);

    $invoice->lines()->create(frsUiLine($net, test()->income));
    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

function frsUiBill(string $date, int $net): Bill
{
    $bill = Bill::create([
        'contact_id' => test()->vendor->id,
        'bill_type' => BillType::Vendor->value,
        'bill_no' => 'B-'.uniqid(),
        'bill_date' => $date,
        'due_date' => $date,
    ]);

    $bill->lines()->create(frsUiLine($net, test()->expenseAccount));
    app(BillPoster::class)->post($bill);

    return $bill->fresh();
}

/**
 * The VAT account line a document posted, as the return lists it.
 */
function frsUiLineId(string $sourceType, int $sourceId): int
{
    return (int) app(TaxReturnCalculator::class)
        ->calculate(test()->agency, test()->start, test()->end)
        ->returnLines()
        ->first(fn (array $line) => $line['source_type'] === $sourceType && (int) $line['source_id'] === $sourceId)['journal_line_id'];
}

/**
 * The text of the first element carrying a data-test hook.
 */
function frsUiText(string $html, string $hook): ?string
{
    return preg_match('/data-test="'.preg_quote($hook, '/').'"[^>]*>\s*([^<]*?)\s*</', $html, $found) === 1
        ? html_entity_decode($found[1])
        : null;
}

function frsUiForm()
{
    return Livewire::test('pages::tax-returns.form', ['company' => test()->company])
        ->set('tax_agency_id', test()->agency->id)
        ->set('period_start', test()->start->toDateString())
        ->set('period_end', test()->end->toDateString());
}

/*
|--------------------------------------------------------------------------
| The agency dialog
|--------------------------------------------------------------------------
*/

it('offers the Flat Rate Scheme in the agency dialog only to a company that files a VAT return', function () {
    Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->assertSeeHtml('data-test="agency-flat-rate"')
        ->assertSeeHtml('data-test="agency-flat-rate-switch"')
        // Off until it is turned on: no rates, no accounts to choose.
        ->assertDontSeeHtml('data-test="agency-flat-rate-left-on"');

    $canadian = Company::factory()->create();
    $canadian->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $canadian);

    Livewire::test('pages::settings.lists.tax-codes', ['company' => $canadian])
        ->call('openAgencyCreate')
        ->assertDontSeeHtml('data-test="agency-flat-rate"');
});

it('pre-fills one rate row at 16.5% when the scheme is turned on', function () {
    Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->assertSet('a_flat_rate_on', false)
        ->assertSet('a_flat_rates', [])
        ->set('a_flat_rate_on', true)
        ->assertSet('a_flat_rates', [['from' => '', 'percent' => '16.5']])
        ->assertSeeHtml('data-test="agency-flat-rate-percent-0"')
        ->assertSeeHtml('data-test="agency-flat-rate-left-on"')
        // Turning it off and on again keeps what was typed.
        ->set('a_flat_rates.0.percent', '12')
        ->set('a_flat_rate_on', false)
        ->set('a_flat_rate_on', true)
        ->assertSet('a_flat_rates', [['from' => '', 'percent' => '12']]);
});

it('saves the scheme through the agency dialog and loads it back', function () {
    Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->set('a_flat_rate_on', true)
        // The first-year rate, then the full one a year later; typed out of
        // order and with a comma, as a French keyboard would.
        ->set('a_flat_rates.0.from', '2026-04-01')
        ->set('a_flat_rates.0.percent', '16,5')
        ->call('addFlatRate')
        ->set('a_flat_rates.1.from', '2025-04-01')
        ->set('a_flat_rates.1.percent', '15.5%')
        ->call('saveAgency')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="agency-flat-rate-badge"')
        ->assertSee('Flat Rate Scheme 16.5%');

    $agency = $this->agency->fresh();

    expect($agency->flat_rate_scheme)->toBe([
        'rates' => [
            ['from' => '2025-04-01', 'basis_points' => 1550],
            ['from' => '2026-04-01', 'basis_points' => 1650],
        ],
        'left_on' => null,
    ])
        ->and($agency->flatRateIncomeAccount->name)->toBe(SaveTaxAgency::FLAT_RATE_INCOME_ACCOUNT_NAME)
        ->and($agency->flatRateExpenseAccount->name)->toBe(SaveTaxAgency::FLAT_RATE_EXPENSE_ACCOUNT_NAME);

    Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->assertSet('a_flat_rate_on', true)
        ->assertSet('a_flat_rates', [
            ['from' => '2025-04-01', 'percent' => '15.5'],
            ['from' => '2026-04-01', 'percent' => '16.5'],
        ])
        ->assertSet('a_flat_rate_left_on', '')
        ->assertSet('a_flat_rate_income_account_id', $agency->flat_rate_income_account_id)
        ->assertSet('a_flat_rate_expense_account_id', $agency->flat_rate_expense_account_id);
});

it('saves a chosen account, a leaving date and a removed rate', function () {
    frsUiJoinScheme([
        ['from' => '2025-04-01', 'basis_points' => 1550],
        ['from' => '2026-04-01', 'basis_points' => 1650],
    ]);

    $otherIncome = Account::query()->where('code', '4000')->firstOrFail();

    Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->call('removeFlatRate', 1)
        ->set('a_flat_rate_left_on', '2026-10-01')
        ->set('a_flat_rate_income_account_id', $otherIncome->id)
        ->call('saveAgency')
        ->assertHasNoErrors()
        // Left on 1 October, so no rate is in force today.
        ->assertDontSeeHtml('data-test="agency-flat-rate-badge"');

    $agency = $this->agency->fresh();

    expect($agency->flat_rate_scheme)->toBe([
        'rates' => [['from' => '2025-04-01', 'basis_points' => 1550]],
        'left_on' => '2026-10-01',
    ])
        ->and($agency->flat_rate_income_account_id)->toBe($otherIncome->id)
        ->and($agency->flatRateExpenseAccount->name)->toBe(SaveTaxAgency::FLAT_RATE_EXPENSE_ACCOUNT_NAME);
});

it('shows what is wrong with the scheme at the dialog’s own fields', function () {
    $component = Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->set('a_flat_rate_on', true);

    // No start date; the rate is fine.
    $component->call('saveAgency')->assertHasErrors(['a_flat_rates.0.from'])->assertHasNoErrors(['a_flat_rates.0.percent']);

    // Not a percentage at all, then one out of range.
    $component->set('a_flat_rates.0.from', '2025-04-01')
        ->set('a_flat_rates.0.percent', 'sixteen')
        ->call('saveAgency')
        ->assertHasErrors(['a_flat_rates.0.percent'])
        ->set('a_flat_rates.0.percent', '16.555')
        ->call('saveAgency')
        ->assertHasErrors(['a_flat_rates.0.percent'])
        ->set('a_flat_rates.0.percent', '100')
        ->call('saveAgency')
        ->assertHasErrors(['a_flat_rates.0.percent']);

    // Left before the rate starts, and the payable account as the income account.
    $component->set('a_flat_rates.0.percent', '16.5')
        ->set('a_flat_rate_left_on', '2025-01-01')
        ->set('a_flat_rate_income_account_id', $this->agency->payable_account_id)
        ->call('saveAgency')
        ->assertHasErrors(['a_flat_rate_left_on', 'a_flat_rate_income_account_id']);

    // No rate at all.
    $component->call('removeFlatRate', 0)
        ->set('a_flat_rate_left_on', '')
        ->set('a_flat_rate_income_account_id', null)
        ->call('saveAgency')
        ->assertHasErrors(['a_flat_rates']);

    expect($this->agency->fresh()->flat_rate_scheme)->toBeNull();
});

it('refuses, in the dialog, a payable account that is one of the scheme accounts', function () {
    $agency = frsUiJoinScheme();

    // The dialog loads the agency's scheme accounts into their pickers, so
    // the clash is reported at the scheme account…
    $component = Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $agency->id)
        ->assertSet('a_flat_rate_income_account_id', $agency->flat_rate_income_account_id)
        ->set('a_payable_account_id', $agency->flat_rate_income_account_id)
        ->call('saveAgency')
        ->assertHasErrors(['a_flat_rate_income_account_id']);

    // …and at the payable account when that picker is left blank, which
    // keeps the agency's current account.
    $component->set('a_flat_rate_income_account_id', null)
        ->call('saveAgency')
        ->assertHasErrors(['a_payable_account_id'])
        ->assertHasNoErrors(['a_flat_rate_income_account_id']);

    expect($agency->fresh()->payable_account_id)->toBe($this->agency->payable_account_id);
});

it('turns the scheme off and lets go of its accounts', function () {
    frsUiJoinScheme();

    expect($this->agency->flat_rate_income_account_id)->not->toBeNull();

    Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->assertSet('a_flat_rate_on', true)
        ->set('a_flat_rate_on', false)
        ->call('saveAgency')
        ->assertHasNoErrors();

    $agency = $this->agency->fresh();

    expect($agency->flat_rate_scheme)->toBeNull()
        ->and($agency->flat_rate_income_account_id)->toBeNull()
        ->and($agency->flat_rate_expense_account_id)->toBeNull();
});

it('leaves the scheme alone when a Canadian company saves an agency', function () {
    $canadian = Company::factory()->create();
    $canadian->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $canadian);

    // The browser can set the properties even though the block is not shown.
    Livewire::test('pages::settings.lists.tax-codes', ['company' => $canadian])
        ->call('openAgencyCreate')
        ->set('a_name', 'City of Toronto')
        ->set('a_flat_rate_on', true)
        ->set('a_flat_rates', [['from' => '2025-04-01', 'percent' => '16.5']])
        ->call('saveAgency')
        ->assertHasNoErrors();

    expect(TaxAgency::query()->where('name', 'City of Toronto')->firstOrFail()->flat_rate_scheme)->toBeNull();
});

it('refuses the agency dialog’s save to a member who may only view tax codes', function () {
    $viewer = grantedMember($this->company, [Activity::TaxCodes->value => Grant::partial(PermissionAction::View)]);

    Livewire::actingAs($viewer)
        ->test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->set('editingAgencyId', $this->agency->id)
        ->set('a_name', $this->agency->name)
        ->set('a_flat_rate_on', true)
        ->set('a_flat_rates', [['from' => '2025-04-01', 'percent' => '16.5']])
        ->call('saveAgency')
        ->assertForbidden();

    expect($this->agency->fresh()->flat_rate_scheme)->toBeNull();

    // With Modify the same call goes through.
    $editor = grantedMember($this->company, [Activity::TaxCodes->value => Grant::partial(PermissionAction::View, PermissionAction::Modify)]);

    Livewire::actingAs($editor)
        ->test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->call('openAgencyEdit', $this->agency->id)
        ->set('a_flat_rate_on', true)
        ->set('a_flat_rates.0.from', '2025-04-01')
        ->call('saveAgency')
        ->assertHasNoErrors();

    expect($this->agency->fresh()->flatRateScheme()?->rateOn('2026-02-01'))->toBe(1650);
});

/*
|--------------------------------------------------------------------------
| The tax return form
|--------------------------------------------------------------------------
*/

it('shows the scheme on the return form only when the period is under it', function () {
    frsUiInvoice('2026-02-10', 1000000);

    frsUiForm()
        ->assertDontSeeHtml('data-test="flat-rate-panel"')
        ->assertDontSeeHtml('data-test="preview-flat-rate"')
        ->assertDontSee('Outside the scheme');

    frsUiJoinScheme();

    $component = frsUiForm()
        ->assertSeeHtml('data-test="flat-rate-panel"')
        ->assertSeeHtml('data-test="outside-scheme-help"')
        ->assertSee('Outside the scheme')
        ->assertSee('Worked out live until the return is filed.');

    $html = $component->html();

    // Collected stays the VAT charged; the scheme's tile makes the four add up.
    expect(frsUiText($html, 'preview-collected'))->toBe('2,000.00')
        ->and(frsUiText($html, 'preview-flat-rate'))->toBe('-20.00')
        ->and(frsUiText($html, 'preview-net'))->toBe('1,980.00')
        ->and(frsUiText($html, 'flat-rate-segment-turnover'))->toBe('£12,000.00')
        ->and(frsUiText($html, 'flat-rate-segment-rate'))->toBe('16.5%')
        ->and(frsUiText($html, 'flat-rate-segment-vat'))->toBe('£1,980.00')
        ->and(frsUiText($html, 'flat-rate-vat-charged'))->toBe('-£2,000.00')
        ->and(frsUiText($html, 'flat-rate-effect'))->toBe('-£20.00')
        ->and(frsUiText($html, 'reconciliation-return-flat-rate'))->toBe('-20.00')
        ->and(frsUiText($html, 'reconciliation-difference'))->toBe('0.00');

    // What filing will post: DR VAT payable £20 / CR the scheme's income account.
    $component->assertSee('Filing will post')
        ->assertSee($this->agency->payableAccount->code.' — '.$this->agency->payableAccount->displayName())
        ->assertSee($this->agency->flatRateIncomeAccount->code.' — '.SaveTaxAgency::FLAT_RATE_INCOME_ACCOUNT_NAME);

    expect($html)->toContain('data-test="flat-rate-journal-income-debit"')
        ->and($html)->toContain('data-test="flat-rate-journal-income-credit"')
        // No purchases, so nothing to write off to the Irrecoverable VAT account.
        ->and($html)->not->toContain('data-test="flat-rate-journal-expense-debit"');
});

it('moves a purchase outside the scheme from the return form, and back', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);
    $bill = frsUiBill('2026-02-20', 500000);
    $lineId = frsUiLineId(Bill::class, $bill->id);

    $component = frsUiForm()->assertSeeHtml('data-test="outside-scheme-line-'.$lineId.'"');

    // In the scheme the £1,000 input VAT is not reclaimed: £1,980 is owed.
    expect($component->instance()->preview->netCents)->toBe(198000)
        ->and($component->instance()->preview->flatRate->inputVatNotReclaimedCents())->toBe(100000);

    $component->call('toggleOutsideScheme', $lineId)
        ->assertSet('outsideSchemeLineIds', [$lineId])
        // £6,000 including VAT clears the capital goods minimum.
        ->assertDontSeeHtml('data-test="small-outside-purchase-warning"');

    // Outside it the £1,000 is reclaimed: £1,980 − £1,000.
    expect($component->instance()->preview->netCents)->toBe(98000)
        ->and($component->instance()->preview->flatRate->inputVatNotReclaimedCents())->toBe(0)
        ->and($component->instance()->preview->flatRate->outsideInputVatCents())->toBe(100000)
        ->and(frsUiText($component->html(), 'preview-net'))->toBe('980.00')
        ->and(frsUiText($component->html(), 'flat-rate-outside-input-vat'))->toBe('£1,000.00');

    $component->call('toggleOutsideScheme', $lineId)->assertSet('outsideSchemeLineIds', []);

    expect($component->instance()->preview->netCents)->toBe(198000);
});

it('moves a whole document: unticking either line of a voided purchase brings both back', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);
    $bill = frsUiBill('2026-02-20', 500000);
    app(BillPoster::class)->void($bill, CarbonImmutable::parse('2026-03-05'));

    // The bill and its reversal are both on the return.
    $lineIds = app(TaxReturnCalculator::class)
        ->calculate($this->agency, $this->start, $this->end)
        ->returnLines()
        ->filter(fn (array $line) => $line['source_type'] === Bill::class && (int) $line['source_id'] === $bill->id)
        ->pluck('journal_line_id')
        ->map(fn ($id) => (int) $id)
        ->values()
        ->all();

    expect($lineIds)->toHaveCount(2);

    $outside = fn ($component) => $component->instance()->preview->returnLines()
        ->filter(fn (array $line) => $line['scheme'] === 'outside')
        ->pluck('journal_line_id')
        ->map(fn ($id) => (int) $id)
        ->sort()
        ->values()
        ->all();

    // One tick takes both lines outside the scheme…
    $component = frsUiForm()->call('toggleOutsideScheme', $lineIds[0])->assertSet('outsideSchemeLineIds', [$lineIds[0]]);

    expect($outside($component))->toBe($lineIds);

    // …and clicking the other line, which shows as ticked, clears the tick.
    $component->call('toggleOutsideScheme', $lineIds[1])->assertSet('outsideSchemeLineIds', []);

    expect($outside($component))->toBe([]);
});

it('saves the ticks with the draft and loads them back', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);
    $bill = frsUiBill('2026-02-20', 500000);
    $lineId = frsUiLineId(Bill::class, $bill->id);

    frsUiForm()
        ->set('tax_return_no', 'TR-FRS-TICK')
        ->call('toggleOutsideScheme', $lineId)
        ->call('saveDraft')
        ->assertHasNoErrors();

    $return = TaxReturn::where('tax_return_no', 'TR-FRS-TICK')->firstOrFail();

    expect($return->outside_scheme_journal_line_ids)->toBe([$lineId])
        ->and($return->net_cents)->toBe(98000);

    Livewire::test('pages::tax-returns.form', ['company' => $this->company, 'tax_return' => $return])
        ->assertSet('outsideSchemeLineIds', [$lineId])
        ->call('toggleOutsideScheme', $lineId)
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect($return->fresh()->outside_scheme_journal_line_ids)->toBe([])
        ->and($return->fresh()->net_cents)->toBe(198000);
});

it('only saves a tick that matches a line the preview treats as outside the scheme', function () {
    frsUiJoinScheme();
    $invoice = frsUiInvoice('2026-02-10', 1000000);
    $bill = frsUiBill('2026-02-20', 500000);
    $billLine = frsUiLineId(Bill::class, $bill->id);
    $invoiceLine = frsUiLineId(Invoice::class, $invoice->id);

    // Ids the browser made up are dropped; the real one stays.
    frsUiForm()
        ->set('tax_return_no', 'TR-FRS-FORGED')
        ->set('outsideSchemeLineIds', [$billLine, 987654, 0, -3])
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect(TaxReturn::where('tax_return_no', 'TR-FRS-FORGED')->firstOrFail()->outside_scheme_journal_line_ids)->toBe([$billLine]);

    // A period the line is no longer in drops it too.
    frsUiForm()
        ->set('tax_return_no', 'TR-FRS-STALE')
        ->call('toggleOutsideScheme', $billLine)
        ->call('toggleOutsideScheme', $invoiceLine)
        ->set('period_start', '2026-02-01')
        ->set('period_end', '2026-02-15')
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect(TaxReturn::where('tax_return_no', 'TR-FRS-STALE')->firstOrFail()->outside_scheme_journal_line_ids)->toBe([$invoiceLine]);
});

it('saves no ticks for an agency that is not on the scheme', function () {
    frsUiInvoice('2026-02-10', 1000000);
    $bill = frsUiBill('2026-02-20', 500000);
    $lineId = frsUiLineId(Bill::class, $bill->id);

    frsUiForm()
        ->set('tax_return_no', 'TR-FRS-NONE')
        // The method does nothing here, and a property set by hand is dropped.
        ->call('toggleOutsideScheme', $lineId)
        ->assertSet('outsideSchemeLineIds', [])
        ->set('outsideSchemeLineIds', [$lineId])
        ->call('saveDraft')
        ->assertHasNoErrors();

    $return = TaxReturn::where('tax_return_no', 'TR-FRS-NONE')->firstOrFail();

    expect($return->outside_scheme_journal_line_ids)->toBe([])
        // Unchanged from today: £2,000 collected less £1,000 reclaimed.
        ->and($return->net_cents)->toBe(100000);
});

it('fixes output VAT with no sales document outside the scheme', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);

    // VAT keyed straight onto the payable account by a manual journal entry.
    $entry = app(JournalPoster::class)->post(app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-03-01',
        'memo' => 'Manual VAT entry',
        'lines' => [
            ['account_id' => $this->income->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->agency->payable_account_id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ]));

    $lineId = (int) app(TaxReturnCalculator::class)
        ->calculate($this->agency, $this->start, $this->end)
        ->returnLines()
        ->first(fn (array $line) => (int) $line['entry_id'] === $entry->id)['journal_line_id'];

    $component = frsUiForm()
        ->assertSeeHtml('data-test="outside-scheme-fixed-'.$lineId.'"')
        ->assertDontSeeHtml('data-test="outside-scheme-line-'.$lineId.'"');

    $before = $component->instance()->preview->netCents;

    // £1,980 flat rate VAT plus the £50, due in full.
    expect($before)->toBe(203000);

    $component->call('toggleOutsideScheme', $lineId)->assertSet('outsideSchemeLineIds', []);

    expect($component->instance()->preview->netCents)->toBe($before);
});

it('fixes the void of a purchase a filed return reclaimed outside the scheme', function () {
    frsUiJoinScheme();
    $bill = frsUiBill('2026-02-20', 500000);   // £5,000.00 + £1,000.00 VAT

    // Q1 reclaims the VAT outside the scheme and is filed.
    app(TaxReturnFiler::class)->file(app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => $this->start->toDateString(),
        'period_end' => $this->end->toDateString(),
        'outside_scheme_journal_line_ids' => [frsUiLineId(Bill::class, $bill->id)],
    ]));

    app(BillPoster::class)->void($bill, CarbonImmutable::parse('2026-04-20'));

    $component = Livewire::test('pages::tax-returns.form', ['company' => $this->company])
        ->set('tax_agency_id', $this->agency->id)
        ->set('period_start', '2026-04-01')
        ->set('period_end', '2026-06-30')
        ->assertSeeHtml('data-test="outside-scheme-credits-help"');

    $reversal = $component->instance()->preview->returnLines()->sole();
    $lineId = (int) $reversal['journal_line_id'];

    // Outside with the purchase it reverses: ticked, and not the reviewer's to move.
    expect($reversal['scheme'])->toBe('outside_with_original')
        ->and($component->instance()->preview->netCents)->toBe(100000);

    $component
        ->assertSeeHtml('data-test="outside-scheme-fixed-'.$lineId.'"')
        ->assertDontSeeHtml('data-test="outside-scheme-line-'.$lineId.'"')
        ->assertSee('This is the void of a transaction that a filed return accounted for outside the scheme')
        ->call('toggleOutsideScheme', $lineId)
        ->assertSet('outsideSchemeLineIds', []);

    expect($component->instance()->preview->netCents)->toBe(100000);

    // The £1,000 refund of Q1 was never received, so the difference is accepted.
    $component->set('acceptDifference', true)->call('fileReturn')->assertHasNoErrors();

    $filed = TaxReturn::query()->where('period_start', '2026-04-01')->sole();

    expect($filed->status)->toBe(TaxReturnStatus::Filed)
        ->and($filed->outside_scheme_journal_line_ids)->toBe([])
        ->and($filed->vat_boxes['box4'])->toBe(-100000)
        ->and($filed->vat_boxes['box7'])->toBe(-500000);

    // The filed page marks it from the treatment frozen on the line.
    $html = Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $filed])->html();

    expect(substr_count($html, 'data-test="outside-scheme-badge"'))->toBe(1);
});

it('warns, without blocking, when a purchase ticked outside the scheme is under £2,000 including VAT', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);
    $small = frsUiBill('2026-02-20', 100000);   // £1,200.00 including VAT
    $lineId = frsUiLineId(Bill::class, $small->id);

    $component = frsUiForm()
        ->set('tax_return_no', 'TR-FRS-SMALL')
        ->assertDontSeeHtml('data-test="small-outside-purchase-warning"')
        ->call('toggleOutsideScheme', $lineId)
        ->assertSeeHtml('data-test="small-outside-purchase-warning"')
        ->assertSee('Some purchases outside the scheme cost less than £2,000 including VAT.')
        ->assertSee('£1,200.00');

    expect($component->instance()->smallOutsidePurchases)->toHaveCount(1)
        ->and($component->instance()->smallOutsidePurchases[0]['gross_cents'])->toBe(120000)
        ->and($component->instance()->canFile)->toBeTrue();

    // It is only a warning: the return files with the tick in place.
    $component->call('fileReturn')->assertHasNoErrors();

    $return = TaxReturn::where('tax_return_no', 'TR-FRS-SMALL')->firstOrFail();

    expect($return->status)->toBe(TaxReturnStatus::Filed)
        ->and($return->outside_scheme_journal_line_ids)->toBe([$lineId])
        // £1,980 flat rate VAT less the £200 reclaimed.
        ->and($return->net_cents)->toBe(178000);
});

/*
|--------------------------------------------------------------------------
| The tax return show page
|--------------------------------------------------------------------------
*/

it('shows the scheme live on a draft and as filed once the return is filed', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);
    frsUiBill('2026-02-20', 100000);

    $return = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => $this->start->toDateString(),
        'period_end' => $this->end->toDateString(),
    ]);

    $draft = Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return])
        ->assertSeeHtml('data-test="flat-rate-panel"')
        ->assertSee('Filing will post')
        ->assertSee($this->agency->flatRateExpenseAccount->code.' — '.SaveTaxAgency::FLAT_RATE_EXPENSE_ACCOUNT_NAME)
        ->assertDontSee('Posted to the ledger as');

    $html = $draft->html();

    // £2,000 charged − £200 input VAT + the scheme's £180 = £1,980 owed.
    expect(frsUiText($html, 'tax-return-collected'))->toBe('2,000.00')
        ->and(frsUiText($html, 'tax-return-paid'))->toBe('200.00')
        ->and(frsUiText($html, 'tax-return-flat-rate'))->toBe('180.00')
        ->and(frsUiText($html, 'tax-return-net'))->toBe('1,980.00')
        ->and(frsUiText($html, 'flat-rate-vat'))->toBe('£1,980.00')
        ->and(frsUiText($html, 'flat-rate-input-vat'))->toBe('£200.00')
        ->and(frsUiText($html, 'flat-rate-effect'))->toBe('£180.00')
        ->and(frsUiText($html, 'vat-box-1-amount'))->toBe('£1,980.00')
        ->and(frsUiText($html, 'vat-box-4-amount'))->toBe('£0.00')
        ->and(frsUiText($html, 'vat-box-6-amount'))->toBe('£12,000')
        ->and(frsUiText($html, 'reconciliation-return-flat-rate'))->toBe('180.00')
        ->and(substr_count($html, 'Worked out live until the return is filed.'))->toBe(2);

    // Filed from the page itself.
    $filed = Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return])
        ->call('file')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="flat-rate-panel"')
        ->assertSee('Posted on filing')
        ->assertSee('Posted to the ledger as')
        ->assertSeeHtml('data-test="flat-rate-entry-link"');

    $return = $return->fresh();

    expect($return->status)->toBe(TaxReturnStatus::Filed)
        ->and($return->flat_rate)->not->toBeNull()
        ->and(substr_count($filed->html(), 'As filed.'))->toBe(2);

    // The agency moves to another rate afterwards; the filed return does not.
    frsUiJoinScheme([['from' => '2025-04-01', 'basis_points' => 1000]]);

    $html = Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return->fresh()])
        ->assertSee('As filed.')
        ->html();

    expect(frsUiText($html, 'flat-rate-segment-rate'))->toBe('16.5%')
        ->and(frsUiText($html, 'flat-rate-segment-vat'))->toBe('£1,980.00')
        ->and(frsUiText($html, 'tax-return-flat-rate'))->toBe('180.00')
        ->and(frsUiText($html, 'tax-return-net'))->toBe('1,980.00')
        ->and(frsUiText($html, 'reconciliation-difference'))->toBe('0.00');
});

it('marks a line outside the scheme on the show page', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);
    $bill = frsUiBill('2026-02-20', 500000);

    $return = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => $this->start->toDateString(),
        'period_end' => $this->end->toDateString(),
        'outside_scheme_journal_line_ids' => [frsUiLineId(Bill::class, $bill->id)],
    ]);

    $html = Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return])->html();

    expect(substr_count($html, 'data-test="outside-scheme-badge"'))->toBe(1)
        ->and(frsUiText($html, 'vat-box-4-amount'))->toBe('£1,000.00')
        ->and(frsUiText($html, 'vat-box-7-amount'))->toBe('£5,000');

    app(TaxReturnFiler::class)->file($return);

    $html = Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return->fresh()])->html();

    expect(substr_count($html, 'data-test="outside-scheme-badge"'))->toBe(1);
});

it('marks every line outside the scheme on a filed return, ticked or not', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);

    // Output VAT keyed straight onto the VAT account: always outside, never ticked.
    app(JournalPoster::class)->post(app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-03-01',
        'memo' => 'Manual VAT entry',
        'lines' => [
            ['account_id' => $this->income->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->agency->payable_account_id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ]));

    $return = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => $this->start->toDateString(),
        'period_end' => $this->end->toDateString(),
    ]);

    $draft = Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return])->html();

    app(TaxReturnFiler::class)->file($return);

    $filed = Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return->fresh()])->html();

    // The same line carries the badge before and after filing.
    expect(substr_count($draft, 'data-test="outside-scheme-badge"'))->toBe(1)
        ->and(substr_count($filed, 'data-test="outside-scheme-badge"'))->toBe(1)
        ->and($return->fresh()->lines->pluck('flat_rate_treatment')->map->value->all())->toBe(['in_scheme', 'always_outside']);
});

it('shows no scheme on the return of an agency that is not on it', function () {
    frsUiInvoice('2026-02-10', 1000000);

    $return = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => $this->start->toDateString(),
        'period_end' => $this->end->toDateString(),
    ]);

    Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return])
        ->assertSeeHtml('data-test="vat-boxes"')
        ->assertDontSeeHtml('data-test="flat-rate-panel"')
        ->assertDontSeeHtml('data-test="tax-return-flat-rate"')
        ->assertDontSeeHtml('data-test="reconciliation-return-flat-rate"');
});

/*
|--------------------------------------------------------------------------
| The reports
|--------------------------------------------------------------------------
*/

it('shows the scheme and a gross Box 6 on the VAT Return report', function () {
    frsUiJoinScheme();
    frsUiInvoice('2026-02-10', 1000000);

    $component = Livewire::test('pages::reports.vat-return', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->assertSeeHtml('data-test="flat-rate-panel"')
        ->assertSeeHtml('data-test="vat-return-flat-rate-note"')
        ->assertSee('You owe HM Revenue & Customs £1,980.00 for this period.')
        ->assertSee('The Flat Rate Scheme is worked out once it is turned on for the tax agency')
        // The note no longer says the flat rate is left to other software.
        ->assertDontSee('special schemes (flat rate')
        ->assertDontSee('at its value before VAT, in whole pounds');

    $html = $component->html();

    expect(frsUiText($html, 'vat-box-1-amount'))->toBe('£1,980.00')
        ->and(frsUiText($html, 'vat-box-4-amount'))->toBe('£0.00')
        ->and(frsUiText($html, 'vat-box-5-amount'))->toBe('£1,980.00')
        // Gross: £10,000 of sales plus the £2,000 VAT charged on them.
        ->and(frsUiText($html, 'vat-box-6-amount'))->toBe('£12,000')
        ->and(frsUiText($html, 'vat-box-7-amount'))->toBe('£0')
        ->and(frsUiText($html, 'flat-rate-segment-turnover'))->toBe('£12,000.00')
        ->and(frsUiText($html, 'flat-rate-segment-vat'))->toBe('£1,980.00');
});

it('splits the VAT Return report’s panel where the flat rate changes', function () {
    frsUiJoinScheme([
        ['from' => '2025-04-01', 'basis_points' => 1550],
        ['from' => '2026-02-01', 'basis_points' => 1650],
    ]);
    frsUiInvoice('2026-01-15', 1000000);
    frsUiInvoice('2026-02-10', 1000000);

    $html = Livewire::test('pages::reports.vat-return', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->assertSee('2026-01-01 → 2026-01-31')
        ->assertSee('2026-02-01 → 2026-03-31')
        ->assertSee('15.5%')
        ->html();

    // £12,000 at 15.5% is £1,860; £12,000 at 16.5% is £1,980.
    expect(substr_count($html, 'data-test="flat-rate-segment"'))->toBe(2)
        ->and(frsUiText($html, 'flat-rate-turnover'))->toBe('£24,000.00')
        ->and(frsUiText($html, 'vat-box-1-amount'))->toBe('£3,840.00')
        ->and(frsUiText($html, 'vat-box-6-amount'))->toBe('£24,000');
});

it('leaves the VAT Return report as it was for an agency that is not on the scheme', function () {
    frsUiInvoice('2026-02-10', 1000000);

    $html = Livewire::test('pages::reports.vat-return', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->assertDontSeeHtml('data-test="flat-rate-panel"')
        ->assertDontSeeHtml('data-test="vat-return-flat-rate-note"')
        ->assertSee('at its value before VAT, in whole pounds')
        ->assertSee('LineLedger does not submit VAT returns.')
        ->html();

    expect(frsUiText($html, 'vat-box-1-amount'))->toBe('£2,000.00')
        ->and(frsUiText($html, 'vat-box-6-amount'))->toBe('£10,000');
});

it('describes Box 6 as including VAT only when the return is under the scheme', function () {
    // HMRC's own wording, and what the box holds under the scheme (VAT Notice
    // 700/12 §4.1): the sales in the scheme count including VAT.
    $excluding = 'Total value of sales and all other outputs, excluding VAT';
    $including = 'Total value of sales and all other outputs, including VAT on Flat Rate Scheme sales';

    frsUiInvoice('2026-02-10', 1000000);

    $return = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => $this->start->toDateString(),
        'period_end' => $this->end->toDateString(),
    ]);

    $report = fn () => Livewire::actingAs($this->owner)
        ->test('pages::reports.vat-return', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31');
    $csv = fn (): string => base64_decode($report()->call('exportCsv')->effects['download']['content']);
    $show = fn () => Livewire::actingAs($this->owner)
        ->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return->fresh()]);

    // Not on the scheme: every box reads as it always has.
    $report()->assertSee($excluding)->assertDontSee($including);
    $show()->assertSee($excluding)->assertDontSee($including);
    expect($csv())->toContain($excluding)->not->toContain($including);

    frsUiJoinScheme();

    // On the scheme: the report, its CSV and the draft return all say so.
    $report()->assertSee($including)->assertDontSee($excluding);
    $show()->assertSee($including)->assertDontSee($excluding);
    expect($csv())->toContain($including)->not->toContain($excluding);

    // Purchases are still counted before VAT, so Box 7 keeps its wording.
    $report()->assertSee('Total value of purchases and all other inputs, excluding VAT');

    // A filed return reads its frozen record, whatever the agency does next.
    app(TaxReturnFiler::class)->file($return->fresh());
    app(SaveTaxAgency::class)->handle(['name' => $this->agency->name, 'flat_rate_scheme' => null], $this->agency->fresh());

    $show()->assertSee('As filed.')->assertSee($including)->assertDontSee($excluding);
});

it('points the Sales Tax report at the VAT Return for an agency on the scheme', function () {
    frsUiInvoice('2026-02-10', 1000000);

    Livewire::test('pages::reports.sales-tax', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->assertDontSeeHtml('data-test="sales-tax-flat-rate"');

    frsUiJoinScheme();

    Livewire::actingAs($this->owner)
        ->test('pages::reports.sales-tax', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->assertSeeHtml('data-test="sales-tax-flat-rate"')
        ->assertSee('This period is under the Flat Rate Scheme for '.$this->agency->label().'.')
        ->assertSeeHtml('data-test="sales-tax-flat-rate-link"')
        ->assertSeeHtml('agency='.$this->agency->id)
        // The report itself still shows the VAT in the books.
        ->assertSee('2,000.00');

    // Left the scheme before the period: the normal rules, so no callout.
    frsUiJoinScheme([['from' => '2025-04-01', 'basis_points' => 1650]], '2025-10-01');

    Livewire::test('pages::reports.sales-tax', ['company' => $this->company])
        ->set('startDate', '2026-01-01')
        ->set('endDate', '2026-03-31')
        ->assertDontSeeHtml('data-test="sales-tax-flat-rate"');
});
