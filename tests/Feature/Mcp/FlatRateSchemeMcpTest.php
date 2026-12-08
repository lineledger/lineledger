<?php

declare(strict_types=1);

use App\Actions\MasterData\SaveTaxAgency;
use App\Enums\BillType;
use App\Enums\Country;
use App\Mcp\Resources\CompanyProfileResource;
use App\Mcp\Resources\TaxCodesResource;
use App\Mcp\Tools\CompanyProfileTool;
use App\Mcp\Tools\SalesTaxTool;
use App\Mcp\Tools\TaxCodesTool;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\TaxCalculator;
use App\Support\Mcp\FlatRateSchemeNote;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Request;

/*
|--------------------------------------------------------------------------
| UK VAT Flat Rate Scheme on the MCP server (issue #323)
|--------------------------------------------------------------------------
|
| The company profile and the tax-codes listing name the scheme and the flat
| rate in force today, and the sales-tax tool takes a scheme agency's net owing
| from the tax return's own sums. An agency that is not on the scheme reads
| exactly as it did before.
|
*/

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::UnitedKingdom)->create([
        'name' => 'Bramley Consulting Ltd',
        'address_region' => 'ENG',
    ]);
    bindMcpTenant($this->company);

    $this->vat = TaxCode::where('code', 'VAT')->firstOrFail();
    $this->agency = $this->vat->agency;
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
    Auth::forgetGuards();
});

/**
 * Put the agency on the scheme through the shared action, as the settings page
 * and the API do.
 *
 * @param  list<array{from: string, basis_points: int}>  $rates
 */
function frsMcpJoinScheme(array $rates = [['from' => '2025-04-01', 'basis_points' => 1650]], ?string $leftOn = null): TaxAgency
{
    test()->agency = app(SaveTaxAgency::class)->handle([
        'name' => test()->agency->name,
        'flat_rate_scheme' => ['rates' => $rates, 'left_on' => $leftOn],
    ], test()->agency)->fresh();

    return test()->agency;
}

/**
 * @return array<string, mixed>
 */
function frsMcpStandardRatedLine(int $netPence, Account $account): array
{
    $totals = app(TaxCalculator::class)->line('1', $netPence, test()->vat);

    return [
        'account_id' => $account->id,
        'description' => 'Standard rated',
        'quantity' => '1',
        'unit_price_cents' => $netPence,
        'tax_code_id' => test()->vat->id,
        'line_subtotal_cents' => $totals['subtotal_cents'],
        'line_tax_cents' => $totals['tax_cents'],
        'line_total_cents' => $totals['total_cents'],
        'line_order' => 0,
    ];
}

function frsMcpInvoice(string $date, int $netPence): void
{
    $customer = Contact::firstOrCreate(['display_name' => 'Customer Ltd'], ['is_customer' => true]);

    $invoice = Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => 'INV-'.uniqid(),
        'invoice_date' => $date,
        'due_date' => $date,
    ]);
    $invoice->lines()->create(frsMcpStandardRatedLine($netPence, Account::query()->where('code', '4000')->firstOrFail()));

    app(InvoicePoster::class)->post($invoice);
}

function frsMcpBill(string $date, int $netPence): void
{
    $vendor = Contact::firstOrCreate(['display_name' => 'Supplier Ltd'], ['is_vendor' => true]);

    $bill = Bill::create([
        'contact_id' => $vendor->id,
        'bill_type' => BillType::Vendor->value,
        'bill_no' => 'B-'.uniqid(),
        'bill_date' => $date,
        'due_date' => $date,
    ]);
    $bill->lines()->create(frsMcpStandardRatedLine($netPence, Account::query()->where('code', '6040')->firstOrFail()));

    app(BillPoster::class)->post($bill);
}

function frsMcpSalesTax(string $start = '2026-01-01', string $end = '2026-03-31'): string
{
    $response = (new SalesTaxTool)->handle(new Request(['start' => $start, 'end' => $end]));

    expect($response->isError())->toBeFalse();

    return (string) $response->content();
}

/*
|--------------------------------------------------------------------------
| Sales tax tool
|--------------------------------------------------------------------------
*/

it('SalesTax: a Flat Rate Scheme agency owes the flat rate, not collected less paid', function () {
    frsMcpJoinScheme();
    frsMcpInvoice('2026-02-10', 1000000);   // £10,000 + £2,000 VAT
    frsMcpBill('2026-02-12', 100000);       // £1,000 + £200 VAT, not reclaimed

    $content = frsMcpSalesTax();

    expect($content)
        // The ledger's VAT, and the net a return for the period would show.
        ->toContain("- {$this->agency->name}: collected £2,000.00, paid £200.00, net owed £1,980.00")
        ->toContain('VAT Flat Rate Scheme: net owed is the flat rate VAT')
        ->toContain('Flat rate VAT £1,980.00: 16.5% of £12,000.00 turnover including VAT (Jan 1, 2026 – Mar 31, 2026)')
        ->toContain('VAT due in full outside the scheme: £0.00')
        ->toContain('Input VAT reclaimed outside the scheme: £0.00')
        ->toContain('Replaced by the flat rate: £2,000.00 of VAT charged on sales. Not reclaimed: £200.00 of input VAT.')
        // The totals add up: 2,000.00 − 200.00 + 180.00 = 1,980.00.
        ->toContain('Total collected: £2,000.00')
        ->toContain('Total paid: £200.00')
        ->toContain('Flat Rate Scheme effect on net owed: £180.00')
        ->toContain('Total net owed: £1,980.00')
        ->not->toContain('Part of this period is off the scheme');
});

it('SalesTax: a change of flat rate shows one calculation each side of the date', function () {
    frsMcpJoinScheme([
        ['from' => '2025-04-01', 'basis_points' => 1550],
        ['from' => '2026-02-15', 'basis_points' => 1650],
    ]);
    frsMcpInvoice('2026-01-20', 500000);   // £6,000 gross at 15.5% = £930.00
    frsMcpInvoice('2026-03-05', 500000);   // £6,000 gross at 16.5% = £990.00

    $content = frsMcpSalesTax();

    expect($content)
        ->toContain('Flat rate VAT £930.00: 15.5% of £6,000.00 turnover including VAT (Jan 1, 2026 – Feb 14, 2026)')
        ->toContain('Flat rate VAT £990.00: 16.5% of £6,000.00 turnover including VAT (Feb 15, 2026 – Mar 31, 2026)')
        ->toContain('net owed £1,920.00');
});

it('SalesTax: a period that straddles the joining date says part of it is off the scheme', function () {
    frsMcpJoinScheme([['from' => '2026-02-01', 'basis_points' => 1650]]);
    frsMcpInvoice('2026-01-20', 500000);   // before joining: £1,000 VAT due in full
    frsMcpInvoice('2026-03-05', 500000);   // on the scheme: £6,000 gross at 16.5% = £990.00

    $content = frsMcpSalesTax();

    expect($content)
        ->toContain('net owed £1,990.00')
        ->toContain('Flat rate VAT £990.00: 16.5% of £6,000.00 turnover including VAT (Feb 1, 2026 – Mar 31, 2026)')
        ->toContain('VAT due in full outside the scheme: £1,000.00')
        ->toContain('Part of this period is off the scheme');
});

it('SalesTax: an agency that is not on the scheme reads exactly as before', function () {
    frsMcpInvoice('2026-02-10', 1000000);
    frsMcpBill('2026-02-12', 100000);

    expect(frsMcpSalesTax())->toBe(implode("\n", [
        "Company: {$this->company->name}",
        'Period: Jan 1, 2026 – Mar 31, 2026',
        'Sales tax by agency (collected / paid / net owed):',
        '',
        "- {$this->agency->name}: collected £2,000.00, paid £200.00, net owed £1,800.00",
        '',
        'Total collected: £2,000.00',
        'Total paid: £200.00',
        'Total net owed: £1,800.00',
    ]));
});

it('SalesTax: a period wholly before the agency joined reads exactly as before', function () {
    frsMcpJoinScheme([['from' => '2026-04-01', 'basis_points' => 1650]]);
    frsMcpInvoice('2026-02-10', 1000000);
    frsMcpBill('2026-02-12', 100000);

    expect(frsMcpSalesTax())
        ->toContain("- {$this->agency->name}: collected £2,000.00, paid £200.00, net owed £1,800.00")
        ->toContain('Total net owed: £1,800.00')
        ->not->toContain('Flat Rate Scheme');
});

/*
|--------------------------------------------------------------------------
| Company profile and tax codes
|--------------------------------------------------------------------------
*/

it('CompanyProfile: names the scheme and the flat rate in force today', function () {
    CarbonImmutable::setTestNow('2026-06-15 12:00:00');
    frsMcpJoinScheme();

    $resourceText = (string) (new CompanyProfileResource)->handle(new Request([]))->content();
    $toolText = (string) (new CompanyProfileTool)->handle(new Request([]))->content();

    expect($resourceText)
        ->toContain("  {$this->agency->name} — VAT Flat Rate Scheme: on the scheme at 16.5% today (since Apr 1, 2025).")
        ->toContain('the VAT owed is the flat rate × turnover including VAT')
        ->toContain('capital goods of £2,000 or more including VAT')
        // Still a VAT-return organization.
        ->toContain('VAT: quarterly nine-box VAT return')
        ->and($toolText)->toBe($resourceText);
});

it('CompanyProfile: an organization that is not on the scheme reads exactly as before', function () {
    $content = (string) (new CompanyProfileTool)->handle(new Request([]))->content();

    expect($content)
        ->toContain('VAT: quarterly nine-box VAT return (VAT Return report); filed outside LineLedger through Making Tax Digital software.')
        ->not->toContain('Flat Rate Scheme');

    // Joining adds its lines and changes nothing else.
    frsMcpJoinScheme();
    $onScheme = (string) (new CompanyProfileTool)->handle(new Request([]))->content();
    $added = array_values(array_diff(explode("\n", $onScheme), explode("\n", $content)));

    expect(array_values(array_diff(explode("\n", $content), explode("\n", $onScheme))))->toBe([])
        ->and($added)->toHaveCount(2)
        ->and($added[0])->toContain('VAT Flat Rate Scheme: on the scheme at 16.5% today');
});

it('TaxCodes: marks an agency on the scheme with its flat rate', function () {
    CarbonImmutable::setTestNow('2026-06-15 12:00:00');

    $before = (string) (new TaxCodesTool)->handle(new Request([]))->content();
    expect($before)->not->toContain('Flat Rate Scheme');

    frsMcpJoinScheme();

    $resourceText = (string) (new TaxCodesResource)->handle(new Request([]))->content();
    $toolText = (string) (new TaxCodesTool)->handle(new Request([]))->content();
    $lines = explode("\n", $resourceText);
    $header = array_search("{$this->agency->name} (API id {$this->agency->id})", $lines, true);

    expect($header)->not->toBeFalse()
        // Directly under the agency, above its codes.
        ->and($lines[$header + 1])->toBe('  VAT Flat Rate Scheme: on the scheme at 16.5% today (since Apr 1, 2025). The codes below still set the VAT charged on each document.')
        ->and($resourceText)->toContain('VAT')
        ->and($toolText)->toBe($resourceText)
        // The one new line is the only difference from the listing before.
        ->and(array_values(array_diff($lines, explode("\n", $before))))->toBe([$lines[$header + 1]])
        ->and(array_values(array_diff(explode("\n", $before), $lines)))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| The note both listings share
|--------------------------------------------------------------------------
*/

it('FlatRateSchemeNote: describes each stage of an agency’s time on the scheme', function (string $today, string $expected) {
    $scheme = new FlatRateScheme([
        ['from' => '2025-04-01', 'basis_points' => 1550],
        ['from' => '2026-04-01', 'basis_points' => 1650],
    ], '2027-04-01');

    expect(FlatRateSchemeNote::for($scheme, CarbonImmutable::parse($today)))->toBe($expected);
})->with([
    'before joining' => ['2025-03-31', 'VAT Flat Rate Scheme: joins on Apr 1, 2025 at 15.5%; under the normal VAT rules until then.'],
    'at the first rate, with changes dated' => ['2025-04-01', 'VAT Flat Rate Scheme: on the scheme at 15.5% today (since Apr 1, 2025); 16.5% from Apr 1, 2026; back under the normal VAT rules from Apr 1, 2027.'],
    'at the later rate' => ['2026-12-07', 'VAT Flat Rate Scheme: on the scheme at 16.5% today (since Apr 1, 2025); back under the normal VAT rules from Apr 1, 2027.'],
    'the last day on the scheme' => ['2027-03-31', 'VAT Flat Rate Scheme: on the scheme at 16.5% today (since Apr 1, 2025); back under the normal VAT rules from Apr 1, 2027.'],
    'after leaving' => ['2027-04-01', 'VAT Flat Rate Scheme: left; back under the normal VAT rules since Apr 1, 2027. Was on the scheme from Apr 1, 2025, last at 16.5%.'],
]);

it('FlatRateSchemeNote: says nothing about changes when none are dated', function () {
    $scheme = new FlatRateScheme([['from' => '2025-04-01', 'basis_points' => 1200]]);

    expect(FlatRateSchemeNote::for($scheme, CarbonImmutable::parse('2026-12-07')))
        ->toBe('VAT Flat Rate Scheme: on the scheme at 12% today (since Apr 1, 2025).');
});
